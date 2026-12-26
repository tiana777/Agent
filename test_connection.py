"""Étape 1 : tester la base SANS le LLM.   python test_connection.py"""
import db

print("Chaîne de connexion (sans mot de passe) :", db.connection_string().split("PWD=")[0])
r = db.run_select("SELECT @@SERVERNAME AS serveur, DB_NAME() AS base, @@VERSION AS version")
print(r if "erreur" in r else f"OK -> {r['lignes'][0][0]} / {r['lignes'][0][1]}")

print("\nTests du garde-fou (tous doivent être REFUSÉS) :")
for sql in ["DELETE FROM commandes", "SELECT 1; DROP TABLE x", "SELECT * INTO copie FROM commandes",
            "EXEC sp_who", "SELECT 1 -- commentaire", "UPDATE t SET a=1"]:
    res = db.run_select(sql)
    print(("  refusée  " if "refusée" in str(res.get("erreur", "")) else "  !! ACCEPTÉE !! "), sql)

t = db.list_tables()
print(f"\nTables visibles : {len(t.get('lignes', []))}")
