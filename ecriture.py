"""Écritures CONTRÔLÉES sur les ventes (tables commandes / commande_lignes).

Principes de sécurité :
  * le LLM n'envoie JAMAIS de SQL d'écriture : il demande une opération structurée (modifier, supprimer, créer...) et ce module
    construit lui-même les requêtes paramétrées, limitées à 2 tables et à une liste blanche de colonnes ;
  * chaque opération produit d'abord un PLAN (aperçu avant/après) ; rien n'est écrit tant que l'utilisateur n'a pas confirmé
    dans l'interface (la confirmation est dans agent.py, hors de portée du LLM) ;
  * une opération = une transaction : nombre de lignes touchées vérifié, annulation complète au moindre écart ;
  * plafond de lignes par opération, refus des ventes ambiguës, avertissement renforcé si la vente appartient à une clôture/RAZ ;
  * journal des écritures avec l'IMAGE AVANT de chaque ligne (logs/ecritures.jsonl) : /defaire restaure l'état précédent.
"""
import datetime
import decimal
import json
import os
import re
from pathlib import Path

import pyodbc

import db

JOURNAL = Path(__file__).with_name("logs") / "ecritures.jsonl"
MAX_LIGNES = int(os.getenv("MAX_ECRITURE_LIGNES", "100"))
BASES_LIBRES = {b.strip().lower() for b in os.getenv("ECRITURE_BASES_LIBRES", "POS_TEST").split(",") if b.strip()}

CHAMPS_VENTE = {  # colonne -> type
    "date_commande": "dt", "date_paiement": "dt", "type_paiement": "txt", "vendeur": "txt", "serveur": "txt",
    "etat": "int", "type_vente": "txt", "num_table": "int", "caisse": "txt", "point_de_vente": "txt",
}
CHAMPS_LIGNE = {"quantite": "int", "Pu": "num", "offert": "int", "commentaire": "txt", "design_article": "txt"}
TOTAL_SQL = ("UPDATE dbo.commandes SET montant_total = (SELECT ISNULL(SUM(montant), 0) FROM dbo.commande_lignes "
             "WHERE num_piece = ? AND ISNULL(offert, 0) <> 3) WHERE num_piece = ?")


class Refus(Exception):
    """Opération refusée par le garde-fou ou impossible (message destiné à l'utilisateur et au LLM)."""


class Plan:
    def __init__(self, operation: str, resume: str):
        self.operation = operation
        self.resume = resume
        self.affichage = []     # (action, objet, détail) pour l'aperçu : action = CREE / MODIFIE / SUPPRIME
        self.alertes = []       # avertissements affichés en jaune
        self.cloture = False    # touche une vente déjà couverte par une clôture/RAZ -> confirmation renforcée
        self.avant = {"commandes": [], "commande_lignes": []}   # image avant (pour /defaire)
        self.cree = {"commandes": [], "commande_lignes": []}    # clés des lignes créées (remplies à l'exécution)
        self.run = None         # fonction(cur) -> dict, exécute les requêtes dans la transaction
        self.nb_lignes = 0


# ---------------------------------------------------------------- utilitaires
def connexion() -> pyodbc.Connection:
    c = pyodbc.connect(db.connection_string(lecture_seule=False), timeout=10, autocommit=False)
    c.timeout = db.TIMEOUT
    return c


def _dicts(cur) -> list:
    cols = [d[0] for d in cur.description]
    return [dict(zip(cols, r)) for r in cur.fetchall()]


def _q(cur, sql, *params) -> list:
    cur.execute(sql, params)
    return _dicts(cur)


def _date(v, heure_defaut=None) -> datetime.datetime:
    """Accepte AAAA-MM-JJ, AAAA-MM-JJ HH:MM[:SS] ou JJ/MM/AAAA [HH:MM]. Sans heure : heure_defaut (datetime) ou maintenant."""
    if isinstance(v, datetime.datetime):
        return v
    s = str(v).strip().replace("T", " ")
    m = re.fullmatch(r"(\d{2})/(\d{2})/(\d{4})(?: (\d{1,2}:\d{2}(?::\d{2})?))?", s)
    if m:
        s = f"{m.group(3)}-{m.group(2)}-{m.group(1)}" + (f" {m.group(4)}" if m.group(4) else "")
    m = re.fullmatch(r"(\d{4}-\d{2}-\d{2})(?: (\d{1,2}):(\d{2})(?::(\d{2}))?)?", s)
    if not m:
        raise Refus(f"Date invalide « {v} » : utilisez AAAA-MM-JJ ou AAAA-MM-JJ HH:MM.")
    try:
        d = datetime.date.fromisoformat(m.group(1))
    except ValueError:
        raise Refus(f"Date inexistante : {v}.")
    if m.group(2) is not None:
        return datetime.datetime(d.year, d.month, d.day, int(m.group(2)), int(m.group(3)), int(m.group(4) or 0))
    h = heure_defaut or datetime.datetime.now()
    return datetime.datetime(d.year, d.month, d.day, h.hour, h.minute, h.second)


