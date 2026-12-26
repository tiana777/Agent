"""Accès SQL Server : lectures validées (SELECT seul, plafonnées, journalisées). Les écritures passent UNIQUEMENT par ecriture.py."""
import os
import re
import time
import json
import datetime
import decimal
from pathlib import Path

import pyodbc
from dotenv import load_dotenv

load_dotenv(Path(__file__).with_name(".env"))

LOG_FILE = Path(__file__).with_name("logs") / "queries.log"
MAX_ROWS = int(os.getenv("MAX_ROWS", "200"))
TIMEOUT = int(os.getenv("QUERY_TIMEOUT_SEC", "20"))


class RefusedQuery(Exception):
    """Requête refusée par le garde-fou (jamais envoyée à la base)."""


_base_choisie = None
_serveur_choisi = None


def current_server() -> str:
    return _serveur_choisi or os.getenv("DB_SERVER", ".")


def set_server(nom: str) -> None:
    """Change de serveur SQL pour la suite de la session (la base courante est alors oubliée)."""
    global _serveur_choisi, _base_choisie
    if not re.fullmatch(r"[\w .\\()\-]{1,128}", nom or ""):
        raise ValueError("Nom de serveur invalide.")
    _serveur_choisi = nom
    _base_choisie = "master"


def current_db() -> str:
    return _base_choisie or os.getenv("DB_NAME", "master")


def set_database(nom: str) -> str:
    """Change de base pour la suite de la session (la base doit exister et être accessible)."""
    global _base_choisie
    if not re.fullmatch(r"[\w .\-]{1,128}", nom or ""):
        raise ValueError("Nom de base invalide.")
    existantes = [r[0] for r in list_databases().get("lignes", [])]
    trouve = next((b for b in existantes if b.lower() == nom.lower()), None)
    if trouve is None:
        raise ValueError("Base introuvable ou inaccessible : " + nom)
    _base_choisie = trouve
    return trouve


def connection_string(serveur=None, base=None, lecture_seule: bool = True) -> str:
    parts = [
        f"DRIVER={{{os.getenv('DB_DRIVER', 'ODBC Driver 18 for SQL Server')}}}",
        f"SERVER={serveur or current_server()}",
        f"DATABASE={base or current_db()}",
        f"TrustServerCertificate={os.getenv('DB_TRUST_CERT', 'yes')}",
    ]
    if lecture_seule:
        # Indique au serveur que la session est en lecture seule (utile surtout avec les groupes de disponibilité).
        parts.append("ApplicationIntent=ReadOnly")
    if os.getenv("DB_TRUSTED", "1") == "1":
        parts.append("Trusted_Connection=yes")
    else:
        parts.append(f"UID={os.getenv('DB_USER', '')}")
        parts.append(f"PWD={os.getenv('DB_PASSWORD', '')}")
    return ";".join(parts)


def connect(base=None) -> pyodbc.Connection:
    conn = pyodbc.connect(connection_string(base=base), timeout=10, autocommit=False)
    conn.timeout = TIMEOUT  # délai maximal d'une requête
    return conn


# Colonnes jamais transmises au LLM (mots de passe, codes d'accès, jetons...) : masquées dans tous les résultats.
SENSIBLE = re.compile(
    r"(passw|pwd|mot_?de_?passe|hash|token|secret|jwt|salt|num_?acces|code_?acces|code_?pin|^pin$|iban|carte_?num)",
    re.IGNORECASE,
)

# ---------------------------------------------------------------- garde-fou SQL
_FORBIDDEN = re.compile(
    r"\b(insert|update|delete|drop|alter|create|truncate|merge|exec|execute|grant|revoke|deny|into|"
    r"openrowset|openquery|opendatasource|bulk|backup|restore|shutdown|waitfor|dbcc|use|kill|reconfigure|"
    r"xp_\w+|sp_\w+)\b",
    re.IGNORECASE,
)


