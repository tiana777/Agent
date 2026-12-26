---
nom: moyens_paiement
description: Répartition des encaissements par moyen de paiement (espèces, Mvola, TPE...)
bases: POS, POS_TEST
mots: paiement, encaissement, mvola, espece, tpe, airtel, orange
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

Par moyen (run_select) :
SELECT c.type_paiement, COUNT(*) AS ventes, SUM(c.montant_total) AS montant, CAST(100.0 * SUM(c.montant_total) / NULLIF(SUM(SUM(c.montant_total)) OVER (), 0) AS decimal(5,1)) AS pourcentage FROM dbo.commandes c WHERE c.etat = 1 AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY c.type_paiement ORDER BY montant DESC
