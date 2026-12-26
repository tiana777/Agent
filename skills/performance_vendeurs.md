---
nom: performance_vendeurs
description: Comparer les vendeurs / caissiers : ventes, chiffre d'affaires, panier moyen
bases: POS, POS_TEST
mots: vendeur, caissier, performance
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

Par vendeur (run_select) :
SELECT c.vendeur, COUNT(*) AS ventes, SUM(c.montant_total) AS ca, AVG(c.montant_total) AS panier_moyen FROM dbo.commandes c WHERE c.etat = 1 AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY c.vendeur ORDER BY ca DESC
