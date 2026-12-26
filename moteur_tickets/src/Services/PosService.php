<?php
/**
 * POS - Service Métier Point de Vente (Modern Architecture)
 * Gestion du catalogue d'articles, prise de commandes et validation
 */
namespace Pos\Services;
use Pos\Core\Database;
class PosService
{
    private $db;
    public function __construct()
    {
        $this->db = Database::getInstance();
    }
    /**
     * Récupère la liste des catégories / familles d'articles
     */
    public function getCategories()
    {
        $sql = "SELECT CL_No, CL_Intitule, CL_Code FROM F_CATALOGUE ORDER BY CL_Intitule ASC";
        return $this->db->query($sql);
    }
    /**
     * Récupère les articles d'une catégorie
     */
    public function getArticlesByCategory($clNo)
    {
        $sql = "SELECT AR_Ref, AR_Design, AR_PrixVen, AR_Photo, CL_No1 FROM F_ARTICLE WHERE CL_No1 = ? AND AR_Sommeil = 0 ORDER BY AR_Design ASC";
        return $this->db->query($sql, [$clNo]);
    }
    /**
     * Recherche des articles par mot-clé
     */
    public function searchArticles($keyword)
    {
        $sql = "SELECT TOP 50 AR_Ref, AR_Design, AR_PrixVen, CL_No1 FROM F_ARTICLE WHERE (AR_Design LIKE ? OR AR_Ref LIKE ?) AND AR_Sommeil = 0 ORDER BY AR_Design ASC";
        $param = '%' . $keyword . '%';
        return $this->db->query($sql, [$param, $param]);
    }
    /**
     * Récupère les tables configurées
     */
    public function getTables()
    {
        $sql = "SELECT * FROM tables_salle ORDER BY etage ASC, CAST(num_table AS INT) ASC";
        return $this->db->query($sql);
    }
    /**
     * Récupère les commandes en cours
     */
    public function getActiveOrders($caisse, $pointDeVente)
    {
        $sql = "SELECT E.*, COUNT(L.ref_article) as nb_articles 
                FROM commandes E 
                LEFT JOIN commande_lignes L ON L.num_piece = E.num_piece
                WHERE E.etat = 0 AND E.caisse = ? AND E.point_de_vente = ?
                GROUP BY E.num_piece, E.type_vente, E.num_table, E.montant_total, E.date_commande, 
                         E.point_de_vente, E.caisse, E.biper, E.etat, E.id, E.vendeur, E.type_paiement, 
                         E.rajout_commande, E.date_paiement, E.num_ticket, E.serveur, E.infos_paiement, E.imprim_actif, E.data_serveur
                ORDER BY E.date_commande DESC";
        return $this->db->query($sql, [$caisse, $pointDeVente]);
    }
}
?>