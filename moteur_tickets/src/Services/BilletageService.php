<?php
/**
 * POS - Service de Billetage (billetage)
 * Source legacy : recap_billetage.php, save_billetage.php, table biettage.sql
 */
namespace Pos\Services;
use Pos\Core\Database;
class BilletageService
{
    private $db;
    public function __construct()
    {
        $this->db = Database::getInstance();
    }
    /**
     * Enregistre un billetage de caisse.
     */
    public function save($data)
    {
        $champs = ['c_20000', 'c_10000', 'c_5000', 'c_2000', 'c_1000', 'c_500', 'c_200', 'c_100', 'c_50', 'c_20'];
        $valeurs = [];
        $total = 0;
        foreach ($champs as $c) {
            $v = isset($data[$c]) ? (int)$data[$c] : 0;
            $valeurs[$c] = $v;
            $total += $v * (int)substr($c, 2);
        }
        $espece = isset($data['espece']) ? (float)$data['espece'] : $total;
        $mvola = isset($data['Mvola']) ? (float)$data['Mvola'] : 0;
        $airtel = isset($data['airtel']) ? (float)$data['airtel'] : 0;
        $orange = isset($data['orange']) ? (float)$data['orange'] : 0;
        $cheque = isset($data['cheque']) ? (float)$data['cheque'] : 0;
        $tpe = isset($data['tpe']) ? (float)$data['tpe'] : 0;
        $offert = isset($data['offert']) ? (float)$data['offert'] : 0;
        $totalComplet = $espece + $mvola + $airtel + $orange + $cheque + $tpe;
        $ecart = isset($data['ecart']) ? (float)$data['ecart'] : ($espece - $total);
        $sql = "INSERT INTO billetage
                (num_pv, vendeur, caisse, c_20000, c_10000, c_5000, c_2000, c_1000, c_500, c_200, c_100, c_50, c_20,
                 Total, date_save, status, Total_complet, Mvola, airtel, orange, cheque, tpe, offert, espece, ecart)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                    GETDATE(),
                    1, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $params = [
            isset($data['num_pv']) ? $data['num_pv'] : '',
            isset($data['vendeur']) ? $data['vendeur'] : '',
            isset($data['caisse']) ? (int)$data['caisse'] : 0,
            $valeurs['c_20000'], $valeurs['c_10000'], $valeurs['c_5000'], $valeurs['c_2000'],
            $valeurs['c_1000'], $valeurs['c_500'], $valeurs['c_200'], $valeurs['c_100'],
            $valeurs['c_50'], $valeurs['c_20'],
            $total, $totalComplet, $mvola, $airtel, $orange, $cheque, $tpe, $offert, $espece, $ecart
        ];
        $ok = $this->db->execute($sql, $params);
        return ['success' => $ok, 'total' => $total, 'total_complet' => $totalComplet, 'ecart' => $ecart];
    }
    /**
     * Total du billetage sur une plage (optionnel caisse).
     */
    public function getTotal($dateStart, $dateEnd, $pointDeVente, $caisse = null)
    {
        $where = " WHERE CONVERT(DATE, date_save) BETWEEN CONVERT(DATE, ?) AND CONVERT(DATE, ?) ";
        $params = [$dateStart, $dateEnd];
        if (!empty($caisse)) {
            $where .= " AND caisse = ? ";
            $params[] = $caisse;
        }
        $sql = "SELECT COUNT(id) AS nb, SUM(Total) AS total_espece, SUM(Total_complet) AS total_complet, SUM(ecart) AS total_ecart
                FROM billetage $where";
        $row = $this->db->queryOne($sql, $params);
        return $row !== null ? $row : ['nb' => 0, 'total_espece' => 0, 'total_complet' => 0, 'total_ecart' => 0];
    }
}