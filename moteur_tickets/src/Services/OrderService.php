<?php
/**
 * POS - Service Métier des Commandes (Modern Architecture)
 * Source legacy : famille_article.php, actions/ref_article_traitement.php,
 * validation_change_table_transfert.php, panier_*.php
 */
namespace Pos\Services;
use Pos\Core\Database;
use Pos\Core\Config;
class OrderService
{
    private $db;
    private $config;
    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->config = Config::getInstance();
    }
    /**
     * Commandes en cours (etat = 0) pour une caisse / point de vente.
     */
    public function getActiveOrders($caisse, $pointDeVente)
    {
        $sql = "SELECT E.*, COUNT(L.ref_article) AS nb_articles
                FROM commandes E
                LEFT JOIN commande_lignes L ON L.num_piece = E.num_piece
                WHERE E.etat = 0 AND E.caisse = ? AND E.point_de_vente = ?
                GROUP BY E.num_piece, E.type_vente, E.num_table, E.montant_total, E.date_commande,
                         E.point_de_vente, E.caisse, E.biper, E.etat, E.id, E.vendeur, E.type_paiement,
                         E.rajout_commande, E.date_paiement, E.num_ticket, E.serveur, E.infos_paiement, E.imprim_actif, E.data_serveur
                ORDER BY E.date_commande DESC";
        return $this->db->query($sql, [$caisse, $pointDeVente]);
    }
    /**
     * Détail d'une commande (entête + lignes).
     */
    public function getOrder($numPiece)
    {
        $entete = $this->db->queryOne("SELECT * FROM commandes WHERE num_piece = ?", [$numPiece]);
        if ($entete === null) {
            return null;
        }
        $lignes = $this->db->query(
            "SELECT * FROM commande_lignes WHERE num_piece = ? AND ISNULL(offert, 0) <> 3",
            [$numPiece]
        );
        $entete['lignes'] = $lignes;
        return $entete;
    }
    /**
     * Crée une nouvelle commande (num_piece + num_ticket via procédures legacy).
     * Retourne array(num_piece, num_ticket).
     */
    public function createOrder($typeVente, $numTable, $caisse, $pointDeVente, $biper = null, $serveur = null)
    {
        $numPiece = $this->nextNumPiece($pointDeVente, $caisse);
        if ($numPiece === null) {
            return null;
        }
        $numTicket = $this->nextNumTicket($pointDeVente, $this->initialTicketForCaisse($caisse));
        if ($numTicket === null) {
            return null;
        }
        $this->db->execute(
            "INSERT INTO commandes
                (num_piece, type_vente, num_table, montant_total, date_commande, point_de_vente, caisse, biper, etat, vendeur, type_paiement, rajout_commande, date_paiement, num_ticket, serveur, infos_paiement, imprim_actif)
             VALUES (?, ?, ?, 0, GETDATE(), ?, ?, ?, 0, ?, NULL, 0, NULL, ?, ?, NULL, 0)",
            [$numPiece, $typeVente, $numTable, $pointDeVente, $caisse, $biper, null, $numTicket, $serveur]
        );
        return ['num_piece' => $numPiece, 'num_ticket' => $numTicket];
    }
    /**
     * Ajoute un article (ou incrémente la quantité si déjà présent).
     */
    public function addLine($numPiece, $refArticle, $quantite = 1)
    {
        $quantite = max(1, (int)$quantite);
        $article = $this->db->queryOne(
            "SELECT AR_Ref, AR_Design, AR_PrixVen FROM F_ARTICLE WHERE AR_Ref = ?",
            [$refArticle]
        );
        if ($article === null) {
            return false;
        }
        $pu = (float)$article['AR_PrixVen'];
        $design = $article['AR_Design'];
        $existing = $this->db->queryOne(
            "SELECT quantite FROM commande_lignes WHERE num_piece = ? AND ref_article = ? AND ISNULL(offert, 0) = 0",
            [$numPiece, $refArticle]
        );
        if ($existing !== null) {
            $newQty = (int)$existing['quantite'] + $quantite;
            $montant = $pu * $newQty;
            $ok = $this->db->execute(
                "UPDATE commande_lignes SET quantite = ?, montant = ? WHERE num_piece = ? AND ref_article = ? AND ISNULL(offert, 0) = 0",
                [$newQty, $montant, $numPiece, $refArticle]
            );
        } else {
            $montant = $pu * $quantite;
            $ok = $this->db->execute(
                "INSERT INTO commande_lignes (num_piece, ref_article, design_article, Pu, montant, quantite, offert, rajout, commentaire)
                 VALUES (?, ?, ?, ?, ?, ?, 0, 0, '')",
                [$numPiece, $refArticle, $design, $pu, $montant, $quantite]
            );
        }
        $this->recomputeTotal($numPiece);
        return $ok;
    }
    /**
     * Modifie la quantité d'une ligne.
     */
    public function changeQty($numPiece, $refArticle, $quantite)
    {
        $quantite = (int)$quantite;
        $line = $this->db->queryOne(
            "SELECT Pu FROM commande_lignes WHERE num_piece = ? AND ref_article = ? AND ISNULL(offert, 0) = 0",
            [$numPiece, $refArticle]
        );
        if ($line === null) {
            return false;
        }
        if ($quantite <= 0) {
            return $this->removeLine($numPiece, $refArticle);
        }
        $montant = (float)$line['Pu'] * $quantite;
        $ok = $this->db->execute(
            "UPDATE commande_lignes SET quantite = ?, montant = ? WHERE num_piece = ? AND ref_article = ? AND ISNULL(offert, 0) = 0",
            [$quantite, $montant, $numPiece, $refArticle]
        );
        $this->recomputeTotal($numPiece);
        return $ok;
    }
    /**
     * Supprime une ligne (soft delete legacy : offert = 3).
     */
    public function removeLine($numPiece, $refArticle)
    {
        $ok = $this->db->execute(
            "UPDATE commande_lignes SET offert = 3 WHERE num_piece = ? AND ref_article = ?",
            [$numPiece, $refArticle]
        );
        $this->recomputeTotal($numPiece);
        return $ok;
    }
    /**
     * Marque une ligne comme offerte (offert = 1, montant = 0).
     */
    public function setOffert($numPiece, $refArticle, $commentaire = '')
    {
        $ok = $this->db->execute(
            "UPDATE commande_lignes SET offert = 1, montant = 0, commentaire = ? WHERE num_piece = ? AND ref_article = ?",
            [$commentaire, $numPiece, $refArticle]
        );
        $this->recomputeTotal($numPiece);
        return $ok;
    }
    /**
     * Transfère une commande vers une autre table.
     */
    public function transferTable($numPiece, $nouvelleTable)
    {
        $source = $this->db->queryOne("SELECT * FROM commandes WHERE num_piece = ?", [$numPiece]);
        if ($source === null) {
            return false;
        }
        $pointDeVente = $source['point_de_vente'];
        $caisse = $source['caisse'];
        $newPiece = $this->nextNumPiece($pointDeVente, $caisse);
        if ($newPiece === null) {
            return false;
        }
        $newTicket = $this->nextNumTicket($pointDeVente, $this->initialTicketForCaisse($caisse));
        if ($newTicket === null) {
            return false;
        }
        $this->db->beginTransaction();
        try {
            $okHeader = $this->db->execute(
                "INSERT INTO commandes
                    (num_piece, type_vente, num_table, montant_total, date_commande, point_de_vente, caisse, biper, etat, vendeur, type_paiement, rajout_commande, date_paiement, num_ticket, serveur, infos_paiement, imprim_actif)
                 VALUES (?, ?, ?, 0, GETDATE(), ?, ?, ?, 0, ?, NULL, 1, NULL, ?, ?, NULL, ?)",
                [$newPiece, $source['type_vente'], $nouvelleTable, $pointDeVente, $caisse, $source['biper'], $source['vendeur'], $newTicket, $source['serveur'], $source['imprim_actif']]
            );
            $okLines = $this->db->execute(
                "UPDATE commande_lignes SET num_piece = ? WHERE num_piece = ?",
                [$newPiece, $numPiece]
            );
            $okClose = $this->db->execute(
                "UPDATE commandes SET etat = 2 WHERE num_piece = ?",
                [$numPiece]
            );
            if (!$okHeader || !$okLines || !$okClose) {
                throw new \RuntimeException('Transfert de table interrompu.');
            }
            $this->recomputeTotal($newPiece);
            $this->db->commit();
        } catch (\Exception $e) {
            $this->db->rollBack();
            return false;
        }
        return ['num_piece' => $newPiece, 'ancien_num_piece' => $numPiece];
    }
    /**
     * Recalcule montant_total d'une commande.
     */
    private function recomputeTotal($numPiece)
    {
        $row = $this->db->queryOne(
            "SELECT SUM(montant) AS total FROM commande_lignes WHERE num_piece = ? AND ISNULL(offert, 0) <> 3",
            [$numPiece]
        );
        $total = ($row !== null && $row['total'] !== null) ? (float)$row['total'] : 0;
        $this->db->execute(
            "UPDATE commandes SET montant_total = ? WHERE num_piece = ?",
            [$total, $numPiece]
        );
        return $total;
    }
    private function nextNumPiece($pointDeVente, $caisse)
    {
        $row = $this->db->queryOne("EXEC proc_num_piece_incrementation ?, ?", [$pointDeVente, $caisse]);
        return ($row !== null && isset($row['nouveau_num_piece'])) ? $row['nouveau_num_piece'] : null;
    }
    private function nextNumTicket($pointDeVente, $initialTicket)
    {
        $row = $this->db->queryOne("EXEC proc_num_ticket_incrementation ?, ?", [$pointDeVente, $initialTicket]);
        if ($row === null || !isset($row['nouveau_num_piece'])) {
            return null;
        }
        $numTicket = (string)$row['nouveau_num_piece'];
        return preg_match('/^[0-9]{4}$/', $numTicket) === 1 ? $numTicket : null;
    }
    private function initialTicketForCaisse($caisse)
    {
        $map = $this->config->getInitialTicket();
        return isset($map[$caisse]) ? $map[$caisse] : '1';
    }
}