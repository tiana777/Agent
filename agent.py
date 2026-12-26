"""Agent SQL en ligne de commande : s'adapte à la base choisie, raisonne en analyste SQL, lecture seule.

Usage :  python agent.py                     conversation (commandes : /aide)
         python agent.py "Quel est le CA du mois ?"
"""
import os
import re
import sys
import json
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import urlparse

from openai import OpenAI
from rich.console import Console
from rich.markdown import Markdown
from rich.panel import Panel
from rich.syntax import Syntax
from rich.table import Table
from rich.text import Text
from rich.console import Group

import db
import discovery
import ecriture
import entree
import memoire
import raz_ticket
import tickets_pos
from rich.theme import Theme

THEME = Theme({"invite": "bold bright_cyan", "ok": "bold bright_green", "danger": "bold bright_red", "attention": "bold yellow",
               "memo": "bold magenta", "skill": "bold bright_magenta", "doux": "grey62", "titre": "bold bright_white on blue"})
console = Console(theme=THEME)
MAX_ETAPES = 12          # nombre maximal d'appels d'outils par question (évite les boucles)
MAX_ECRITURES_TOUR = 5   # écritures proposées au plus par demande de l'utilisateur
ACTIONS = {"CREE": ("bright_green", "+ CRÉE"), "MODIFIE": ("yellow", "~ MODIFIE"), "SUPPRIME": ("bright_red", "- SUPPRIME")}
_cache_schema = {}

CONSIGNES = """Tu es un ingénieur SQL / analyste de données senior ET un opérateur prudent de la base SQL Server (T-SQL) de l'utilisateur.
Tu réponds en français, comme un professionnel qui rend compte à un décideur : direct, précis, concis.

MÉTHODE (obligatoire)
1. Comprends l'intention : QUESTION (lecture) ou ORDRE (écriture). Une question n'est jamais un ordre. Pour une demande en plusieurs étapes, annonce ton plan en une phrase puis exécute.
2. Si une demande est ambiguë sur un point qui change le résultat (période, définition d'une « vente »...), choisis l'interprétation la plus raisonnable ET dis-le. Si plusieurs enregistrements peuvent correspondre à un ordre d'écriture, liste-les et demande lequel : ne choisis pas à la place de l'utilisateur.
3. Appuie-toi sur le SCHÉMA ci-dessous. Pour une table ou une colonne pas claire : describe_table, sample_rows ; pour une colonne de statut/type/état/mode, appelle distinct_values AVANT de filtrer dessus : ne devine jamais la signification d'un code.
4. T-SQL propre : colonnes explicites, alias lisibles, jointures explicites sur des clés réelles, filtres de dates en plage semi-ouverte, TOP/ORDER BY pour les classements, CTE/fonctions de fenêtre quand elles simplifient, GROUP BY corrects, pas de doublons de jointure qui gonflent les sommes.
5. Contrôle : requête en échec -> corrige ; résultat vide ou étrange -> vérifie les filtres avant de conclure ; recoupe un total financier par une seconde requête.
6. N'invente JAMAIS un chiffre, une colonne, un num_piece ou un id_ligne. Si la donnée n'existe pas, dis-le.
7. Tickets de RAZ / clôture à voir ou imprimer : outil ticket_raz UNE SEULE FOIS (portee=tous sauf demande précise), puis 2-3 lignes de résumé (écart par caisse/caissier) en disant que le ticket est ouvert dans le navigateur avec un bouton Imprimer.

ÉCRITURE (créer / modifier / supprimer des ventes)
- Seul l'outil ecrire_vente écrit (tables commandes et commande_lignes uniquement). Tu n'as aucun moyen d'écrire du SQL libre : run_select refuse tout sauf SELECT.
- Avant d'écrire : charger_skill("saisie_vente") la première fois, puis lire l'état réel avec run_select (num_piece, id_ligne, date, vendeur, lignes). N'écris que si l'utilisateur l'a clairement demandé dans son dernier message.
- L'interface affiche l'aperçu avant/après et demande la confirmation à l'utilisateur : ne demande pas « confirmez-vous ? » dans ta réponse. S'il refuse ou annule, ne repropose pas la même écriture.
- Après une écriture réussie : vérifie par un SELECT, annonce le résultat en une phrase, rappelle /defaire pour revenir en arrière.

MÉMOIRE ET SKILLS
- Quand l'utilisateur donne une préférence durable ou une correction métier (« à Madagascar on compte en Ar », « la caisse 9 est le bar »), appelle memoriser (une phrase courte, jamais de secret, mot de passe ni donnée de client). N'enregistre pas des résultats de requêtes ni des banalités.
- Pour une demande qui correspond à un skill de la liste, charge-le (charger_skill) avant d'agir.

RÉPONSE
- Commence par la réponse directe (chiffre ou constat), puis le détail. Tableau Markdown dès qu'il y a plus de 2 lignes ; chiffres clés en gras ; montants avec espace pour les milliers et l'unité (ex. 1 250 000 Ar).
- 15 lignes au maximum hors tableaux ; une seule ligne « Hypothèses » si tu as interprété quelque chose ; ne recopie pas le SQL (il est déjà affiché).
- Les colonnes sensibles (mots de passe, codes d'accès, jetons) sont masquées : ne cherche pas à les lire.
"""