def validate_select(sql: str) -> str:
    """Retourne le SQL nettoyé ou lève RefusedQuery. Une seule instruction SELECT (ou WITH ... SELECT)."""
    if not isinstance(sql, str) or not sql.strip():
        raise RefusedQuery("Requête vide.")
    s = sql.strip()
    if "--" in s or "/*" in s or "*/" in s:
        raise RefusedQuery("Les commentaires SQL sont interdits.")
    s = s.rstrip(";").strip()
    if ";" in re.sub(r"'(?:[^']|'')*'", "''", s):  # ';' hors chaînes = plusieurs instructions
        raise RefusedQuery("Une seule instruction est autorisée.")
    sans_chaines = re.sub(r"'(?:[^']|'')*'", "''", s)  # on ignore le contenu des chaînes de caractères
    if not re.match(r"^(select|with)\b", sans_chaines, re.IGNORECASE):
        raise RefusedQuery("Seules les requêtes SELECT (ou WITH ... SELECT) sont autorisées.")
    sens = SENSIBLE.search(sans_chaines)
    if sens:
        raise RefusedQuery(f"Colonne sensible interdite ({sens.group(0)}).")
    m = _FORBIDDEN.search(sans_chaines)
    if m:
        raise RefusedQuery(f"Mot interdit dans la requête : {m.group(0).upper()}.")
    return s


# ---------------------------------------------------------------- journal
def _log(entry: dict) -> None:
    LOG_FILE.parent.mkdir(exist_ok=True)
    entry["date"] = datetime.datetime.now().isoformat(timespec="seconds")
    with LOG_FILE.open("a", encoding="utf-8") as f:
        f.write(json.dumps(entry, ensure_ascii=False) + "\n")


def _jsonable(v):
    if isinstance(v, (datetime.datetime, datetime.date, datetime.time)):
        return v.isoformat()
    if isinstance(v, decimal.Decimal):
        return float(v)
    if isinstance(v, (bytes, bytearray)):
        return f"<binaire {len(v)} octets>"
    return v


# ---------------------------------------------------------------- exécution
# Anciennes bases GastroPOS : mêmes ventes sous d'autres noms. On traduit à la lecture, la base n'est pas modifiée.
ANCIENNES = {"commandes": "GASTRO_COMMANDE_ENTETE", "commande_lignes": "GASTRO_COMMANDE_LIGNES"}
_structures = {}


def ancienne(base=None) -> bool:
    cle = (current_server(), base or current_db())
    if cle not in _structures:
        conn = None
        try:
            conn = connect(base)
            r = conn.cursor().execute("SELECT CASE WHEN OBJECT_ID('dbo.commandes') IS NULL "
                                      "AND OBJECT_ID('dbo.GASTRO_COMMANDE_ENTETE') IS NOT NULL THEN 1 ELSE 0 END").fetchone()
            _structures[cle] = bool(r[0])
        except Exception:
            return False
        finally:
            if conn is not None:
                conn.close()
    return _structures[cle]


def adapter(sql: str, base=None) -> str:
    """Traduit les noms de tables actuels vers ceux d'une ancienne base (les textes entre apostrophes sont laissés tels quels)."""
    if not ancienne(base):
        return sql
    sql = re.sub(r"\bl\.id_ligne\s*,\s*", "", sql)  # les anciennes lignes n'ont pas d'identifiant
    return re.sub(r"'(?:[^']|'')*'|\b(commande_lignes|commandes)\b",
                  lambda m: ANCIENNES[m.group(1).lower()] if m.group(1) else m.group(0), sql, flags=re.IGNORECASE)


def run_select(sql: str) -> dict:
    return _execute(sql, MAX_ROWS)


