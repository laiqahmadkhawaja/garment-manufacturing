<?php
/**
 * Garment Manufacturing ERP - System Update & Migration Manager
 * Allows Super Admins to upload a ZIP package, select a project folder,
 * or scan a server folder path, preview new/changed files and DB migrations,
 * and apply updates safely after confirmation with automatic file backups.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_role('super_admin');

$pageTitle = 'System Update & Migration Manager';
$activeNav = 'system_update';
$db = get_db();

$appRoot = realpath(__DIR__ . '/../../') ?: dirname(__DIR__, 2);
$stagingBase = $appRoot . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'update_staging';
$backupBase = $appRoot . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'update_backups';

// =========================================================================
// HELPER FUNCTIONS
// =========================================================================
function su_rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    if ($items === false) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            su_rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

// Clean up abandoned staging folders older than 6 hours
if (is_dir($stagingBase)) {
    foreach (scandir($stagingBase) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $p = $stagingBase . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($p) && (time() - @filemtime($p)) > 21600) {
            su_rrmdir($p);
        }
    }
}

function su_normalize_rel_path(string $path): ?string {
    if (strpos($path, "\0") !== false) return null;
    $path = str_replace('\\', '/', trim($path));
    $path = ltrim($path, '/');
    if ($path === '') return null;

    $parts = explode('/', $path);
    $clean = [];
    foreach ($parts as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') return null; // Block traversal
        $clean[] = $seg;
    }
    if (empty($clean)) return null;
    return implode('/', $clean);
}

function su_is_excluded(string $relPath): bool {
    $low = strtolower($relPath);
    $excludedPrefixes = [
        '.git/', '.planning/', '.vscode/', '.idea/', 'node_modules/',
        'backups/', 'uploads/', 'vendor/', '__macosx/', 'keygen/'
    ];
    foreach ($excludedPrefixes as $pref) {
        if (str_starts_with($low, $pref) || strpos($low, '/' . $pref) !== false) return true;
    }
    $base = strtolower(basename($relPath));
    if (in_array($base, ['.ds_store', 'thumbs.db', 'error.log', 'garment.zip', '.gitattributes', '.meta.json', 'keygen.php', 'license.key'], true)) {
        return true;
    }
    return false;
}

function su_is_text_file(string $relPath): bool {
    $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
    $base = strtolower(basename($relPath));
    if ($base === '.htaccess' || $base === '.gitignore') return true;
    return in_array($ext, [
        'php', 'css', 'js', 'sql', 'html', 'htm', 'json', 'md', 'txt',
        'xml', 'yml', 'yaml', 'ini', 'csv', 'svg'
    ], true);
}

function su_content_hash(string $filePath, string $relPath): string {
    if (su_is_text_file($relPath)) {
        $raw = @file_get_contents($filePath);
        if ($raw === false) return '';
        $norm = str_replace(["\r\n", "\r"], "\n", $raw);
        return hash('sha256', $norm);
    }
    return hash_file('sha256', $filePath) ?: '';
}

function su_collect_files(string $baseDir): array {
    $files = [];
    if (!is_dir($baseDir)) return $files;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $fi) {
        if ($fi->isDir() || $fi->isLink()) continue;
        $full = $fi->getPathname();
        $rel = substr($full, strlen(rtrim($baseDir, '/\\')) + 1);
        $norm = su_normalize_rel_path($rel);
        if ($norm === null) continue;
        $files[$norm] = $full;
    }
    return $files;
}

/**
 * If all non-junk files sit under one single top-level wrapper folder
 * (e.g., Garment-main/ or Garment/) containing project markers, strip it.
 */
function su_detect_wrapper_prefix(array $rawFiles): string {
    if (empty($rawFiles)) return '';
    $firstSegments = [];
    foreach (array_keys($rawFiles) as $rel) {
        $seg = explode('/', $rel, 2)[0];
        if (in_array(strtolower($seg), ['.ds_store', 'thumbs.db', '__macosx', '.meta.json'], true)) continue;
        $firstSegments[$seg] = true;
    }
    if (count($firstSegments) !== 1) return '';
    $top = (string)array_key_first($firstSegments);
    $markers = ['index.php', 'login.php', 'migrate.php', 'config/', 'modules/', 'includes/', 'assets/'];
    foreach (array_keys($rawFiles) as $rel) {
        if (!str_starts_with($rel, $top . '/')) continue;
        $sub = substr($rel, strlen($top) + 1);
        foreach ($markers as $m) {
            if ($sub === $m || str_starts_with($sub, $m)) {
                return $top . '/';
            }
        }
    }
    return '';
}

function su_scan_stage(string $stageDir, string $appRoot): array {
    $rawFiles = su_collect_files($stageDir);
    $wrapper = su_detect_wrapper_prefix($rawFiles);

    $newFiles = [];
    $modifiedFiles = [];
    $unchangedCount = 0;
    $excludedCount = 0;
    $migrationFiles = [];

    foreach ($rawFiles as $rawRel => $srcPath) {
        if (str_starts_with($rawRel, '__MACOSX/')) {
            $excludedCount++;
            continue;
        }
        $rel = ($wrapper !== '' && str_starts_with($rawRel, $wrapper))
            ? substr($rawRel, strlen($wrapper))
            : $rawRel;
        $rel = su_normalize_rel_path($rel);
        if ($rel === null || su_is_excluded($rel)) {
            $excludedCount++;
            continue;
        }

        $destPath = $appRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $size = (int)@filesize($srcPath);
        $isConfig = ($rel === 'config/config.php');
        $isMigration = in_array($rel, ['migrate.php', 'database/migrate_schema.php', 'database/schema.sql'], true)
            || (str_starts_with($rel, 'database/migrations/') && str_ends_with(strtolower($rel), '.php'))
            || (str_starts_with($rel, 'database/') && str_ends_with(strtolower($rel), '.sql'));

        if (!file_exists($destPath)) {
            $newFiles[$rel] = [
                'rel' => $rel,
                'raw_rel' => $rawRel,
                'src' => $srcPath,
                'size' => $size,
                'is_text' => su_is_text_file($rel),
                'is_config' => $isConfig,
                'is_migration' => $isMigration,
            ];
            if ($isMigration) $migrationFiles[] = $rel;
        } else {
            $srcHash = su_content_hash($srcPath, $rel);
            $dstHash = su_content_hash($destPath, $rel);
            if ($srcHash !== $dstHash) {
                $modifiedFiles[$rel] = [
                    'rel' => $rel,
                    'raw_rel' => $rawRel,
                    'src' => $srcPath,
                    'dest' => $destPath,
                    'size' => $size,
                    'old_size' => (int)@filesize($destPath),
                    'is_text' => su_is_text_file($rel),
                    'is_config' => $isConfig,
                    'is_migration' => $isMigration,
                ];
                if ($isMigration) $migrationFiles[] = $rel;
            } else {
                $unchangedCount++;
            }
        }
    }

    ksort($newFiles);
    ksort($modifiedFiles);

    return [
        'wrapper' => $wrapper,
        'new' => $newFiles,
        'modified' => $modifiedFiles,
        'unchanged_count' => $unchangedCount,
        'excluded_count' => $excludedCount,
        'migration_files' => array_values(array_unique($migrationFiles)),
    ];
}