def _num(v, nom, entier=False, minimum=None):
    try:
        x = decimal.Decimal(str(v).replace(" ", "").replace(",", "."))
    except decimal.InvalidOperation:
        raise Refus(f"{nom} invalide : « {v} ».")
    if entier and x != x.to_integral_value():
        raise Refus(f"{nom} doit être un nombre entier.")
    if minimum is not None and x < minimum:
        raise Refus(f"{nom} doit être ≥ {minimum}.")
    return int(x) if entier else x


def _modes_paiement(cur) -> dict:
    """Modes de paiement réellement utilisés dans la base (casse d'origine) : on refuse les valeurs inventées."""
    rows = _q(cur, "SELECT DISTINCT type_paiement FROM dbo.commandes WHERE type_paiement IS NOT NULL")
    modes = {str(r["type_paiement"]).lower(): str(r["type_paiement"]) for r in rows}
    modes.setdefault("offert", "Offert")
    return modes


def _une_vente(cur, num_piece: str) -> dict:
    num_piece = str(num_piece or "").strip()
    if not num_piece:
        raise Refus("num_piece manquant.")
    rows = _q(cur, "SELECT * FROM dbo.commandes WHERE num_piece = ?", num_piece)
    if not rows:
        raise Refus(f"Aucune vente avec le num_piece « {num_piece} ».")
    if len(rows) > 1:
        raise Refus(f"{len(rows)} ventes portent le num_piece « {num_piece} » : opération ambiguë, refusée.")
    return rows[0]


def _lignes_de(cur, num_piece: str) -> list:
    return _q(cur, "SELECT * FROM dbo.commande_lignes WHERE num_piece = ? ORDER BY id_ligne", num_piece)


def _session_pour(cur, caisse, pv, quand):
    """Même règle que le trigger du POS : session de la caisse ouverte à cette date/heure. Retourne (id, cloturee) ou (None, False)."""
    cols = {r["COLUMN_NAME"].lower() for r in _q(cur, "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS "
                                                       "WHERE TABLE_NAME = 'sessions_utilisateurs'")}
    if not cols:
        return None, False
    cl = "s.billetage_id" + (", s.raz_id" if "raz_id" in cols else "")
    r = _q(cur, f"SELECT TOP 1 s.id, {cl} FROM dbo.sessions_utilisateurs s WHERE s.caisse = ? AND s.point_de_vente = ? "
                "AND s.opened_at <= ? AND (s.closed_at IS NULL OR s.closed_at >= ?) ORDER BY s.opened_at DESC",
           int(caisse) if str(caisse).isdigit() else -1, pv, quand, quand)
    if not r:
        return None, False
    x = r[0]
    return x["id"], bool(x.get("billetage_id") or x.get("raz_id"))


def _vente_cloturee(cur, vente: dict) -> bool:
    if not vente.get("session_id"):
        return False
    cols = {r["COLUMN_NAME"].lower() for r in _q(cur, "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS "
                                                       "WHERE TABLE_NAME = 'sessions_utilisateurs'")}
    cl = "billetage_id" + (", raz_id" if "raz_id" in cols else "")
    r = _q(cur, f"SELECT {cl} FROM dbo.sessions_utilisateurs WHERE id = ?", vente["session_id"])
    return bool(r and (r[0].get("billetage_id") or r[0].get("raz_id")))


def _resume_vente(v: dict) -> str:
    d = v.get("date_paiement") or v.get("date_commande")
    return (f"vente {v['num_piece']} (ticket {v.get('num_ticket') or '-'}, {v.get('vendeur') or '?'}, "
            f"{_ar(v.get('montant_total'))}, {d.strftime('%d/%m/%Y %H:%M') if d else 'sans date'})")


def _ar(v) -> str:
    return f"{round(float(v or 0)):,}".replace(",", " ") + " Ar"


def _fige(row: dict) -> dict:
    return {k: db._jsonable(v) for k, v in row.items()}


