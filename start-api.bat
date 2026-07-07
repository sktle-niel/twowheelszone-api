@echo off
title TWO WHEELS ZONE API - localhost:8001
cd /d "%~dp0"
echo ================================================
echo   TWO WHEELS ZONE API
echo   http://localhost:8001
echo ================================================
echo Keep this window OPEN while developing.
echo Make sure Laragon (MySQL) is running too.
echo Press Ctrl+C to stop.
echo.
php -S localhost:8001 -t public
pause
