---
nom: ecarts_caisse
description: Historique des écarts de caisse enregistrés au billetage (manques et excédents)
bases: POS, POS_TEST
mots: ecart, manque, excedent, billetage
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

Écarts non nuls (run_select) :
SELECT TOP 100 b.date_save, b.vendeur, b.caisse, b.Total AS especes_comptees, b.ecart FROM dbo.billetage b WHERE ISNULL(b.ecart,0) <> 0 ORDER BY b.date_save DESC

Cumul par vendeur (run_select) :
SELECT b.vendeur, COUNT(*) AS clotures, SUM(b.ecart) AS ecart_total FROM dbo.billetage b GROUP BY b.vendeur ORDER BY ecart_total