function su_preserve_db_credentials(string $incomingContent, string $liveConfigPath): string {
    if (!is_file($liveConfigPath)) return $incomingContent;
    $liveContent = @file_get_contents($liveConfigPath);
    if ($liveContent === false) return $incomingContent;

    $keys = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'];
    foreach ($keys as $key) {
        $pattern = "/^\\s*(?:if\\s*\\(\\s*!defined\\(\\s*['\"]" . $key . "['\"]\\s*\\)\\s*\\)\\s*)?define\\(\\s*['\"]" . $key . "['\"]\\s*,.*?\\);.*$/m";
        if (preg_match($pattern, $liveContent, $liveMatch) && preg_match($pattern, $incomingContent)) {
            $safeReplacement = str_replace(['\\', '$'], ['\\\\', '\\$'], $liveMatch[0]);
            $incomingContent = preg_replace($pattern, $safeReplacement, $incomingContent, 1) ?? $incomingContent;
        }
    }
    return $incomingContent;
}

function su_build_line_diff(string $oldText, string $newText, int $maxLines = 220): array {
    $oldLines = explode("\n", str_replace(["\r\n", "\r"], "\n", $oldText));
    $newLines = explode("\n", str_replace(["\r\n", "\r"], "\n", $newText));

    $oldSet = array_flip($oldLines);
    $newSet = array_flip($newLines);
    $diff = [];
    $added = 0;
    $removed = 0;

    // Simple LCS/line-index diff capped cleanly for large files
    $n = count($oldLines);
    $m = count($newLines);
    if ($n * $m <= 160000) {
        // Compute Myers/DP LCS on reasonably sized files
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $dp[$i][$j] = ($oldLines[$i] === $newLines[$j])
                    ? ($dp[$i + 1][$j + 1] + 1)
                    : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }
        $i = 0;
        $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $oldLines[$i] === $newLines[$j]) {
                $i++;
                $j++;
            } elseif ($j < $m && ($i === $n || $dp[$i][$j + 1] >= $dp[$i + 1][$j])) {
                $added++;
                if (count($diff) < $maxLines) $diff[] = ['type' => 'add', 'line' => $j + 1, 'text' => $newLines[$j]];
                $j++;
            } else {
                $removed++;
                if (count($diff) < $maxLines) $diff[] = ['type' => 'del', 'line' => $i + 1, 'text' => $oldLines[$i]];
                $i++;
            }
        }
    } else {
        foreach ($oldLines as $idx => $l) {
            if (!isset($newSet[$l])) {
                $removed++;
                if (count($diff) < $maxLines) $diff[] = ['type' => 'del', 'line' => $idx + 1, 'text' => $l];
            }
        }
        foreach ($newLines as $idx => $l) {
            if (!isset($oldSet[$l])) {
                $added++;
                if (count($diff) < $maxLines) $diff[] = ['type' => 'add', 'line' => $idx + 1, 'text' => $l];
            }
        }
    }

    return [
        'added' => $added,
        'removed' => $removed,
        'truncated' => ($added + $removed) > $maxLines,
        'lines' => $diff,
    ];
}

function su_valid_token(string $token): bool {
    return (bool)preg_match('/^upd_[a-f0-9]{16}$/', $token);
}

// =========================================================================
// AJAX ENDPOINTS (FOLDER CHUNK STAGING + DIFF PREVIEW)
// =========================================================================
$reqAction = $_REQUEST['action'] ?? '';