def _verifier_base(cur):
    tables = {r["TABLE_NAME"].lower() for r in _q(cur, "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES")}
    if not {"commandes", "commande_lignes"} <= tables:
        raise Refus("Cette base n'a pas les tables commandes / commande_lignes : écritures non prises en charge ici.")


def base_libre() -> bool:
    """True pour une base de test (confirmation simple) ; False pour une base réelle (il faut retaper son nom)."""
    return db.current_db().lower() in BASES_LIBRES


# ---------------------------------------------------------------- construction des plans
def _plan_modifier_vente(cur, num_piece, champs: dict, date=None, forcer=False) -> Plan:
    v = _une_vente(cur, num_piece)
    champs = dict(champs or {})
    if date not in (None, ""):
        base_h = v.get("date_paiement") or v.get("date_commande")
        champs["date_commande"] = _date(date, v.get("date_commande") or base_h)
        if v.get("date_paiement") is not None:
            champs["date_paiement"] = _date(date, v.get("date_paiement"))
    inconnus = [k for k in champs if k not in CHAMPS_VENTE]
    if inconnus:
        raise Refus(f"Champ(s) non modifiable(s) : {', '.join(inconnus)}. Autorisés : {', '.join(CHAMPS_VENTE)}.")
    if not champs:
        raise Refus("Aucun champ à modifier.")
    neufs = {}
    modes = None
    for k, val in champs.items():
        t = CHAMPS_VENTE[k]
        if val is None or val == "":
            if k in ("etat", "date_commande"):
                raise Refus(f"{k} ne peut pas être vide.")
            neufs[k] = None
        elif t == "dt":
            neufs[k] = _date(val, v.get(k))
        elif t == "int":
            neufs[k] = _num(val, k, entier=True, minimum=0)
        else:
            neufs[k] = str(val).strip()
        if k == "type_paiement" and neufs[k] is not None:
            modes = modes or _modes_paiement(cur)
            if neufs[k].lower() not in modes:
                raise Refus(f"Mode de paiement « {neufs[k]} » inconnu. Valeurs de cette base : {', '.join(sorted(set(modes.values())))}.")
            neufs[k] = modes[neufs[k].lower()]
        if k == "etat" and neufs[k] not in (0, 1):
            raise Refus("etat doit valoir 0 (en cours) ou 1 (payée).")
    reels = {k: x for k, x in neufs.items() if x != v.get(k)}
    if not reels:
        raise Refus("Les valeurs demandées sont déjà celles de la vente : rien à modifier.")
    p = Plan("modifier_vente", f"Modifier la {_resume_vente(v)}")
    p.avant["commandes"] = [_fige(v)]
    for k, x in reels.items():
        p.affichage.append(("MODIFIE", f"{v['num_piece']} · {k}", f"{_aff(v.get(k))}  →  {_aff(x)}"))
    cloturee = _vente_cloturee(cur, v)
    nouvelle_date = reels.get("date_paiement") or reels.get("date_commande")
    set_sql = [f"{k} = ?" for k in reels]
    params = list(reels.values())
    if "date_paiement" in reels or "etat" in reels:
        # le trigger du POS ne réaffecte la session que si session_id est NULL : on le remet à NULL pour qu'elle suive la nouvelle date
        set_sql.append("session_id = NULL")
        cible = reels.get("date_paiement") or v.get("date_paiement") or v.get("date_commande")
        sid, sess_close = _session_pour(cur, reels.get("caisse", v.get("caisse")), reels.get("point_de_vente", v.get("point_de_vente")), cible)
        if neufs.get("etat", v.get("etat")) == 1:
            if sid is None:
                p.alertes.append("Aucune session de caisse ne couvre cette date : la vente ne sera rattachée à aucune clôture/RAZ.")
            elif sess_close:
                cloturee = True
                p.alertes.append("La nouvelle date tombe dans une session DÉJÀ CLÔTURÉE (billetage/RAZ) : ses totaux ne correspondront plus.")
    if cloturee:
        p.cloture = True
        p.alertes.append("Cette vente appartient à une session déjà clôturée (billetage/RAZ) : les tickets de RAZ déjà imprimés ne correspondront plus.")
    p.nb_lignes = 1

    def run(c):
        c.execute(f"UPDATE dbo.commandes SET {', '.join(set_sql)} WHERE id = ?", params + [v["id"]])
        if c.rowcount != 1:
            raise Refus(f"{c.rowcount} ligne(s) touchée(s) au lieu de 1 : annulé.")
        return {"num_piece": v["num_piece"], "modifie": list(reels)}
    p.run = run
    return p


