@echo off
rem Lance l'agent SQL. Portable : crée l'environnement Python au premier lancement (aucun chemin absolu).
cd /d "%~dp0"
chcp 65001 >nul
set PYTHONIOENCODING=utf-8
if not exist ".env" (
  copy ".env.example" ".env" >nul
  echo Fichier .env cree a partir de .env.example : renseignez LLM_BASE_URL, LLM_API_KEY et DB_SERVER, puis relancez.
  notepad ".env"
  exit /b 1
)
rem Python portable fourni dans le dossier : rien a installer.
if exist "python\python.exe" (
  "python\python.exe" agent.py %*
  if errorlevel 1 pause
  exit /b
)
if not exist ".venv\Scripts\python.exe" (
  echo Premier lancement : installation de l'environnement Python...
  python -m venv .venv || (echo Python 3.10+ est requis. & pause & exit /b 1)
  ".venv\Scripts\python" -m pip install -q -r requirements.txt || (pause & exit /b 1)
)
".venv\Scripts\python" agent.py %*
