---
nom: articles_offerts
description: Articles offerts : quantité, valeur et vendeur concerné
bases: POS, POS_TEST
mots: offert, gratuit
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

Offerts (run_select) :
SELECT c.vendeur, l.design_article, SUM(l.quantite) AS quantite, SUM(l.quantite * l.Pu) AS valeur FROM dbo.commande_lignes l JOIN dbo.commandes c ON c.num_piece = l.num_piece WHERE l.offert IN (1,3) AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY c.vendeur, l.design_article ORDER BY valeur DESC
