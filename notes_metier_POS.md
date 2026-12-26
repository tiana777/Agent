Notes métier de la base POS (caisse de restaurant) — à respecter :
- commandes : une ligne par vente/ticket. etat = 1 -> vente payée ; etat = 0 -> commande en cours (non encaissée). montant_total, type_paiement (Espece, Mvola, AirtelMoney, OrangeMoney, TPE, cheque, billet, Offert), vendeur (caissier), point_de_vente, caisse, date_commande, date_paiement, session_id.
- commande_lignes : détail des articles (ref_article, design_article, quantite, Pu, montant, offert). offert = 1 ou 3 -> article offert (exclu des ventes réelles).
- sessions_utilisateurs : une ligne par session de caisse d'un utilisateur (username, caisse, point_de_vente, opened_at, closed_at, jour_comptable, status open/closed). Le JOUR COMPTABLE d'une vente est celui de l'ouverture de sa session (jour_comptable), pas forcément la date calendaire.
- CLÔTURE / RAZ : se fait par BILLETAGE (comptage de la caisse). Table billetage : c_20000...c_20 = nombre de billets/pièces, Total = espèces comptées, ecart = écart enregistré, vendeur, caisse, num_pv, date_save, portee.
  * portee = 'caissier' : billetage d'UN caissier (clôt seulement ses sessions : sessions_utilisateurs.billetage_id).
  * portee = 'global' : RAZ GLOBALE de la caisse (clôt tout le reste du cycle : sessions_utilisateurs.raz_id).
  * Une session est clôturée quand billetage_id (ou raz_id) est renseigné. raz_id IS NULL = session pas encore couverte par une RAZ.
- Écart de caisse = espèces comptées (billetage.Total) - espèces attendues (ventes payées en espèces : commandes etat=1 et type_paiement='Espece' sur les mêmes sessions). Négatif = manque, positif = excédent.
- Montants en ariary (Ar).
