#!/usr/bin/env sh
# Lance l'agent SQL (Linux/macOS). Portable : crée l'environnement Python au premier lancement.
cd "$(dirname "$0")" || exit 1
[ -f .env ] || { cp .env.example .env; echo "Fichier .env cree : renseignez-le puis relancez."; exit 1; }
[ -x .venv/bin/python ] || { python3 -m venv .venv && .venv/bin/python -m pip install -q -r requirements.txt; }
exec .venv/bin/python agent.py "$@"