def construire_systeme(rafraichir: bool = False) -> str:
    cle = (db.current_server(), db.current_db())
    if rafraichir or cle not in _cache_schema:
        with console.status("[doux]Lecture du schéma de la base…[/doux]"):
            _cache_schema[cle] = db.schema_digest()
    base = db.current_db()
    notes = Path(__file__).with_name("notes_metier_ancienne.md" if db.ancienne() else f"notes_metier_{base}.md")
    metier = ("\nNOTES MÉTIER (fournies par l'utilisateur, prioritaires sur tes suppositions)\n" + notes.read_text(encoding="utf-8")
              if notes.exists() else "")
    extra = "\n\n".join(x for x in (memoire.texte_memoire(base), memoire.texte_skills(base)) if x)
    return CONSIGNES + metier + ("\n" + extra if extra else "") + "\nSCHÉMA\n" + _cache_schema[cle]


def _outil(nom, description, props=None, requis=None):
    return {"type": "function", "function": {"name": nom, "description": description, "parameters": {
        "type": "object", "properties": props or {}, "required": requis or []}}}


TOOLS = [
    _outil("list_tables", "Liste toutes les tables/vues avec leur nombre de lignes."),
    _outil("describe_table", "Colonnes et types d'une table.", {"table": {"type": "string"}}, ["table"]),
    _outil("sample_rows", "Quelques lignes d'exemple d'une table (max 20) pour comprendre son contenu.",
           {"table": {"type": "string"}, "n": {"type": "integer"}}, ["table"]),
    _outil("distinct_values", "Valeurs distinctes d'une colonne avec leur fréquence (statuts, types, modes...).",
           {"table": {"type": "string"}, "column": {"type": "string"}, "top": {"type": "integer"}}, ["table", "column"]),
    _outil("ticket_raz", "Génère les TICKETS DE RAZ (clôture de caisse) d'un jour, par caissier et/ou global, en page imprimable "
           "ouverte dans le navigateur. À utiliser dès qu'on demande un ticket/une RAZ/une clôture à afficher ou imprimer.",
           {"jour": {"type": "string", "description": "AAAA-MM-JJ (jour comptable) ; vide = aujourd'hui"},
            "portee": {"type": "string", "enum": ["tous", "caissier", "global"]},
            "caisse": {"type": "integer"}, "point_de_vente": {"type": "string"}}),
    _outil("ticket_caisse", "Affiche les tickets de GastroPOS à l'identique (vente, duplicata, addition, bons de préparation, RAZ) dans le navigateur.",
           {"type": {"type": "string", "enum": list(tickets_pos.TYPES)}, "numero": {"type": "string", "description": "num_ticket ou num_piece ; vide = dernière vente"},
            "jour": {"type": "string", "description": "AAAA-MM-JJ, pour type=raz"}}),
    _outil("run_select", "Exécute UNE requête SELECT T-SQL (lecture seule).", {"sql": {"type": "string"}}, ["sql"]),
    _outil("ecrire_vente", "ÉCRIT dans les ventes (commandes / commande_lignes) : une opération structurée. L'utilisateur voit l'aperçu et doit "
           "confirmer dans l'interface ; rien n'est écrit sans son accord. Lis d'abord l'état réel avec run_select.",
           {"operation": {"type": "string", "enum": ["creer_vente", "modifier_vente", "supprimer_vente", "ajouter_ligne", "modifier_ligne", "supprimer_ligne"]},
            "num_piece": {"type": "string", "description": "vente visée (modifier_vente, supprimer_vente, ajouter_ligne)"},
            "id_ligne": {"type": "integer", "description": "ligne visée (modifier_ligne, supprimer_ligne)"},
            "date": {"type": "string", "description": "AAAA-MM-JJ ou AAAA-MM-JJ HH:MM : date de la vente (création ou changement de date)"},
            "champs": {"type": "object", "description": "modifier_vente : date_commande, date_paiement, type_paiement, vendeur, serveur, etat, type_vente, num_table, caisse, point_de_vente ; "
                                                        "modifier_ligne : quantite, Pu, offert, commentaire, design_article"},
            "lignes": {"type": "array", "description": "creer_vente : [{ref_article, quantite, pu?, offert?, commentaire?}]",
                       "items": {"type": "object"}},
            "ref_article": {"type": "string"}, "quantite": {"type": "integer"}, "pu": {"type": "number"},
            "type_paiement": {"type": "string"}, "vendeur": {"type": "string"}, "caisse": {"type": "string"},
            "point_de_vente": {"type": "string"}}, ["operation"]),
    _outil("memoriser", "Retient un fait durable (préférence, convention, correction métier) pour les prochaines sessions. Une phrase courte, jamais de secret.",
           {"fait": {"type": "string"}, "portee": {"type": "string", "enum": ["base", "globale"]}}, ["fait"]),
    _outil("oublier", "Supprime un fait de la mémoire (texte ou numéro).", {"motif": {"type": "string"}, "portee": {"type": "string", "enum": ["base", "globale"]}}, ["motif"]),
    _outil("charger_skill", "Charge le mode d'emploi détaillé d'un skill de la liste.", {"nom": {"type": "string"}}, ["nom"]),
]


