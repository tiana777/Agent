---
nom: raz_cloture
description: Tickets de RAZ / clôture de caisse par caissier et global, écart espèces, impression dans le navigateur
bases: POS, POS_TEST
---
RAZ / CLÔTURE
- Pour AFFICHER ou IMPRIMER un ticket de RAZ : outil ticket_raz (une seule fois, portee=tous sauf demande précise). Il ouvre une page imprimable dans le navigateur.
- billetage = comptage des espèces d'une clôture ; sessions_utilisateurs relie les ventes (commandes.session_id) à un billetage (billetage_id = caissier, raz_id = RAZ globale si la migration est présente).
- Écart = espèces comptées (billetage.Total) − espèces attendues (ventes payées en espèces de la clôture).
- Après avoir modifié ou supprimé des ventes d'une session déjà clôturée, le ticket de RAZ recalculé ne correspond plus à celui qui avait été imprimé : le dire.
