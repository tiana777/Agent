<?php
/**
 * POS - Service des Rapports et Récapitulatifs de Ventes (Z de caisse)
 */
namespace Pos\Services;
use Pos\Core\Database;
class ReportService
{
    private $db;
    public function __construct()
    {
        $this->db = Database::getInstance();
    }
    /**
     * Calcule le récapitulatif des ventes par famille d'articles entre 2 dates
     */
    public function getSalesSummaryByFamily($dateStart, $dateEnd, $pointDeVente, $caisse = null)
    {
        $whereCaisse = "";
        $params = [$dateStart, $dateEnd, $pointDeVente];
        if (!empty($caisse)) {
            $whereCaisse = " AND E.caisse = ? ";
            $params[] = $caisse;
        }
        $sql = "SELECT C.CL_No, C.CL_Intitule,
                       L.ref_article, L.design_article,
                       SUM(L.quantite) as quantite,
                       AVG(L.Pu) as pu,
                       SUM(L.Pu * L.quantite) as montant
                FROM commande_lignes L
                INNER JOIN commandes E ON E.num_piece = L.num_piece
                LEFT JOIN F_ARTICLE A ON A.AR_Ref=L.ref_article
                LEFT JOIN F_CATALOGUE C ON C.CL_No=A.CL_No1
                WHERE CONVERT(DATE, E.date_paiement) BETWEEN CONVERT(DATE, ?) AND CONVERT(DATE, ?)
                  AND E.etat = 1
                  AND E.point_de_vente = ?
                  $whereCaisse
                GROUP BY C.CL_No, C.CL_Intitule, L.ref_article, L.design_article
                ORDER BY C.CL_Intitule ASC, L.design_article ASC";
        return $this->db->query($sql, $params);
    }
    /**
     * Total global des ventes payées et répartition par mode de paiement
     */
    public function getPaymentBreakdown($dateStart, $dateEnd, $pointDeVente, $caisse = null)
    {
        $whereCaisse = "";
        $params = [$dateStart, $dateEnd, $pointDeVente];
        if (!empty($caisse)) {
            $whereCaisse = " AND caisse = ? ";
            $params[] = $caisse;
        }
        $sql = "SELECT ISNULL(type_paiement, 'ESPECES') as mode,
                       COUNT(num_piece) as nb_tickets,
                       SUM(montant_total) as total
                FROM commandes
                WHERE CONVERT(DATE, date_paiement) BETWEEN CONVERT(DATE, ?) AND CONVERT(DATE, ?)
                  AND etat = 1
                  AND point_de_vente = ?
                  $whereCaisse
                GROUP BY type_paiement";
        return $this->db->query($sql, $params);
    }
    /**
     * Récapitulatif Z de caisse (ventes payées + répartition paiement) sur une plage.
     */
    public function getZReport($dateStart, $dateEnd, $pointDeVente, $caisse = null)
    {
        return [
            'families'  => $this->getSalesSummaryByFamily($dateStart, $dateEnd, $pointDeVente, $caisse),
            'payments'  => $this->getPaymentBreakdown($dateStart, $dateEnd, $pointDeVente, $caisse),
            'total'     => $this->getTotalSales($dateStart, $dateEnd, $pointDeVente, $caisse),
        ];
    }
    /**
     * Total global des ventes payées.
     */
    public function getTotalSales($dateStart, $dateEnd, $pointDeVente, $caisse = null)
    {
        $whereCaisse = "";
        $params = [$dateStart, $dateEnd, $pointDeVente];
        if (!empty($caisse)) {
            $whereCaisse = " AND caisse = ? ";
            $params[] = $caisse;
        }
        $sql = "SELECT COUNT(num_piece) AS nb_tickets, SUM(montant_total) AS total
                FROM commandes
                WHERE CONVERT(DATE, date_paiement) BETWEEN CONVERT(DATE, ?) AND CONVERT(DATE, ?)
                  AND etat = 1 AND point_de_vente = ? $whereCaisse";
        $row = $this->db->queryOne($sql, $params);
        return $row !== null ? $row : ['nb_tickets' => 0, 'total' => 0];
    }
    /**
     * Historique des ventes (entête) sur une plage.
     */
    public function getHistoVentes($dateStart, $dateEnd, $pointDeVente, $caisse = null)
    {
        $whereCaisse = "";
        $params = [$dateStart, $dateEnd, $pointDeVente];
        if (!empty($caisse)) {
            $whereCaisse = " AND caisse = ? ";
            $params[] = $caisse;
        }
        $sql = "SELECT num_piece, num_ticket, type_vente, num_table, montant_total, date_commande, date_paiement,
                       type_paiement, vendeur, serveur, etat
                FROM commandes
                WHERE CONVERT(DATE, date_paiement) BETWEEN CONVERT(DATE, ?) AND CONVERT(DATE, ?)
                  AND point_de_vente = ? $whereCaisse
                ORDER BY date_paiement DESC";
        return $this->db->query($sql, $params);
    }
    /**
     * Récapitulatif par caissier.
     */
    public function getRecapCaissier($dateStart, $dateEnd, $pointDeVente)
    {
        $sql = "SELECT vendeur, COUNT(num_piece) AS nb_tickets, SUM(montant_total) AS total
                FROM commandes
                WHERE CONVERT(DATE, date_paiement) BETWEEN CONVERT(DATE, ?) AND CONVERT(DATE, ?)
                  AND etat = 1 AND point_de_vente = ?
                GROUP BY vendeur
                ORDER BY total DESC";
        return $this->db->query($sql, [$dateStart, $dateEnd, $pointDeVente]);
    }
    /**
     * Récapitulatif des articles offerts.
     */
    public function getRecapOfferts($dateStart, $dateEnd, $pointDeVente)
    {
        $sql = "SELECT L.ref_article, L.design_article, SUM(L.quantite) AS quantite
                FROM commande_lignes L
                INNER JOIN commandes E ON E.num_piece = L.num_piece
                WHERE CONVERT(DATE, E.date_paiement) BETWEEN CONVERT(DATE, ?) AND CONVERT(DATE, ?)
                  AND E.etat = 1 AND E.point_de_vente = ? AND L.offert = 1
                GROUP BY L.ref_article, L.design_article
                ORDER BY quantite DESC";
        return $this->db->query($sql, [$dateStart, $dateEnd, $pointDeVente]);
    }
}
?>