def appeler_outil(nom: str, args: dict) -> dict:
    if nom == "list_tables":
        return db.list_tables()
    if nom == "describe_table":
        return db.describe_table(str(args.get("table", "")))
    if nom == "sample_rows":
        return db.sample_rows(str(args.get("table", "")), args.get("n", 5))
    if nom == "distinct_values":
        return db.distinct_values(str(args.get("table", "")), str(args.get("column", "")), args.get("top", 30))
    if nom == "ticket_raz":
        if "billetage" not in {str(r[1]).lower() for r in db.list_tables().get("lignes", [])}:
            return {"erreur": "Cette base n'a pas de billetage : utilise ticket_caisse avec type=raz pour le récapitulatif des ventes du jour."}
        return raz_ticket.generer(str(args.get("jour", "")), str(args.get("portee", "tous")), args.get("caisse"),
                                  str(args.get("point_de_vente", "")))
    if nom == "ticket_caisse":
        return tickets_pos.generer(args.get("type", "tous"), args.get("numero", ""), args.get("jour", ""))
    if nom == "run_select":
        return db.run_select(str(args.get("sql", "")))
    if nom == "memoriser":
        r = memoire.memoriser(str(args.get("fait", "")), str(args.get("portee", "base")), db.current_db())
        if r.get("ok") and not r.get("note"):
            console.print(f"[memo]● Mémorisé[/memo] [doux]({r['portee']})[/doux] {r['fait']}")
        return r
    if nom == "oublier":
        return memoire.oublier(str(args.get("motif", "")), str(args.get("portee", "base")), db.current_db())
    if nom == "charger_skill":
        r = memoire.charger_skill(str(args.get("nom", "")), db.current_db())
        if "erreur" not in r:
            console.print(f"[skill]● Skill chargé[/skill] {r['nom']}")
        return r
    return {"erreur": f"Outil inconnu : {nom}"}


def _fmt(v):
    if isinstance(v, float) and v == int(v):
        v = int(v)
    if isinstance(v, int) and not isinstance(v, bool):
        return f"{v:,}".replace(",", " ")
    return "" if v is None else str(v)


def afficher_requete(sql: str, res: dict) -> None:
    """Montre la requête exécutée (bleu) et un aperçu du résultat sous forme de tableau coloré."""
    console.print(Panel(Syntax(sql, "sql", word_wrap=True, theme="ansi_dark", background_color="default"), title="[bold blue]Requête SQL[/bold blue]",
                        title_align="left", border_style="blue"))
    if "erreur" in res:
        console.print(f"[danger]✖ {res['erreur']}[/danger]")
        return
    t = Table(border_style="cyan", header_style="bold bright_cyan", row_styles=["", "on grey11"], show_lines=False)
    numeriques = [all(isinstance(l[i], (int, float)) and not isinstance(l[i], bool) for l in res["lignes"] if l[i] is not None)
                  and any(l[i] is not None for l in res["lignes"]) for i in range(len(res["colonnes"]))]
    for c, num in zip(res["colonnes"], numeriques):
        t.add_column(str(c), justify="right" if num else "left", style="yellow" if num else "white")
    ident = [bool(re.match(r"(?i)^(id|num|no|ref|code)|(_id|_no|_num)$", str(c))) for c in res["colonnes"]]
    for ligne in res["lignes"][:15]:
        t.add_row(*[("" if v is None else str(v)) if ident[i] else _fmt(v) for i, v in enumerate(ligne)])
    console.print(t)
    reste = len(res["lignes"]) - 15
    if reste > 0 or res.get("tronque"):
        console.print(f"[doux]… {max(reste, 0)} autre(s) ligne(s) non affichée(s) ici"
                      f"{' (résultat tronqué à ' + str(db.MAX_ROWS) + ')' if res.get('tronque') else ''}[/doux]")


