---
nom: commandes_en_cours
description: Commandes non encaissées (tables ouvertes), depuis quand et pour quel montant
bases: POS, POS_TEST
mots: en cours, non paye, non encaisse, table ouverte
---
Période des exemples : les 30 derniers jours. Adapte les dates à la demande (début inclus, fin exclue) et annonce la période.
Ne présente que les chiffres renvoyés par la requête. Résultat vide : dis-le.

Non payées (run_select) :
SELECT TOP 100 c.num_piece, c.num_table, c.vendeur, c.serveur, c.date_commande, c.montant_total FROM dbo.commandes c WHERE c.etat = 0 ORDER BY c.date_commande
