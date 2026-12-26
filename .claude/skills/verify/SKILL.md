---
name: verify
description: Vérifier l'agent SQL dans une vraie console Windows (frappes injectées, écran relu)
---
- Lancer `python\python.exe agent.py` avec `CREATE_NEW_CONSOLE`, puis `AttachConsole(pid)`, `WriteConsoleInputW` pour les touches et `ReadConsoleOutputCharacterW` pour l'écran.
- Au démarrage : invites `Serveur [` puis `Base [` (Entrée = défaut), puis `Vous ›`.
- Ne pas valider de phrase libre (envoyée au LLM) : utiliser `/aide`, `/memoire`, ou Échap.
- Touches étendues : `dwControlKeyState` = 0x100. Tester « à » : même code que le préfixe des flèches.
