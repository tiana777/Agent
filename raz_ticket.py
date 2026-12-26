"""Tickets de RAZ (clôture de caisse) d'un jour : par caissier et global, en page HTML imprimable ouverte dans le navigateur.

Lecture seule : tout passe par db._execute (garde-fou SELECT, journal). Le ticket reprend la logique de l'écran de clôture du POS :
  - RAZ de caissier : ventes payées des sessions couvertes par ce billetage (sessions_utilisateurs.billetage_id) pour ce caissier ;
  - RAZ globale     : ventes payées de toutes les sessions couvertes par la RAZ (sessions_utilisateurs.raz_id) ;
  - écart = espèces comptées (billetage.Total) - espèces attendues (ventes payées en espèces), recalculé.
"""
import datetime
import html
import re
import webbrowser
from pathlib import Path

import db

DOSSIER = Path(__file__).with_name("tickets")
_derniere_ouverture = {}  # chemin -> instant : évite d'ouvrir plusieurs onglets pour la même page
MODES = [("espece", "Espèces"), ("mvola", "Mvola"), ("airtel", "Airtel Money"), ("orange", "Orange Money"),
         ("tpe", "Carte (TPE)"), ("cheque", "Chèque"), ("billet", "Billet / bon")]


def _q(sql: str) -> list:
    r = db._execute(sql, 100000)
    if "erreur" in r:
        raise RuntimeError(r["erreur"])
    return r["lignes"]


def _esc_sql(v: str) -> str:
    return str(v).replace("'", "''")


def _ar(v) -> str:
    return f"{round(float(v or 0)):,}".replace(",", " ") + " Ar"


def _nom_entreprise() -> str:
    try:
        r = _q("SELECT TOP 1 nom FROM dbo.entreprise ORDER BY id")
        return (r[0][0] or "").strip() or "Entreprise"
    except Exception:
        return "Entreprise"


def _colonnes(table: str) -> set:
    return {str(r[0]).lower() for r in _q(f"SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = '{table}'")}


def _billetages(jour: str, portee: str, caisse, pv) -> list:
    # Bases sans la migration « clôture par caissier » (colonne portee absente) : tous les billetages sont globaux.
    a_portee = "portee" in _colonnes("billetage")
    pcol = "b.portee" if a_portee else "'global'"
    where = [f"(b.session_id IN (SELECT s.id FROM dbo.sessions_utilisateurs s WHERE s.jour_comptable = '{jour}') "
             f"OR (b.session_id IS NULL AND CONVERT(DATE, b.date_save) = '{jour}'))"]
    if portee in ("caissier", "global"):
        where.append(f"{pcol} = '{portee}'")
    if caisse not in (None, ""):
        where.append(f"b.caisse = {int(caisse)}")
    if pv:
        where.append(f"b.num_pv = '{_esc_sql(pv)}'")
    return _q(f"SELECT b.id, {pcol}, b.vendeur, b.caisse, b.num_pv, b.Total, b.ecart, b.Total_complet, "
              "CONVERT(VARCHAR(5), b.date_save, 108) FROM dbo.billetage b WHERE " + " AND ".join(where) +
              " ORDER BY b.caisse, b.id")


