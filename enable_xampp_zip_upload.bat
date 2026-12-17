@echo off
setlocal EnableExtensions EnableDelayedExpansion
title Garment ERP - Enable XAMPP ZIP Extension ^& Large Upload Limits

echo ============================================================================
echo   Garment ERP - Enable XAMPP ZIP Support ^& Upload Limits
echo ============================================================================
echo.

:: 1. Auto-detect XAMPP directory (or accept optional path argument %~1)
set "XAMPP_DIR=%~1"
set "SCRIPT_DIR=%~dp0"

for %%I in ("%SCRIPT_DIR%..") do set "PARENT1=%%~fI"
for %%I in ("%SCRIPT_DIR%..\..") do set "PARENT2=%%~fI"

if not defined XAMPP_DIR if exist "%PARENT1%\php\php.ini" set "XAMPP_DIR=%PARENT1%"
if not defined XAMPP_DIR if exist "%PARENT2%\php\php.ini" set "XAMPP_DIR=%PARENT2%"
if not defined XAMPP_DIR if exist "C:\xampp\php\php.ini" set "XAMPP_DIR=C:\xampp"
if not defined XAMPP_DIR if exist "D:\xampp\php\php.ini" set "XAMPP_DIR=D:\xampp"
if not defined XAMPP_DIR if exist "E:\xampp\php\php.ini" set "XAMPP_DIR=E:\xampp"
if not defined XAMPP_DIR if exist "C:\Program Files\xampp\php\php.ini" set "XAMPP_DIR=C:\Program Files\xampp"

if not defined XAMPP_DIR (
    echo [!] XAMPP folder automatically detect nhi ho saka.
    set /p "XAMPP_DIR=Please enter your XAMPP installation path (e.g. C:\xampp): "
)

if "%XAMPP_DIR:~-1%"=="\" set "XAMPP_DIR=%XAMPP_DIR:~0,-1%"

set "PHP_INI=%XAMPP_DIR%\php\php.ini"
set "PHP_EXE=%XAMPP_DIR%\php\php.exe"

if not exist "%PHP_INI%" (
    echo.
    echo [ERROR] php.ini not found at: "%PHP_INI%"
    echo Please verify your XAMPP installation path and run again.
    echo.
    if "%~1"=="" pause
    exit /b 1
)

echo [OK] Found XAMPP   : "%XAMPP_DIR%"
echo [OK] Target php.ini: "%PHP_INI%"
echo.

:: 2. Create timestamped backup of php.ini
for /f %%T in ('powershell -NoProfile -Command "Get-Date -Format yyyyMMdd_HHmmss"') do set "TS=%%T"
set "BACKUP_INI=%PHP_INI%.bak_%TS%"
copy /Y "%PHP_INI%" "%BACKUP_INI%" >nul
if errorlevel 1 (
    echo [ERROR] Could not create backup of php.ini. Try right-clicking ^-> Run as Administrator.
    if "%~1"=="" pause
    exit /b 1
)
echo [OK] Backup created: "%BACKUP_INI%"

:: 3. Update php.ini safely using PowerShell via env variable (handles CRLF & commented lines cleanly)
set "TARGET_PHP_INI=%PHP_INI%"
powershell -NoProfile -ExecutionPolicy Bypass -Command ^
    "$iniPath = $env:TARGET_PHP_INI;" ^
    "$content = [System.IO.File]::ReadAllText($iniPath);" ^
    "$nl = if ($content.Contains(\"`r`n\")) { \"`r`n\" } else { \"`n\" };" ^
    "function Set-IniVal([string]$txt, [string]$key, [string]$val, [string]$nl) {" ^
    "  $rx = '(?m)^[ \t]*;?[ \t]*' + [regex]::Escape($key) + '[ \t]*=[^\r\n]*';" ^
    "  if ($txt -match $rx) {" ^
    "    return [regex]::Replace($txt, $rx, \"$key=$val\", 1);" ^
    "  }" ^
    "  return ($txt.TrimEnd() + $nl + \"$key=$val\" + $nl);" ^
    "}" ^
    "$zipRx = '(?m)^[ \t]*;?[ \t]*extension[ \t]*=[ \t]*(?:php_)?zip(?:\.dll)?[ \t]*\r?$';" ^
    "if ($content -match $zipRx) {" ^
    "  $script:zipReplaced = $false;" ^
    "  $content = [regex]::Replace($content, $zipRx, { param($m) if (-not $script:zipReplaced) { $script:zipReplaced = $true; 'extension=zip' } else { '' } });" ^
    "} else {" ^
    "  $content = $content.TrimEnd() + $nl + 'extension=zip' + $nl;" ^
    "}" ^
    "$content = Set-IniVal $content 'file_uploads' 'On' $nl;" ^
    "$content = Set-IniVal $content 'upload_max_filesize' '256M' $nl;" ^
    "$content = Set-IniVal $content 'post_max_size' '256M' $nl;" ^
    "$content = Set-IniVal $content 'max_file_uploads' '500' $nl;" ^
    "$content = Set-IniVal $content 'max_execution_time' '300' $nl;" ^
    "$content = Set-IniVal $content 'max_input_time' '300' $nl;" ^
    "$content = Set-IniVal $content 'memory_limit' '512M' $nl;" ^
    "[System.IO.File]::WriteAllText($iniPath, $content, [System.Text.UTF8Encoding]::new($false));"

if errorlevel 1 (
    echo [ERROR] Failed to update php.ini. Restoring backup...
    copy /Y "%BACKUP_INI%" "%PHP_INI%" >nul
    if "%~1"=="" pause
    exit /b 1
)

echo [OK] Enabled extension=zip
echo [OK] Set file_uploads=On, upload_max_filesize=256M, post_max_size=256M
echo [OK] Set max_file_uploads=500, max_execution_time=300, memory_limit=512M
echo.

:: 4. Verify ZipArchive works in PHP (using updated php.ini)
if exist "%PHP_EXE%" (
    "%PHP_EXE%" -c "%PHP_INI%" -r "if (class_exists('ZipArchive')) { echo '[OK] Verified: PHP ZipArchive class is ACTIVE.' . PHP_EOL; exit(0); } else { echo '[WARN] ZipArchive still not loaded! Check php_zip.dll in php/ext.' . PHP_EOL; exit(1); }"
    echo.
)

:: 5. Restart Apache automatically if installed as Windows service (only when running against real XAMPP)
if "%~1"=="" (
    sc query Apache2.4 >nul 2>&1
    if !errorlevel!==0 (
        echo [*] Restarting Apache2.4 Windows service...
        net stop Apache2.4 >nul 2>&1
        net start Apache2.4 >nul 2>&1
        if !errorlevel!==0 (
            echo [OK] Apache2.4 service restarted successfully!
            goto :done
        )
    )
)

echo ============================================================================
echo   IMPORTANT STEP: Restart Apache in XAMPP Control Panel!
echo   1. Open XAMPP Control Panel
echo   2. Click [Stop] next to Apache
echo   3. Click [Start] next to Apache
echo   Us k baad System Update / ZIP upload bina kisi error k kaam kry ga!
echo ============================================================================

:done
echo.
if "%~1"=="" pause
exit /b 0
