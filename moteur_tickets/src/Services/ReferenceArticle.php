<?php
namespace Pos\Services;

/**
 * Références d'articles générées par l'application : PPP-NNNNN-C
 *   PPP   préfixe de la famille (3 lettres, PIZ pour PIZZA, BOI pour BOISSONS…)
 *   NNNNN numéro d'ordre dans le préfixe, sur 5 chiffres, jamais réutilisé
 *   C     clé de contrôle ISO/IEC 7064 (MOD 11,10) calculée sur NNNNN : une faute de frappe est détectée
 * Tient dans les 19 caractères de F_ARTICLE.AR_Ref. Les anciennes références ne sont jamais touchées.
 */
class ReferenceArticle
{
    const PREFIXES = [
        'BOISSONS' => 'BOI', 'CUISINE' => 'CUI', 'DIVERS' => 'DIV', 'GLACE' => 'GLA', 'PATISSERIE' => 'PAT',
        'PIZZA' => 'PIZ', 'PIZZAGM' => 'PZG', 'PIZZAPM' => 'PZP', 'SNACK' => 'SNA',
    ];

    /** Clé ISO/IEC 7064, MOD 11,10 (système hybride, un chiffre) d'une suite de chiffres. */
    public static function cle($chiffres)
    {
        $p = 10;
        foreach (str_split((string)$chiffres) as $c) {
            $s = ((int)$c + $p) % 10;
            if ($s === 0) {
                $s = 10;
            }
            $p = (2 * $s) % 11;
        }
        return (string)((11 - $p) % 10);
    }

    /** Une suite de chiffres suivie de sa clé est valide quand le calcul complet retombe sur 1. */
    public static function valide($reference)
    {
        if (!preg_match('/^[A-Z]{3}-(\d{5})-(\d)$/', (string)$reference, $m)) {
            return false;
        }
        return self::cle($m[1]) === $m[2];
    }

    public static function prefixe($famille)
    {
        $f = strtoupper(trim((string)$famille));
        if (isset(self::PREFIXES[$f])) {
            return self::PREFIXES[$f];
        }
        $lettres = preg_replace('/[^A-Z]/', '', $f);
        return str_pad(substr($lettres, 0, 3), 3, 'X');
    }

    public static function formater($prefixe, $numero)
    {
        $n = str_pad((string)(int)$numero, 5, '0', STR_PAD_LEFT);
        return $prefixe . '-' . $n . '-' . self::cle($n);
    }

    /** Prochaine référence libre de la famille, ou null si la base ne répond pas. */
    public static function suivante($conn, $famille)
    {
        $prefixe = self::prefixe($famille);
        $stmt = sqlsrv_query($conn,
            "SELECT MAX(CAST(SUBSTRING(AR_Ref, 5, 5) AS INT)) AS dernier FROM dbo.F_ARTICLE WITH (UPDLOCK, HOLDLOCK)
             WHERE AR_Ref LIKE ? ESCAPE '\\'", [$prefixe . '-[0-9][0-9][0-9][0-9][0-9]-[0-9]']);
        if ($stmt === false) {
            return null;
        }
        $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
        sqlsrv_free_stmt($stmt);
        $n = ($row && $row['dernier'] !== null ? (int)$row['dernier'] : 0) + 1;
        return $n > 99999 ? null : self::formater($prefixe, $n);
    }
}
