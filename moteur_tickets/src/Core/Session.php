<?php
/**
 * POS - Gestion de session (auth caisse / utilisateur)
 *
 * Source de vérité : un jeton JWT signé, posé dans le cookie HttpOnly "pos_jwt".
 * À chaque requête, Session::start() le valide et remplit $_SESSION à partir de ses claims,
 * pour que les pages existantes continuent de lire $_SESSION. Sans jeton valide, toute
 * donnée d'authentification présente dans $_SESSION est effacée.
 */
namespace Pos\Core;

use Pos\Security\Jwt;

class Session
{
    const COOKIE_NAME = 'pos_jwt';
    const TTL_SECONDS = 43200; // 12 h : une journée de caisse

    private static $authKeys = ['caisse', 'nom', 'profil', 'point_de_vente', 'pos_user_id', 'pos_role', 'login_time', 'sid'];

    public static function start()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (headers_sent()) {
            throw new \RuntimeException('Impossible de démarrer la session après l’envoi des en-têtes.');
        }
        session_name('pos_session');
        // Cookie de session abîmé (caractères interdits) : session_start() afficherait un avertissement
        // qui casse la redirection en cours. On repart sur un identifiant neuf.
        if (isset($_COOKIE['pos_session']) && !preg_match('/^[a-zA-Z0-9,-]{1,128}$/D', (string)$_COOKIE['pos_session'])) {
            unset($_COOKIE['pos_session']);
            session_id(bin2hex(openssl_random_pseudo_bytes(16)));
        }
        session_start();
        if (!isset($_SESSION['initiated'])) {
            $_SESSION['initiated'] = time();
        }
        self::restoreFromToken();
    }

    public static function currentCaisse()
    {
        self::start();
        return isset($_SESSION['caisse']) ? $_SESSION['caisse'] : null;
    }

    public static function currentUser()
    {
        self::start();
        return isset($_SESSION['nom']) ? $_SESSION['nom'] : null;
    }

    public static function requireAuth()
    {
        self::start();
        if (!isset($_SESSION['caisse']) || $_SESSION['caisse'] === '') {
            \Pos\Http\Response::error('Authentification requise', 401);
        }
    }

    /**
     * Accès refusé : une page ouverte dans le navigateur renvoie vers l'accueil par défaut de l'utilisateur
     * (gérant/admin : accueil.php, caissier : accueil_user.php) au lieu d'afficher un message ;
     * les appels programmatiques (AJAX, POST, API) gardent le code 403 et le message.
     */
    public static function refuseAccess($message, $statut = 403)
    {
        self::start();
        $accept = isset($_SERVER['HTTP_ACCEPT']) ? (string)$_SERVER['HTTP_ACCEPT'] : '';
        $navigation = (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET') === 'GET'
            && stripos($accept, 'text/html') !== false
            && empty($_SERVER['HTTP_X_REQUESTED_WITH']);
        $caisse = isset($_SESSION['caisse']) ? (string)$_SESSION['caisse'] : '';
        if ($navigation && $caisse !== '') {
            $role = isset($_SESSION['pos_role']) ? (string)$_SESSION['pos_role'] : '';
            $profil = isset($_SESSION['profil']) ? strtoupper(trim((string)$_SESSION['profil'])) : '';
            $gerant = in_array($role, ['manager', 'admin', 'super_admin'], true)
                || ($role === '' && in_array($profil, ['1', 'GERANT', 'GÉRANT', 'MANAGER', 'ADMIN', 'SUPER_ADMIN'], true));
            $pv = isset($_SESSION['point_de_vente']) ? (string)$_SESSION['point_de_vente'] : '';
            header('Location: ' . ($gerant ? 'accueil.php' : 'accueil_user.php') . '?caisse=' . rawurlencode($caisse) . '&point_de_vente=' . rawurlencode($pv));
            exit;
        }
        http_response_code((int)$statut);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $message;
        exit;
    }

    public static function requireSuperAdmin()
    {
        self::start();
        if (!isset($_SESSION['pos_role']) || $_SESSION['pos_role'] !== 'super_admin') {
            self::refuseAccess('Accès réservé au super-administrateur.');
        }
    }

    public static function isSuperAdmin()
    {
        self::start();
        return isset($_SESSION['pos_role']) && $_SESSION['pos_role'] === 'super_admin';
    }

    /**
     * Ouvre la session d'un utilisateur : régénère l'identifiant PHP, remplit $_SESSION
     * et émet un jeton JWT propre à cette connexion (identifiant de session "sid").
     */
    public static function login($caisse, $nom, $profil, $pointDeVente, $userId = null, $role = null)
    {
        self::start();
        session_regenerate_id(true);

        $sid = bin2hex(openssl_random_pseudo_bytes(16));
        $_SESSION['caisse'] = $caisse;
        $_SESSION['nom'] = $nom;
        $_SESSION['profil'] = $profil;
        $_SESSION['point_de_vente'] = $pointDeVente;
        $_SESSION['pos_user_id'] = $userId;
        $_SESSION['pos_role'] = $role;
        $_SESSION['login_time'] = time();
        $_SESSION['sid'] = $sid;

        $token = Jwt::encode([
            'sub' => (string)$userId,
            'nom' => (string)$nom,
            'caisse' => (string)$caisse,
            'point_de_vente' => (string)$pointDeVente,
            'profil' => (string)$profil,
            'role' => $role === null ? '' : (string)$role,
            'sid' => $sid,
        ], self::TTL_SECONDS);

        // Signature positionnelle de session_set_cookie_params().
        if (PHP_VERSION_ID >= 70300) {
            // SameSite=Lax : le cookie n'accompagne pas les requêtes POST venues d'un autre site (CSRF).
            setcookie(self::COOKIE_NAME, $token, [
                'expires' => time() + self::TTL_SECONDS, 'path' => '/', 'secure' => self::isHttps(),
                'httponly' => true, 'samesite' => 'Lax',
            ]);
        } else {
            setcookie(self::COOKIE_NAME, $token, time() + self::TTL_SECONDS, '/', '', self::isHttps(), true);
        }
        $_COOKIE[self::COOKIE_NAME] = $token;
    }

    public static function logout()
    {
        self::start();
        // Fermeture de la session utilisateur en base (sans effacer une clôture déjà faite par billetage)
        if (isset($_SESSION['sid'])) {
            \Pos\Services\SessionRecordService::close($_SESSION['sid']);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        setcookie(self::COOKIE_NAME, '', time() - 42000, '/', '', self::isHttps(), true);
        unset($_COOKIE[self::COOKIE_NAME]);
        session_destroy();
    }

    /**
     * Relit le jeton JWT et recopie ses claims dans $_SESSION. Sans jeton valide, efface les données d'auth.
     */
    private static function restoreFromToken()
    {
        $claims = null;
        $token = isset($_COOKIE[self::COOKIE_NAME]) ? $_COOKIE[self::COOKIE_NAME] : '';
        if ($token !== '') {
            try {
                $claims = Jwt::decode($token);
            } catch (\RuntimeException $e) {
                error_log('[POS AUTH] ' . $e->getMessage());
                $claims = null;
            }
        }

        if ($claims === null || !isset($claims['caisse'], $claims['sid'])) {
            foreach (self::$authKeys as $key) {
                unset($_SESSION[$key]);
            }
            return;
        }

        $_SESSION['caisse'] = $claims['caisse'];
        $_SESSION['nom'] = isset($claims['nom']) ? $claims['nom'] : '';
        $_SESSION['profil'] = isset($claims['profil']) ? $claims['profil'] : '';
        $_SESSION['point_de_vente'] = isset($claims['point_de_vente']) ? $claims['point_de_vente'] : '';
        $_SESSION['pos_user_id'] = isset($claims['sub']) ? $claims['sub'] : null;
        $_SESSION['pos_role'] = isset($claims['role']) && $claims['role'] !== '' ? $claims['role'] : null;
        $_SESSION['login_time'] = isset($claims['iat']) ? (int)$claims['iat'] : time();
        $_SESSION['sid'] = $claims['sid'];
    }

    private static function isHttps()
    {
        return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    }
}
