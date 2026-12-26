---
nom: chiffre_affaires
description: Chiffre d'affaires, nombre de ventes et panier moyen par jour, mois ou point de vente
bases: POS, POS_TEST
mots: chiffre d'affaire, recette, panier moyen, combien vendu
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

CA par jour (run_select) :
SELECT CAST(c.date_paiement AS date) AS jour, COUNT(*) AS ventes, SUM(c.montant_total) AS ca, AVG(c.montant_total) AS panier_moyen FROM dbo.commandes c WHERE c.etat = 1 AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY CAST(c.date_paiement AS date) ORDER BY jour

CA par point de vente et caisse (run_select) :
SELECT c.point_de_vente, c.caisse, COUNT(*) AS ventes, SUM(c.montant_total) AS ca FROM dbo.commandes c WHERE c.etat = 1 AND c.date_paiement >= DATEADD(day,-30,CAST(GETDATE() AS date)) AND c.date_paiement < DATEADD(day,1,CAST(GETDATE() AS date)) GROUP BY c.point_de_vente, c.caisse ORDER BY ca DESC

CA par mois (run_select) :
SELECT YEAR(c.date_paiement) AS annee, MONTH(c.date_paiement) AS mois, COUNT(*) AS ventes, SUM(c.montant_total) AS ca FROM dbo.commandes c WHERE c.etat = 1 AND c.date_paiement >= DATEADD(month,-12,CAST(GETDATE() AS date)) GROUP BY YEAR(c.date_paiement), MONTH(c.date_paiement) ORDER BY annee, mois
