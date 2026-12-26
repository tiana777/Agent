---
nom: meilleurs_articles
description: Articles les plus vendus ou les moins vendus, en quantité et en montant
bases: POS, POS_TEST
mots: article, produit, plus vendu, moins vendu, top
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

Top 10 (ASC au lieu de DESC pour les moins vendus) (run_select) :
SELECT TOP 10 l.ref_article, l.design_article, SUM(l.quantite) AS quantite, SUM(l.montant) AS montant FROM dbo.commande_lignes l JOIN dbo.commandes c ON c.num_piece = l.num_piece WHERE c.etat = 1 AND ISNULL(l.offert,0) NOT IN (1,3) AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY l.ref_article, l.design_article ORDER BY quantite DESC