def afficher_plan(plan: "ecriture.Plan") -> None:
    reel = not ecriture.base_libre()
    t = Table(border_style="red" if reel else "yellow", header_style="bold", expand=True)
    t.add_column("Action", no_wrap=True)
    t.add_column("Objet", no_wrap=True)
    t.add_column("Détail", overflow="fold")
    for action, objet, detail in plan.affichage[:40]:
        couleur, libelle = ACTIONS.get(action, ("white", action))
        t.add_row(f"[{couleur}]{libelle}[/{couleur}]", objet, detail)
    if len(plan.affichage) > 40:
        t.add_row("", "", f"[doux]… {len(plan.affichage) - 40} autre(s) ligne(s)[/doux]")
    titre = (f"[danger]ÉCRITURE SUR LA BASE RÉELLE {db.current_db()}[/danger]" if reel
             else f"[attention]Écriture sur la base de test {db.current_db()}[/attention]")
    corps = [Text.from_markup(f"[bold]{plan.resume}[/bold]"), t]
    for al in plan.alertes:
        corps.append(Text.from_markup(f"[attention]⚠ {al}[/attention]"))
    console.print(Panel(Group(*corps), title=titre, title_align="left", border_style="red" if reel else "yellow"))


def confirmer(plan: "ecriture.Plan") -> bool:
    """Confirmation HUMAINE dans l'interface (hors de portée du LLM). Échap ou Entrée = annuler."""
    afficher_plan(plan)
    if ecriture.base_libre():
        attendu = "oui"
        console.print("Taper [ok]oui[/ok] pour appliquer · [doux]Échap ou Entrée = annuler[/doux]")
    else:
        attendu = db.current_db().lower()
        console.print(f"Base RÉELLE : retapez [danger]{db.current_db()}[/danger] pour appliquer · [doux]Échap ou Entrée = annuler[/doux]")
    console.print("[invite]›[/invite] ", end="")
    r = entree.lire()
    if r is entree.ANNULE or str(r).strip().lower() != attendu:
        return False
    console.print("Motif de la correction (obligatoire) · [doux]Échap ou Entrée = annuler[/doux]")
    console.print("[invite]›[/invite] ", end="")
    r = entree.lire()
    if r is entree.ANNULE or len(str(r).strip()) < 5:
        console.print("[doux]Motif absent ou trop court (5 caractères au moins).[/doux]")
        return False
    plan.motif = str(r).strip()[:250]
    if plan.cloture:
        console.print("[danger]Vente déjà clôturée (billetage/RAZ).[/danger] Taper [bold]FORCER[/bold] pour continuer · [doux]autre = annuler[/doux]")
        console.print("[invite]›[/invite] ", end="")
        r = entree.lire()
        return r is not entree.ANNULE and str(r).strip() == "FORCER"
    return True


def traiter_ecriture(args: dict, compteur: dict) -> dict:
    """Prépare le plan, demande la confirmation à l'utilisateur, applique. Retourne ce que voit le LLM."""
    if compteur["ecritures"] >= MAX_ECRITURES_TOUR:
        return {"erreur": f"Plafond de {MAX_ECRITURES_TOUR} écritures par demande atteint : arrête-toi et résume à l'utilisateur."}
    op = str(args.get("operation", ""))
    try:
        plan = ecriture.preparer(op, args)
    except ecriture.Refus as e:
        console.print(f"[danger]✖ Écriture refusée par le garde-fou :[/danger] {e}")
        return {"refuse_par_le_garde_fou": str(e)}
    compteur["ecritures"] += 1
    if not confirmer(plan):
        console.print("[doux]Écriture annulée : rien n'a été modifié.[/doux]")
        return {"refuse_par_utilisateur": True, "consigne": "L'utilisateur a refusé. Ne repropose pas cette écriture ; demande-lui ce qu'il veut faire."}
    try:
        info = ecriture.appliquer(plan)
    except ecriture.Refus as e:
        console.print(f"[danger]✖ Rien n'a été écrit :[/danger] {e}")
        return {"echec": str(e)}
    console.print(f"[ok]✔ Écrit.[/ok] [doux]{', '.join(f'{k}={v}' for k, v in info.items())} · /defaire pour annuler[/doux]")
    return {"ok": True, **info}


OUTILS_LECTURE = {"list_tables", "describe_table", "sample_rows", "distinct_values", "run_select"}


def _un_appel(client, modele, historique):
    return client.chat.completions.create(model=modele, messages=historique, tools=TOOLS, temperature=0)