if ($reqAction === 'preview_diff') {
    $token = trim($_GET['stage'] ?? '');
    $rel = su_normalize_rel_path($_GET['file'] ?? '');
    if (!su_valid_token($token) || $rel === null) {
        json_response(['status' => 'error', 'message' => 'Invalid stage token or file path.'], 400);
    }
    $stageDir = $stagingBase . DIRECTORY_SEPARATOR . $token;
    $scan = su_scan_stage($stageDir, $appRoot);
    $item = $scan['modified'][$rel] ?? $scan['new'][$rel] ?? null;
    if (!$item) {
        json_response(['status' => 'error', 'message' => 'File not found in staged package.'], 404);
    }
    if (!$item['is_text']) {
        json_response([
            'status' => 'success',
            'is_text' => false,
            'message' => 'Binary file (' . number_format($item['size'] / 1024, 1) . ' KB). Diff preview is available for text/code files only.'
        ]);
    }
    $newText = @file_get_contents($item['src']) ?: '';
    $oldText = isset($item['dest']) && is_file($item['dest']) ? (@file_get_contents($item['dest']) ?: '') : '';
    $diff = su_build_line_diff($oldText, $newText);
    json_response([
        'status' => 'success',
        'is_text' => true,
        'is_new' => !isset($item['dest']),
        'file' => $rel,
        'diff' => $diff
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $reqAction === 'stage_folder_chunk') {
    $token = trim($_POST['token'] ?? '');
    $csrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verify_csrf($csrf)) {
        json_response(['status' => 'error', 'message' => 'Security token expired. Refresh and try again.'], 403);
    }
    if ($token === '') {
        $token = 'upd_' . bin2hex(random_bytes(8));
    } elseif (!su_valid_token($token)) {
        json_response(['status' => 'error', 'message' => 'Invalid staging token.'], 400);
    }

    $stageDir = $stagingBase . DIRECTORY_SEPARATOR . $token;
    if (!is_dir($stageDir) && !@mkdir($stageDir, 0775, true)) {
        json_response(['status' => 'error', 'message' => 'Failed to create staging directory under backups/.'], 500);
    }

    $relPaths = $_POST['relative_paths'] ?? [];
    $uploaded = $_FILES['folder_files'] ?? null;
    if (!is_array($relPaths) || !$uploaded || !is_array($uploaded['tmp_name'] ?? null)) {
        json_response(['status' => 'error', 'message' => 'No folder files received in chunk.'], 400);
    }

    $saved = 0;
    foreach ($uploaded['tmp_name'] as $idx => $tmpName) {
        if (($uploaded['error'][$idx] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($tmpName)) {
            continue;
        }
        $rel = su_normalize_rel_path((string)($relPaths[$idx] ?? ($uploaded['name'][$idx] ?? '')));
        if ($rel === null || su_is_excluded($rel)) {
            continue;
        }
        $dest = $stageDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $destDir = dirname($dest);
        if (!is_dir($destDir)) @mkdir($destDir, 0775, true);
        if (@move_uploaded_file($tmpName, $dest)) {
            $saved++;
        }
    }

    @file_put_contents($stageDir . DIRECTORY_SEPARATOR . '.meta.json', json_encode([
        'source_type' => 'folder_upload',
        'source_label' => trim($_POST['folder_label'] ?? 'Uploaded Folder'),
        'created_at' => date('Y-m-d H:i:s'),
    ]));

    json_response(['status' => 'success', 'token' => $token, 'saved' => $saved]);
}

// =========================================================================
// MAIN POST ACTIONS (ZIP STAGE, SERVER PATH STAGE, CANCEL, APPLY UPDATE)
// =========================================================================
$stageToken = trim($_GET['stage'] ?? '');
$applyReport = null;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';

    // 1. Stage uploaded ZIP file
    if ($action === 'upload_zip') {
        $file = $_FILES['update_zip'] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errCode = $file['error'] ?? -1;
            $error = "Please select a valid .zip file (Upload error code: $errCode).";
        } elseif (!class_exists('ZipArchive')) {
            $error = 'PHP ZipArchive extension is not enabled on this server. Use the Folder upload or Server Folder Path option.';
        } else {
            $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
            if ($ext !== 'zip') {
                $error = 'Only .zip archives are supported here.';
            } else {
                $token = 'upd_' . bin2hex(random_bytes(8));
                $stageDir = $stagingBase . DIRECTORY_SEPARATOR . $token;
                if (!is_dir($stageDir) && !@mkdir($stageDir, 0775, true)) {
                    $error = 'Unable to create staging directory under backups/. Check folder permissions.';
                } else {
                    $zip = new ZipArchive();
                    if ($zip->open($file['tmp_name']) !== true) {
                        su_rrmdir($stageDir);
                        $error = 'Failed to open ZIP archive. Ensure the file is a valid ZIP.';
                    } else {
                        for ($i = 0; $i < $zip->numFiles; $i++) {
                            $entryName = $zip->getNameIndex($i);
                            if ($entryName === false || str_ends_with($entryName, '/')) continue;
                            $rel = su_normalize_rel_path($entryName);
                            if ($rel === null || su_is_excluded($rel)) continue;
                            $dest = $stageDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                            $destDir = dirname($dest);
                            if (!is_dir($destDir)) @mkdir($destDir, 0775, true);
                            $stream = $zip->getStream($entryName);
                            if ($stream !== false) {
                                $out = @fopen($dest, 'wb');
                                if ($out !== false) {
                                    stream_copy_to_stream($stream, $out);
                                    fclose($out);
                                }
                                fclose($stream);
                            }
                        }
                        $zip->close();
                        @file_put_contents($stageDir . DIRECTORY_SEPARATOR . '.meta.json', json_encode([
                            'source_type' => 'zip',
                            'source_label' => basename((string)$file['name']),
                            'created_at' => date('Y-m-d H:i:s'),
                        ]));
                        redirect('modules/settings/system_update.php?stage=' . urlencode($token), 'Package scanned! Review new & modified files below before confirming.');
                    }
                }
            }
        }
    }

    // 2. Stage local/server folder path
    if ($action === 'scan_server_folder') {
        $srcFolder = trim($_POST['server_folder_path'] ?? '');
        $realSrc = $srcFolder !== '' ? realpath($srcFolder) : false;
        if (!$realSrc || !is_dir($realSrc)) {
            $error = 'The specified folder path does not exist or is not readable on this server.';
        } elseif ($realSrc === $appRoot) {
            $error = 'Source folder cannot be the live application root itself.';
        } else {
            $token = 'upd_' . bin2hex(random_bytes(8));
            $stageDir = $stagingBase . DIRECTORY_SEPARATOR . $token;
            if (!is_dir($stageDir) && !@mkdir($stageDir, 0775, true)) {
                $error = 'Unable to create staging directory under backups/.';
            } else {
                $files = su_collect_files($realSrc);
                foreach ($files as $rel => $fullPath) {
                    if (su_is_excluded($rel)) continue;
                    $dest = $stageDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                    $destDir = dirname($dest);
                    if (!is_dir($destDir)) @mkdir($destDir, 0775, true);
                    @copy($fullPath, $dest);
                }
                @file_put_contents($stageDir . DIRECTORY_SEPARATOR . '.meta.json', json_encode([
                    'source_type' => 'server_folder',
                    'source_label' => $realSrc,
                    'created_at' => date('Y-m-d H:i:s'),
                ]));
                redirect('modules/settings/system_update.php?stage=' . urlencode($token), 'Folder scanned! Review new & modified files below before confirming.');
            }
        }
    }

    // 3. Cancel & discard staged update
    if ($action === 'cancel_stage') {
        $token = trim($_POST['stage_token'] ?? '');
        if (su_valid_token($token)) {
            su_rrmdir($stagingBase . DIRECTORY_SEPARATOR . $token);
        }
        redirect('modules/settings/system_update.php', 'Staged update discarded. No live files or database changes were made.', 'info');
    }

    // 4. Confirm & Apply Selected Updates + Run Migrations
    if ($action === 'apply_update') {
        $token = trim($_POST['stage_token'] ?? '');
        $selectedFiles = $_POST['selected_files'] ?? [];
        $preserveConfigDb = !empty($_POST['preserve_config_db']);
        $runMigrations = !empty($_POST['run_migrations']);

        if (!su_valid_token($token)) {
            $error = 'Invalid staging token.';
        } else {
            $stageDir = $stagingBase . DIRECTORY_SEPARATOR . $token;
            if (!is_dir($stageDir)) {
                $error = 'Staged package has expired or was already applied. Please upload/scan again.';
            } else {
                $scan = su_scan_stage($stageDir, $appRoot);
                $allowedMap = $scan['new'] + $scan['modified'];
                $toApply = [];
                if (is_array($selectedFiles)) {
                    foreach ($selectedFiles as $f) {
                        $norm = su_normalize_rel_path((string)$f);
                        if ($norm !== null && isset($allowedMap[$norm])) {
                            $toApply[$norm] = $allowedMap[$norm];
                        }
                    }
                }

                if (empty($toApply) && !$runMigrations) {
                    $error = 'No files or database migrations were selected to apply.';
                    $stageToken = $token;
                } else {
                    $backupTag = 'update_' . date('Y-m-d_His');
                    $thisBackupDir = $backupBase . DIRECTORY_SEPARATOR . $backupTag;
                    $addedList = [];
                    $updatedList = [];
                    $failedList = [];
                    $backedUpCount = 0;

                    foreach ($toApply as $rel => $info) {
                        $destPath = $appRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                        $destDir = dirname($destPath);
                        if (!is_dir($destDir) && !@mkdir($destDir, 0775, true)) {
                            $failedList[] = "$rel (Could not create directory)";
                            continue;
                        }

                        $isOverwrite = file_exists($destPath);
                        if ($isOverwrite) {
                            $bkPath = $thisBackupDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                            $bkDir = dirname($bkPath);
                            if (!is_dir($bkDir)) @mkdir($bkDir, 0775, true);
                            if (@copy($destPath, $bkPath)) {
                                $backedUpCount++;
                            }
                        }

                        $written = false;
                        if ($rel === 'config/config.php' && $preserveConfigDb && $isOverwrite) {
                            $incoming = @file_get_contents($info['src']);
                            if ($incoming !== false) {
                                $merged = su_preserve_db_credentials($incoming, $destPath);
                                $written = (@file_put_contents($destPath, $merged) !== false);
                            }
                        } else {
                            $written = @copy($info['src'], $destPath);
                        }

                        if ($written) {
                            if ($isOverwrite) $updatedList[] = $rel;
                            else $addedList[] = $rel;
                        } else {
                            $failedList[] = "$rel (Write permission denied)";
                        }
                    }

                    // Run Database Migrations if requested
                    $migrationLogs = [];
                    $migrationElapsed = 0;
                    $migrationError = '';
                    if ($runMigrations) {
                        $migrateFile = $appRoot . DIRECTORY_SEPARATOR . 'migrate.php';
                        if (is_file($migrateFile)) {
                            try {
                                $runEmbeddedMigration = static function (string $path): array {
                                    $MIGRATE_EMBEDDED = true;
                                    $results = [];
                                    ob_start();
                                    $ret = include $path;
                                    ob_end_clean();
                                    if (is_array($ret) && isset($ret['results'])) {
                                        return $ret;
                                    }
                                    return ['results' => $results, 'elapsed_ms' => 0];
                                };
                                $migRes = $runEmbeddedMigration($migrateFile);
                                $migrationLogs = $migRes['results'] ?? [];
                                $migrationElapsed = $migRes['elapsed_ms'] ?? 0;
                            } catch (Throwable $e) {
                                $migrationError = $e->getMessage();
                            }
                        } else {
                            $migrationError = 'migrate.php not found in application root.';
                        }
                    }

                    // Clean up staging folder after apply
                    su_rrmdir($stageDir);

                    log_audit('SYSTEM_UPDATE', 'system', null, null, [
                        'added_count' => count($addedList),
                        'updated_count' => count($updatedList),
                        'failed_count' => count($failedList),
                        'backup_dir' => $backedUpCount > 0 ? $backupTag : null,
                        'migrations_run' => $runMigrations,
                        'migration_entries' => count($migrationLogs),
                    ]);

                    $applyReport = [
                        'added' => $addedList,
                        'updated' => $updatedList,
                        'failed' => $failedList,
                        'backup_tag' => $backedUpCount > 0 ? $backupTag : null,
                        'backed_up_count' => $backedUpCount,
                        'migrations_run' => $runMigrations,
                        'migration_logs' => $migrationLogs,
                        'migration_elapsed' => $migrationElapsed,
                        'migration_error' => $migrationError,
                    ];
                }
            }
        }
    }
}

