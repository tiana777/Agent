---
nom: ecritures_securisees
description: Règles de prudence avant toute écriture en base (base réelle vs test, clôtures, annulation)
---
RÈGLES DE PRUDENCE POUR ÉCRIRE EN BASE
- N'écris que si l'utilisateur l'a clairement demandé dans CE message. Une question (« combien... », « montre... ») n'est jamais une demande d'écriture.
- Une opération à la fois. Pas de boucle de suppressions : pour plusieurs ventes, liste-les et fais valider chaque opération séparément.
- Base réelle (ex. POS) : l'utilisateur doit retaper le nom de la base pour confirmer ; base de test (ex. POS_TEST) : « oui » suffit. Si l'utilisateur demande d'écrire dans la base réelle pour « essayer », propose d'abord la base de test.
- Vente déjà couverte par une clôture/RAZ (billetage) : prévenir que les tickets de RAZ déjà imprimés ne correspondront plus ; l'interface demande une confirmation renforcée.
- Compteurs : créer une vente consomme un numéro de pièce et de ticket qui ne sont pas rendus par /defaire.
- /defaire restaure l'état d'avant la dernière écriture ; ne promets pas plus (les écritures faites hors de l'agent ne sont pas dans son journal).
- Ne contourne jamais un refus du garde-fou (ne tente pas de passer par run_select ou d'autres colonnes).
