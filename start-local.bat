@echo off
chcp 65001 >nul
cd /d "%~dp0"

set "PHP_EXE="
where php >nul 2>nul
if %errorlevel%==0 (
    set "PHP_EXE=php"
) else (
    for /f "delims=" %%i in ('dir /b /s "%LOCALAPPDATA%\Microsoft\WinGet\Packages\PHP.PHP.8.3*\php.exe" 2^>nul') do set "PHP_EXE=%%i"
)

if "%PHP_EXE%"=="" (
    echo [Ошибка] PHP 8.3 не найден. Установите через: winget install PHP.PHP.8.3
    pause
    exit /b 1
)

echo Запуск локального веб-дашборда СКУД...
echo Откройте в браузере: http://127.0.0.1:8080
echo Логин по умолчанию: admin / admin123
echo Для остановки нажмите Ctrl+C
echo.
start "" http://127.0.0.1:8080
"%PHP_EXE%" -S 127.0.0.1:8080 -t public