def _execute(sql: str, limite: int, journal: bool = True, base=None) -> dict:
    """Valide puis exécute la requête dans une transaction annulée à la fin (rien n'est jamais validé)."""
    t0 = time.time()
    try:
        s = adapter(validate_select(sql), base)
    except RefusedQuery as e:
        _log({"statut": "refusée", "sql": sql, "raison": str(e)})
        return {"erreur": f"Requête refusée : {e}"}
    conn = None
    try:
        conn = connect(base)
        cur = conn.cursor()
        cur.execute(s)
        cols = [c[0] for c in cur.description] if cur.description else []
        rows = cur.fetchmany(limite + 1)
        tronque = len(rows) > limite
        masques = [bool(SENSIBLE.search(c)) for c in cols]
        rows = [[("<masqué>" if m else _jsonable(v)) for v, m in zip(r, masques)] for r in rows[:limite]]
        if journal:
            _log({"statut": "ok", "base": current_db(), "sql": s, "lignes": len(rows), "tronque": tronque,
                  "ms": int((time.time() - t0) * 1000)})
        return {"colonnes": cols, "lignes": rows, "tronque": tronque,
                "note": f"Résultat limité à {limite} lignes." if tronque else ""}
    except Exception as e:  # erreur SQL : renvoyée au modèle pour qu'il corrige sa requête
        _log({"statut": "erreur", "base": current_db(), "sql": s, "raison": str(e)[:300]})
        return {"erreur": str(e)[:400]}
    finally:
        if conn is not None:
            try:
                conn.rollback()
            finally:
                conn.close()


def _ident(nom: str) -> str:
    """Identifiant SQL sûr (lettres, chiffres, _ et espaces), entre crochets."""
    propre = re.sub(r"[^\w ]", "", nom or "", flags=re.UNICODE).strip()
    if not propre:
        raise RefusedQuery("Nom invalide.")
    return "[" + propre + "]"


def _table_ref(table: str) -> str:
    parts = (table or "").replace("[", "").replace("]", "").split(".")
    return ".".join(_ident(p) for p in parts[-2:])


def list_databases() -> dict:
    """Bases accessibles du serveur courant (hors bases système), avec leur taille en Mo."""
    return _execute(
        "SELECT d.name, CAST(SUM(f.size) * 8.0 / 1024 AS INT) AS taille_mo FROM sys.databases d "
        "JOIN sys.master_files f ON f.database_id = d.database_id "
        "WHERE HAS_DBACCESS(d.name) = 1 AND d.database_id > 4 AND d.state = 0 GROUP BY d.name ORDER BY d.name",
        500, journal=False, base="master")


def list_tables() -> dict:
    return _execute(
        "SELECT t.TABLE_SCHEMA, t.TABLE_NAME, t.TABLE_TYPE, ISNULL(r.n, 0) AS nb_lignes "
        "FROM INFORMATION_SCHEMA.TABLES t LEFT JOIN (SELECT s.name AS sch, o.name AS nom, SUM(p.row_count) AS n "
        "FROM sys.dm_db_partition_stats p JOIN sys.tables o ON o.object_id = p.object_id "
        "JOIN sys.schemas s ON s.schema_id = o.schema_id WHERE p.index_id IN (0, 1) GROUP BY s.name, o.name) r "
        "ON r.sch = t.TABLE_SCHEMA AND r.nom = t.TABLE_NAME ORDER BY t.TABLE_SCHEMA, t.TABLE_NAME", 5000)


def describe_table(table: str) -> dict:
    nom = re.sub(r"[^\w ]", "", (table or "").split(".")[-1], flags=re.UNICODE)
    cols = _execute(
        "SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS "
        f"WHERE TABLE_NAME = '{nom}' ORDER BY ORDINAL_POSITION", 1000)
    if "erreur" in cols:
        return cols
    cols["lignes"] = [r for r in cols["lignes"] if not SENSIBLE.search(str(r[0]))]
    return cols


def sample_rows(table: str, n: int = 5) -> dict:
    n = max(1, min(int(n or 5), 20))
    try:
        return _execute(f"SELECT TOP {n} * FROM {_table_ref(table)}", n)
    except RefusedQuery as e:
        return {"erreur": str(e)}


def distinct_values(table: str, column: str, top: int = 30) -> dict:
    top = max(1, min(int(top or 30), 100))
    try:
        if SENSIBLE.search(column or ""):
            return {"erreur": "Colonne sensible : non accessible."}
        c = _ident(column)
        return _execute(f"SELECT TOP {top} {c} AS valeur, COUNT(*) AS nb FROM {_table_ref(table)} "
                        f"GROUP BY {c} ORDER BY COUNT(*) DESC", top)
    except RefusedQuery as e:
        return {"erreur": str(e)}


