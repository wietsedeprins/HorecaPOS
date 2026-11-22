@echo off
rem HorecaPOS print-bridge starten (Windows). Zet dit bestand in dezelfde map als print-bridge.php.
rem Pas het pad naar php.exe aan als PHP niet in C:\php staat.
cd /d "%~dp0"
"C:\php\php.exe" print-bridge.php start
