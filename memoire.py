"""Mémoire et skills PORTABLES : tout est stocké en fichiers texte à côté du programme (aucun chemin absolu, aucun secret).

  memoire/globale.md       faits valables pour toutes les bases (préférences de l'utilisateur, conventions)
  memoire/<BASE>.md        faits propres à une base (une ligne = un fait)
  skills/<nom>.md          compétences : en-tête (nom, description) + mode d'emploi, chargées à la demande par l'agent
Copier le dossier sur un autre poste suffit à tout emporter (voir /exporter).
"""
import re
import unicodedata
import zipfile
from pathlib import Path

import db

RACINE = Path(__file__).parent
DOSSIER_MEMOIRE = RACINE / "memoire"
DOSSIER_SKILLS = RACINE / "skills"
MAX_FAITS = 60
MAX_CAR = 300


def _nom_fichier(portee: str, base: str) -> Path:
    if portee == "globale":
        return DOSSIER_MEMOIRE / "globale.md"
    return DOSSIER_MEMOIRE / (re.sub(r"[^\w.-]", "_", base or "base") + ".md")


def lire_faits(portee: str, base: str = "") -> list:
    f = _nom_fichier(portee, base)
    if not f.exists():
        return []
    return [l[2:].strip() for l in f.read_text(encoding="utf-8").splitlines() if l.startswith("- ") and l[2:].strip()]


def _ecrire(portee: str, base: str, faits: list) -> None:
    DOSSIER_MEMOIRE.mkdir(exist_ok=True)
    _nom_fichier(portee, base).write_text("".join(f"- {x}\n" for x in faits), encoding="utf-8")


# Une mémoire ne doit jamais contenir de secrets : on refuse ce qui y ressemble.
_SECRET = re.compile(r"(gsk_[A-Za-z0-9]{10,}|sk-[A-Za-z0-9]{10,}|api[_ -]?key|mot de passe|password|passwd|token|secret)", re.IGNORECASE)


def memoriser(fait: str, portee: str, base: str) -> dict:
    fait = " ".join(str(fait or "").split())
    if not fait:
        return {"erreur": "Fait vide."}
    if len(fait) > MAX_CAR:
        return {"erreur": f"Fait trop long ({len(fait)} > {MAX_CAR} caractères) : reformulez en une phrase courte."}
    if _SECRET.search(fait):
        return {"erreur": "Ce texte ressemble à un secret (clé, mot de passe) : il n'est jamais mémorisé."}
    portee = "globale" if portee == "globale" else "base"
    faits = lire_faits(portee, base)
    if any(x.lower() == fait.lower() for x in faits):
        return {"ok": True, "note": "Déjà mémorisé."}
    if len(faits) >= MAX_FAITS:
        return {"erreur": f"Mémoire pleine ({MAX_FAITS} faits) : supprimez-en avec /oublier avant d'ajouter."}
    faits.append(fait)
    _ecrire(portee, base, faits)
    return {"ok": True, "portee": portee, "fait": fait}


def oublier(motif: str, portee: str, base: str) -> dict:
    """Supprime les faits contenant le motif (ou le numéro). Retourne ce qui a été supprimé."""
    portee = "globale" if portee == "globale" else "base"
    faits = lire_faits(portee, base)
    m = str(motif or "").strip().lower()
    if not m:
        return {"erreur": "Précisez quoi oublier."}
    gardes = [x for i, x in enumerate(faits, 1) if not (m == str(i) or m in x.lower())]
    sup = [x for x in faits if x not in gardes]
    if not sup:
        return {"erreur": "Aucun fait ne correspond."}
    _ecrire(portee, base, gardes)
    return {"oublie": sup}


def texte_memoire(base: str) -> str:
    g, b = lire_faits("globale"), lire_faits("base", base)
    out = []
    if g:
        out.append("MÉMOIRE GÉNÉRALE (préférences et conventions retenues d'une session à l'autre)\n" + "\n".join("- " + x for x in g))
    if b:
        out.append(f"MÉMOIRE DE LA BASE {base} (faits retenus)\n" + "\n".join("- " + x for x in b))
    return "\n\n".join(out)


# ---------------------------------------------------------------- skills
def _simple(t: str) -> str:
    """Minuscules sans accents, pour comparer des mots."""
    return "".join(c for c in unicodedata.normalize("NFD", str(t).lower()) if not unicodedata.combining(c))


def skill_pour(question: str, base: str = ""):
    """Le skill dont les mots-clés (en-tête « mots ») correspondent le mieux à la question, ou None."""
    q = _simple(question)
    notes = [(sum(len(m) for m in s["mots"] if re.search(r"\b" + re.escape(m), q)), s) for s in lister_skills(base)]
    score, skill = max(notes, key=lambda x: x[0], default=(0, None))
    return skill if score else None


def _parse_skill(fichier: Path) -> dict:
    t = fichier.read_text(encoding="utf-8")
    m = re.match(r"^---\s*\n(.*?)\n---\s*\n(.*)$", t, re.DOTALL)
    meta, corps = ({}, t)
    if m:
        for l in m.group(1).splitlines():
            if ":" in l:
                k, _, v = l.partition(":")
                meta[k.strip().lower()] = v.strip()
        corps = m.group(2)
    return {"nom": meta.get("nom") or fichier.stem, "description": meta.get("description", ""), "corps": corps.strip(),
            "mots": [m.strip() for m in _simple(meta.get("mots", "")).split(",") if m.strip()],
            "bases": [b.strip().lower() for b in meta.get("bases", "").split(",") if b.strip()]}


def lister_skills(base: str = "") -> list:
    if not DOSSIER_SKILLS.exists():
        return []
    skills = [_parse_skill(f) for f in sorted(DOSSIER_SKILLS.glob("*.md"))]
    if base and db.ancienne(base):  # mêmes analyses que la base actuelle, sans billetage, sessions ni écritures
        base = "pos"
        skills = [s for s in skills if s["nom"] not in ("ecarts_caisse", "raz_cloture", "ecritures_securisees", "saisie_vente", "deplacer_ventes")]
    return [s for s in skills if not s["bases"] or (base or "").lower() in s["bases"]]


def charger_skill(nom: str, base: str = "") -> dict:
    n = str(nom or "").strip().lower()
    for s in lister_skills(base):
        if s["nom"].lower() == n:
            return {"nom": s["nom"], "instructions": s["corps"]}
    return {"erreur": f"Skill inconnu : {nom}. Disponibles : {', '.join(s['nom'] for s in lister_skills(base)) or 'aucun'}."}


def texte_skills(base: str) -> str:
    sk = lister_skills(base)
    if not sk:
        return ""
    return ("SKILLS DISPONIBLES (compétences détaillées : appelle charger_skill(nom) AVANT de traiter une demande qui correspond)\n"
            + "\n".join(f"- {s['nom']} : {s['description']}" for s in sk))


# ---------------------------------------------------------------- portabilité
def exporter(destination: Path) -> Path:
    """Crée une archive zip du programme, des skills et des mémoires SANS secrets (.env), journaux, tickets ni environnement Python."""
    exclus = {".venv", "__pycache__", "logs", "tickets", ".git"}
    destination = Path(destination)
    with zipfile.ZipFile(destination, "w", zipfile.ZIP_DEFLATED) as z:
        for f in RACINE.rglob("*"):
            rel = f.relative_to(RACINE)
            if f.is_dir() or any(p in exclus for p in rel.parts) or f.name in (".env", ".env.sauv") or f.suffix in (".pyc", ".zip"):
                continue
            z.write(f, "agent_sql/" + rel.as_posix())
    return destination
