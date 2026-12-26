---
nom: comparaison_periodes
description: Comparer deux périodes (cette semaine et la précédente, ce mois et le précédent)
bases: POS, POS_TEST
mots: compar, evolution, par rapport
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

7 derniers jours contre les 7 précédents (run_select) :
SELECT CASE WHEN c.date_paiement >= DATEADD(day,-6,CAST(GETDATE() AS date)) THEN '7 derniers jours' ELSE '7 jours avant' END AS periode, COUNT(*) AS ventes, SUM(c.montant_total) AS ca FROM dbo.commandes c WHERE c.etat = 1 AND c.date_paiement >= DATEADD(day,-13,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY CASE WHEN c.date_paiement >= DATEADD(day,-6,CAST(GETDATE() AS date)) THEN '7 derniers jours' ELSE '7 jours avant' END
