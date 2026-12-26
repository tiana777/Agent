---
nom: deplacer_ventes
description: Déplacer une ou plusieurs ventes à une autre date (changer la date d'une vente)
bases: POS, POS_TEST
mots: deplac, changer la date, change la date, autre date, reporter, antidat
---
DÉPLACER DES VENTES À UNE AUTRE DATE
1. Retrouve chaque vente avec run_select par num_piece (le numéro de pièce, pas le numéro de ticket) : SELECT num_piece, num_ticket, date_paiement, montant_total, vendeur, caisse FROM dbo.commandes WHERE ...
2. Si l'utilisateur donne un numéro de ticket ou une description : liste les ventes avec leur num_piece et demande laquelle. Ne devine pas.
3. Une écriture par vente : ecrire_vente(operation="modifier_vente", num_piece="...", date="AAAA-MM-JJ" ou "AAAA-MM-JJ HH:MM"). Sans heure, l'heure d'origine est gardée. 5 ventes au plus par demande.
4. L'interface demande la confirmation. Prévenir : la vente change de session de caisse, donc de RAZ et de chiffre d'affaires du jour ; une clôture déjà imprimée ne correspondra plus.
Commande directe sans le modèle : /deplacer NUM_PIECE [NUM_PIECE…] AAAA-MM-JJ [HH:MM]   ou   /deplacer NUM_PIECE=DATE NUM_PIECE=DATE. /defaire annule la dernière.
