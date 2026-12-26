<?php
/**
 * POS - Service des Bornes (commandes_borne / _LIGNES_BORNE)
 * Source legacy : donnee_born.php, panier_encours_borne.php
 */
namespace Pos\Services;
use Pos\Core\Database;
class BorneService
{
    private $db;
    public function __construct()
    {
        $this->db = Database::getInstance();
    }
    /**
     * Commandes bornes en cours (etat = 0).
     */
    public function getActiveOrders($caisse, $pointDeVente)
    {
        $sql = "SELECT E.*, COUNT(L.ref_article) AS nb_articles
                FROM commandes_borne E
                LEFT JOIN commande_lignes_borne L ON L.num_piece = E.num_piece
                WHERE E.etat = 0 AND E.caisse = ? AND E.point_de_vente = ?
                GROUP BY E.num_piece, E.type_vente, E.num_table, E.montant_total, E.date_commande,
                         E.point_de_vente, E.caisse, E.biper, E.etat, E.id, E.vendeur, E.type_paiement,
                         E.rajout_commande, E.date_paiement, E.num_ticket, E.serveur, E.infos_paiement, E.imprim_actif, E.data_serveur
                ORDER BY E.date_commande DESC";
        return $this->db->query($sql, [$caisse, $pointDeVente]);
    }
    /**
     * Détail d'une commande borne.
     */
    public function getOrder($numPiece)
    {
        $entete = $this->db->queryOne("SELECT * FROM commandes_borne WHERE num_piece = ?", [$numPiece]);
        if ($entete === null) {
            return null;
        }
        $entete['lignes'] = $this->db->query(
            "SELECT * FROM commande_lignes_borne WHERE num_piece = ? AND ISNULL(offert, 0) <> 3",
            [$numPiece]
        );
        return $entete;
    }
}