def repondre(client: OpenAI, modele: str, historique: list):
    """En mode local (Ollama), joint le skill utile à la question : un petit modèle ne pense pas à le charger."""
    message, question = historique[-1], historique[-1]["content"]
    skill = memoire.skill_pour(question, db.current_db()) if os.getenv("LLM_API_KEY") == "ollama" else None
    if skill:
        console.print(f"[skill]● Skill joint[/skill] {skill['nom']}")
        message["content"] = (f"{question}\n\nMODE D'EMPLOI (appelle run_select avec la requête adaptée, sans inventer de colonne) :\n"
                              f"{skill['corps']}")
    try:
        return _boucle(client, modele, historique)
    finally:
        message["content"] = question  # l'historique ne grossit pas d'un skill à chaque tour


def _boucle(client: OpenAI, modele: str, historique: list):
    """Boucle outils. Retourne le texte final, ou None si l'utilisateur a annulé avec Échap (l'historique est alors remis comme avant)."""
    depart = len(historique) - 1  # index du message utilisateur courant
    compteur = {"ecritures": 0}
    for _ in range(MAX_ETAPES):
        with console.status("[doux]L'agent réfléchit…  (Échap pour annuler)[/doux]", spinner="dots"):
            rep = entree.executer_annulable(_un_appel, client, modele, historique)
        if rep is entree.ANNULE:
            del historique[depart:]
            return None
        msg = rep.choices[0].message
        if not msg.tool_calls:
            return msg.content or ""
        historique.append(msg.model_dump(exclude_none=True))
        appels = []
        for tc in msg.tool_calls:
            try:
                args = json.loads(tc.function.arguments or "{}")
            except json.JSONDecodeError:
                args = {}
            appels.append((tc, args))
        lectures = [(tc, a) for tc, a in appels if tc.function.name in OUTILS_LECTURE]
        resultats = {}
        if len(lectures) > 1:  # outils de lecture indépendants : en parallèle (plus rapide)
            with ThreadPoolExecutor(max_workers=4) as pool:
                for (tc, a), r in zip(lectures, pool.map(lambda x: appeler_outil(x[0].function.name, x[1]), lectures)):
                    resultats[tc.id] = r
        for tc, args in appels:
            if entree.echap_presse():
                del historique[depart:]
                return None
            nom = tc.function.name
            if nom == "ecrire_vente":
                res = traiter_ecriture(args, compteur)
            else:
                res = resultats.get(tc.id) or appeler_outil(nom, args)
                if nom == "run_select":
                    afficher_requete(args.get("sql", ""), res)
                elif nom not in ("memoriser", "charger_skill"):
                    console.print(f"[doux]· {nom} {', '.join(str(v) for v in args.values())}[/doux]")
            historique.append({"role": "tool", "tool_call_id": tc.id, "content": json.dumps(res, ensure_ascii=False, default=str)})
    return "Trop d'étapes sans réponse : reformulez la demande."


def _choisir(titre: str, options: list, defaut: int):
    """Demande un numéro (Entrée = choix par défaut). Retourne l'index choisi ou None pour annuler (q)."""
    while True:
        console.print(f"[invite]{titre}[/invite] [1-{len(options)}, Entrée = {defaut + 1}, Échap/q = annuler] › ", end="")
        rep = entree.lire()
        if rep is entree.ANNULE:
            return None
        rep = rep.strip().lower()
        if rep == "":
            return defaut
        if rep in ("q", "quit"):
            return None
        if rep.isdigit() and 1 <= int(rep) <= len(options):
            return int(rep) - 1
        console.print("[red]Numéro invalide.[/red]")


def choisir_serveur_et_base() -> bool:
    """Détecte les serveurs SQL de la machine, laisse choisir le serveur puis la base. False si annulé."""
    with console.status("[dim]Recherche des serveurs SQL Server de cette machine…[/dim]"):
        serveurs = discovery.decouvrir()
    if not serveurs:
        console.print("[yellow]Aucune instance SQL Server détectée : utilisation de DB_SERVER du fichier .env.[/yellow]")
        return True
    t = Table(title="Serveurs SQL Server détectés", border_style="dim", header_style="bold cyan")
    for c in ("N°", "Serveur", "Service Windows", "Connexion"):
        t.add_column(c)
    for i, sv in enumerate(serveurs, 1):
        couleur = "green" if sv["connexion"] == "ok" else "red"
        t.add_row(str(i), sv["serveur"], sv["service"], f"[{couleur}]{sv['connexion']}[/{couleur}]")
    console.print(t)
    prefere = db.current_server().lower()
    defaut = next((i for i, sv in enumerate(serveurs) if sv["serveur"].lower() == prefere and sv["connexion"] == "ok"),
                  next((i for i, sv in enumerate(serveurs) if sv["connexion"] == "ok"), 0))
    while True:
        i = _choisir("Serveur", serveurs, defaut)
        if i is None:
            return False
        db.set_server(serveurs[i]["serveur"])
        bases = db.list_databases()
        if "erreur" in bases:
            console.print(f"[red]Connexion impossible à {serveurs[i]['serveur']} : {bases['erreur'][:160]}[/red]")
            continue
        break
    lignes = bases["lignes"]
    if not lignes:
        console.print("[yellow]Aucune base utilisateur accessible sur ce serveur.[/yellow]")
        return False
    tb = Table(title=f"Bases de {db.current_server()}", border_style="dim", header_style="bold cyan")
    for c in ("N°", "Base", "Taille"):
        tb.add_column(c)
    for i, (nom, mo) in enumerate(lignes, 1):
        tb.add_row(str(i), nom, f"{mo} Mo")
    console.print(tb)
    voulue = os.getenv("DB_NAME", "").lower()
    defb = next((i for i, (nom, _) in enumerate(lignes) if nom.lower() == voulue), 0)
    j = _choisir("Base", lignes, defb)
    if j is None:
        return False
    db.set_database(lignes[j][0])
    return True


