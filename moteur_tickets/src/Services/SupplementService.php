<?php
/**
 * POS - Suppléments des plats.
 *
 * Un supplément est un article ordinaire du catalogue (F_ARTICLE) que l'admin rattache à un plat
 * (table article_supplements, écran admin_articles.php). À la vente, il devient une ligne enfant du plat
 * dans commande_lignes (id_ligne_parent). Sans migration 013 ou sans supplément configuré, tout se comporte
 * comme avant : disponible() renvoie false et les lectures renvoient des listes vides.
 *
 * Fonctionne avec la connexion sqlsrv brute ($conn) utilisée par les pages (paiement, impression, admin).
 */
namespace Pos\Services;

class SupplementService
{
    /** Quantité maximale d'un supplément sur une ligne (même borne que les quantités du panier). */
    const QTE_MAX = 9999;

    private static $dispo = null;

    /** La migration 013 est-elle passée (table et colonnes présentes) ? */
    public static function disponible($conn)
    {
        if (self::$dispo !== null) {
            return self::$dispo;
        }
        $stmt = @sqlsrv_query(
            $conn,
            "SELECT CASE WHEN OBJECT_ID('dbo.article_supplements', 'U') IS NOT NULL
                          AND COL_LENGTH('dbo.commande_lignes', 'id_ligne') IS NOT NULL
                          AND COL_LENGTH('dbo.commande_lignes', 'id_ligne_parent') IS NOT NULL THEN 1 ELSE 0 END AS ok"
        );
        $row = $stmt ? sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC) : null;
        self::$dispo = $row && (int)$row['ok'] === 1;
        return self::$dispo;
    }

    /** Oublie le résultat de disponible() (tests, migration passée en cours de route). */
    public static function oublier()
    {
        self::$dispo = null;
    }

    /**
     * Suppléments actifs de tous les plats, pour l'écran de vente : array(ref_plat => [ ['ref','design','price'], ... ]).
     * Un supplément retiré de la vente (cbFlag <> 0) n'est pas proposé.
     */
    public static function tousParPlat($conn)
    {
        $res = [];
        if (!self::disponible($conn)) {
            return $res;
        }
        $stmt = sqlsrv_query(
            $conn,
            "SELECT S.ref_article, S.ref_supplement, A.AR_Design, A.AR_PrixVen
             FROM dbo.article_supplements S
             INNER JOIN F_ARTICLE A ON A.AR_Ref = S.ref_supplement AND A.cbFlag = 0
             WHERE S.actif = 1
             ORDER BY S.ref_article, S.ordre, A.AR_Design"
        );
        if (!$stmt) {
            return $res;
        }
        while ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
            $res[trim((string)$r['ref_article'])][] = [
                'ref' => trim((string)$r['ref_supplement']),
                'design' => (string)$r['AR_Design'],
                'price' => (float)$r['AR_PrixVen'],
            ];
        }
        return $res;
    }

    /** Références des suppléments (actifs ou non) d'un plat, dans l'ordre d'affichage. */
    public static function refsDuPlat($conn, $refPlat)
    {
        $refs = [];
        if (!self::disponible($conn)) {
            return $refs;
        }
        $stmt = sqlsrv_query(
            $conn,
            "SELECT ref_supplement FROM dbo.article_supplements WHERE ref_article = ? ORDER BY ordre, ref_supplement",
            [$refPlat]
        );
        while ($stmt && ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC))) {
            $refs[] = trim((string)$r['ref_supplement']);
        }
        return $refs;
    }

    /** Ce supplément est-il autorisé (actif) pour ce plat ? */
    public static function autorise($conn, $refPlat, $refSupplement)
    {
        if (!self::disponible($conn)) {
            return false;
        }
        $stmt = sqlsrv_query(
            $conn,
            "SELECT 1 AS ok FROM dbo.article_supplements WHERE ref_article = ? AND ref_supplement = ? AND actif = 1",
            [$refPlat, $refSupplement]
        );
        return $stmt && sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC) ? true : false;
    }

    /**
     * Remplace la liste des suppléments d'un plat. Les références inconnues du catalogue, le plat lui-même
     * et les doublons sont ignorés. Renvoie le nombre de suppléments enregistrés, ou false en cas d'erreur.
     */
    public static function definir($conn, $refPlat, array $refsSupplements)
    {
        if (!self::disponible($conn)) {
            return false;
        }
        $propres = [];
        foreach ($refsSupplements as $ref) {
            $ref = trim((string)$ref);
            if ($ref !== '' && $ref !== $refPlat && !in_array($ref, $propres, true)) {
                $propres[] = $ref;
            }
        }
        if (sqlsrv_begin_transaction($conn) === false) {
            return false;
        }
        $ok = sqlsrv_query($conn, "DELETE FROM dbo.article_supplements WHERE ref_article = ?", [$refPlat]) !== false;
        $nb = 0;
        foreach ($propres as $ordre => $ref) {
            if (!$ok) {
                break;
            }
            $stmt = sqlsrv_query(
                $conn,
                "INSERT INTO dbo.article_supplements (ref_article, ref_supplement, ordre)
                 SELECT ?, AR_Ref, ? FROM F_ARTICLE WHERE AR_Ref = ?",
                [$refPlat, $ordre, $ref]
            );
            if ($stmt === false) {
                $ok = false;
                break;
            }
            $nb += (int)sqlsrv_rows_affected($stmt);
        }
        if (!$ok) {
            sqlsrv_rollback($conn);
            return false;
        }
        sqlsrv_commit($conn);
        return $nb;
    }

    /**
     * Range les lignes d'une commande pour l'impression : chaque supplément (id_ligne_parent) vient juste sous son
     * plat, préfixé de « + ». $heritage : champs que le supplément reprend de son plat (ex. ['sect_famille'] pour qu'il
     * sorte sur le même bon). Sans ligne enfant, ou sans colonnes id_ligne / id_ligne_parent dans les lignes
     * (migration 013 non passée), la liste est renvoyée inchangée. Appel répété sans effet de bord.
     */
    public static function regrouper(array $lignes, array $heritage = [])
    {
        $enfants = [];
        $plats = [];
        foreach ($lignes as $l) {
            if (isset($l['id_ligne_parent']) && $l['id_ligne_parent'] !== null) {
                $enfants[(int)$l['id_ligne_parent']][] = $l;
            } else {
                $plats[] = $l;
            }
        }
        if (empty($enfants)) {
            return $lignes;
        }
        $marque = function (array $e) {
            $design = trim((string)$e['design_article']);
            if (strncmp($design, '+ ', 2) !== 0) {
                $e['design_article'] = '+ ' . $design;
            }
            return $e;
        };
        $res = [];
        foreach ($plats as $plat) {
            $res[] = $plat;
            $id = isset($plat['id_ligne']) ? (int)$plat['id_ligne'] : 0;
            if ($id !== 0 && isset($enfants[$id])) {
                foreach ($enfants[$id] as $e) {
                    foreach ($heritage as $champ) {
                        if (array_key_exists($champ, $plat)) {
                            $e[$champ] = $plat[$champ];
                        }
                    }
                    $res[] = $marque($e);
                }
                unset($enfants[$id]);
            }
        }
        // Supplément dont le plat n'est plus sur la commande : il garde ses propres champs, à la suite.
        foreach ($enfants as $orphelins) {
            foreach ($orphelins as $e) {
                $res[] = $marque($e);
            }
        }
        return $res;
    }

    /**
     * Contrôle serveur des suppléments d'un panier. $lignes : liste de lignes déjà relues au catalogue
     * ['ref' => ..., 'qte' => int, 'parent' => null|int (rang de la ligne plat dans $lignes)].
     * Renvoie null si tout est valide, sinon le message de refus.
     */
    public static function verifierPanier($conn, array $lignes)
    {
        foreach ($lignes as $rang => $l) {
            if ($l['parent'] === null) {
                continue;
            }
            $p = $l['parent'];
            // Le plat précède toujours ses suppléments (les lignes s'enregistrent dans l'ordre du panier).
            if (!is_int($p) || $p < 0 || $p >= $rang || $lignes[$p]['parent'] !== null) {
                return 'Supplément ' . $l['ref'] . ' : plat associé introuvable.';
            }
            if (!self::autorise($conn, $lignes[$p]['ref'], $l['ref'])) {
                return 'Supplément ' . $l['ref'] . ' non autorisé pour ' . $lignes[$p]['ref'] . '.';
            }
            if ($l['qte'] > $lignes[$p]['qte']) {
                return 'Supplément ' . $l['ref'] . ' : quantité supérieure à celle du plat ' . $lignes[$p]['ref'] . '.';
            }
        }
        // Un même supplément ne peut pas figurer deux fois sous le même plat.
        $vus = [];
        foreach ($lignes as $l) {
            if ($l['parent'] === null) {
                continue;
            }
            $cle = $l['parent'] . '|' . $l['ref'];
            if (isset($vus[$cle])) {
                return 'Supplément ' . $l['ref'] . ' en double sous le même plat.';
            }
            $vus[$cle] = true;
        }
        return null;
    }
}
