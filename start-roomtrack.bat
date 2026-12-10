@echo off
setlocal
cd /d "%~dp0"
set "PHP_EXE=C:\xampp\php\php.exe"
if not exist "%PHP_EXE%" (
  echo Could not find PHP at %PHP_EXE%.
  echo Install XAMPP or update the PHP path in this launcher.
  pause
  exit /b 1
)
"%PHP_EXE%" -r "require 'config.php'; roomtrack_db(); echo 'MySQL connection ready.';"
if errorlevel 1 (
  echo.
  echo Start MySQL in the XAMPP Control Panel and import schema.sql in phpMyAdmin first.
  pause
  exit /b 1
)
set "PORT=4173"
:check_port
netstat -ano -p tcp | findstr /r /c:":%PORT% .*LISTENING" >nul
if errorlevel 1 goto start_server
set /a PORT+=1
if %PORT% GTR 4190 (
  echo No free RoomTrack port was found between 4173 and 4190.
  pause
  exit /b 1
)
goto check_port
:start_server
echo.
echo RoomTrack PHP is running at http://127.0.0.1:%PORT%/
echo Keep this window open while using RoomTrack.
echo Press Ctrl+C here to stop the server.
echo.
"%PHP_EXE%" -S 127.0.0.1:%PORT% router.php
pause
