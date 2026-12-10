@echo off
cd /d "%~dp0"
echo Demarrage du serveur AvivaRide sur http://127.0.0.1:8000 ...
"C:\xampp\php\php.exe" -S 127.0.0.1:8000 -t public public\router.php
pause
