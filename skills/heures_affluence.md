---
nom: heures_affluence
description: Heures de pointe et jours de la semaine les plus chargés
bases: POS, POS_TEST
mots: heure, affluence, pointe, jour de la semaine
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

Par heure (run_select) :
SELECT DATEPART(hour, c.date_paiement) AS heure, COUNT(*) AS ventes, SUM(c.montant_total) AS ca FROM dbo.commandes c WHERE c.etat = 1 AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY DATEPART(hour, c.date_paiement) ORDER BY heure

Par jour de la semaine (run_select) :
SELECT DATENAME(weekday, c.date_paiement) AS jour, COUNT(*) AS ventes, SUM(c.montant_total) AS ca FROM dbo.commandes c WHERE c.etat = 1 AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY DATENAME(weekday, c.date_paiement) ORDER BY ca DESC