def _aff(x) -> str:
    if x is None:
        return "(vide)"
    if isinstance(x, datetime.datetime):
        return x.strftime("%d/%m/%Y %H:%M:%S")
    if isinstance(x, decimal.Decimal):
        return f"{x:f}".rstrip("0").rstrip(".") if "." in f"{x:f}" else f"{x:f}"
    return str(x)


def _plan_supprimer_vente(cur, num_piece, forcer=False) -> Plan:
    v = _une_vente(cur, num_piece)
    lignes = _lignes_de(cur, v["num_piece"])
    if len(lignes) + 1 > MAX_LIGNES:
        raise Refus(f"{len(lignes) + 1} lignes à supprimer : plafond de {MAX_LIGNES} dépassé.")
    p = Plan("supprimer_vente", f"SUPPRIMER la {_resume_vente(v)} et ses {len(lignes)} ligne(s)")
    p.avant = {"commandes": [_fige(v)], "commande_lignes": [_fige(x) for x in lignes]}
    p.affichage.append(("SUPPRIME", f"vente {v['num_piece']}", f"{_resume_vente(v)}"))
    for x in lignes:
        p.affichage.append(("SUPPRIME", f"ligne {x['id_ligne']}", f"{x['quantite']} × {x['design_article']} = {_ar(x['montant'])}"))
    if _vente_cloturee(cur, v):
        p.cloture = True
        p.alertes.append("Cette vente appartient à une session déjà clôturée (billetage/RAZ) : les tickets de RAZ déjà imprimés ne correspondront plus.")
    if v.get("etat") == 1:
        p.alertes.append("Vente déjà PAYÉE : le chiffre d'affaires du jour baissera.")
    p.nb_lignes = len(lignes) + 1

    def run(c):
        c.execute("DELETE FROM dbo.commande_lignes WHERE num_piece = ?", v["num_piece"])
        if c.rowcount != len(lignes):
            raise Refus(f"{c.rowcount} ligne(s) supprimée(s) au lieu de {len(lignes)} : annulé.")
        c.execute("DELETE FROM dbo.commandes WHERE id = ?", v["id"])
        if c.rowcount != 1:
            raise Refus("La vente n'a pas pu être supprimée : annulé.")
        return {"supprime": v["num_piece"], "lignes": len(lignes)}
    p.run = run
    return p


def _article(cur, ref):
    r = _q(cur, "SELECT AR_Ref, AR_Design, AR_PrixVen FROM dbo.F_ARTICLE WHERE AR_Ref = ?", str(ref or "").strip())
    if not r:
        raise Refus(f"Article « {ref} » introuvable (F_ARTICLE.AR_Ref).")
    return r[0]


def _plan_ajouter_ligne(cur, num_piece, ref_article, quantite=1, pu=None, offert=0, commentaire="") -> Plan:
    v = _une_vente(cur, num_piece)
    a = _article(cur, ref_article)
    q = _num(quantite, "quantite", entier=True, minimum=1)
    prix = _num(pu, "Pu", minimum=0) if pu not in (None, "") else decimal.Decimal(str(a["AR_PrixVen"] or 0))
    off = _num(offert or 0, "offert", entier=True, minimum=0)
    montant = prix * q
    p = Plan("ajouter_ligne", f"Ajouter {q} × {a['AR_Design']} à la {_resume_vente(v)}")
    p.avant = {"commandes": [_fige(v)], "commande_lignes": []}
    p.affichage.append(("CREE", f"ligne de {v['num_piece']}", f"{q} × {a['AR_Design']} à {_ar(prix)} = {_ar(montant)}"))
    p.affichage.append(("MODIFIE", f"{v['num_piece']} · montant_total", f"{_ar(v['montant_total'])}  →  {_ar(float(v['montant_total'] or 0) + float(montant))} (approx.)"))
    if _vente_cloturee(cur, v):
        p.cloture = True
        p.alertes.append("Cette vente appartient à une session déjà clôturée (billetage/RAZ) : les tickets de RAZ déjà imprimés ne correspondront plus.")
    p.nb_lignes = 2

    def run(c):
        c.execute("INSERT INTO dbo.commande_lignes (num_piece, ref_article, design_article, Pu, montant, quantite, offert, rajout, commentaire) "
                  "OUTPUT INSERTED.id_ligne VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)",
                  v["num_piece"], a["AR_Ref"], a["AR_Design"], prix, montant, q, off, commentaire or "")
        nouvelle = c.fetchone()[0]
        p.cree["commande_lignes"].append(nouvelle)
        c.execute(TOTAL_SQL, v["num_piece"], v["num_piece"])
        return {"id_ligne": nouvelle}
    p.run = run
    return p


