<?php
/**
 * POS - Service de Paiement (Modern Architecture)
 * Source legacy : views/paiement.php
 */
namespace Pos\Services;
use Pos\Core\Database;
class PaymentService
{
    private $db;
    public function __construct()
    {
        $this->db = Database::getInstance();
    }
    /**
     * Valide le paiement d'une commande (etat 0 -> 1).
     * Règle legacy : paiement après 00h-05h rattaché à la veille.
     */
    public function pay($numPiece, $typePaiement = 'ESPECES', $infosPaiement = '', $offert = null, $commentaire = '')
    {
        $entete = $this->db->queryOne("SELECT num_piece FROM commandes WHERE num_piece = ?", [$numPiece]);
        if ($entete === null) {
            return ['success' => false, 'message' => 'num_piece introuvable'];
        }
        $numTicket = $this->fetchNumTicket($numPiece);
        $caisse = $this->db->queryOne("SELECT caisse FROM commandes WHERE num_piece = ?", [$numPiece]);
        $caisseNo = ($caisse !== null) ? $caisse['caisse'] : null;
        $nom = $this->getCaisseNom($caisseNo);
        $ligne = $this->db->queryOne(
            "SELECT TOP 1 offert AS offerts, commentaire FROM commande_lignes WHERE num_piece = ?",
            [$numPiece]
        );
        $exitsOffert = ($ligne !== null) ? (int)$ligne['offerts'] : 0;
        $infosLigne = ($ligne !== null) ? $ligne['commentaire'] : '';
        $dateExpr = $this->datePaiementExpr();
        if ($exitsOffert === 1) {
            $this->db->execute(
                "UPDATE commandes
                 SET etat = 1, date_paiement = {$dateExpr}, type_paiement = ?, num_ticket = ?, infos_paiement = ?, vendeur = ?, montant_total = 0
                 WHERE num_piece = ?",
                ['Offert', $numTicket, $infosLigne, $nom, $numPiece]
            );
        } else {
            if ((string)$offert === '4') {
                $this->db->execute(
                    "UPDATE commande_lignes SET offert = 4, commentaire = ? WHERE num_piece = ?",
                    [$commentaire, $numPiece]
                );
            }
            $this->db->execute(
                "UPDATE commandes
                 SET etat = 1, date_paiement = {$dateExpr}, type_paiement = ?, num_ticket = ?, infos_paiement = ?, vendeur = ?
                 WHERE num_piece = ?",
                [$typePaiement, $numTicket, $infosPaiement, $nom, $numPiece]
            );
        }
        return [
            'success'       => true,
            'num_piece'     => $numPiece,
            'num_ticket'    => $numTicket,
            'type_paiement' => ($exitsOffert === 1) ? 'Offert' : $typePaiement,
            'montant_total' => ($exitsOffert === 1) ? 0 : $this->getMontantTotal($numPiece),
        ];
    }
    private function fetchNumTicket($numPiece, $table = 'commandes')
    {
        $allowed = ['commandes', 'commandes_borne'];
        if (!in_array($table, $allowed, true)) {
            $table = 'commandes';
        }
        $row = $this->db->queryOne("SELECT num_ticket FROM {$table} WHERE num_piece = ?", [$numPiece]);
        return $row !== null ? $row['num_ticket'] : null;
    }
    private function getCaisseNom($caisse)
    {
        if ($caisse === null || $caisse === '') {
            return '';
        }
        $row = $this->db->queryOne("SELECT Nom FROM caisses_connectees WHERE caisse = ?", [$caisse]);
        return $row !== null ? $row['Nom'] : '';
    }
    private function getMontantTotal($numPiece)
    {
        $row = $this->db->queryOne("SELECT montant_total FROM commandes WHERE num_piece = ?", [$numPiece]);
        return $row !== null ? (float)$row['montant_total'] : 0;
    }
    /**
     * Date de paiement : jour comptable de la session en cours, avec l'heure réelle.
     */
    private function datePaiementExpr()
    {
        return JourComptable::sql();
    }
}