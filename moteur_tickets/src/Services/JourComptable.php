<?php
/**
 * POS - Jour comptable et clôture de caisse, rattachés à la SESSION de caisse.
 *
 * Plus de règle d'heure (00h-05h) : le jour comptable d'une session est le jour de son OUVERTURE
 * (sessions_utilisateurs.jour_comptable), et il le reste même si la session dépasse minuit.
 * Une RAZ (billetage) couvre les sessions de sa caisse pas encore billetées et les clôture
 * (sessions_utilisateurs.billetage_id, voir la migration 014).
 */
namespace Pos\Services;

use Pos\Core\Database;

class JourComptable
{
    private static $cacheJour = array();

    private static function sid()
    {
        return isset($_SESSION['sid']) ? (string)$_SESSION['sid'] : '';
    }

    /** Jour comptable (AAAA-MM-JJ) de la session en cours ; à défaut de session, la date du jour. */
    public static function jour()
    {
        $sid = self::sid();
        if ($sid !== '' && isset(self::$cacheJour[$sid])) {
            return self::$cacheJour[$sid];
        }
        $jour = date('Y-m-d');
        if ($sid !== '') {
            try {
                $row = Database::getInstance()->queryOne(
                    "SELECT CONVERT(VARCHAR(10), jour_comptable, 23) AS j FROM dbo.sessions_utilisateurs WHERE sid = ?",
                    array($sid)
                );
                if ($row && isset($row['j']) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $row['j'])) {
                    $jour = $row['j'];
                }
            } catch (\Exception $e) {
                error_log('[POS JOUR] ' . $e->getMessage());
            }
            self::$cacheJour[$sid] = $jour;
        }
        return $jour;
    }

    /** Date et heure à enregistrer : le jour comptable de la session avec l'heure réelle (expression SQL). */
    public static function sql()
    {
        return "CONVERT(DATETIME, '" . self::jour() . date(' H:i:s') . "', 120)";
    }

    /** Jour comptable au format jj/mm/aaaa. */
    public static function jourFr()
    {
        return date('d/m/Y', strtotime(self::jour()));
    }

    /** Même jour comptable au format jj-mm-aaaa. */
    public static function jourTiret()
    {
        return date('d-m-Y', strtotime(self::jour()));
    }

    /**
     * Condition SQL sur l'alias « s » (sessions_utilisateurs) : les sessions que couvre une RAZ.
     * Avec un billetage donné : les sessions qu'il a couvertes ; sinon celles pas encore billetées.
     */
    public static function conditionSessions($pointDeVente = '', $caisse = '', $idBilletage = 0, $portee = 'global', $caissier = '')
    {
        $idBilletage = (int)$idBilletage;
        $colonne = ($portee === 'caissier') ? 's.billetage_id' : 's.raz_id';
        if ($idBilletage > 0) {
            return $colonne . " = " . $idBilletage;
        }
        $cond = $colonne . " IS NULL";
        $pv = preg_replace('/[^0-9A-Za-z_-]/', '', (string)$pointDeVente);
        if ($pv !== '') {
            $cond .= " AND s.point_de_vente = '" . $pv . "'";
        }
        if ($caisse !== '' && ctype_digit((string)$caisse)) {
            $cond .= " AND s.caisse = " . (int)$caisse;
        }
        if ($portee === 'caissier') {
            $cond .= " AND s.username = '" . str_replace("'", "''", (string)$caissier) . "'";
        }
        return $cond;
    }

    /**
     * Etat de clôture d'un récap, lu dans la base (et non déduit de l'adresse de la page) :
     *  - 'a_completer' : le billetage donné existe mais n'a pas encore reçu les totaux du système (Total_complet vide) ;
     *  - 'a_cloturer'  : aucun billetage donné, et la caisse a des sessions ouvertes pas encore billetées ;
     *  - 'cloture'     : billetage déjà complété, ou rien à clôturer : le récap ne fait que s'afficher.
     */
    public static function etatCloture($pointDeVente, $caisse, $idBilletage = 0, $portee = 'global', $caissier = '')
    {
        $db = Database::getInstance();
        $idBilletage = (int)$idBilletage;
        if ($idBilletage > 0) {
            $row = $db->queryOne("SELECT CASE WHEN Total_complet IS NULL THEN 1 ELSE 0 END AS a_completer FROM dbo.billetage WHERE id = ?", array($idBilletage));
            if ($row) {
                return ((int)$row['a_completer'] === 1) ? 'a_completer' : 'cloture';
            }
        }
        $row = $db->queryOne("SELECT COUNT(*) AS n FROM dbo.sessions_utilisateurs s WHERE " . self::conditionSessions($pointDeVente, $caisse, 0, $portee, $caissier));
        return ($row && (int)$row['n'] > 0) ? 'a_cloturer' : 'cloture';
    }

    /** Dernier billetage (id) ayant clôturé des sessions de cette caisse, ou 0 s'il n'y en a pas. */
    public static function dernierBilletage($pointDeVente, $caisse, $portee = 'global', $caissier = '')
    {
        $colonne = ($portee === 'caissier') ? 's.billetage_id' : 's.raz_id';
        $sql = "SELECT MAX(" . $colonne . ") AS id FROM dbo.sessions_utilisateurs s WHERE " . $colonne . " IS NOT NULL AND s.point_de_vente = ? AND s.caisse = ?";
        $args = array((string)$pointDeVente, (int)$caisse);
        if ($portee === 'caissier') {
            $sql .= " AND s.username = ?";
            $args[] = (string)$caissier;
        }
        $row = Database::getInstance()->queryOne($sql, $args);
        return ($row && $row['id'] !== null) ? (int)$row['id'] : 0;
    }

    /**
     * La caisse est-elle clôturée pour la session en cours ? Oui si cette session a été couverte par un billetage.
     * Sans session identifiable (borne, appel sans cookie) : on regarde la session la plus récente de la caisse.
     */
    public static function caisseCloturee($pointDeVente, $caisse)
    {
        $db = Database::getInstance();
        $sid = self::sid();
        if ($sid !== '') {
            $row = $db->queryOne(
                "SELECT billetage_id FROM dbo.sessions_utilisateurs WHERE sid = ?",
                array($sid)
            );
            if ($row) {
                return $row['billetage_id'] !== null;
            }
        }
        $row = $db->queryOne(
            "SELECT TOP 1 billetage_id FROM dbo.sessions_utilisateurs
             WHERE point_de_vente = ? AND caisse = ? ORDER BY opened_at DESC, id DESC",
            array((string)$pointDeVente, (int)$caisse)
        );
        return $row ? $row['billetage_id'] !== null : false;
    }
}