def _plan_modifier_ligne(cur, id_ligne, champs: dict) -> Plan:
    rows = _q(cur, "SELECT * FROM dbo.commande_lignes WHERE id_ligne = ?", int(_num(id_ligne, "id_ligne", entier=True)))
    if not rows:
        raise Refus(f"Aucune ligne avec id_ligne = {id_ligne}.")
    x = rows[0]
    v = _une_vente(cur, x["num_piece"])
    champs = dict(champs or {})
    inconnus = [k for k in champs if k not in CHAMPS_LIGNE]
    if inconnus:
        raise Refus(f"Champ(s) non modifiable(s) : {', '.join(inconnus)}. Autorisés : {', '.join(CHAMPS_LIGNE)}.")
    if not champs:
        raise Refus("Aucun champ à modifier.")
    neuf = dict(x)
    for k, val in champs.items():
        t = CHAMPS_LIGNE[k]
        neuf[k] = (_num(val, k, entier=True, minimum=1 if k == "quantite" else 0) if t == "int"
                   else _num(val, k, minimum=0) if t == "num" else str(val or "").strip())
    base_old = (x["Pu"] or 0) * (x["quantite"] or 0)
    ratio = (x["montant"] / base_old) if base_old else decimal.Decimal(1)
    if "quantite" in champs or "Pu" in champs:
        neuf["montant"] = (decimal.Decimal(str(neuf["Pu"])) * int(neuf["quantite"]) * decimal.Decimal(str(ratio))).quantize(decimal.Decimal("0.01"))
    reels = {k: val for k, val in neuf.items() if k in list(CHAMPS_LIGNE) + ["montant"] and val != x.get(k)}
    if not reels:
        raise Refus("Les valeurs demandées sont déjà celles de la ligne : rien à modifier.")
    p = Plan("modifier_ligne", f"Modifier la ligne {x['id_ligne']} ({x['design_article']}) de la {_resume_vente(v)}")
    p.avant = {"commandes": [_fige(v)], "commande_lignes": [_fige(x)]}
    for k, val in reels.items():
        p.affichage.append(("MODIFIE", f"ligne {x['id_ligne']} · {k}", f"{_aff(x.get(k))}  →  {_aff(val)}"))
    if _vente_cloturee(cur, v):
        p.cloture = True
        p.alertes.append("Cette vente appartient à une session déjà clôturée (billetage/RAZ) : les tickets de RAZ déjà imprimés ne correspondront plus.")
    p.nb_lignes = 2

    def run(c):
        c.execute(f"UPDATE dbo.commande_lignes SET {', '.join(k + ' = ?' for k in reels)} WHERE id_ligne = ?", list(reels.values()) + [x["id_ligne"]])
        if c.rowcount != 1:
            raise Refus(f"{c.rowcount} ligne(s) touchée(s) au lieu de 1 : annulé.")
        c.execute(TOTAL_SQL, v["num_piece"], v["num_piece"])
        return {"id_ligne": x["id_ligne"], "modifie": list(reels)}
    p.run = run
    return p


def _plan_supprimer_ligne(cur, id_ligne) -> Plan:
    rows = _q(cur, "SELECT * FROM dbo.commande_lignes WHERE id_ligne = ?", int(_num(id_ligne, "id_ligne", entier=True)))
    if not rows:
        raise Refus(f"Aucune ligne avec id_ligne = {id_ligne}.")
    x = rows[0]
    v = _une_vente(cur, x["num_piece"])
    restantes = len(_lignes_de(cur, v["num_piece"])) - 1
    p = Plan("supprimer_ligne", f"Supprimer la ligne {x['id_ligne']} ({x['design_article']}) de la {_resume_vente(v)}")
    p.avant = {"commandes": [_fige(v)], "commande_lignes": [_fige(x)]}
    p.affichage.append(("SUPPRIME", f"ligne {x['id_ligne']}", f"{x['quantite']} × {x['design_article']} = {_ar(x['montant'])}"))
    p.affichage.append(("MODIFIE", f"{v['num_piece']} · montant_total", f"{_ar(v['montant_total'])}  →  recalculé"))
    if restantes == 0:
        p.alertes.append("C'est la DERNIÈRE ligne : la vente restera sans ligne (total 0). Pour tout supprimer, utilisez supprimer_vente.")
    if _vente_cloturee(cur, v):
        p.cloture = True
        p.alertes.append("Cette vente appartient à une session déjà clôturée (billetage/RAZ) : les tickets de RAZ déjà imprimés ne correspondront plus.")
    p.nb_lignes = 2

    def run(c):
        c.execute("DELETE FROM dbo.commande_lignes WHERE id_ligne = ?", x["id_ligne"])
        if c.rowcount != 1:
            raise Refus(f"{c.rowcount} ligne(s) supprimée(s) au lieu de 1 : annulé.")
        c.execute(TOTAL_SQL, v["num_piece"], v["num_piece"])
        return {"supprime": x["id_ligne"]}
    p.run = run
    return p


