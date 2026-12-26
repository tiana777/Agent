# Agent SQL local (lecture + écritures contrôlées sur les ventes)

Poser une question ou donner un ordre en français. Lectures : le LLM écrit un `SELECT`, validé puis exécuté. Écritures : uniquement
par des opérations structurées sur les ventes (voir ci-dessous), toujours après votre confirmation.

## Lancer (portable)
`lancer.bat` (Windows) ou `./lancer.sh` : crée l'environnement Python au premier lancement, ouvre `.env` à remplir si absent.
Aucun chemin absolu : le dossier entier (programme, `skills/`, `memoire/`) se copie sur un autre poste (`/exporter` fait une archive sans clés).

## Version portable (Windows 64 bits)
`python/` contient Python 3.14 et les paquets ; `prerequis/` les installateurs Microsoft (ODBC 18, Visual C++).
Sur une nouvelle machine : `installer_prerequis.bat` une fois, créer `.env` depuis `.env.example`, puis `lancer.bat`.
SQL Server et le service d'IA (FreeLLMAPI, Ollama...) ne sont pas inclus. Ces deux dossiers ne sont pas versionnés.

`ollama/` (processeur seul, modèle `qwen2.5:3b` inclus) : lancez `lancer_local.bat` pour travailler sans internet (lent sans carte graphique).
`node/` : Node 24 portable, utile seulement pour faire tourner FreeLLMAPI, qui n'est pas inclus dans ce dossier.

## Interface
Échap annule la demande en cours (ou efface la saisie) · couleurs : bleu = requête, vert = réponse/créations, jaune = modifications,
rouge = suppressions et base réelle, magenta = mémoire/skills · `/aide` liste les commandes.

## Écritures (créer / modifier / supprimer des ventes)
Exemples : « Crée une vente de 2 Madeleine le 2026-12-20 à 12:30 en espèces, vendeur X, caisse 9, PV 402 » ·
« Passe la vente 402902836 au 2026-12-18 » · « Supprime la ligne 3250 » · « Mets la quantité de la ligne 3251 à 4 ».
Garde-fous : le LLM ne peut pas écrire de SQL ; seules `commandes` et `commande_lignes` sont modifiables, colonnes en liste blanche ;
aperçu avant/après puis confirmation humaine (base de test : `oui` ; base réelle : retaper son nom ; vente déjà clôturée : `FORCER`) ;
une transaction par opération avec contrôle du nombre de lignes ; 5 écritures max par demande ; journal `logs/ecritures.jsonl`
avec l'image avant ; `/defaire` restaure la dernière écriture. Les numéros de pièce/ticket consommés par une création ne sont pas rendus.
Bases où `oui` suffit : `ECRITURE_BASES_LIBRES` dans `.env` (défaut POS_TEST).

## Mémoire et skills
`memoire/globale.md` et `memoire/<BASE>.md` : faits retenus d'une session à l'autre (jamais de secrets). `/memoire`, `/oublier`.
`skills/*.md` : modes d'emploi chargés à la demande (ajoutez les vôtres : en-tête `nom`, `description`, éventuellement `bases`).

## Installation (une fois)
```
cd C:\Users\Ben\tools\freellmapi\sql-agent
python -m venv .venv
.venv\Scripts\activate
pip install -r requirements.txt
```
Puis ouvrez `.env` : renseignez `LLM_API_KEY` (la *Unified API key* de FreeLLMAPI) ; `DB_SERVER` / `DB_NAME` sont déjà réglés sur POS.

## Étape 1 — tester la base SANS le LLM
```
python test_connection.py
```
Doit afficher le nom du serveur, la base, la liste des tables, et **refuser** les 6 requêtes dangereuses.

## Étape 2 — l'agent
Lancez FreeLLMAPI (`npm run dev`), puis :
```
python agent.py
python agent.py "Quel est le chiffre d'affaires du jour ?"
```

## Brancher un autre modèle (dans `.env`)
| Modèle | LLM_BASE_URL | LLM_API_KEY | LLM_MODEL |
|---|---|---|---|
| FreeLLMAPI | http://localhost:3001/v1 | Unified API key | auto |
| Ollama local | http://localhost:11434/v1 | ollama | un modèle avec appels d'outils (ex. qwen2.5) |
| OpenAI | https://api.openai.com/v1 | votre clé | gpt-4o-mini |
| Anthropic (couche compatible OpenAI) | https://api.anthropic.com/v1 | votre clé | un modèle Claude |

## Sécurité
1. **Garde-fou Python** (`db.py`) : une seule instruction, `SELECT`/`WITH` uniquement, pas de commentaires, mots interdits (INSERT, UPDATE, DELETE, DROP, EXEC, INTO...), plafond de lignes, délai maximal, transaction toujours annulée.
2. **Compte en lecture seule** (recommandé) : `lecture_seule.sql`.
3. **Journal** : chaque requête (acceptée ou refusée) dans `logs/queries.log`.
4. **Confidentialité** : les résultats lus sont envoyés au LLM. Avec FreeLLMAPI ou une API en ligne, ils quittent votre PC. Pour les données sensibles (clients), utilisez Ollama ou n'interrogez que des totaux.