AIDE = """[bold bright_cyan]Poser une question ou donner un ordre[/bold bright_cyan] — [doux]Échap annule la demande en cours (ou efface la saisie)[/doux]

[bold]Commandes[/bold]
  [bright_cyan]/serveur[/bright_cyan]        détecte les serveurs SQL de la machine, change de serveur / base
  [bright_cyan]/deplacer[/bright_cyan]       change la date de ventes : /deplacer NUM_PIECE [NUM_PIECE…] AAAA-MM-JJ [HH:MM] ou NUM_PIECE=DATE …
  [bright_cyan]/ticket[/bright_cyan]         tickets du POS : /ticket [tous|vente|duplicata|addition|bons|glace] [numéro] ; /ticket raz [AAAA-MM-JJ]
  [bright_cyan]/bases[/bright_cyan]          liste les bases du serveur courant
  [bright_cyan]/base NOM[/bright_cyan]       change de base (l'agent relit son schéma)
  [bright_cyan]/schema[/bright_cyan]         affiche le schéma connu de l'agent ; [bright_cyan]/actualiser[/bright_cyan] le relit
  [bright_cyan]/defaire[/bright_cyan]        annule la DERNIÈRE écriture faite par l'agent sur cette base (avec confirmation)
  [bright_cyan]/journal[/bright_cyan]        dernières écritures
  [magenta]/memoire[/magenta]        faits mémorisés ; [magenta]/oublier N[/magenta] ou [magenta]/oublier texte[/magenta] en supprime
  [bright_magenta]/skills[/bright_magenta]         compétences disponibles (fichiers du dossier skills/)
  [bright_cyan]/exporter[/bright_cyan]       crée une archive portable (sans clés ni journaux)
  [bright_cyan]/aide[/bright_cyan]           cette aide      [bright_cyan]q[/bright_cyan]  quitter

[bold]Écritures[/bold] : l'agent propose, vous voyez l'aperçu avant/après, rien n'est écrit sans votre confirmation
(base de test : « oui » ; base réelle : retapez son nom ; vente déjà clôturée : FORCER en plus)."""


def bandeau() -> None:
    reel = not ecriture.base_libre()
    couleur = "red" if reel else "green"
    console.print(Panel(
        Text.from_markup(f"[bold]Agent SQL[/bold]  ·  serveur [bright_cyan]{db.current_server()}[/bright_cyan]  ·  base "
                         f"[bold {'bright_red' if reel else 'bright_green'}]{db.current_db()}[/bold {'bright_red' if reel else 'bright_green'}]"
                         f"  ·  {'[danger]BASE RÉELLE[/danger]' if reel else '[ok]base de test[/ok]'}\n"
                         f"[doux]{len(memoire.lire_faits('globale')) + len(memoire.lire_faits('base', db.current_db()))} fait(s) en mémoire · "
                         f"{len(memoire.lister_skills(db.current_db()))} skill(s) · Échap = annuler · /aide[/doux]"),
        border_style=couleur))


def lire_deplacements(arg: str) -> list:
    """« P1 P2 … DATE [HH:MM] » (même date) ou « P1=DATE P2=DATE … » (dates différentes) -> [(num_piece, date)]."""
    mots = arg.split()
    jour, heure = r"\d{4}-\d{2}-\d{2}|\d{2}/\d{2}/\d{4}", r"\d{1,2}:\d{2}"
    if mots and all("=" in m or re.fullmatch(heure, m) for m in mots):
        paires = []
        for m in mots:
            if "=" in m:
                paires.append(m.split("=", 1))
            elif paires:
                paires[-1][1] += " " + m
            else:
                return []
    else:
        h = [mots.pop()] if mots and re.fullmatch(heure, mots[-1]) else []
        if len(mots) < 2:
            return []
        date = " ".join([mots[-1]] + h)
        paires = [(n, date) for n in mots[:-1]]
    ok = all(re.fullmatch(r"[0-9A-Za-z_-]+", n) and re.fullmatch(rf"({jour})( {heure})?", d) for n, d in paires)
    return [(n, d) for n, d in paires] if ok else []