def _plan_creer_vente(cur, lignes, date=None, type_paiement="Espece", vendeur="", caisse=None, point_de_vente=None,
                      type_vente="vente_direct", etat=1) -> Plan:
    if not isinstance(lignes, list) or not lignes:
        raise Refus("Il faut au moins une ligne : [{ref_article, quantite, pu (facultatif), offert (facultatif)}].")
    if len(lignes) + 1 > MAX_LIGNES:
        raise Refus(f"Plafond de {MAX_LIGNES} lignes par opération dépassé.")
    procs = {r["name"].lower() for r in _q(cur, "SELECT name FROM sys.objects WHERE type = 'P'")}
    if not {"proc_num_piece_incrementation", "proc_num_ticket_incrementation"} <= procs:
        raise Refus("Les procédures de numérotation du POS sont absentes de cette base : création de vente impossible ici.")
    # valeurs par défaut cohérentes avec la base : dernière vente de la caisse demandée
    ref = _q(cur, "SELECT TOP 1 point_de_vente, caisse, vendeur FROM dbo.commandes ORDER BY id DESC")
    pv = str(point_de_vente or (ref[0]["point_de_vente"] if ref else "")).strip()
    cs = str(caisse if caisse not in (None, "") else (ref[0]["caisse"] if ref else "")).strip()
    vend = str(vendeur or (ref[0]["vendeur"] if ref else "")).strip()
    if not pv or not cs or not vend:
        raise Refus("Précisez point_de_vente, caisse et vendeur (la base ne permet pas de les deviner).")
    etat = int(_num(etat, "etat", entier=True, minimum=0))
    if etat not in (0, 1):
        raise Refus("etat doit valoir 0 ou 1.")
    quand = _date(date) if date not in (None, "") else datetime.datetime.now()
    modes = _modes_paiement(cur)
    tp = None
    if etat == 1:
        tp = modes.get(str(type_paiement or "").lower())
        if tp is None:
            raise Refus(f"Mode de paiement « {type_paiement} » inconnu. Valeurs de cette base : {', '.join(sorted(set(modes.values())))}.")
    sid, sess_close = _session_pour(cur, cs, pv, quand) if etat == 1 else (None, False)
    prepare = []
    total = decimal.Decimal(0)
    for i, l in enumerate(lignes, 1):
        if not isinstance(l, dict):
            raise Refus(f"Ligne {i} invalide.")
        a = _article(cur, l.get("ref_article"))
        q = _num(l.get("quantite", 1), f"quantite (ligne {i})", entier=True, minimum=1)
        prix = _num(l["pu"], f"pu (ligne {i})", minimum=0) if l.get("pu") not in (None, "") else decimal.Decimal(str(a["AR_PrixVen"] or 0))
        off = _num(l.get("offert") or 0, f"offert (ligne {i})", entier=True, minimum=0)
        m = prix * q
        if off != 3:
            total += m
        prepare.append((a, q, prix, m, off, str(l.get("commentaire") or "")))
    p = Plan("creer_vente", f"CRÉER une vente de {_ar(total)} le {quand.strftime('%d/%m/%Y %H:%M')} (caisse {cs}, PV {pv}, {vend}, {tp or 'en cours'})")
    p.affichage.append(("CREE", "vente", f"{quand.strftime('%d/%m/%Y %H:%M')} · caisse {cs} · PV {pv} · {vend} · {tp or 'non payée'} · total {_ar(total)}"))
    for a, q, prix, m, off, com in prepare:
        p.affichage.append(("CREE", "ligne", f"{q} × {a['AR_Design']} à {_ar(prix)} = {_ar(m)}" + (" (offert)" if off else "")))
    if etat == 1:
        if sid is None:
            p.alertes.append("Aucune session de caisse ne couvre cette date : la vente ne sera rattachée à aucune clôture/RAZ.")
        elif sess_close:
            p.cloture = True
            p.alertes.append("Cette date tombe dans une session DÉJÀ CLÔTURÉE (billetage/RAZ) : ses totaux ne correspondront plus.")
    p.alertes.append("Un nouveau numéro de pièce et de ticket sera consommé (compteurs du POS).")
    p.nb_lignes = len(prepare) + 1

    def run(c):
        c.execute("EXEC proc_num_piece_incrementation ?, ?", pv, cs)
        r = c.fetchone()
        num_piece = r[0] if r else None
        while num_piece is None and c.nextset():
            r = c.fetchone()
            num_piece = r[0] if r else None
        c.execute("EXEC proc_num_ticket_incrementation ?, ?", pv, "1")
        r = c.fetchone()
        num_ticket = r[0] if r else None
        if not num_piece or not num_ticket:
            raise Refus("Les procédures de numérotation n'ont rien renvoyé : annulé.")
        c.execute("INSERT INTO dbo.commandes (num_piece, type_vente, num_table, montant_total, date_commande, point_de_vente, caisse, biper, "
                  "etat, vendeur, type_paiement, rajout_commande, date_paiement, num_ticket, serveur, infos_paiement, imprim_actif, data_serveur) "
                  "VALUES (?, ?, 0, ?, ?, ?, ?, 0, ?, ?, ?, 0, ?, ?, '', '', 0, 0)",
                  str(num_piece), type_vente, total, quand, pv, cs, etat, vend, tp, quand if etat == 1 else None, str(num_ticket))
        p.cree["commandes"].append(str(num_piece))
        for a, q, prix, m, off, com in prepare:
            c.execute("INSERT INTO dbo.commande_lignes (num_piece, ref_article, design_article, Pu, montant, quantite, offert, rajout, commentaire) "
                      "OUTPUT INSERTED.id_ligne VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)",
                      str(num_piece), a["AR_Ref"], a["AR_Design"], prix, m, q, off, com)
            p.cree["commande_lignes"].append(c.fetchone()[0])
        c.execute(TOTAL_SQL, str(num_piece), str(num_piece))
        return {"num_piece": str(num_piece), "num_ticket": str(num_ticket), "lignes": len(prepare)}
    p.run = run
    return p