def _donnees(b) -> dict:
    bid, portee, vendeur, caisse, pv = int(b[0]), b[1], str(b[2] or "").strip(), b[3], str(b[4] or "")
    col = "billetage_id" if portee == "caissier" or "raz_id" not in _colonnes("sessions_utilisateurs") else "raz_id"
    base = (f"c.etat = 1 AND c.session_id IN (SELECT s.id FROM dbo.sessions_utilisateurs s WHERE s.{col} = {bid})"
            f" AND c.point_de_vente = '{_esc_sql(pv)}'")
    if portee == "caissier":
        base += f" AND c.vendeur = '{_esc_sql(vendeur)}'"
    lignes = _q("SELECT ISNULL(NULLIF(LTRIM(RTRIM(cat.CL_Intitule)), ''), 'Sans catégorie') AS categorie, l.design_article, "
                "SUM(l.quantite), SUM(l.montant) FROM dbo.commande_lignes l JOIN dbo.commandes c ON c.num_piece = l.num_piece "
                "LEFT JOIN dbo.F_ARTICLE a ON a.AR_Ref = l.ref_article LEFT JOIN dbo.F_CATALOGUE cat ON cat.CL_No = a.CL_No1 "
                f"WHERE {base} AND l.offert NOT IN (1, 3) AND l.montant <> 0 "
                "GROUP BY ISNULL(NULLIF(LTRIM(RTRIM(cat.CL_Intitule)), ''), 'Sans catégorie'), l.design_article "
                "ORDER BY categorie, l.design_article")
    modes = _q("SELECT ISNULL(c.type_paiement, 'Autre'), SUM(l.montant) FROM dbo.commande_lignes l "
               f"JOIN dbo.commandes c ON c.num_piece = l.num_piece WHERE {base} AND l.offert NOT IN (1, 3) AND l.montant <> 0 "
               "GROUP BY ISNULL(c.type_paiement, 'Autre')")
    offerts = _q("SELECT ISNULL(SUM(l.quantite * l.Pu), 0) FROM dbo.commande_lignes l JOIN dbo.commandes c ON c.num_piece = l.num_piece "
                 f"WHERE {base} AND l.offert = 1")
    par_mode = {}
    for m, t in modes:
        par_mode[str(m).lower()] = par_mode.get(str(m).lower(), 0.0) + float(t or 0)
    total = sum(par_mode.values())
    attendu = sum(v for k, v in par_mode.items() if k.startswith("espece"))
    compte = float(b[5] or 0)
    if portee == "global" and col == "raz_id":
        # RAZ globale : espèces comptées = billetages des caissiers couverts par cette RAZ + le billetage global lui-même.
        r = _q("SELECT ISNULL(SUM(b2.Total), 0) FROM dbo.billetage b2 WHERE b2.id = %d OR b2.session_id IN "
               "(SELECT s.id FROM dbo.sessions_utilisateurs s WHERE s.raz_id = %d)" % (bid, bid))
        compte = float(r[0][0] or 0) if r else compte
    return {"id": bid, "portee": portee, "vendeur": vendeur, "caisse": caisse, "pv": pv, "heure": b[8],
            "lignes": lignes, "par_mode": par_mode, "total": total, "attendu": attendu, "compte": compte,
            "ecart_calcule": compte - attendu, "ecart_saisi": b[6], "complet": b[7] is not None,
            "offerts": float(offerts[0][0] or 0) if offerts else 0.0}


def _ticket_html(d: dict, entreprise: str, jour_fr: str) -> str:
    e = html.escape
    titre = f"RAZ DU CAISSIER {e(d['vendeur'].upper())}" if d["portee"] == "caissier" else "RAZ GLOBALE DE LA CAISSE"
    o = [f"<section class='ticket'><h1>{e(entreprise)}</h1><h2>{titre}</h2>",
         f"<p class='c'>Jour comptable {jour_fr}<br>Point de vente {e(d['pv'])} · Caisse {d['caisse']}<br>"
         f"Billetage n° {d['id']} à {e(str(d['heure'] or ''))}</p><hr>"]
    if not d["complet"]:
        o.append("<p class='alerte'>⚠ Clôture non terminée pour ce billetage (totaux à compléter).</p>")
    cat = None; q_cat = 0.0; t_cat = 0.0
    def fin_cat():
        if cat is not None:
            o.append(f"<tr class='st'><td>Sous-total</td><td class='n'>{q_cat:g}</td><td class='n'>{_ar(t_cat)}</td></tr>")
    o.append("<table>")
    if not d["lignes"]:
        o.append("<tr><td colspan='3' class='c'>Aucune vente sur cette clôture.</td></tr>")
    for c, design, q, t in d["lignes"]:
        if c != cat:
            fin_cat(); cat = c; q_cat = 0.0; t_cat = 0.0
            o.append(f"<tr class='cat'><td colspan='3'>{e(str(c).upper())}</td></tr>")
        q = float(q or 0); t = float(t or 0); q_cat += q; t_cat += t
        o.append(f"<tr><td>{e(str(design or '').strip())}</td><td class='n'>{q:g}</td><td class='n'>{_ar(t)}</td></tr>")
    fin_cat()
    o.append(f"<tr class='tot'><td colspan='2'>TOTAL VENTES</td><td class='n'>{_ar(d['total'])}</td></tr></table><hr>")
    o.append("<h3>Règlements</h3><table>")
    deja = set()
    for cle, lib in MODES:
        v = sum(x for k, x in d["par_mode"].items() if k.startswith(cle))
        deja.update(k for k in d["par_mode"] if k.startswith(cle))
        if v:
            o.append(f"<tr><td>{lib}</td><td class='n'>{_ar(v)}</td></tr>")
    for k, v in d["par_mode"].items():
        if k not in deja and v:
            o.append(f"<tr><td>{e(k)}</td><td class='n'>{_ar(v)}</td></tr>")
    if d["offerts"]:
        o.append(f"<tr><td>Offerts (valeur)</td><td class='n'>{_ar(d['offerts'])}</td></tr>")
    o.append("</table><hr><table>")
    o.append(f"<tr><td>Espèces attendues</td><td class='n'>{_ar(d['attendu'])}</td></tr>")
    o.append(f"<tr><td>Espèces comptées (billetage)</td><td class='n'>{_ar(d['compte'])}</td></tr>")
    ec = d["ecart_calcule"]
    cls = "ok" if abs(ec) < 0.5 else "ko"
    texte = "Aucun écart" if abs(ec) < 0.5 else (f"Excédent {_ar(ec)}" if ec > 0 else f"Manque {_ar(-ec)}")
    o.append(f"<tr class='tot {cls}'><td>ÉCART DE CAISSE</td><td class='n'>{texte}</td></tr>")
    if d["ecart_saisi"] is not None and abs(float(d["ecart_saisi"]) - ec) >= 0.5:
        o.append(f"<tr class='note'><td colspan='2'>Écart enregistré à la clôture : {_ar(d['ecart_saisi'])} (différent du recalcul)</td></tr>")
    o.append("</table><p class='c fin'>— Fin du ticket —</p></section>")
    return "".join(o)


