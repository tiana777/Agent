---
nom: controle_anomalies
description: Contrôle de cohérence : totaux différents des lignes, ventes payées sans moyen de paiement
bases: POS, POS_TEST
mots: anomalie, incoheren, controle
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

Total différent des lignes (run_select) :
SELECT TOP 50 c.num_piece, c.date_paiement, c.montant_total, SUM(CASE WHEN ISNULL(l.offert,0) IN (1,3) THEN 0 ELSE l.montant END) AS total_lignes FROM dbo.commandes c LEFT JOIN dbo.commande_lignes l ON l.num_piece = c.num_piece WHERE c.etat = 1 AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY c.num_piece, c.date_paiement, c.montant_total HAVING ABS(c.montant_total - ISNULL(SUM(CASE WHEN ISNULL(l.offert,0) IN (1,3) THEN 0 ELSE l.montant END),0)) > 0.5 ORDER BY c.date_paiement DESC

Payées sans moyen de paiement (run_select) :
SELECT TOP 50 c.num_piece, c.date_paiement, c.vendeur, c.montant_total FROM dbo.commandes c WHERE c.etat = 1 AND ISNULL(c.type_paiement,'') = '' AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date))