// =========================================================================
// LOAD STAGED PACKAGE FOR PREVIEW (IF ?stage=... PRESENT)
// =========================================================================
$stagedScan = null;
$stagedMeta = null;
if ($stageToken !== '' && su_valid_token($stageToken) && $applyReport === null) {
    $stageDir = $stagingBase . DIRECTORY_SEPARATOR . $stageToken;
    if (is_dir($stageDir)) {
        $stagedScan = su_scan_stage($stageDir, $appRoot);
        $metaPath = $stageDir . DIRECTORY_SEPARATOR . '.meta.json';
        if (is_file($metaPath)) {
            $stagedMeta = json_decode((string)@file_get_contents($metaPath), true);
        }
    } else {
        $error = 'Staged update session not found or expired. Please upload or scan again.';
    }
}

// List recent update backups
$updateBackups = [];
if (is_dir($backupBase)) {
    foreach (scandir($backupBase, SCANDIR_SORT_DESCENDING) ?: [] as $dirName) {
        if ($dirName === '.' || $dirName === '..') continue;
        $full = $backupBase . DIRECTORY_SEPARATOR . $dirName;
        if (is_dir($full)) {
            $count = count(su_collect_files($full));
            $updateBackups[] = [
                'name' => $dirName,
                'files_count' => $count,
                'created_at' => @filemtime($full) ?: time()
            ];
        }
    }
}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>

    <div class="app-content">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-4">
            <div>
                <h4 class="fw-bold mb-1 text-dark">
                    <i class="bi bi-cloud-arrow-up-fill text-primary me-2"></i>System Update & Migration Manager
                </h4>
                <p class="text-muted small mb-0">Upload a ZIP package or folder, inspect new &amp; modified files, confirm updates, and run database migrations safely.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= BASE_URL ?>migrate.php" target="_blank" class="btn btn-outline-success btn-sm">
                    <i class="bi bi-database-check me-1"></i> Run Standalone DB Check
                </a>
                <a href="<?= BASE_URL ?>modules/settings/index.php" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left me-1"></i> Back to Settings
                </a>
            </div>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger py-2 small d-flex align-items-center gap-2 mb-4">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <span><?= clean($error) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($applyReport !== null): ?>
            <!-- ========================================================= -->
            <!-- STEP 3: APPLIED UPDATE & MIGRATION REPORT -->
            <!-- ========================================================= -->
            <div class="card-modern mb-4 border-success">
                <div class="card-modern-header bg-success-subtle">
                    <h6 class="fw-bold mb-0 text-success-emphasis">
                        <i class="bi bi-check-circle-fill me-2"></i>System Update Completed
                    </h6>
                    <a href="<?= BASE_URL ?>modules/settings/system_update.php" class="btn btn-sm btn-primary fw-semibold">
                        <i class="bi bi-arrow-repeat me-1"></i> Upload Another Package
                    </a>
                </div>
                <div class="card-modern-body">
                    <div class="row g-3 mb-4">
                        <div class="col-6 col-md-3">
                            <div class="p-3 rounded-3 border bg-success-subtle text-center">
                                <div class="small text-success-emphasis fw-semibold">New Files Added</div>
                                <div class="fs-3 fw-bold text-success"><?= count($applyReport['added']) ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="p-3 rounded-3 border bg-warning-subtle text-center">
                                <div class="small text-warning-emphasis fw-semibold">Files Updated</div>
                                <div class="fs-3 fw-bold text-warning-emphasis"><?= count($applyReport['updated']) ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="p-3 rounded-3 border bg-light text-center">
                                <div class="small text-muted fw-semibold">Backed Up</div>
                                <div class="fs-3 fw-bold text-dark"><?= (int)$applyReport['backed_up_count'] ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="p-3 rounded-3 border <?= empty($applyReport['failed']) ? 'bg-light' : 'bg-danger-subtle' ?> text-center">
                                <div class="small fw-semibold <?= empty($applyReport['failed']) ? 'text-muted' : 'text-danger' ?>">Failed</div>
                                <div class="fs-3 fw-bold <?= empty($applyReport['failed']) ? 'text-dark' : 'text-danger' ?>"><?= count($applyReport['failed']) ?></div>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($applyReport['backup_tag'])): ?>
                        <div class="alert alert-info py-2 small mb-3">
                            <i class="bi bi-shield-check me-1"></i>
                            Overwritten files were backed up to <code>backups/update_backups/<?= clean($applyReport['backup_tag']) ?>/</code>.
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($applyReport['failed'])): ?>
                        <div class="alert alert-danger small mb-3">
                            <strong>Failed Files:</strong>
                            <ul class="mb-0 mt-1">
                                <?php foreach ($applyReport['failed'] as $fErr): ?>
                                    <li><code><?= clean($fErr) ?></code></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($applyReport['added']) || !empty($applyReport['updated'])): ?>
                        <div class="row g-3 mb-4">
                            <?php if (!empty($applyReport['added'])): ?>
                                <div class="col-12 col-md-6">
                                    <h6 class="fw-bold small text-success mb-2">Added Files (<?= count($applyReport['added']) ?>)</h6>
                                    <div class="border rounded p-2 bg-light font-monospace small" style="max-height: 220px; overflow-y: auto;">
                                        <?php foreach ($applyReport['added'] as $p): ?>
                                            <div><span class="badge bg-success me-1">+</span><?= clean($p) ?></div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($applyReport['updated'])): ?>
                                <div class="col-12 col-md-6">
                                    <h6 class="fw-bold small text-warning-emphasis mb-2">Updated Files (<?= count($applyReport['updated']) ?>)</h6>
                                    <div class="border rounded p-2 bg-light font-monospace small" style="max-height: 220px; overflow-y: auto;">
                                        <?php foreach ($applyReport['updated'] as $p): ?>
                                            <div><span class="badge bg-warning text-dark me-1">M</span><?= clean($p) ?></div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($applyReport['migrations_run']): ?>
                        <h6 class="fw-bold text-dark mb-2">
                            <i class="bi bi-database-check text-primary me-1"></i>Database Migration Results
                            <span class="badge bg-light text-dark border ms-2"><?= $applyReport['migration_elapsed'] ?> ms</span>
                        </h6>
                        <?php if (!empty($applyReport['migration_error'])): ?>
                            <div class="alert alert-danger small"><?= clean($applyReport['migration_error']) ?></div>
                        <?php elseif (!empty($applyReport['migration_logs'])): ?>
                            <div class="table-responsive border rounded-3" style="max-height: 320px; overflow-y: auto;">
                                <table class="table table-sm table-striped align-middle mb-0" style="font-size: 0.82rem;">
                                    <thead class="table-dark sticky-top">
                                        <tr>
                                            <th>#</th>
                                            <th>Component</th>
                                            <th class="text-center">Status</th>
                                            <th>Details</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($applyReport['migration_logs'] as $idx => $ml): ?>
                                            <tr>
                                                <td><?= $idx + 1 ?></td>
                                                <td class="font-monospace fw-semibold"><?= clean($ml['title']) ?></td>
                                                <td class="text-center">
                                                    <span class="badge bg-<?= clean($ml['type']) ?>"><?= clean($ml['status']) ?></span>
                                                </td>
                                                <td><?= clean($ml['message']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif ($stagedScan !== null): ?>
            <!-- ========================================================= -->
            <!-- STEP 2: PREVIEW NEW & MODIFIED FILES + CONFIRMATION -->
            <!-- ========================================================= -->
            <?php
            $newCount = count($stagedScan['new']);
            $modCount = count($stagedScan['modified']);
            $hasDbChanges = !empty($stagedScan['migration_files']);
            $totalSelectable = $newCount + $modCount;
            ?>
            <form method="POST" action="<?= BASE_URL ?>modules/settings/system_update.php" id="applyUpdateForm">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="apply_update">
                <input type="hidden" name="stage_token" value="<?= clean($stageToken) ?>">

                <div class="card-modern mb-4">
                    <div class="card-modern-header flex-wrap gap-2">
                        <div>
                            <h6 class="fw-bold mb-0 text-dark">
                                <i class="bi bi-file-diff text-primary me-2"></i>Update Package Comparison Summary
                            </h6>
                            <div class="text-muted small">
                                Source: <strong><?= clean($stagedMeta['source_label'] ?? 'Staged Package') ?></strong>
                                <?php if (!empty($stagedScan['wrapper'])): ?>
                                    &middot; Root unwrapped from <code><?= clean($stagedScan['wrapper']) ?></code>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" id="btnSelectAllUpdateFiles">
                                <i class="bi bi-check-all me-1"></i> Select All
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="btnDeselectAllUpdateFiles">
                                <i class="bi bi-x-lg me-1"></i> Deselect All
                            </button>
                        </div>
                    </div>
                    <div class="card-modern-body">
                        <div class="row g-3 mb-4">
                            <div class="col-6 col-md-3">
                                <div class="p-3 rounded-3 border bg-success-subtle text-center">
                                    <div class="small fw-semibold text-success-emphasis">New Files</div>
                                    <div class="fs-3 fw-bold text-success"><?= $newCount ?></div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="p-3 rounded-3 border bg-warning-subtle text-center">
                                    <div class="small fw-semibold text-warning-emphasis">Changed Files</div>
                                    <div class="fs-3 fw-bold text-warning-emphasis"><?= $modCount ?></div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="p-3 rounded-3 border bg-light text-center">
                                    <div class="small fw-semibold text-muted">Unchanged (Skipped)</div>
                                    <div class="fs-3 fw-bold text-secondary"><?= (int)$stagedScan['unchanged_count'] ?></div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="p-3 rounded-3 border <?= $hasDbChanges ? 'bg-primary-subtle border-primary' : 'bg-light' ?> text-center">
                                    <div class="small fw-semibold <?= $hasDbChanges ? 'text-primary' : 'text-muted' ?>">DB / Migration Files</div>
                                    <div class="fs-3 fw-bold <?= $hasDbChanges ? 'text-primary' : 'text-secondary' ?>"><?= count($stagedScan['migration_files']) ?></div>
                                </div>
                            </div>
                        </div>

                        <?php if ($totalSelectable === 0): ?>
                            <div class="alert alert-success d-flex align-items-center gap-2 mb-3">
                                <i class="bi bi-check-circle-fill fs-5"></i>
                                <span>All files in this package match the live system! You can still run database migrations below if needed, or discard this stage.</span>
                            </div>
                        <?php else: ?>
                            <!-- New Files Table -->
                            <?php if ($newCount > 0): ?>
                                <h6 class="fw-bold text-success mb-2">
                                    <i class="bi bi-file-earmark-plus-fill me-1"></i> New Files to Add (<?= $newCount ?>)
                                </h6>
                                <div class="table-responsive border rounded-3 mb-4" style="max-height: 280px; overflow-y: auto;">
                                    <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.84rem;">
                                        <thead class="table-light sticky-top">
                                            <tr>
                                                <th style="width: 38px;" class="text-center">Apply</th>
                                                <th>File Path</th>
                                                <th class="text-end" style="width: 100px;">Size</th>
                                                <th class="text-end" style="width: 110px;">Inspect</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($stagedScan['new'] as $f): ?>
                                                <tr>
                                                    <td class="text-center">
                                                        <input type="checkbox" class="form-check-input chk-update-file" name="selected_files[]" value="<?= clean($f['rel']) ?>" checked>
                                                    </td>
                                                    <td class="font-monospace">
                                                        <span class="badge bg-success me-1">NEW</span>
                                                        <?= clean($f['rel']) ?>
                                                        <?php if ($f['is_migration']): ?>
                                                            <span class="badge bg-primary-subtle text-primary border ms-1">Migration/DB</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-end text-muted"><?= number_format($f['size'] / 1024, 1) ?> KB</td>
                                                    <td class="text-end">
                                                        <?php if ($f['is_text']): ?>
                                                            <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 btn-view-diff" data-file="<?= clean($f['rel']) ?>" data-stage="<?= clean($stageToken) ?>">
                                                                <i class="bi bi-eye me-1"></i>View
                                                            </button>
                                                        <?php else: ?>
                                                            <span class="text-muted small">Binary</span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>

                            <!-- Modified Files Table -->
                            <?php if ($modCount > 0): ?>
                                <h6 class="fw-bold text-warning-emphasis mb-2">
                                    <i class="bi bi-pencil-square me-1"></i> Changed Files to Update (<?= $modCount ?>)
                                </h6>
                                <div class="table-responsive border rounded-3 mb-4" style="max-height: 320px; overflow-y: auto;">
                                    <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.84rem;">
                                        <thead class="table-light sticky-top">
                                            <tr>
                                                <th style="width: 38px;" class="text-center">Apply</th>
                                                <th>File Path</th>
                                                <th class="text-end" style="width: 140px;">Size (Old → New)</th>
                                                <th class="text-end" style="width: 110px;">Diff</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($stagedScan['modified'] as $f): ?>
                                                <tr>
                                                    <td class="text-center">
                                                        <input type="checkbox" class="form-check-input chk-update-file" name="selected_files[]" value="<?= clean($f['rel']) ?>" checked>
                                                    </td>
                                                    <td class="font-monospace">
                                                        <span class="badge bg-warning text-dark me-1">MOD</span>
                                                        <?= clean($f['rel']) ?>
                                                        <?php if ($f['is_config']): ?>
                                                            <span class="badge bg-danger-subtle text-danger border ms-1">DB Credentials</span>
                                                        <?php endif; ?>
                                                        <?php if ($f['is_migration']): ?>
                                                            <span class="badge bg-primary-subtle text-primary border ms-1">Migration/DB</span>
                                                        <?php endif; ?>
                                                        <?php if ($f['rel'] === 'database/schema.sql'): ?>
                                                            <span class="badge bg-light text-muted border ms-1" title="Fresh-install SQL only; never drops live tables">Schema Reference</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-end text-muted small">
                                                        <?= number_format($f['old_size'] / 1024, 1) ?> → <strong><?= number_format($f['size'] / 1024, 1) ?> KB</strong>
                                                    </td>
                                                    <td class="text-end">
                                                        <?php if ($f['is_text']): ?>
                                                            <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2 btn-view-diff" data-file="<?= clean($f['rel']) ?>" data-stage="<?= clean($stageToken) ?>">
                                                                <i class="bi bi-file-diff me-1"></i>Diff
                                                            </button>
                                                        <?php else: ?>
                                                            <span class="text-muted small">Binary</span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>

                        <!-- Options & Migration Confirmation -->
                        <div class="p-3 bg-light rounded-3 border mb-4">
                            <div class="row g-3">
                                <?php if (isset($stagedScan['modified']['config/config.php'])): ?>
                                    <div class="col-12">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="preserve_config_db" value="1" id="chkPreserveDb" checked>
                                            <label class="form-check-label fw-semibold text-dark" for="chkPreserveDb">
                                                Preserve current server DB credentials (<code>DB_HOST</code>, <code>DB_NAME</code>, <code>DB_USER</code>, <code>DB_PASS</code>) when updating <code>config/config.php</code>
                                            </label>
                                            <div class="form-text small">Recommended for live hosting so localhost credentials in a ZIP never overwrite your live server connection.</div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <div class="col-12">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="run_migrations" value="1" id="chkRunMigrations" <?= ($hasDbChanges || $totalSelectable > 0) ? 'checked' : '' ?>>
                                        <label class="form-check-label fw-bold text-primary" for="chkRunMigrations">
                                            <i class="bi bi-database-gear me-1"></i> Run Database Schema Migrations &amp; Auto-Repair (<code>migrate.php</code>) after applying files
                                        </label>
                                        <div class="form-text small">
                                            Safely adds missing columns/tables, updates ENUMs, and repairs constraints without dropping any existing data.
                                            <?php if ($hasDbChanges): ?>
                                                <span class="text-primary fw-semibold">Detected DB/migration files: <?= clean(implode(', ', $stagedScan['migration_files'])) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Confirm / Cancel Actions -->
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2 border-top">
                            <span class="text-muted small">
                                <i class="bi bi-shield-lock text-success me-1"></i>
                                Overwritten files are automatically backed up to <code>backups/update_backups/</code> before replacement.
                            </span>
                            <div class="d-flex gap-2">
                                <button type="submit" form="cancelStageForm" class="btn btn-outline-danger px-4">
                                    <i class="bi bi-trash me-1"></i> Cancel &amp; Discard
                                </button>
                                <button type="submit" class="btn btn-success px-5 fw-bold shadow-sm" onclick="return confirm('Apply the selected file updates and run selected database migrations?');">
                                    <i class="bi bi-check-circle-fill me-1"></i> Confirm &amp; Apply Update
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </form>

            <form method="POST" action="<?= BASE_URL ?>modules/settings/system_update.php" id="cancelStageForm" class="d-none">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="cancel_stage">
                <input type="hidden" name="stage_token" value="<?= clean($stageToken) ?>">
            </form>

        <?php else: ?>
            <!-- ========================================================= -->
            <!-- STEP 1: CHOOSE PACKAGE SOURCE (ZIP / FOLDER / SERVER PATH) -->
            <!-- ========================================================= -->
            <div class="card-modern mb-4">
                <div class="card-modern-header">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-box-seam-fill text-primary me-2"></i>Step 1: Select Update Package (ZIP or Folder)
                    </h6>
                    <span class="badge bg-primary-subtle text-primary border">Two-Step Safe Deploy</span>
                </div>
                <div class="card-modern-body">
                    <ul class="nav nav-pills mb-4 gap-2" role="tablist">
                        <li class="nav-item">
                            <button class="nav-link active fw-semibold" data-bs-toggle="pill" data-bs-target="#src-zip" type="button">
                                <i class="bi bi-file-earmark-zip-fill me-1"></i> Upload ZIP File
                            </button>
                        </li>
                        <li class="nav-item">
                            <button class="nav-link fw-semibold" data-bs-toggle="pill" data-bs-target="#src-folder" type="button">
                                <i class="bi bi-folder2-open me-1"></i> Select Folder (Browser)
                            </button>
                        </li>
                        <li class="nav-item">
                            <button class="nav-link fw-semibold" data-bs-toggle="pill" data-bs-target="#src-server-path" type="button">
                                <i class="bi bi-hdd-network me-1"></i> Server / Local Folder Path
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content">
                        <!-- Option A: ZIP Upload -->
                        <div class="tab-pane fade show active" id="src-zip">
                            <form method="POST" action="" enctype="multipart/form-data" class="row g-3 align-items-end">
                                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                <input type="hidden" name="action" value="upload_zip">

                                <div class="col-12 col-md-8">
                                    <label class="form-label fw-semibold">Choose System Update Archive (<code>.zip</code>) *</label>
                                    <input type="file" name="update_zip" accept=".zip" class="form-control" required>
                                    <div class="form-text small">
                                        Supports GitHub ZIPs or zipped project folders (e.g. <code>Garment.zip</code>). Nested root folders are automatically unwrapped, and nothing is modified until you confirm.
                                    </div>
                                </div>
                                <div class="col-12 col-md-4">
                                    <button type="submit" class="btn btn-primary w-100 fw-bold">
                                        <i class="bi bi-search me-1"></i> Scan ZIP &amp; Preview Changes
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- Option B: Folder Picker (Chunked AJAX Upload) -->
                        <div class="tab-pane fade" id="src-folder">
                            <div class="row g-3 align-items-end">
                                <div class="col-12 col-md-8">
                                    <label class="form-label fw-semibold">Choose Project Folder from Your Computer *</label>
                                    <input type="file" id="inpFolderPicker" webkitdirectory directory multiple class="form-control">
                                    <div class="form-text small">
                                        Uploads files in small safe batches (automatically skipping <code>.git</code>, <code>backups</code>, <code>uploads</code>, <code>node_modules</code>) so even 100+ files work under shared-hosting limits.
                                    </div>
                                </div>
                                <div class="col-12 col-md-4">
                                    <button type="button" id="btnScanFolder" class="btn btn-primary w-100 fw-bold">
                                        <i class="bi bi-folder-check me-1"></i> Upload Folder &amp; Preview
                                    </button>
                                </div>
                            </div>
                            <div id="folderUploadProgressWrap" class="mt-3 d-none">
                                <div class="d-flex justify-content-between small mb-1">
                                    <span id="folderUploadStatus" class="fw-semibold text-primary">Preparing files...</span>
                                    <span id="folderUploadPct" class="fw-bold">0%</span>
                                </div>
                                <div class="progress" style="height: 10px;">
                                    <div id="folderUploadBar" class="progress-bar progress-bar-striped progress-bar-animated" style="width: 0%"></div>
                                </div>
                            </div>
                        </div>

                        <!-- Option C: Server / Local Folder Path -->
                        <div class="tab-pane fade" id="src-server-path">
                            <form method="POST" action="" class="row g-3 align-items-end">
                                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                <input type="hidden" name="action" value="scan_server_folder">

                                <div class="col-12 col-md-8">
                                    <label class="form-label fw-semibold">Absolute Folder Path on This Machine / Server *</label>
                                    <input type="text" name="server_folder_path" class="form-control font-monospace" placeholder="e.g. C:\Users\Name\Downloads\Garment_new or /home/user/update_pkg" required>
                                    <div class="form-text small">
                                        Compares files directly from a folder already on the server/PC without needing to upload over HTTP.
                                    </div>
                                </div>
                                <div class="col-12 col-md-4">
                                    <button type="submit" class="btn btn-primary w-100 fw-bold">
                                        <i class="bi bi-search me-1"></i> Scan Folder &amp; Preview
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Update Backups History -->
            <div class="card-modern">
                <div class="card-modern-header">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-clock-history text-secondary me-2"></i>Previous Update File Backups (<?= count($updateBackups) ?>)
                    </h6>
                    <span class="text-muted small">Stored in <code>backups/update_backups/</code></span>
                </div>
                <div class="card-modern-body p-0">
                    <div class="table-responsive">
                        <table class="table table-modern align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Backup Snapshot</th>
                                    <th>Created At</th>
                                    <th class="text-end">Backed-up Files</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($updateBackups)): ?>
                                    <tr>
                                        <td colspan="3" class="text-center py-4 text-muted">No update snapshots created yet. Overwritten files are backed up here automatically on each update.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($updateBackups as $ub): ?>
                                        <tr>
                                            <td class="font-monospace fw-semibold text-primary"><?= clean($ub['name']) ?></td>
                                            <td><?= date('d M Y, h:i A', $ub['created_at']) ?></td>
                                            <td class="text-end"><span class="badge bg-light text-dark border"><?= (int)$ub['files_count'] ?> files</span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Diff Preview Modal -->
    <div class="modal fade" id="modalDiffPreview" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg bg-white">
                <div class="modal-header bg-dark text-white py-2">
                    <h6 class="modal-title fw-bold font-monospace mb-0" id="diffModalTitle">File Diff</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-0 bg-light" id="diffModalBody" style="max-height: 70vh; overflow: auto;">
                    <div class="p-4 text-center text-muted">Loading diff...</div>
                </div>
            </div>
        </div>
    </div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Select / Deselect All staged files
    const btnSelAll = document.getElementById('btnSelectAllUpdateFiles');
    const btnDeselAll = document.getElementById('btnDeselectAllUpdateFiles');
    if (btnSelAll) {
        btnSelAll.addEventListener('click', () => {
            document.querySelectorAll('.chk-update-file').forEach(c => c.checked = true);
        });
    }
    if (btnDeselAll) {
        btnDeselAll.addEventListener('click', () => {
            document.querySelectorAll('.chk-update-file').forEach(c => c.checked = false);
        });
    }

    // Diff Preview Modal (attach to body so .app-main stacking context never dims it behind backdrop)
    const diffModalEl = document.getElementById('modalDiffPreview');
    if (diffModalEl && diffModalEl.parentElement !== document.body) {
        document.body.appendChild(diffModalEl);
    }
    const diffModal = (diffModalEl && window.bootstrap) ? new bootstrap.Modal(diffModalEl) : null;
    document.querySelectorAll('.btn-view-diff').forEach(btn => {
        btn.addEventListener('click', function() {
            const file = this.dataset.file;
            const stage = this.dataset.stage;
            document.getElementById('diffModalTitle').textContent = file;
            const body = document.getElementById('diffModalBody');
            body.innerHTML = '<div class="p-4 text-center text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Computing diff...</div>';
            if (diffModal) diffModal.show();

            fetch(`<?= BASE_URL ?>modules/settings/system_update.php?action=preview_diff&stage=${encodeURIComponent(stage)}&file=${encodeURIComponent(file)}`)
                .then(r => r.json())
                .then(data => {
                    if (data.status !== 'success') {
                        body.innerHTML = `<div class="p-4 text-danger">${data.message || 'Failed to load diff.'}</div>`;
                        return;
                    }
                    if (!data.is_text) {
                        body.innerHTML = `<div class="p-4 text-muted">${data.message}</div>`;
                        return;
                    }
                    const d = data.diff;
                    let html = `<div class="p-2 px-3 bg-white border-bottom small d-flex gap-3">
                        <span class="text-success fw-bold">+${d.added} added</span>
                        <span class="text-danger fw-bold">-${d.removed} removed</span>
                        ${d.truncated ? '<span class="text-muted">(Preview capped at first 220 changed lines)</span>' : ''}
                    </div><pre class="mb-0 p-3 font-monospace small" style="font-size: 12px; line-height: 1.45; white-space: pre-wrap;">`;
                    if (!d.lines.length) {
                        html += '<span class="text-muted">No line differences detected.</span>';
                    } else {
                        d.lines.forEach(ln => {
                            const esc = String(ln.text).replace(/[&<>]/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;'}[s]));
                            if (ln.type === 'add') {
                                html += `<div style="background:#dcfce7;color:#14532d;">+ [L${ln.line}] ${esc}</div>`;
                            } else {
                                html += `<div style="background:#fee2e2;color:#7f1d1d;">- [L${ln.line}] ${esc}</div>`;
                            }
                        });
                    }
                    html += '</pre>';
                    body.innerHTML = html;
                })
                .catch(err => {
                    body.innerHTML = `<div class="p-4 text-danger">Error: ${err.message}</div>`;
                });
        });
    });

    // Chunked Browser Folder Uploader
    const inpFolder = document.getElementById('inpFolderPicker');
    const btnScanFolder = document.getElementById('btnScanFolder');
    if (btnScanFolder && inpFolder) {
        const excludedRe = /(^|\/)(\.git|\.planning|\.vscode|\.idea|node_modules|backups|uploads|vendor)(\/|$)|(^|\/)(\.ds_store|thumbs\.db|error\.log|garment\.zip)$/i;
        btnScanFolder.addEventListener('click', async function() {
            const allFiles = Array.from(inpFolder.files || []);
            const files = allFiles.filter(f => !excludedRe.test(f.webkitRelativePath || f.name));
            if (files.length === 0) {
                alert('Please select a project folder containing valid files.');
                return;
            }

            const wrap = document.getElementById('folderUploadProgressWrap');
            const bar = document.getElementById('folderUploadBar');
            const pct = document.getElementById('folderUploadPct');
            const status = document.getElementById('folderUploadStatus');
            wrap.classList.remove('d-none');
            btnScanFolder.disabled = true;

            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const folderLabel = (files[0].webkitRelativePath || '').split('/')[0] || 'Selected Folder';
            let token = '';
            const chunkSize = 10;

            try {
                for (let i = 0; i < files.length; i += chunkSize) {
                    const chunk = files.slice(i, i + chunkSize);
                    const fd = new FormData();
                    fd.append('action', 'stage_folder_chunk');
                    fd.append('csrf_token', csrf);
                    fd.append('folder_label', folderLabel);
                    if (token) fd.append('token', token);
                    chunk.forEach(f => {
                        fd.append('relative_paths[]', f.webkitRelativePath || f.name);
                        fd.append('folder_files[]', f, f.name);
                    });

                    const res = await fetch('<?= BASE_URL ?>modules/settings/system_update.php', {
                        method: 'POST',
                        body: fd
                    });
                    const data = await res.json();
                    if (data.status !== 'success') {
                        throw new Error(data.message || 'Chunk upload failed.');
                    }
                    token = data.token;
                    const done = Math.min(files.length, i + chunk.length);
                    const p = Math.round((done / files.length) * 100);
                    bar.style.width = p + '%';
                    pct.textContent = p + '%';
                    status.textContent = `Uploading folder files: ${done} / ${files.length}...`;
                }
                status.textContent = 'Comparing files & preparing preview...';
                window.location.href = `<?= BASE_URL ?>modules/settings/system_update.php?stage=${encodeURIComponent(token)}`;
            } catch (err) {
                alert('Folder upload failed: ' + err.message);
                btnScanFolder.disabled = false;
            }
        });
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
