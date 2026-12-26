@echo off
rem Mode 100%% local : Ollama et le modele fournis dans ce dossier. Ne modifie pas .env.
cd /d "%~dp0"
set "OLLAMA_MODELS=%~dp0ollama\models"
set "OLLAMA_HOST=127.0.0.1:11434"
set "OLLAMA_CONTEXT_LENGTH=8192"
set "OLLAMA_KEEP_ALIVE=30m"
start "Ollama (fermer apres usage)" /min "%~dp0ollama\ollama.exe" serve
set "LLM_BASE_URL=http://127.0.0.1:11434/v1"
set "LLM_API_KEY=ollama"
set "LLM_MODEL=qwen2.5:3b"
set "LLM_TIMEOUT=900"
call "%~dp0lancer.bat" %*
