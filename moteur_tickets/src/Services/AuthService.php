<?php
/**
 * POS - Service d'authentification (login caisse / code accès)
 * Les comptes sont stockés dans dbo.utilisateurs.
 */
namespace Pos\Services;
use Pos\Core\Database;
use Pos\Core\Session;
use Pos\Security\Password;
class AuthService
{
    private $db;
    public function __construct()
    {
        $this->db = Database::getInstance();
    }
    /**
     * Authentifie un code d'accès et ouvre la session caisse.
     * Retourne array(nom, profil, caisse) ou null si échec.
     */
    public function login($caisse, $code, $pointDeVente = null)
    {
        $code = trim((string)$code);
        if ($code === '') {
            return null;
        }
        // Trop d'essais ratés : aucun essai tant que le blocage dure (voir LoginThrottle).
        if (\Pos\Security\LoginThrottle::attente() > 0) {
            return null;
        }
        // Repère du code (voir database/migrations/006_pin_repere.sql) : désigne directement le compte,
        // une seule vérification bcrypt au lieu d'une par compte actif.
        $secret = (string)\Pos\Core\Config::getInstance()->getJwtSecret();
        // Clé dérivée, distincte du secret qui signe les jetons : une fuite de l'un ne donne pas l'autre.
        $cleRepere = $secret !== '' ? hash_hmac('sha256', 'pin-repere-v2', $secret) : '';
        $repere = $cleRepere !== '' ? hash_hmac('sha256', 'pin:' . $code, $cleRepere) : '';
        $repereDisponible = false;
        $user = null;
        $dejaVerifies = [];
        if ($repere !== '') {
            try {
                $candidats = $this->db->query(
                    "SELECT id, username, access_code_hash, legacy_profile, role
                     FROM dbo.utilisateurs
                     WHERE is_active = 1 AND pin_repere = ?",
                    [$repere]
                );
            } catch (\Exception $e) {
                $candidats = false;   // migration 006 pas encore appliquée
            }
            if (is_array($candidats)) {
                $repereDisponible = true;
                foreach ($candidats as $candidate) {
                    $dejaVerifies[$candidate['id']] = true;
                    if (Password::verify($code, $candidate['access_code_hash'])) {
                        $user = $candidate;
                        break;
                    }
                }
            }
        }
        if ($user === null) {
            // Pas de repère (1re connexion du compte, code changé, mauvais code) : tous les comptes actifs.
            $users = $this->db->query(
                "SELECT id, username, access_code_hash, legacy_profile, role
                 FROM dbo.utilisateurs
                 WHERE is_active = 1"
            );
            if ($users === false) {
                throw new \RuntimeException('Impossible de vérifier les identifiants.');
            }
            foreach ($users as $candidate) {
                if (isset($dejaVerifies[$candidate['id']])) {
                    continue;
                }
                if (Password::verify($code, $candidate['access_code_hash'])) {
                    $user = $candidate;
                    break;
                }
            }
            if ($user === null) {
                \Pos\Security\LoginThrottle::echec();
                return null;
            }
            if ($repereDisponible) {
                // Le repère suit le compte qui possède ce code (un repère ne désigne qu'un compte).
                $this->db->execute(
                    "UPDATE dbo.utilisateurs SET pin_repere = NULL WHERE pin_repere = ? AND id <> ?",
                    [$repere, $user['id']]
                );
                $this->db->execute(
                    "UPDATE dbo.utilisateurs SET pin_repere = ? WHERE id = ?",
                    [$repere, $user['id']]
                );
            }
        }
        \Pos\Security\LoginThrottle::succes();
        $role = $user['role'];
        $profil = in_array($role, ['super_admin', 'admin', 'manager'], true)
            ? '1'
            : $user['legacy_profile'];
        Session::login(
            $caisse,
            $user['username'],
            $profil,
            $pointDeVente,
            $user['id'],
            $role
        );
        // Session utilisateur en base : sert à rattacher ventes et billetages à cette session
        SessionRecordService::open($_SESSION['sid'], $user['id'], $user['username'], $caisse, $pointDeVente);
        return [
            'id'     => $user['id'],
            'nom'    => $user['username'],
            'profil' => $profil,
            'role'   => $role,
            'caisse' => $caisse,
        ];
    }
    public function logout()
    {
        Session::logout();
    }
}