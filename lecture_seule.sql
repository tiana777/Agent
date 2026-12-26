-- Recommandé : un compte SQL qui NE PEUT QUE LIRE (défense en profondeur, en plus du garde-fou Python).
-- À exécuter une fois, en administrateur, dans SSMS / sqlcmd.  Choisissez vous-même le mot de passe.
USE master;
CREATE LOGIN agent_lecture WITH PASSWORD = '<A_CHOISIR>', CHECK_POLICY = ON;
USE POS;
CREATE USER agent_lecture FOR LOGIN agent_lecture;
ALTER ROLE db_datareader ADD MEMBER agent_lecture;      -- lecture de toutes les tables
DENY INSERT, UPDATE, DELETE, ALTER, EXECUTE TO agent_lecture;
-- Puis dans .env :  DB_TRUSTED=0  DB_USER=agent_lecture  DB_PASSWORD=<le mot de passe>