# ---------------------------------------------------------------- API publique
def preparer(operation: str, a: dict) -> Plan:
    """Construit le plan (lecture seule). Lève Refus si l'opération est interdite ou invalide."""
    base = db.current_db().lower()
    if base in ("master", "tempdb", "model", "msdb"):
        raise Refus("Les bases système sont interdites.")
    if db.ancienne():
        raise Refus("Ancienne structure GastroPOS : lecture seule. Sans identifiant de ligne ni sessions, une écriture ne pourrait pas être annulée sûrement.")
    conn = connexion()
    try:
        cur = conn.cursor()
        _verifier_base(cur)
        if operation == "modifier_vente":
            return _plan_modifier_vente(cur, a.get("num_piece"), a.get("champs") or {}, a.get("date"))
        if operation == "supprimer_vente":
            return _plan_supprimer_vente(cur, a.get("num_piece"))
        if operation == "ajouter_ligne":
            return _plan_ajouter_ligne(cur, a.get("num_piece"), a.get("ref_article"), a.get("quantite", 1), a.get("pu"),
                                       a.get("offert", 0), a.get("commentaire", ""))
        if operation == "modifier_ligne":
            return _plan_modifier_ligne(cur, a.get("id_ligne"), a.get("champs") or {})
        if operation == "supprimer_ligne":
            return _plan_supprimer_ligne(cur, a.get("id_ligne"))
        if operation == "creer_vente":
            return _plan_creer_vente(cur, a.get("lignes"), a.get("date"), a.get("type_paiement", "Espece"), a.get("vendeur", ""),
                                     a.get("caisse"), a.get("point_de_vente"), a.get("type_vente", "vente_direct"), a.get("etat", 1))
        raise Refus(f"Opération inconnue : {operation}.")
    except Refus:
        raise
    except pyodbc.Error as e:
        raise Refus(f"Erreur SQL pendant la préparation : {str(e)[:200]}")
    finally:
        conn.close()


def _journaliser(entree: dict) -> None:
    JOURNAL.parent.mkdir(exist_ok=True)
    with JOURNAL.open("a", encoding="utf-8") as f:
        f.write(json.dumps(entree, ensure_ascii=False) + "\n")


