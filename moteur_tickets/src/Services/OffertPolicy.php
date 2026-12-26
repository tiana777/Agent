<?php
/**
 * POS - Offerts.
 *
 * - Activation admin : parametres.offert_actif ('1' = offerts autorisés, défaut ; '0' = désactivés).
 * - Totaux de RAZ : une ligne offerte (offert = 1) compte pour son montant encaissé
 *   (0 pour un offert à 100 %, la part payée pour un offert partiel).
 */
namespace Pos\Services;

use Pos\Core\Database;

class OffertPolicy
{
    const KEY_ACTIF = 'offert_actif';

    /** Lit un réglage parametres ; null si absent ou en erreur. */
    private static function config($key)
    {
        try {
            $row = Database::getInstance()->queryOne(
                "SELECT config_value FROM dbo.parametres WHERE config_key = ?",
                [$key]
            );
            return $row === null ? null : trim((string)$row['config_value']);
        } catch (\Exception $e) {
            error_log('[POS OFFERT] ' . $e->getMessage());
            return null;
        }
    }

    /** Les offerts sont-ils activés ? Par défaut oui si le réglage est absent. */
    public static function actif()
    {
        $value = self::config(self::KEY_ACTIF);
        return $value === null || $value === '1';
    }

    /** Taux d'offre actifs (id, libelle, taux), triés par taux croissant. */
    public static function taux()
    {
        try {
            $rows = Database::getInstance()->query(
                "SELECT id, libelle, taux FROM dbo.offert_types WHERE actif = 1 AND taux BETWEEN 1 AND 100 ORDER BY taux"
            );
            return is_array($rows) ? $rows : [];
        } catch (\Exception $e) {
            error_log('[POS OFFERT] ' . $e->getMessage());
            return [];
        }
    }

    /** Le taux (1 à 100) est-il un taux d'offre actif ? */
    public static function tauxActif($taux)
    {
        if (!ctype_digit((string)$taux)) {
            return false;
        }
        foreach (self::taux() as $t) {
            if ((int)$t['taux'] === (int)$taux) {
                return true;
            }
        }
        return false;
    }

    /** Types d'offre actifs (id, libelle), triés. */
    public static function types()
    {
        try {
            $rows = Database::getInstance()->query(
                "SELECT id, libelle, taux FROM dbo.offert_types WHERE actif = 1 ORDER BY ordre, libelle"
            );
            return is_array($rows) ? $rows : [];
        } catch (\Exception $e) {
            error_log('[POS OFFERT] ' . $e->getMessage());
            return [];
        }
    }

    /** Libellé d'un type d'offre actif, ou null si inconnu / désactivé. */
    public static function libelleType($id)
    {
        if (!ctype_digit((string)$id)) {
            return null;
        }
        try {
            $row = Database::getInstance()->queryOne(
                "SELECT libelle FROM dbo.offert_types WHERE id = ? AND actif = 1",
                [(int)$id]
            );
            return $row === null ? null : $row['libelle'];
        } catch (\Exception $e) {
            error_log('[POS OFFERT] ' . $e->getMessage());
            return null;
        }
    }

    /** Expression SQL du montant d'une ligne pour les totaux de RAZ (montant encaissé). */
    public static function montantLigneSql($alias = 'L')
    {
        return "CASE WHEN {$alias}.offert IN (1,2) THEN {$alias}.montant ELSE {$alias}.Pu*{$alias}.quantite END";
    }
}