CSS = """
body{font-family:Consolas,'Courier New',monospace;background:#e5e7eb;margin:0;padding:16px;color:#111}
.barre{max-width:340px;margin:0 auto 12px;display:flex;gap:8px;justify-content:space-between;align-items:center;font-family:Segoe UI,Arial,sans-serif}
.barre button{background:#dc2626;color:#fff;border:0;border-radius:8px;padding:8px 14px;font-weight:700;cursor:pointer}
.ticket{width:300px;margin:0 auto 18px;background:#fff;padding:14px 12px;box-shadow:0 2px 10px rgba(0,0,0,.2);font-size:12px;page-break-after:always}
h1{font-size:15px;text-align:center;margin:0 0 4px}h2{font-size:13px;text-align:center;margin:0 0 6px}h3{font-size:12px;margin:6px 0 2px}
.c{text-align:center}hr{border:0;border-top:1px dashed #000;margin:8px 0}
table{width:100%;border-collapse:collapse}td{padding:1px 0;vertical-align:top}td.n{text-align:right;white-space:nowrap}
tr.cat td{font-weight:700;padding-top:6px}tr.st td{border-top:1px dotted #000;font-style:italic}
tr.tot td{font-weight:700;border-top:1px solid #000;padding-top:3px}tr.ko td{color:#b91c1c}tr.ok td{color:#15803d}
tr.note td{font-size:10px;color:#555}.alerte{background:#fef3c7;padding:4px;font-size:11px}.fin{margin:10px 0 0;font-size:11px}
@media print{body{background:#fff;padding:0}.barre{display:none}.ticket{box-shadow:none;margin:0;width:100%}}
"""


def generer(jour: str = "", portee: str = "tous", caisse=None, point_de_vente: str = "", ouvrir: bool = True) -> dict:
    """Construit la page de tickets de RAZ du jour et l'ouvre dans le navigateur. Retourne un résumé (sans données sensibles)."""
    jour = (jour or datetime.date.today().isoformat()).strip()
    if not re.fullmatch(r"\d{4}-\d{2}-\d{2}", jour):
        return {"erreur": "Date invalide : format AAAA-MM-JJ attendu."}
    portee = portee if portee in ("caissier", "global") else "tous"
    try:
        bil = _billetages(jour, portee, caisse, re.sub(r"[^0-9A-Za-z_-]", "", point_de_vente or ""))
        if not bil:
            return {"tickets": 0, "message": f"Aucune RAZ enregistrée le {jour}."}
        entreprise = _nom_entreprise()
        jour_fr = datetime.date.fromisoformat(jour).strftime("%d/%m/%Y")
        donnees = [_donnees(b) for b in bil]
    except Exception as exc:
        return {"erreur": f"Impossible de construire les tickets : {str(exc)[:200]}"}
    DOSSIER.mkdir(exist_ok=True)
    chemin = DOSSIER / f"raz_{jour}.html"
    corps = "".join(_ticket_html(d, entreprise, jour_fr) for d in donnees)
    chemin.write_text(f"<!DOCTYPE html><html lang='fr'><head><meta charset='utf-8'><title>Tickets de RAZ {jour_fr}</title>"
                      f"<style>{CSS}</style></head><body><div class='barre'><b>Tickets de RAZ — {jour_fr}</b>"
                      f"<button onclick='window.print()'>Imprimer</button></div>{corps}</body></html>", encoding="utf-8")
    if ouvrir:
        import time
        if time.time() - _derniere_ouverture.get(str(chemin), 0) > 30:
            webbrowser.open(chemin.resolve().as_uri())
        _derniere_ouverture[str(chemin)] = time.time()
    return {"tickets": len(donnees), "fichier": str(chemin), "ouvert_dans_le_navigateur": ouvrir,
            "resume": [{"type": d["portee"], "caissier": d["vendeur"] if d["portee"] == "caissier" else "", "caisse": d["caisse"],
                        "total_ventes": round(d["total"]), "especes_attendues": round(d["attendu"]),
                        "especes_comptees": round(d["compte"]), "ecart": round(d["ecart_calcule"])} for d in donnees]}
