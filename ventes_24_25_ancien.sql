-- Ventes payées du 24 et du 25/12/2026, avec leurs lignes (ancienne base, lecture seule)
SELECT c.num_piece, c.num_ticket, c.date_commande, c.date_paiement,
       c.caisse, c.vendeur, c.type_paiement, c.infos_paiement, c.montant_total,
       l.ref_article, l.design_article, l.quantite, l.Pu, l.montant, l.offert
FROM dbo.GASTRO_COMMANDE_ENTETE c
LEFT JOIN dbo.GASTRO_COMMANDE_LIGNES l ON l.num_piece = c.num_piece
WHERE c.etat = 1
  AND c.date_paiement >= '20261224'
  AND c.date_paiement <  '20261226'
ORDER BY c.date_paiement, c.num_piece, l.ref_article;
