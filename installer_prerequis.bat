@echo off
rem A lancer une seule fois sur une nouvelle machine Windows (droits administrateur demandes).
cd /d "%~dp0prerequis"
echo [1/2] Visual C++ Redistributable...
start /wait "" "vc_redist.x64.exe" /install /passive /norestart
echo [2/2] ODBC Driver 18 for SQL Server...
start /wait "" msiexec /i "%~dp0prerequis\msodbcsql18_x64.msi"
echo Termine. Vous pouvez lancer lancer.bat.
pause