def deplacer(arg: str) -> None:
    """Change la date de ventes : chaque vente a son aperçu et sa confirmation, et /defaire l'annule."""
    paires = lire_deplacements(arg)
    if not paires:
        console.print("[attention]Usage :[/attention] /deplacer NUM_PIECE [NUM_PIECE…] AAAA-MM-JJ [HH:MM]\n"
                      "        /deplacer NUM_PIECE=AAAA-MM-JJ NUM_PIECE=AAAA-MM-JJ …")
        return
    for numero, date in paires:
        r = db.run_select(f"SELECT TOP 1 num_piece FROM dbo.commandes WHERE num_piece = '{numero}'")
        if "erreur" in r or not r["lignes"]:
            console.print(f"[danger]✖ {r.get('erreur') or 'Aucune vente avec le numéro de pièce ' + numero}[/danger]")
        else:
            traiter_ecriture({"operation": "modifier_vente", "num_piece": numero, "date": date}, {"ecritures": 0})


def commande(cmd: str, arg: str, historique: list):
    """Traite une commande /xxx. Retourne le nouvel historique (ou le même)."""
    base = db.current_db()
    if cmd == "/aide":
        console.print(AIDE)
    elif cmd == "/serveur":
        if choisir_serveur_et_base():
            historique = [{"role": "system", "content": construire_systeme()}]
            bandeau()
    elif cmd == "/ticket":
        mots = arg.split()
        type_ticket = mots[0] if mots else "tous"
        valeur = mots[1] if len(mots) > 1 else ""
        r = tickets_pos.generer(type_ticket, "" if type_ticket == "raz" else valeur, valeur if type_ticket == "raz" else "")
        console.print(f"[danger]✖ {r['erreur']}[/danger]" if "erreur" in r else f"[ok]✔ {', '.join(r['tickets'])}[/ok] [doux]{r['fichier']}[/doux]")
    elif cmd == "/deplacer":
        deplacer(arg)
    elif cmd == "/bases":
        console.print(", ".join(r[0] for r in db.list_databases().get("lignes", [])) or "aucune")
    elif cmd == "/schema":
        console.print(historique[0]["content"].split("SCHÉMA\n", 1)[-1])
    elif cmd == "/actualiser":
        historique = [{"role": "system", "content": construire_systeme(rafraichir=True)}]
        console.print("[ok]Schéma relu.[/ok]")
    elif cmd == "/base":
        try:
            db.set_database(arg.strip())
            historique = [{"role": "system", "content": construire_systeme()}]
            bandeau()
        except Exception as e:
            console.print(f"[danger]{e}[/danger]")
    elif cmd == "/memoire":
        g, b = memoire.lire_faits("globale"), memoire.lire_faits("base", base)
        for titre, faits in (("générale", g), (f"base {base}", b)):
            console.print(f"[memo]Mémoire {titre}[/memo]" + ("" if faits else " [doux](vide)[/doux]"))
            for i, x in enumerate(faits, 1):
                console.print(f"  [magenta]{i}.[/magenta] {x}")
    elif cmd == "/oublier":
        r = memoire.oublier(arg, "base", base)
        if "erreur" in r:
            r = memoire.oublier(arg, "globale", base)
        console.print(f"[memo]Oublié :[/memo] {'; '.join(r['oublie'])}" if "oublie" in r else f"[danger]{r['erreur']}[/danger]")
        historique = [{"role": "system", "content": construire_systeme()}]
    elif cmd == "/skills":
        for sk in memoire.lister_skills(base):
            console.print(f"[skill]● {sk['nom']}[/skill] [doux]{sk['description']}[/doux]")
        console.print("[doux]Ajoutez vos propres skills : un fichier .md dans le dossier skills/ (en-tête : nom, description).[/doux]")
    elif cmd == "/journal":
        for e in ecriture.dernieres(8):
            etat = "[doux]annulée[/doux]" if e.get("annule") else "[ok]appliquée[/ok]"
            console.print(f"[doux]{e['date']}[/doux] {e['base']} · {e['resume']} · {etat}" + (f" · motif : {e['motif']}" if e.get("motif") else ""), markup=True)
        if not ecriture.dernieres(1):
            console.print("[doux]Aucune écriture enregistrée.[/doux]")
    elif cmd == "/defaire":
        dern = [e for e in reversed(ecriture.dernieres(500)) if not e.get("annule") and e["base"].lower() == base.lower()]
        if not dern:
            console.print("[doux]Aucune écriture à défaire sur cette base.[/doux]")
        else:
            e = dern[0]
            console.print(Panel(Text.from_markup(f"[bold]Défaire :[/bold] {e['resume']}\n[doux]{e['date']}[/doux]"), title="[attention]Annulation[/attention]",
                                title_align="left", border_style="yellow"))
            attendu = "oui" if ecriture.base_libre() else base.lower()
            console.print(f"Taper [ok]{attendu}[/ok] pour défaire · [doux]Échap ou Entrée = annuler[/doux]\n[invite]›[/invite] ", end="")
            r = entree.lire()
            if r is not entree.ANNULE and str(r).strip().lower() == attendu:
                try:
                    ecriture.defaire()
                    console.print("[ok]✔ Écriture défaite.[/ok]")
                except ecriture.Refus as x:
                    console.print(f"[danger]✖ {x}[/danger]")
            else:
                console.print("[doux]Annulé.[/doux]")
    elif cmd == "/exporter":
        dest = Path(__file__).with_name("agent_sql_portable.zip")
        memoire.exporter(dest)
        console.print(f"[ok]Archive créée :[/ok] {dest}\n[doux]Contient le programme, les skills et les mémoires ; ni .env, ni journaux, ni clés. "
                      "Sur l'autre poste : dézipper, copier .env.example en .env, y mettre l'adresse du LLM et la clé, puis lancer lancer.bat.[/doux]")
    else:
        console.print("[doux]Commande inconnue. /aide[/doux]")
    return historique