def schema_digest(budget: int = 9000) -> str:
    """Résumé compact de la base courante (tables, colonnes, clés, volumétrie) injecté dans le prompt du LLM."""
    q = lambda sql: _execute(sql, 100000, journal=False).get("lignes", [])
    cols = q("SELECT c.TABLE_SCHEMA, c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS c "
             "JOIN INFORMATION_SCHEMA.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME "
             "ORDER BY c.TABLE_SCHEMA, c.TABLE_NAME, c.ORDINAL_POSITION")
    pks = q("SELECT k.TABLE_SCHEMA, k.TABLE_NAME, k.COLUMN_NAME FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS tc "
            "JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k ON k.CONSTRAINT_NAME = tc.CONSTRAINT_NAME "
            "AND k.TABLE_SCHEMA = tc.TABLE_SCHEMA WHERE tc.CONSTRAINT_TYPE = 'PRIMARY KEY'")
    fks = q("SELECT OBJECT_SCHEMA_NAME(fk.parent_object_id), OBJECT_NAME(fk.parent_object_id), "
            "COL_NAME(fkc.parent_object_id, fkc.parent_column_id), OBJECT_SCHEMA_NAME(fk.referenced_object_id), "
            "OBJECT_NAME(fk.referenced_object_id), COL_NAME(fkc.referenced_object_id, fkc.referenced_column_id) "
            "FROM sys.foreign_keys fk JOIN sys.foreign_key_columns fkc ON fk.object_id = fkc.constraint_object_id")
    nb = {(r[0], r[1]): int(r[2] or 0) for r in q(
        "SELECT s.name, o.name, SUM(ps.row_count) FROM sys.dm_db_partition_stats ps "
        "JOIN sys.tables o ON o.object_id = ps.object_id JOIN sys.schemas s ON s.schema_id = o.schema_id "
        "WHERE ps.index_id IN (0, 1) GROUP BY s.name, o.name")}
    tables: dict = {}
    for sch, tab, col, typ in cols:
        if not SENSIBLE.search(col) and typ.lower() not in ('varbinary', 'binary', 'image', 'timestamp', 'rowversion'):
            tables.setdefault((sch, tab), []).append(f"{col} {typ}")
    pk: dict = {}
    for sch, tab, col in pks:
        pk.setdefault((sch, tab), []).append(col)
    fk: dict = {}
    for sch, tab, col, rs, rt, rc in fks:
        fk.setdefault((sch, tab), []).append(f"{col}->{rs}.{rt}.{rc}")
    lignes, taille = [], 0
    ordre = sorted(tables, key=lambda t: -nb.get(t, 0))
    if ancienne():  # des centaines de tables de gestion : seules celles de la caisse sont décrites
        ordre = [t for t in ordre if t[1].startswith("GASTRO_") or t[1] in ("F_ARTICLE", "F_CATALOGUE", "F_FAMILLE")]
        ordre.sort(key=lambda t: not t[1].startswith("GASTRO_COMMANDE"))
    for i, t in enumerate(ordre):
        txt = f"{t[0]}.{t[1]} [{nb.get(t, '?')} l.]"
        if t in pk:
            txt += f" PK({','.join(pk[t])})"
        if t in fk:
            txt += f" FK({'; '.join(fk[t])})"
        txt += " : " + ", ".join(tables[t])
        if taille + len(txt) > budget:
            reste = [f"{x[0]}.{x[1]}" for x in ordre[i:]]
            lignes.append("Autres tables (utilise describe_table) : " + ", ".join(reste))
            break
        lignes.append(txt)
        taille += len(txt)
    en_tete = f"BASE « {current_db()} » — {len(tables)} tables/vues, triées par volume. "
    if not fks:
        en_tete += "Aucune clé étrangère déclarée : déduis les jointures des noms de colonnes communs. "
    return en_tete + "\n" + "\n".join(lignes)
