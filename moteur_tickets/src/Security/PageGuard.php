<?php
/**
 * POS - Garde d'accès aux pages : exige une session authentifiée (jeton JWT valide).
 * À appeler en tout début de fichier, avant toute sortie.
 */
namespace Pos\Security;

use Pos\Core\Session;

class PageGuard
{
    /**
     * Sans session valide : redirection vers la connexion, ou 401 pour les appels AJAX.
     */
    public static function requireLogin($loginPath)
    {
        // Paramètres d'URL ramenés à leur format avant toute lecture par la page (voir InputFilter).
        InputFilter::apply();
        Session::start();
        if (isset($_SESSION['caisse']) && $_SESSION['caisse'] !== '' && isset($_SESSION['sid']) && $_SESSION['sid'] !== '') {
            return;
        }

        $ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if ($ajax) {
            http_response_code(401);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Authentification requise';
            exit;
        }

        header('Location: ' . $loginPath);
        exit;
    }
}