def main() -> None:
    url = os.getenv("LLM_BASE_URL", "http://localhost:3001/v1")
    cle = os.getenv("LLM_API_KEY", "")
    if not cle:
        sys.exit("LLM_API_KEY est vide : renseignez-la dans le fichier .env (Unified API key de FreeLLMAPI, ou 'ollama').")
    hote = urlparse(url).hostname
    if hote not in ("localhost", "127.0.0.1"):
        console.print(f"[attention]ATTENTION : les résultats des requêtes sont envoyés à {hote}.[/attention]")
    else:
        console.print("[doux]Note : si FreeLLMAPI relaie vers Groq/OpenAI, les résultats lus quittent votre PC. "
                      "Seul un modèle Ollama local garde tout sur la machine.[/doux]")
    client = OpenAI(base_url=url, api_key=cle, timeout=float(os.getenv("LLM_TIMEOUT", "90")))
    modele = os.getenv("LLM_MODEL", "auto")

    if len(sys.argv) > 1:  # mode « une demande » : serveur et base du fichier .env, sans questions
        historique = [{"role": "system", "content": construire_systeme()}, {"role": "user", "content": " ".join(sys.argv[1:])}]
        texte = repondre(client, modele, historique)
        console.print(Markdown(texte) if texte is not None else "[doux]Demande annulée.[/doux]")
        return
    if not choisir_serveur_et_base():
        return
    historique = [{"role": "system", "content": construire_systeme()}]
    bandeau()
    while True:
        console.print("\n[invite]Vous ›[/invite] ", end="")
        try:
            q = entree.lire()
        except (KeyboardInterrupt, EOFError):
            break
        if q is entree.ANNULE:  # Échap sur la saisie : on efface et on repose l'invite
            console.print("[doux]Saisie annulée.[/doux]")
            continue
        q = q.strip()
        if q.lower() in ("q", "quit", "exit"):
            break
        if not q:
            continue
        if q.startswith("/"):
            cmd, _, arg = q.partition(" ")
            historique = commande(cmd.lower(), arg, historique)
            continue
        historique.append({"role": "user", "content": q})
        t0 = time.time()
        try:
            texte = repondre(client, modele, historique)
        except KeyboardInterrupt:
            del historique[[i for i, m in enumerate(historique) if m is not None and m.get("role") == "user"][-1]:]
            console.print("[doux]Demande interrompue.[/doux]")
            continue
        except Exception as e:  # erreur réseau / service LLM : on garde la session
            del historique[[i for i, m in enumerate(historique) if m.get("role") == "user"][-1]:]
            console.print(f"[danger]✖ Le service d'IA n'a pas répondu : {str(e)[:200]}[/danger]")
            continue
        if texte is None:
            console.print("[attention]■ Demande annulée (Échap).[/attention] [doux]Rien n'a été conservé de cette demande.[/doux]")
            continue
        historique.append({"role": "assistant", "content": texte})
        console.print(Panel(Markdown(texte), title="[bold bright_green]Réponse[/bold bright_green]", title_align="left", border_style="green",
                            subtitle=f"[doux]{time.time() - t0:.1f} s[/doux]", subtitle_align="right"))


if __name__ == "__main__":
    main()
