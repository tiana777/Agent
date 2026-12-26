"""Tickets de GastroPOS (vente, duplicata, addition, bons, RAZ) produits par le code du POS et dessinés dans le navigateur.

Le moteur (PHP et mise en page copiés de GastroPOS) est dans moteur_tickets/ : seule la base de données est nécessaire,
pas le dossier du POS. Une mise à jour des tickets du POS n'est donc pas reprise automatiquement.
Lecture seule : rien n'est envoyé à une imprimante.
"""
import html
import json
import os
import re
import subprocess
import webbrowser
from pathlib import Path

import db

ICI = Path(__file__).resolve().parent
TYPES = ("tous", "vente", "duplicata", "addition", "bons", "glace", "raz")


MOTEUR = ICI / "moteur_tickets"


def generer(type_ticket: str = "tous", numero: str = "", jour: str = "", ouvrir: bool = True) -> dict:
    type_ticket = (type_ticket or "tous").lower()
    numero, jour = str(numero or "").strip(), str(jour or "").strip()
    if type_ticket not in TYPES:
        return {"erreur": f"Type inconnu. Choix : {', '.join(TYPES)}."}
    if jour and not re.fullmatch(r"\d{4}-\d{2}-\d{2}", jour):
        return {"erreur": "Date invalide : format AAAA-MM-JJ attendu."}
    pos = MOTEUR
    php, js = pos / "php86" / "php.exe", pos / "www" / "pos" / "pages" / "admin_apercu_tickets.js"
    if not php.exists() or not js.exists():
        return {"erreur": f"Moteur de tickets incomplet : {pos}"}
    env = {k: v for k, v in os.environ.items() if not k.startswith("POS_")}  # aucun réglage d'un POS installé
    env.update(POS_ROOT=str(pos), POS_DB_SERVER=db.current_server(), POS_DB_NAME=db.current_db())
    entree = json.dumps({"root": str(pos), "type": type_ticket, "numero": numero, "jour": jour})
    try:
        p = subprocess.run([str(php), str(ICI / "tickets_pos.php")], input=entree.encode(), capture_output=True, env=env, timeout=90)
        r = json.loads(p.stdout.decode("utf-8", "replace"))
    except (subprocess.TimeoutExpired, json.JSONDecodeError) as e:
        return {"erreur": f"Le code du POS n'a pas répondu correctement : {str(e)[:150]}"}
    if "erreur" in r:
        return r
    nom = re.sub(r"[^0-9A-Za-z_-]", "", f"{type_ticket}_{numero or jour or 'dernier'}")
    dossier = ICI / "tickets"
    dossier.mkdir(exist_ok=True)
    chemin = dossier / f"pos_{nom}.html"
    cartes = "".join(f"<section><h2>{html.escape(t['titre'])}</h2><div><canvas data-octets='{t['octets']}'></canvas></div></section>"
                     for t in r["tickets"])
    chemin.write_text(
        "<!DOCTYPE html><html lang='fr'><head><meta charset='utf-8'><title>Tickets</title><style>"
        "body{font-family:Segoe UI,Arial,sans-serif;background:#e5e7eb;display:flex;flex-wrap:wrap;gap:20px;align-items:flex-start;padding:16px}"
        "section div{background:#fff;box-shadow:0 2px 10px rgba(0,0,0,.2)}canvas{width:384px;display:block}h2{font-size:14px}"
        "button{position:fixed;right:16px;top:16px;background:#dc2626;color:#fff;border:0;border-radius:8px;padding:8px 14px;font-weight:700}"
        "@media print{@page{size:80mm auto;margin:0}body{display:block;background:#fff;padding:0}button,h2{display:none}"
        "section{page-break-after:always}div{box-shadow:none}canvas{width:72mm;margin:0 auto}}</style></head><body>"
        f"<button onclick='window.print()'>Imprimer</button>{cartes}<script>{js.read_text(encoding='utf-8')}</script></body></html>",
        encoding="utf-8")
    if ouvrir:
        webbrowser.open(chemin.as_uri())
    return {"tickets": [t["titre"] for t in r["tickets"]], "fichier": str(chemin), "ouvert_dans_le_navigateur": ouvrir}
