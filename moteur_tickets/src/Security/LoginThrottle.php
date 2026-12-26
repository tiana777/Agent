<?php
/**
 * POS - Limite des essais de connexion (codes d'accès à 4 chiffres : sans limite, 10 000 essais passent en minutes).
 * Après MAX_ECHECS échecs dans la fenêtre, plus aucun essai pendant BLOCAGE secondes, quelle que soit la caisse
 * envoyée. Les pages passent par nginx : l'adresse source est toujours la même, la limite est donc par poste.
 * Un succès remet le compteur à zéro. État dans log/login_throttle.json (nginx ne sert aucun .json).
 */
namespace Pos\Security;

use Pos\Core\Config;

class LoginThrottle
{
    const MAX_ECHECS = 5;
    const FENETRE = 600;   // secondes
    const BLOCAGE = 300;   // secondes

    /** Secondes restantes avant le prochain essai autorisé (0 = autorisé). */
    public static function attente()
    {
        $e = self::appliquer(function ($e) {
            return $e;
        });
        return $e['bloque'] > time() ? $e['bloque'] - time() : 0;
    }

    public static function echec()
    {
        $maintenant = time();
        self::appliquer(function ($e) use ($maintenant) {
            if ($e['debut'] === 0 || $maintenant - $e['debut'] > self::FENETRE) {
                $e['debut'] = $maintenant;
                $e['echecs'] = 0;
            }
            $e['echecs']++;
            if ($e['echecs'] >= self::MAX_ECHECS) {
                $e['bloque'] = $maintenant + self::BLOCAGE;
                $e['echecs'] = 0;
                $e['debut'] = 0;
            }
            return $e;
        });
    }

    public static function succes()
    {
        self::appliquer(function ($e) {
            return self::vide();
        });
    }

    private static function vide()
    {
        return ['echecs' => 0, 'debut' => 0, 'bloque' => 0];
    }

    /** Lit l'entrée de ce poste sous verrou, lui applique $fn, réécrit le fichier et renvoie l'entrée. */
    private static function appliquer($fn)
    {
        // POS_THROTTLE_FILE : fichier propre aux tests, pour ne jamais toucher à l'état du vrai poste.
        $fichier = getenv('POS_THROTTLE_FILE') ?: Config::getInstance()->getLogDir() . DIRECTORY_SEPARATOR . 'login_throttle.json';
        $cle = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : 'local';
        $fh = @fopen($fichier, 'c+');
        if ($fh === false) {
            return $fn(self::vide());
        }
        flock($fh, LOCK_EX);
        $etat = json_decode((string)stream_get_contents($fh), true);
        if (!is_array($etat)) {
            $etat = [];
        }
        $entree = isset($etat[$cle]) && is_array($etat[$cle]) ? array_merge(self::vide(), $etat[$cle]) : self::vide();
        $entree = $fn($entree);
        if ($entree['echecs'] === 0 && $entree['bloque'] <= time()) {
            unset($etat[$cle]);
        } else {
            $etat[$cle] = $entree;
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($etat));
        flock($fh, LOCK_UN);
        fclose($fh);
        return $entree;
    }
}
