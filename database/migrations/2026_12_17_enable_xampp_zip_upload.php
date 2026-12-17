<?php
/**
 * One-Time Migration: Run enable_xampp_zip_upload.bat on Windows XAMPP
 * Executed automatically by migrate.php / System Update Manager ONCE and locked in `system_migrations`.
 */

if (PHP_OS_FAMILY !== 'Windows') {
    return 'Skipped: enable_xampp_zip_upload.bat is only required on Windows XAMPP.';
}

$appRoot = dirname(__DIR__, 2);
$batPath = $appRoot . DIRECTORY_SEPARATOR . 'enable_xampp_zip_upload.bat';
if (!is_file($batPath)) {
    throw new RuntimeException('enable_xampp_zip_upload.bat not found in application root.');
}

// Detect active XAMPP directory cleanly (works under Apache mod_php as well as CLI php.exe)
$xamppDir = '';
$loadedIni = php_ini_loaded_file();
if (is_string($loadedIni) && $loadedIni !== '' && is_file($loadedIni)) {
    $iniDir = dirname($loadedIni);
    if (strtolower(basename($iniDir)) === 'php') {
        $xamppDir = dirname($iniDir);
    }
}
if ($xamppDir === '' && defined('PHP_BINARY')) {
    $binParent = dirname(dirname(PHP_BINARY));
    if (is_file($binParent . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.ini')) {
        $xamppDir = $binParent;
    }
}
if ($xamppDir === '') {
    foreach ([dirname($appRoot, 2), dirname($appRoot), 'C:\\xampp', 'D:\\xampp', 'E:\\xampp'] as $cand) {
        if (is_file($cand . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.ini')) {
            $xamppDir = $cand;
            break;
        }
    }
}
if ($xamppDir === '') {
    throw new RuntimeException('Could not auto-detect XAMPP directory containing php/php.ini.');
}

if (!function_exists('exec')) {
    throw new RuntimeException('PHP exec() function is disabled; please run enable_xampp_zip_upload.bat manually.');
}

$cmd = 'cmd /C ""' . $batPath . '" "' . $xamppDir . '"" 2>&1';
$output = [];
$exitCode = 0;
@exec($cmd, $output, $exitCode);

if ($exitCode !== 0) {
    $tail = implode(' | ', array_slice($output, -4));
    throw new RuntimeException("enable_xampp_zip_upload.bat exited with code $exitCode" . ($tail !== '' ? ": $tail" : ''));
}

return "One-time XAMPP setup completed via enable_xampp_zip_upload.bat on \"$xamppDir\" (extension=zip, upload_max_filesize=256M, post_max_size=256M, max_file_uploads=500). Please restart Apache once in XAMPP Control Panel.";
