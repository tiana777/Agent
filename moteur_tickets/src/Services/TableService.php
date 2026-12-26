<?php
/**
 * POS - Service des tables, bippers et serveurs (setup + lecture)
 * Source legacy : connexion/config_table.php, config_biper.php, config_serveur_table.php
 */
namespace Pos\Services;
use Pos\Core\Database;
use Pos\Core\Config;
class TableService
{
    private $db;
    private $config;
    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->config = Config::getInstance();
    }
    public function getTables($pointDeVente = null)
    {
        $pv = $pointDeVente !== null ? $pointDeVente : $this->config->getPointDeVente();
        return $this->db->query(
            "SELECT * FROM tables_salle WHERE point_de_vente = ? ORDER BY etage ASC, CAST(num_table AS INT) ASC",
            [$pv]
        );
    }
    public function getBippers($pointDeVente = null)
    {
        $pv = $pointDeVente !== null ? $pointDeVente : $this->config->getPointDeVente();
        return $this->db->query(
            "SELECT * FROM bippers WHERE point_de_vente = ? AND active = 1 ORDER BY num_bipper ASC",
            [$pv]
        );
    }
    public function getServeurs($pointDeVente = null)
    {
        $pv = $pointDeVente !== null ? $pointDeVente : $this->config->getPointDeVente();
        return $this->db->query(
            "SELECT * FROM serveurs_tables WHERE point_de_vente = ? AND active = 1 ORDER BY nom ASC",
            [$pv]
        );
    }
    /**
     * Initialise les tables/bippers/serveurs pour un point de vente s'ils sont absents.
     * Reproduit la logique legacy des *_CONFIG.
     */
    public function ensureConfig($pointDeVente = null)
    {
        $pv = $pointDeVente !== null ? $pointDeVente : $this->config->getPointDeVente();
        if ($pv === '' || $pv === null) {
            return false;
        }
        $this->seedTables($pv);
        $this->seedBippers($pv);
        $this->seedServeurs($pv);
        return true;
    }
    private function seedTables($pv)
    {
        $row = $this->db->queryOne("SELECT COUNT(*) AS cnt FROM tables_salle WHERE point_de_vente = ?", [$pv]);
        if ($row !== null && (int)$row['cnt'] > 0) {
            return;
        }
        $tables = $this->config->getTables();
        foreach ($tables as $etage => $count) {
            for ($i = 1; $i <= (int)$count; $i++) {
                $this->db->execute(
                    "INSERT INTO tables_salle (num_table, etage, point_de_vente, active) VALUES (?, ?, ?, 1)",
                    [$i, $etage, $pv]
                );
            }
        }
    }
    private function seedBippers($pv)
    {
        $row = $this->db->queryOne("SELECT COUNT(*) AS cnt FROM bippers WHERE point_de_vente = ?", [$pv]);
        if ($row !== null && (int)$row['cnt'] > 0) {
            return;
        }
        foreach ($this->config->getBippers() as $num => $nom) {
            $this->db->execute(
                "INSERT INTO bippers (num_bipper, nom_vendeur, point_de_vente, active) VALUES (?, ?, ?, 1)",
                [$num, $nom, $pv]
            );
        }
    }
    private function seedServeurs($pv)
    {
        $row = $this->db->queryOne("SELECT COUNT(*) AS cnt FROM serveurs_tables WHERE point_de_vente = ?", [$pv]);
        if ($row !== null && (int)$row['cnt'] > 0) {
            return;
        }
        foreach ($this->config->getServeurs() as $nom) {
            $this->db->execute(
                "INSERT INTO serveurs_tables (nom, point_de_vente, active) VALUES (?, ?, 1)",
                [$nom, $pv]
            );
        }
    }
}