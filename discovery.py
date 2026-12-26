"""Découverte des serveurs SQL Server de la machine (instances installées, LocalDB) et test de connexion."""
import re
import shutil
import subprocess
from concurrent.futures import ThreadPoolExecutor

import pyodbc

import db

try:
    import winreg
except ImportError:  # pas Windows
    winreg = None


def _noms_instances() -> list:
    noms = []
    if winreg is None:
        return noms
    for vue in (winreg.KEY_WOW64_64KEY, winreg.KEY_WOW64_32KEY):
        try:
            cle = winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,
                                 r"SOFTWARE\Microsoft\Microsoft SQL Server\Instance Names\SQL", 0, winreg.KEY_READ | vue)
        except OSError:
            continue
        i = 0
        while True:
            try:
                noms.append(winreg.EnumValue(cle, i)[0])
                i += 1
            except OSError:
                break
    return sorted(set(noms), key=str.lower)


def _etats_services() -> dict:
    """Nom d'instance -> état du service Windows (Running / Stopped...)."""
    try:
        sortie = subprocess.run(
            ["powershell", "-NoProfile", "-Command",
             "Get-Service -Name 'MSSQL$*','MSSQLSERVER' -ErrorAction SilentlyContinue | ForEach-Object { $_.Name + '|' + $_.Status }"],
            capture_output=True, text=True, timeout=20).stdout
    except Exception:
        return {}
    etats = {}
    for ligne in sortie.splitlines():
        if "|" in ligne:
            nom, statut = ligne.strip().split("|", 1)
            etats["MSSQLSERVER" if nom == "MSSQLSERVER" else nom.split("$", 1)[1]] = statut
    return etats


def _localdb() -> list:
    exe = shutil.which("sqllocaldb")
    if not exe:
        return []
    try:
        sortie = subprocess.run([exe, "i"], capture_output=True, text=True, timeout=15).stdout
    except Exception:
        return []
    return [n.strip() for n in sortie.splitlines() if n.strip()]


def _tester(serveur: str) -> str:
    """'ok' si la connexion Windows à master fonctionne, sinon un motif court."""
    try:
        c = pyodbc.connect(db.connection_string(serveur=serveur, base="master"), timeout=15)
        c.close()
        return "ok"
    except pyodbc.Error as e:
        msg = str(e)
        if "Login failed" in msg or "28000" in msg:
            return "accès refusé"
        return "injoignable"


def decouvrir() -> list:
    """Liste de dicts {serveur, service, connexion} : instances installées + LocalDB, avec test de connexion."""
    etats = _etats_services()
    candidats = []
    for nom in _noms_instances():
        serveur = "." if nom == "MSSQLSERVER" else f".\\{nom}"
        candidats.append({"serveur": serveur, "service": etats.get(nom, "?")})
    for nom in _localdb():
        candidats.append({"serveur": f"(localdb)\\{nom}", "service": "LocalDB"})
    with ThreadPoolExecutor(max_workers=6) as pool:
        for c, res in zip(candidats, pool.map(lambda c: _tester(c["serveur"]) if c["service"] != "Stopped" else "service arrêté",
                                               candidats)):
            c["connexion"] = res
    return candidats
