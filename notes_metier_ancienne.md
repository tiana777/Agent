Notes métier d'une ANCIENNE base GastroPOS (lecture seule) :
- Ventes : GASTRO_COMMANDE_ENTETE (une ligne par ticket ; etat = 1 payée, 0 en cours ; montant_total, type_paiement, vendeur, caisse, point_de_vente, date_paiement).
- Articles vendus : GASTRO_COMMANDE_LIGNES (num_piece, ref_article, design_article, Pu, quantite, montant, offert ; 1 ou 3 = offert). Pas d'id_ligne.
- Les noms « commandes » et « commande_lignes » sont acceptés dans les requêtes : ils désignent ces deux tables.
- Pas de billetage ni de sessions de caisse : ni écart de caisse ni clôture. Montants en ariary (Ar).
- Les autres tables F_ et P_ sont de la gestion commerciale : ne pas les confondre avec les ventes de caisse.
