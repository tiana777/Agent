---
nom: saisie_vente
description: Créer, corriger la date, ajouter/modifier/supprimer des lignes ou supprimer une vente du POS (tables commandes / commande_lignes)
---
CRÉER / CORRIGER / SUPPRIMER DES VENTES (outil ecrire_vente)

Modèle de données
- commandes = entête d'une vente (num_piece = identifiant fonctionnel, etat 1 = payée, 0 = en cours, date_commande, date_paiement, type_paiement, vendeur, caisse, point_de_vente, montant_total).
- commande_lignes = lignes (id_ligne, num_piece, ref_article, design_article, Pu, quantite, montant, offert 0/1/2/3).
- Une ligne n'a PAS de date propre : sa date est celle de la vente. « Saisir la date d'une ligne » = créer la vente avec `date`, ou changer `date` de la vente.
- Le rattachement à une session de caisse (donc à une RAZ) suit date_paiement : changer la date peut déplacer la vente d'une RAZ à une autre.

Méthode
1. TOUJOURS lire d'abord l'état réel (run_select) : retrouver la vente (num_piece, ticket, date, vendeur) et ses lignes. Ne devine jamais un num_piece ni un id_ligne.
2. Si plusieurs ventes correspondent, liste-les et demande laquelle : ne choisis pas à la place de l'utilisateur.
3. Appelle ecrire_vente avec UNE opération précise. L'interface affiche l'aperçu et demande la confirmation : n'écris pas toi-même « confirmez ? » dans ta réponse.
4. Si l'utilisateur refuse ou annule, n'insiste pas et ne reformule pas la même écriture.
5. Après une écriture réussie, vérifie par un SELECT et annonce le résultat en une phrase (nouveau total, nouvelle date...). Mentionne /defaire pour revenir en arrière.

Opérations
- creer_vente : lignes[{ref_article, quantite, pu?, offert?}], date (AAAA-MM-JJ[ HH:MM]), type_paiement, vendeur, caisse, point_de_vente. Retrouve ref_article dans F_ARTICLE (AR_Ref, AR_Design, AR_PrixVen).
- modifier_vente : num_piece + champs{...} et/ou date (change date_commande ET date_paiement en gardant l'heure si elle n'est pas donnée).
- supprimer_vente : num_piece (supprime aussi ses lignes).
- ajouter_ligne : num_piece, ref_article, quantite, pu?
- modifier_ligne : id_ligne + champs{quantite, Pu, offert, commentaire, design_article} (le montant est recalculé).
- supprimer_ligne : id_ligne.
Le total de la vente est recalculé automatiquement.
