<?php
/**
 * POS - Sessions utilisateur en base (sessions_utilisateurs).
 * Une session est ouverte à la connexion et fermée au logout (ou au billetage, par déclencheur).
 * Le jour comptable d'une session est le jour de son ouverture, sans règle d'heure (voir JourComptable).
 */
namespace Pos\Services;

use Pos\Core\Database;

class SessionRecordService
{
    public static function open($sid, $userId, $username, $caisse, $pointDeVente)
    {
        try {
            $ok = Database::getInstance()->execute(
                "INSERT INTO dbo.sessions_utilisateurs
                   (sid, user_id, username, caisse, point_de_vente, jour_comptable, opened_at, status)
                 VALUES (?, ?, ?, ?, ?,
                   CAST(GETDATE() AS DATE),
                   GETDATE(), 'open')",
                [$sid, $userId, $username, (int)$caisse, (string)$pointDeVente]
            );
            if (!$ok) {
                error_log('[POS SESSION] Ouverture de session non enregistrée.');
            }
            return $ok;
        } catch (\Exception $e) {
            error_log('[POS SESSION] ' . $e->getMessage());
            return false;
        }
    }

    public static function close($sid)
    {
        if ($sid === null || $sid === '') {
            return false;
        }
        try {
            return Database::getInstance()->execute(
                "UPDATE dbo.sessions_utilisateurs
                 SET closed_at = COALESCE(closed_at, GETDATE()), status = 'closed'
                 WHERE sid = ? AND closed_at IS NULL",
                [$sid]
            );
        } catch (\Exception $e) {
            error_log('[POS SESSION] ' . $e->getMessage());
            return false;
        }
    }
}