def appliquer(plan: Plan) -> dict:
    """Exécute le plan dans UNE transaction (validée seulement si tout s'est bien passé) et journalise l'image avant."""
    conn = connexion()
    try:
        cur = conn.cursor()
        info = plan.run(cur)
        conn.commit()
    except Refus:
        conn.rollback()
        raise
    except pyodbc.Error as e:
        conn.rollback()
        raise Refus(f"Erreur SQL, rien n'a été écrit : {str(e)[:200]}")
    finally:
        conn.close()
    _journaliser({"date": datetime.datetime.now().isoformat(timespec="seconds"), "base": db.current_db(), "serveur": db.current_server(),
                  "operation": plan.operation, "resume": plan.resume, "motif": getattr(plan, "motif", ""), "avant": plan.avant, "cree": plan.cree, "annule": False})
    return info


def dernieres(n: int = 10) -> list:
    if not JOURNAL.exists():
        return []
    lignes = [json.loads(x) for x in JOURNAL.read_text(encoding="utf-8").splitlines() if x.strip()]
    return lignes[-n:]


def _typer(valeur, type_sql: str):
    if valeur is None:
        return None
    if type_sql in ("datetime", "date", "smalldatetime", "datetime2") and isinstance(valeur, str):
        return datetime.datetime.fromisoformat(valeur)
    return valeur


def defaire() -> dict:
    """Annule la DERNIÈRE écriture non annulée (de la base courante) : supprime ce qui a été créé, restaure l'image avant."""
    if not JOURNAL.exists():
        raise Refus("Aucune écriture à défaire.")
    toutes = [json.loads(x) for x in JOURNAL.read_text(encoding="utf-8").splitlines() if x.strip()]
    idx = next((i for i in range(len(toutes) - 1, -1, -1)
                if not toutes[i].get("annule") and toutes[i].get("base", "").lower() == db.current_db().lower()
                and toutes[i].get("serveur") == db.current_server()), None)
    if idx is None:
        raise Refus("Aucune écriture à défaire sur cette base.")
    e = toutes[idx]
    conn = connexion()
    try:
        c = conn.cursor()
        types = {}
        for t in ("commandes", "commande_lignes"):
            types[t] = {r["COLUMN_NAME"]: (r["DATA_TYPE"], bool(r["idt"])) for r in _q(
                c, "SELECT COLUMN_NAME, DATA_TYPE, COLUMNPROPERTY(OBJECT_ID('dbo.' + TABLE_NAME), COLUMN_NAME, 'IsIdentity') AS idt "
                   "FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ?", t)}
        # 1) supprimer ce qui avait été créé (lignes puis ventes)
        for idl in e["cree"].get("commande_lignes", []):
            c.execute("DELETE FROM dbo.commande_lignes WHERE id_ligne = ?", idl)
        for np_ in e["cree"].get("commandes", []):
            c.execute("DELETE FROM dbo.commandes WHERE num_piece = ?", np_)
        # 2) restaurer l'image avant : entêtes d'abord, puis lignes
        for table, cle in (("commandes", "id"), ("commande_lignes", "id_ligne")):
            for row in e["avant"].get(table, []):
                existe = c.execute(f"SELECT 1 FROM dbo.{table} WHERE {cle} = ?", row[cle]).fetchone()
                cols = [k for k in row if k in types[table]]
                vals = {k: _typer(row[k], types[table][k][0]) for k in cols}
                if existe:
                    mod = [k for k in cols if not types[table][k][1]]
                    c.execute(f"UPDATE dbo.{table} SET {', '.join(k + ' = ?' for k in mod)} WHERE {cle} = ?", [vals[k] for k in mod] + [row[cle]])
                else:
                    c.execute(f"SET IDENTITY_INSERT dbo.{table} ON")
                    c.execute(f"INSERT INTO dbo.{table} ({', '.join(cols)}) VALUES ({', '.join('?' * len(cols))})", [vals[k] for k in cols])
                    c.execute(f"SET IDENTITY_INSERT dbo.{table} OFF")
        conn.commit()
    except Exception as ex:
        conn.rollback()
        raise Refus(f"Impossible de défaire (rien n'a changé) : {str(ex)[:220]}")
    finally:
        conn.close()
    toutes[idx]["annule"] = True
    JOURNAL.write_text("".join(json.dumps(x, ensure_ascii=False) + "\n" for x in toutes), encoding="utf-8")
    return {"annule": e["resume"]}
