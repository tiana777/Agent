---
nom: rechercher_vente
description: Retrouver une vente ou un ticket et afficher ses lignes
bases: POS, POS_TEST
mots: ticket numero, retrouve, cherche, detail de la vente
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

Trouver (filtre à adapter : num_ticket, montant_total, vendeur, date) (run_select) :
SELECT TOP 20 c.num_piece, c.num_ticket, c.date_commande, c.vendeur, c.type_paiement, c.etat, c.montant_total FROM dbo.commandes c ORDER BY c.date_commande DESC

Lignes d'une vente (remplace 0 par le num_piece trouvé) (run_select) :
SELECT l.id_ligne, l.ref_article, l.design_article, l.quantite, l.Pu, l.montant, l.offert FROM dbo.commande_lignes l WHERE l.num_piece = '0'
