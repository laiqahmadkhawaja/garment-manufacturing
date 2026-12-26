<?php
/**
 * Garment Manufacturing ERP - Core System Configuration & Helpers
 */

date_default_timezone_set('Asia/Karachi');

// Start Output Buffering to prevent header output issues
if (ob_get_level() === 0) {
    ob_start();
}

// Session configuration & start
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

// Production error logging configuration
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../error.log');

// =========================================================================
// 1. DATABASE CONFIGURATION
// Update these credentials for your live hosting server or local environment:
// =========================================================================
if (!defined('DB_HOST')) define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');     // Database host (usually 'localhost' or '127.0.0.1')
if (!defined('DB_PORT')) define('DB_PORT', getenv('DB_PORT') ?: '3306');          // Database port (default: 3306)
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME') ?: 'garment_erp');   // Name of the database on MySQL
if (!defined('DB_USER')) define('DB_USER', getenv('DB_USER') ?: 'root');          // Database username
if (!defined('DB_PASS')) define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : 'Lakhawaja@090078601'); // Database password

// Database Singleton Connection Helper
function get_db(): PDO {
    static $instance = null;
    if ($instance === null) {
        $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        try {
            $instance = new PDO($dsn, DB_USER, DB_PASS, $options);
            try {
                $instance->exec("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");
            } catch (Throwable $ignore) {}
            ensure_lot_soft_delete_columns($instance);
        } catch (PDOException $e) {
            // Smart local fallback: if running on local environment and DB_PASS failed, try empty password
            if (!empty(DB_PASS) && (DB_HOST === '127.0.0.1' || DB_HOST === 'localhost')) {
                try {
                    $instance = new PDO($dsn, DB_USER, '', $options);
                    try {
                        $instance->exec("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");
                    } catch (Throwable $ignore) {}
                    ensure_lot_soft_delete_columns($instance);
                    return $instance;
                } catch (PDOException $e2) {
                    // Fall through to original exception reporting
                }
            }
            error_log("Database connection error: " . $e->getMessage());
            die("<strong>Database connection error:</strong> Unable to connect to MySQL database [<strong>" . htmlspecialchars(DB_NAME) . "</strong>] on <strong>" . htmlspecialchars(DB_HOST) . "</strong>.<br><br>Please verify database credentials in <code>config/config.php</code>.<br><br><small>Technical details: " . htmlspecialchars($e->getMessage()) . "</small>");
        }
    }
    return $instance;
}

// =========================================================================
// 2. BASE URL AUTO-DETECTION
// Automatically detects directory whether hosted at /Garment/, /smartfit/, or domain root.
// Can also be manually overridden: define('BASE_URL', 'https://example.com/smartfit/');
// =========================================================================
if (!defined('BASE_URL')) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
            || (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on');
    $protocol = $isHttps ? "https://" : "http://";
    $hostName = $_SERVER['HTTP_HOST'] ?? 'localhost';
    
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    if (preg_match('#^(.*?)/(modules|includes|config|api|database|scripts)/#', $scriptName, $m)) {
        $sub = $m[1];
    } else {
        $dir = str_replace('\\', '/', dirname($scriptName));
        $sub = ($dir === '/' || $dir === '.' || $dir === '') ? '' : $dir;
    }
    
    define('BASE_URL', rtrim($protocol . $hostName . '/' . ltrim($sub, '/'), '/') . '/');
}

define('APP_NAME', 'Garment ERP');
define('APP_VERSION', '1.0.0');

// =========================================================================
// 3. HARDWARE-LOCKED SOFTWARE LICENSING (ECDSA-256 + ONE-TIME TOFU)
// =========================================================================
if (!defined('LICENSE_APP_NAME')) define('LICENSE_APP_NAME', 'SMARTFIT Garment ERP');
if (!defined('LICENSE_PRODUCT_CODE')) define('LICENSE_PRODUCT_CODE', 'GARMENT-ERP-V1');
if (!defined('LICENSE_SYSTEM_PREFIX')) define('LICENSE_SYSTEM_PREFIX', 'GAR');
if (!defined('KEYGEN_MASTER_PIN')) define('KEYGEN_MASTER_PIN', '8899');
require_once __DIR__ . '/../includes/license.php';
LicenseEngine::enforce();

/**
 * Safe redirect helper
 */
function redirect(string $url, ?string $flashMessage = null, string $flashType = 'success'): void {
    if ($flashMessage !== null) {
        set_flash($flashType, $flashMessage);
    }
    
    if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
        $url = BASE_URL . ltrim($url, '/');
    }
    
    // Clean buffer before redirect
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header("Location: " . $url);
    exit;
}

/**
 * Flash message helpers
 */
function set_flash(string $type, string $message): void {
    if (!isset($_SESSION['flash_messages'])) {
        $_SESSION['flash_messages'] = [];
    }
    $_SESSION['flash_messages'][] = [
        'type' => $type, // success, danger, warning, info
        'message' => $message
    ];
}

function get_flash_messages(): array {
    $messages = $_SESSION['flash_messages'] ?? [];
    unset($_SESSION['flash_messages']);
    return $messages;
}

/**
 * JSON Response helper for AJAX
 */
function json_response(array $data, int $status = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

/**
 * String and Data Sanitization
 */
function clean(mixed $data): mixed {
    if (is_array($data)) {
        return array_map('clean', $data);
    }
    return htmlspecialchars(trim((string)$data), ENT_QUOTES, 'UTF-8');
}

function format_currency(float|int|string $amount): string {
    return 'Rs. ' . number_format((float)$amount, 2);
}

function format_date(?string $date, string $format = 'd M Y'): string {
    if (empty($date) || $date === '0000-00-00') {
        return '-';
    }
    return date($format, strtotime($date));
}

/**
 * Format worker wage rate display based on wage / worker type
 */
function format_worker_wage_label(array $worker): string {
    $type = $worker['worker_type'] ?? 'Piece Rate';
    $defRate = (float)($worker['default_rate'] ?? 0.00);
    $minRate = (float)($worker['rate_per_minute'] ?? 2.50);

    if ($type === 'Daily Wage') {
        return '— Rs. ' . number_format($defRate, 2) . '/day (Daily Wage)';
    } elseif ($type === 'Minute Rate') {
        return '— Rs. ' . number_format($minRate, 2) . '/m (Minute Rate)';
    } elseif ($type === 'Monthly Salary') {
        return '— Rs. ' . number_format($defRate, 2) . '/mo (Monthly Salary)';
    } elseif ($type === 'Contractor' || $type === 'Contract') {
        return $defRate > 0 ? ('— Rs. ' . number_format($defRate, 2) . '/pc (Contractor)') : ' (Contractor)';
    } else { // Piece Rate
        return $defRate > 0 ? ('— Rs. ' . number_format($defRate, 2) . '/pc (Piece Rate)') : ' (Piece Rate)';
    }
}

/**
 * CSRF Protection
 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(?string $token): bool {
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

function check_csrf(): void {
    $token = $_POST['csrf_token'] ?? $_GET['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!verify_csrf($token)) {
        if (!empty($_SESSION['user_id'])) {
            // Re-generate token to allow retry
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        set_flash('danger', 'Security validation expired. Please submit the form again.');
        $backUrl = $_SERVER['HTTP_REFERER'] ?? (defined('BASE_URL') ? BASE_URL : '/');
        header("Location: $backUrl");
        exit;
    }
}

/**
 * Audit log recorder
 */
function log_audit(string $action, string $entityType, ?int $entityId = null, mixed $oldValues = null, mixed $newValues = null): void {
    try {
        $db = get_db();
        $userId = $_SESSION['user_id'] ?? null;
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        
        $stmt = $db->prepare("INSERT INTO audit_logs (user_id, action, entity_type, entity_id, old_values, new_values, ip_address) 
                              VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $userId,
            $action,
            $entityType,
            $entityId,
            $oldValues ? (is_string($oldValues) ? $oldValues : json_encode($oldValues)) : null,
            $newValues ? (is_string($newValues) ? $newValues : json_encode($newValues)) : null,
            $ip
        ]);
    } catch (Exception $e) {
        error_log("Failed to write audit log: " . $e->getMessage());
    }
}

/**
 * Generate sequential, collision-free document numbers.
 * Guaranteed to never duplicate an existing document number in the database.
 */
function generate_doc_number(string $prefix, string $table, string $column): string {
    $db = get_db();
    
    // Whitelist tables and columns to prevent SQL injection
    $allowedTables = [
        'lots', 'production_entries', 'packing_entries', 'dispatches', 
        'dispatch_returns', 'material_purchases', 'material_issues', 
        'material_returns', 'worker_payments', 'warehouse_transfers', 
        'workers', 'customers'
    ];
    $allowedCols = [
        'lot_number', 'entry_number', 'packing_number', 'dispatch_number', 
        'return_number', 'purchase_number', 'issue_number', 'payment_number', 
        'transfer_number', 'code'
    ];
    
    if (!in_array($table, $allowedTables) || !in_array($column, $allowedCols)) {
        $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $column = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
    }
    
    // Disambiguate prefixes that are prefixes of other prefixes (e.g. 'PE-' vs 'PE-CUT-')
    $escapedPrefix = str_replace(['%', '_'], ['\%', '\_'], $prefix);
    $notLikeSql = "";
    $params = [$escapedPrefix . '%'];
    if ($prefix === 'PE-') {
        $notLikeSql = " AND `$column` NOT LIKE 'PE-CUT-%' AND `$column` NOT LIKE 'PE-TEST-%'";
    } elseif ($prefix === 'DIS-') {
        $notLikeSql = " AND `$column` NOT LIKE 'DIST-%'";
    }
    
    // Query recent matching records (last 200) to find maximum sequence number
    $stmt = $db->prepare("SELECT `$column` FROM `$table` WHERE `$column` LIKE ? $notLikeSql ORDER BY `id` DESC LIMIT 200");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    $maxSeq = 100;
    $regex = '/^' . preg_quote($prefix, '/') . '(\d+)/';
    
    if (!empty($rows)) {
        foreach ($rows as $val) {
            if (preg_match($regex, (string)$val, $m)) {
                $num = (int)$m[1];
                if ($num > $maxSeq) {
                    $maxSeq = $num;
                }
            } elseif (preg_match('/(\d+)/', (string)$val, $m)) {
                // Fallback for non-standard formats with digits
                $num = (int)$m[1];
                if ($num > $maxSeq && $num < 999999) { // Avoid epoch timestamps
                    $maxSeq = $num;
                }
            }
        }
    }
    
    $candidateSeq = $maxSeq + 1;
    
    // Collision-safety guarantee: Verify candidate does not already exist anywhere in the database
    $chkStmt = $db->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` = ?");
    do {
        $candidate = $prefix . str_pad((string)$candidateSeq, 4, '0', STR_PAD_LEFT);
        $chkStmt->execute([$candidate]);
        $exists = ((int)$chkStmt->fetchColumn() > 0);
        if ($exists) {
            $candidateSeq++;
        }
    } while ($exists);
    
    return $candidate;
}

/**
 * Ensure a document number is unique for a given table and column.
 * If candidate already exists, appends sequential suffix (-1, -2, etc.) until unique.
 */
function ensure_unique_doc_number(PDO $db, string $table, string $column, string $candidate): string {
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $column = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
    
    $chk = $db->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` = ?");
    $chk->execute([$candidate]);
    if ((int)$chk->fetchColumn() === 0) {
        return $candidate;
    }
    
    $suffix = 1;
    do {
        $test = $candidate . '-' . ($suffix++);
        $chk->execute([$test]);
    } while ((int)$chk->fetchColumn() > 0);
    return $test;
}

/**
 * Get system setting
 */
function get_setting(string $key, string $default = ''): string {
    static $settingsCache = null;
    if ($settingsCache === null) {
        $db = get_db();
        $stmt = $db->query("SELECT setting_key, setting_value FROM system_settings");
        $settingsCache = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    return $settingsCache[$key] ?? $default;
}

/**
 * Helper to get default warehouse ID for raw materials or finished goods.
 * Dynamically resolves active warehouse or returns null if no warehouses exist.
 */
function get_default_warehouse_id(string $type = 'raw'): ?int {
    $db = get_db();
    try {
        if ($type === 'raw') {
            $stmt = $db->query("SELECT id FROM warehouses WHERE (code = 'WH-RAW' OR name LIKE '%Raw%') AND is_active = 1 ORDER BY id ASC LIMIT 1");
            $id = $stmt ? $stmt->fetchColumn() : null;
            if ($id) return (int)$id;
        } else {
            $stmt = $db->query("SELECT id FROM warehouses WHERE (code IN ('WH-MAIN', 'WH-FIN') OR name LIKE '%Finished%' OR name LIKE '%Main%') AND is_active = 1 ORDER BY id ASC LIMIT 1");
            $id = $stmt ? $stmt->fetchColumn() : null;
            if ($id) return (int)$id;
        }

        // Fallback: any active warehouse
        $stmt = $db->query("SELECT id FROM warehouses WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
        $id = $stmt ? $stmt->fetchColumn() : null;
        if ($id) return (int)$id;
    } catch (Exception $e) {
        // Fallback to null
    }
    return null;
}

/**
 * Record an account transaction and update account balance atomically
 * 
 * @param int $accountId Account ID in cash_bank_accounts
 * @param string $date Transaction date (Y-m-d)
 * @param string $type Transaction type ('Deposit', 'Withdrawal', 'Transfer In', 'Transfer Out', 'Customer Payment', 'Supplier Payment', 'Labour Payment', 'Expense', 'Opening Balance', 'Adjustment')
 * @param float $amount Amount
 * @param string $flow 'inflow' (credit to account) or 'outflow' (debit from account)
 * @param string $description Description / notes
 * @param string|null $refType Reference type (e.g. 'EXPENSE', 'TRANSFER', 'WORKER_PAYMENT', 'DISPATCH')
 * @param int|null $refId Reference entity ID
 * @param string|null $refNo Reference voucher / check / receipt number
 * @param int|null $relatedAccId Related account ID (for transfers)
 * @param int|null $userId User performing transaction
 * @return int Transaction ID
 */
function record_account_transaction(
    int $accountId,
    string $date,
    string $type,
    float $amount,
    string $flow,
    string $description = '',
    ?string $refType = null,
    ?int $refId = null,
    ?string $refNo = null,
    ?int $relatedAccId = null,
    ?int $userId = null
): int {
    $db = get_db();
    $amount = abs($amount);
    
    // Fetch current account balance
    $stmt = $db->prepare("SELECT current_balance FROM cash_bank_accounts WHERE id = ? FOR UPDATE");
    $stmt->execute([$accountId]);
    $currentBal = (float)$stmt->fetchColumn();
    
    if ($flow === 'inflow') {
        $debit = 0.00;
        $credit = $amount;
        $newBal = $currentBal + $amount;
        $up = $db->prepare("UPDATE cash_bank_accounts SET current_balance = current_balance + ? WHERE id = ?");
        $up->execute([$amount, $accountId]);
    } else {
        $debit = $amount;
        $credit = 0.00;
        $newBal = $currentBal - $amount;
        $up = $db->prepare("UPDATE cash_bank_accounts SET current_balance = current_balance - ? WHERE id = ?");
        $up->execute([$amount, $accountId]);
    }
    
    $ins = $db->prepare("INSERT INTO account_transactions 
        (account_id, transaction_date, transaction_type, amount, debit, credit, running_balance, related_account_id, reference_type, reference_id, reference_no, description, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $ins->execute([
        $accountId,
        $date,
        $type,
        $amount,
        $debit,
        $credit,
        $newBal,
        $relatedAccId,
        $refType,
        $refId,
        $refNo,
        $description,
        $userId ?? ($_SESSION['user_id'] ?? null)
    ]);
    
    return (int)$db->lastInsertId();
}

/**
 * Auto-issue raw materials to a production lot based on product BOM / Recipe
 * Automatically deducts available warehouse stock, creates material issue records,
 * and detects stock shortages with exact deficiency numbers.
 */
function ensure_bom_variant_columns(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $chk = $db->query("SHOW COLUMNS FROM bom_items LIKE 'qty_with_sleeves'")->fetch();
        if (!$chk) {
            $db->exec("ALTER TABLE bom_items
                ADD COLUMN qty_with_sleeves DECIMAL(12,4) NULL DEFAULT NULL AFTER quantity_per_piece,
                ADD COLUMN qty_sleeveless DECIMAL(12,4) NULL DEFAULT NULL AFTER qty_with_sleeves,
                ADD COLUMN match_lot_colors TINYINT(1) NOT NULL DEFAULT 0 AFTER qty_sleeveless");
        }
    } catch (Exception $e) {
        // Ignore if table not ready
    }
}

/**
 * Calculate BOM material requirements for a lot, supporting Bazo (With Sleeves) vs Sendo (Sleeveless)
 * weights and automatic lot color yarn matching.
 */
function calculate_lot_bom_requirements(PDO $db, int $lotId): array {
    ensure_bom_variant_columns($db);

    $lStmt = $db->prepare("SELECT l.*, p.name AS product_name FROM lots l JOIN products p ON l.product_id = p.id WHERE l.id = ?");
    $lStmt->execute([$lotId]);
    $lot = $lStmt->fetch();
    if (!$lot) {
        return ['lot' => null, 'recipe' => null, 'items' => [], 'bom_summary' => [], 'bazo_mat_cost_per_pc' => 0.0, 'sendo_mat_cost_per_pc' => 0.0, 'est_total_mat_cost' => 0.0, 'slv_pcs' => 0, 'sando_pcs' => 0];
    }

    $totalPieces = (int)$lot['total_pieces'];
    $ab = (!empty($lot['has_anatomy_variants']) && !empty($lot['anatomy_breakdown']))
        ? json_decode($lot['anatomy_breakdown'], true)
        : null;
    $hasAnatomy = !empty($lot['has_anatomy_variants']) && is_array($ab) && (((int)($ab['with_sleeves'] ?? 0) > 0) || ((int)($ab['sleeveless'] ?? 0) > 0));
    $slvPcs = $hasAnatomy ? (int)($ab['with_sleeves'] ?? 0) : $totalPieces;
    $sandoPcs = $hasAnatomy ? (int)($ab['sleeveless'] ?? 0) : 0;

    $bStmt = $db->prepare("SELECT * FROM bom_headers WHERE product_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 1");
    $bStmt->execute([$lot['product_id']]);
    $recipe = $bStmt->fetch();
    if (!$recipe || $totalPieces <= 0) {
        return ['lot' => $lot, 'recipe' => $recipe ?: null, 'items' => [], 'bom_summary' => [], 'bazo_mat_cost_per_pc' => 0.0, 'sendo_mat_cost_per_pc' => 0.0, 'est_total_mat_cost' => 0.0, 'slv_pcs' => $slvPcs, 'sando_pcs' => $sandoPcs];
    }

    $biStmt = $db->prepare("SELECT bi.*, m.name AS material_name, m.code AS material_code, m.category, m.color_id, m.cost_price, m.current_stock, u.code AS unit_code
                            FROM bom_items bi
                            JOIN materials m ON bi.material_id = m.id
                            JOIN units u ON m.unit_id = u.id
                            WHERE bi.bom_id = ?
                            ORDER BY bi.id ASC");
    $biStmt->execute([$recipe['id']]);
    $bomRows = $biStmt->fetchAll();

    // Lot color breakdown
    $lvStmt = $db->prepare("SELECT lv.color_id, c.color_code, c.name AS color_name, SUM(lv.quantity) AS qty
                            FROM lot_variants lv
                            JOIN colors c ON lv.color_id = c.id
                            WHERE lv.lot_id = ?
                            GROUP BY lv.color_id, c.color_code, c.name
                            ORDER BY lv.color_id ASC");
    $lvStmt->execute([$lotId]);
    $lotColors = $lvStmt->fetchAll();

    // Map color_id => material row (active)
    $colorMatRows = $db->query("SELECT m.*, u.code AS unit_code FROM materials m JOIN units u ON m.unit_id = u.id WHERE m.is_active = 1 AND m.color_id IS NOT NULL ORDER BY m.id ASC")->fetchAll();
    $matByColorAndCat = [];
    $matByColor = [];
    foreach ($colorMatRows as $cm) {
        $cid = (int)$cm['color_id'];
        $cat = strtolower(trim((string)$cm['category']));
        if (!isset($matByColorAndCat[$cid][$cat])) $matByColorAndCat[$cid][$cat] = $cm;
        if (!isset($matByColor[$cid])) $matByColor[$cid] = $cm;
    }

    $wastageMult = 1 + ((float)($recipe['wastage_percent'] ?? 0) / 100);
    $expandedItems = [];
    $bomSummary = [];
    $bazoMatCostPerPc = 0.0;
    $sendoMatCostPerPc = 0.0;
    $estTotalMatCost = 0.0;

    foreach ($bomRows as $bi) {
        $qDefault = (float)$bi['quantity_per_piece'];
        $qBazo = ($bi['qty_with_sleeves'] !== null && (float)$bi['qty_with_sleeves'] > 0) ? (float)$bi['qty_with_sleeves'] : $qDefault;
        $qSando = ($bi['qty_sleeveless'] !== null && (float)$bi['qty_sleeveless'] > 0) ? (float)$bi['qty_sleeveless'] : $qDefault;
        $matchColors = !empty($bi['match_lot_colors']);
        $catKey = strtolower(trim((string)$bi['category']));

        $batchRequired = round((($slvPcs * $qBazo) + ($sandoPcs * $qSando)) * $wastageMult, 3);
        $baseUnitCost = (float)$bi['cost_price'];
        $lineEstCost = 0.0;

        if ($matchColors && !empty($lotColors)) {
            $allocatedSum = 0.0;
            $lastIdx = count($lotColors) - 1;
            foreach ($lotColors as $idx => $lc) {
                $cid = (int)$lc['color_id'];
                $cPcs = (int)$lc['qty'];
                if ($cPcs <= 0) continue;

                $cQty = ($idx === $lastIdx)
                    ? round(max(0, $batchRequired - $allocatedSum), 3)
                    : round($batchRequired * ($cPcs / $totalPieces), 3);
                $allocatedSum += $cQty;

                $cMat = $matByColorAndCat[$cid][$catKey] ?? ($matByColor[$cid] ?? null);
                $targetMatId = $cMat ? (int)$cMat['id'] : (int)$bi['material_id'];
                $targetMatName = $cMat ? $cMat['name'] : ($bi['material_name'] . ' (' . ($lc['color_code'] ?: $lc['color_name']) . ')');
                $targetMatCode = $cMat ? $cMat['code'] : $bi['material_code'];
                $targetUnitCode = $cMat ? $cMat['unit_code'] : $bi['unit_code'];
                $targetUnitCost = $cMat ? (float)$cMat['cost_price'] : $baseUnitCost;
                $targetStock = $cMat ? (float)$cMat['current_stock'] : (float)$bi['current_stock'];

                if (!isset($expandedItems[$targetMatId])) {
                    $expandedItems[$targetMatId] = [
                        'material_id' => $targetMatId,
                        'material_name' => $targetMatName,
                        'material_code' => $targetMatCode,
                        'unit_code' => $targetUnitCode,
                        'color_id' => $cMat ? (int)$cMat['color_id'] : null,
                        'cost_price' => $targetUnitCost,
                        'current_stock' => $targetStock,
                        'batch_required' => 0.0
                    ];
                }
                $expandedItems[$targetMatId]['batch_required'] = round($expandedItems[$targetMatId]['batch_required'] + $cQty, 3);
                $lineEstCost += round($cQty * $targetUnitCost, 2);
            }
            $effUnitCost = $batchRequired > 0 ? ($lineEstCost / $batchRequired) : $baseUnitCost;
        } else {
            $targetMatId = (int)$bi['material_id'];
            if (!isset($expandedItems[$targetMatId])) {
                $expandedItems[$targetMatId] = [
                    'material_id' => $targetMatId,
                    'material_name' => $bi['material_name'],
                    'material_code' => $bi['material_code'],
                    'unit_code' => $bi['unit_code'],
                    'color_id' => !empty($bi['color_id']) ? (int)$bi['color_id'] : null,
                    'cost_price' => $baseUnitCost,
                    'current_stock' => (float)$bi['current_stock'],
                    'batch_required' => 0.0
                ];
            }
            $expandedItems[$targetMatId]['batch_required'] = round($expandedItems[$targetMatId]['batch_required'] + $batchRequired, 3);
            $lineEstCost = round($batchRequired * $baseUnitCost, 2);
            $effUnitCost = $baseUnitCost;
        }

        $bazoMatCostPerPc += $qBazo * $wastageMult * $effUnitCost;
        $sendoMatCostPerPc += $qSando * $wastageMult * $effUnitCost;
        $estTotalMatCost += $lineEstCost;

        $bomSummary[] = [
            'material_id' => (int)$bi['material_id'],
            'material_name' => $bi['material_name'],
            'material_code' => $bi['material_code'],
            'unit_code' => $bi['unit_code'],
            'q_default' => $qDefault,
            'q_bazo' => $qBazo,
            'q_sando' => $qSando,
            'match_lot_colors' => $matchColors,
            'batch_required' => $batchRequired,
            'est_cost' => $lineEstCost,
            'current_stock' => (float)$bi['current_stock']
        ];
    }

    return [
        'lot' => $lot,
        'recipe' => $recipe,
        'items' => array_values($expandedItems),
        'bom_summary' => $bomSummary,
        'bazo_mat_cost_per_pc' => round($bazoMatCostPerPc, 2),
        'sendo_mat_cost_per_pc' => round($sendoMatCostPerPc, 2),
        'est_total_mat_cost' => round($estTotalMatCost, 2),
        'slv_pcs' => $slvPcs,
        'sando_pcs' => $sandoPcs
    ];
}

/**
 * Calculate accurate per-piece estimated costs for a lot, split by With Sleeves (Bazo) vs Sleeveless (Sendo).
 */
function calculate_lot_variant_unit_costs(PDO $db, int $lotId): array {
    $bomReq = calculate_lot_bom_requirements($db, $lotId);
    $lot = $bomReq['lot'];
    if (!$lot) {
        return ['total_pieces' => 0, 'net_material_cost' => 0, 'prod_labour_cost' => 0, 'pack_labour_cost' => 0, 'total_cost' => 0, 'avg_cost_per_pc' => 0, 'has_anatomy' => false, 'slv_pcs' => 0, 'sando_pcs' => 0, 'bazo_mat_per_pc' => 0, 'sando_mat_per_pc' => 0, 'bazo_labour_per_pc' => 0, 'sando_labour_per_pc' => 0, 'bazo_cost_per_pc' => 0, 'sando_cost_per_pc' => 0];
    }

    $totalPieces = max(0, (int)$lot['total_pieces']);
    $slvPcs = (int)$bomReq['slv_pcs'];
    $sandoPcs = (int)$bomReq['sando_pcs'];
    $hasAnatomy = ($slvPcs > 0 && $sandoPcs > 0);

    $issuedCost = (float)$db->query("SELECT COALESCE(SUM(total_cost), 0) FROM material_issues WHERE lot_id = " . (int)$lotId)->fetchColumn();
    $returnedCost = (float)$db->query("SELECT COALESCE(SUM(total_cost), 0) FROM material_returns WHERE lot_id = " . (int)$lotId)->fetchColumn();
    $netMatCost = max(0.0, $issuedCost - $returnedCost);

    // If no materials issued yet, use BOM estimate for estimated costing
    $effectiveMatCost = $netMatCost > 0 ? $netMatCost : (float)$bomReq['est_total_mat_cost'];

    $prodLabour = (float)$db->query("SELECT COALESCE(SUM(labour_amount), 0) FROM production_entries WHERE lot_id = " . (int)$lotId)->fetchColumn();
    $packLabour = (float)$db->query("SELECT COALESCE(SUM(labour_amount), 0) FROM packing_entries WHERE lot_id = " . (int)$lotId)->fetchColumn();
    $totalLabour = $prodLabour + $packLabour;

    $totalCost = $effectiveMatCost + $totalLabour;
    $avgCostPerPc = $totalPieces > 0 ? round($totalCost / $totalPieces, 2) : 0.0;

    // Per-variant material cost
    $estTotalMat = (float)$bomReq['est_total_mat_cost'];
    if ($estTotalMat > 0 && ($bomReq['bazo_mat_cost_per_pc'] > 0 || $bomReq['sendo_mat_cost_per_pc'] > 0)) {
        $scale = $effectiveMatCost / $estTotalMat;
        $bazoMatPerPc = round($bomReq['bazo_mat_cost_per_pc'] * $scale, 2);
        $sandoMatPerPc = round($bomReq['sendo_mat_cost_per_pc'] * $scale, 2);
    } else {
        $flatMat = $totalPieces > 0 ? round($effectiveMatCost / $totalPieces, 2) : 0.0;
        $bazoMatPerPc = $flatMat;
        $sandoMatPerPc = $flatMat;
    }

    // Per-variant labour cost (Moday / Sleeves-specific operations go to Bazo only)
    $bazoOnlyLabour = (float)$db->query("SELECT COALESCE(SUM(pe.labour_amount), 0)
        FROM production_entries pe
        JOIN operations o ON pe.operation_id = o.id
        WHERE pe.lot_id = " . (int)$lotId . " AND (LOWER(o.name) LIKE '%moday%' OR LOWER(o.name) LIKE '%sleeve%' OR LOWER(o.name) LIKE '%bazo%')")->fetchColumn();
    $sharedLabour = max(0.0, $totalLabour - $bazoOnlyLabour);

    $sharedLabourPerPc = $totalPieces > 0 ? ($sharedLabour / $totalPieces) : 0.0;
    $bazoLabourPerPc = round($sharedLabourPerPc + ($slvPcs > 0 ? ($bazoOnlyLabour / $slvPcs) : 0.0), 2);
    $sandoLabourPerPc = round($sharedLabourPerPc, 2);

    return [
        'total_pieces' => $totalPieces,
        'net_material_cost' => round($netMatCost, 2),
        'effective_material_cost' => round($effectiveMatCost, 2),
        'prod_labour_cost' => round($prodLabour, 2),
        'pack_labour_cost' => round($packLabour, 2),
        'total_cost' => round($totalCost, 2),
        'avg_cost_per_pc' => $avgCostPerPc,
        'has_anatomy' => $hasAnatomy,
        'slv_pcs' => $slvPcs,
        'sando_pcs' => $sandoPcs,
        'bazo_mat_per_pc' => $bazoMatPerPc,
        'sando_mat_per_pc' => $sandoMatPerPc,
        'bazo_labour_per_pc' => $bazoLabourPerPc,
        'sando_labour_per_pc' => $sandoLabourPerPc,
        'bazo_cost_per_pc' => round($bazoMatPerPc + $bazoLabourPerPc, 2),
        'sando_cost_per_pc' => round($sandoMatPerPc + $sandoLabourPerPc, 2),
    ];
}

/**
 * Auto-issue raw materials to a production lot based on product BOM / Recipe
 * Automatically deducts available warehouse stock, creates material issue records,
 * and detects stock shortages with exact deficiency numbers.
 */
function auto_issue_lot_materials(int $lotId): array {
    $db = get_db();
    $req = calculate_lot_bom_requirements($db, $lotId);
    $lot = $req['lot'];
    if (!$lot) {
        return ['success' => false, 'message' => 'Lot not found', 'issued_items' => [], 'shortages' => [], 'all_fulfilled' => false];
    }

    $totalPieces = (int)$lot['total_pieces'];
    if ($totalPieces <= 0) {
        return ['success' => false, 'message' => 'Lot has 0 pieces', 'issued_items' => [], 'shortages' => [], 'all_fulfilled' => false];
    }

    if (!$req['recipe']) {
        return ['success' => true, 'message' => 'No active recipe configured for product', 'issued_items' => [], 'shortages' => [], 'all_fulfilled' => true];
    }

    $items = $req['items'];
    if (empty($items)) {
        return ['success' => true, 'message' => 'Recipe has no items', 'issued_items' => [], 'shortages' => [], 'all_fulfilled' => true];
    }

    $issuedItems = [];
    $shortages = [];
    $totalIssueCost = 0.00;
    $itemsToIssue = [];

    foreach ($items as $it) {
        $matId = (int)$it['material_id'];
        $batchRequired = round((float)$it['batch_required'], 2);

        $issStmt = $db->prepare("SELECT COALESCE(SUM(mii.quantity), 0)
                                 FROM material_issue_items mii
                                 JOIN material_issues mi ON mii.issue_id = mi.id
                                 WHERE mi.lot_id = ? AND mii.material_id = ?");
        $issStmt->execute([$lotId, $matId]);
        $alreadyIssued = (float)$issStmt->fetchColumn();

        $pendingToIssue = round(max(0, $batchRequired - $alreadyIssued), 2);

        $stkStmt = $db->prepare("SELECT current_stock, cost_price, name, color_id FROM materials WHERE id = ?");
        $stkStmt->execute([$matId]);
        $currMat = $stkStmt->fetch();
        $currStock = (float)($currMat['current_stock'] ?? 0);
        $unitCost = (float)($currMat['cost_price'] ?? 0);
        $colorId = !empty($currMat['color_id']) ? (int)$currMat['color_id'] : null;

        if ($pendingToIssue > 0) {
            if ($currStock >= $pendingToIssue) {
                $qtyToIssue = $pendingToIssue;
                $itemsToIssue[] = [
                    'material_id' => $matId,
                    'material_name' => $it['material_name'],
                    'material_code' => $it['material_code'],
                    'unit_code' => $it['unit_code'],
                    'color_id' => $colorId,
                    'quantity' => $qtyToIssue,
                    'unit_price' => $unitCost,
                    'total_cost' => round($qtyToIssue * $unitCost, 2)
                ];
                $totalIssueCost += round($qtyToIssue * $unitCost, 2);
            } else {
                $shortageAmount = round($pendingToIssue - max(0, $currStock), 2);
                $shortages[] = [
                    'material_id' => $matId,
                    'material_name' => $it['material_name'],
                    'material_code' => $it['material_code'],
                    'unit_code' => $it['unit_code'],
                    'batch_required' => $batchRequired,
                    'already_issued' => $alreadyIssued,
                    'pending' => $pendingToIssue,
                    'current_stock' => $currStock,
                    'shortage' => $shortageAmount
                ];

                if ($currStock > 0) {
                    $qtyToIssue = $currStock;
                    $itemsToIssue[] = [
                        'material_id' => $matId,
                        'material_name' => $it['material_name'],
                        'material_code' => $it['material_code'],
                        'unit_code' => $it['unit_code'],
                        'color_id' => $colorId,
                        'quantity' => $qtyToIssue,
                        'unit_price' => $unitCost,
                        'total_cost' => round($qtyToIssue * $unitCost, 2)
                    ];
                    $totalIssueCost += round($qtyToIssue * $unitCost, 2);
                }
            }
        }
    }

    if (!empty($itemsToIssue)) {
        $db->beginTransaction();
        try {
            $issueNum = generate_doc_number('ISS-', 'material_issues', 'issue_number');
            $issueDate = date('Y-m-d');
            $notes = "Auto-issued from Recipe for Lot #{$lot['lot_number']} ($totalPieces pcs)";

            $iStmt = $db->prepare("INSERT INTO material_issues (issue_number, issue_date, lot_id, total_cost, notes, created_by) VALUES (?, ?, ?, ?, ?, ?)");
            $iStmt->execute([$issueNum, $issueDate, $lotId, $totalIssueCost, $notes, $_SESSION['user_id'] ?? null]);
            $issueId = (int)$db->lastInsertId();

            $itemStmt = $db->prepare("INSERT INTO material_issue_items (issue_id, material_id, quantity, unit_price, total_cost) VALUES (?, ?, ?, ?, ?)");
            $upMat = $db->prepare("UPDATE materials SET current_stock = current_stock - ? WHERE id = ?");
            $upCol = $db->prepare("UPDATE colors SET yarn_stock_kg = GREATEST(0, yarn_stock_kg - ?) WHERE id = ?");
            $whId = get_default_warehouse_id('raw');
            $txStmt = $db->prepare("INSERT INTO inventory_transactions 
                (transaction_date, item_type, material_id, color_id, lot_id, warehouse_id, transaction_type, quantity_out, unit_cost, reference_type, reference_id, remarks, created_by) 
                VALUES (?, 'Material', ?, ?, ?, ?, 'Material Issue', ?, ?, 'MATERIAL_ISSUE', ?, ?, ?)");

            foreach ($itemsToIssue as $iss) {
                $itemStmt->execute([$issueId, $iss['material_id'], $iss['quantity'], $iss['unit_price'], $iss['total_cost']]);
                $upMat->execute([$iss['quantity'], $iss['material_id']]);
                if (!empty($iss['color_id'])) {
                    $upCol->execute([$iss['quantity'], $iss['color_id']]);
                }
                $txStmt->execute([$issueDate, $iss['material_id'], $iss['color_id'], $lotId, $whId, $iss['quantity'], $iss['unit_price'], $issueId, "Auto recipe allocation for Lot #{$lot['lot_number']}", $_SESSION['user_id'] ?? null]);
            }

            log_audit('AUTO_ISSUE_MATERIAL', 'material_issues', $issueId, null, [
                'lot_id' => $lotId,
                'items_count' => count($itemsToIssue),
                'total_cost' => $totalIssueCost
            ]);

            $db->commit();
            $issuedItems = $itemsToIssue;
        } catch (Exception $e) {
            $db->rollBack();
            error_log("Failed to auto issue materials: " . $e->getMessage());
        }
    }

    return [
        'success' => true,
        'issued_items' => $issuedItems,
        'shortages' => $shortages,
        'total_shortage_items' => count($shortages),
        'all_fulfilled' => empty($shortages)
    ];
}

/**
 * Calculate required cutting pieces for garment elements based on lot pieces and anatomy breakdown
 *
 * E.g., if a lot has 100 waistcoats/sweaters with 80 sleeved and 20 sleeveless:
 * Sleeves (2 per piece) -> 80 * 2 = 160 sleeves.
 * Front/Back (1 per piece) -> 100 * 1 = 100 fronts, 100 backs.
 *
 * @param array $productElements List of elements from product_elements table
 * @param int $totalPieces Total lot pieces
 * @param bool $hasAnatomyVariants Whether lot has anatomy breakdown (sleeves vs sleeveless)
 * @param array $anatomyBreakdown Breakdown array with keys 'with_sleeves', 'sleeveless'
 * @return array Calculated elements with batch required, target pieces, notes, and total cutting count
 */
function calculate_lot_element_requirements(array $productElements, int $totalPieces, bool $hasAnatomyVariants = false, array $anatomyBreakdown = []): array {
    $result = [];
    $totalBatchCut = 0;
    $sleevedQty = (int)($anatomyBreakdown['with_sleeves'] ?? $totalPieces);
    $sleevelessQty = (int)($anatomyBreakdown['sleeveless'] ?? 0);

    foreach ($productElements as $pe) {
        $name = trim($pe['element_name'] ?? $pe['name'] ?? '');
        $qtyPerUnit = (float)($pe['quantity'] ?? 1.0);
        $isSleeve = (bool)preg_match('/(sleeve|بازو|bazo|bazu|aasteen|آستین)/iu', $name);
        $isUpperEl = (bool)preg_match('/(upper|اپر)/iu', $name);
        $isModay = !$isUpperEl && (bool)preg_match('/(moday|armhole|موڈھ|موڈے)/iu', $name);
        $isNeck = (bool)preg_match('/(neck|gala|collar|گلا|گلہ|\bv\b)/iu', $name);
        $isCombinedNeckModay = ($isModay && $isNeck);

        if ($hasAnatomyVariants && $isSleeve) {
            $targetPieces = $sleevedQty;
            $batchCut = (int)round($qtyPerUnit * $sleevedQty);
            $calcNote = "For {$sleevedQty} sleeved pieces ({$qtyPerUnit} × {$sleevedQty} = {$batchCut})";
        } elseif ($hasAnatomyVariants && $isCombinedNeckModay) {
            $targetPieces = $totalPieces;
            $modayQty = (int)round(2.0 * $sleevelessQty);
            $batchCut = $totalPieces + $modayQty;
            $calcNote = "Neck ({$totalPieces} × 1) + Moday ({$sleevelessQty} sleeveless × 2) = {$batchCut}";
        } elseif ($hasAnatomyVariants && $isModay) {
            $targetPieces = $sleevelessQty;
            $batchCut = (int)round($qtyPerUnit * $sleevelessQty);
            $calcNote = "For {$sleevelessQty} sleeveless pieces ({$qtyPerUnit} × {$sleevelessQty} = {$batchCut}; {$sleevedQty} sleeved excluded)";
        } else {
            $targetPieces = $totalPieces;
            $batchCut = (int)round($qtyPerUnit * $totalPieces);
            $calcNote = "For all {$totalPieces} pieces ({$qtyPerUnit} × {$totalPieces} = {$batchCut})";
        }

        $totalBatchCut += $batchCut;

        $result[] = [
            'id' => $pe['id'] ?? null,
            'element_name' => $name,
            'quantity_per_unit' => $qtyPerUnit,
            'target_pieces' => $targetPieces,
            'batch_required' => $batchCut,
            'is_sleeve' => $isSleeve,
            'is_moday' => $isModay,
            'calc_note' => $calcNote,
            'original_notes' => $pe['notes'] ?? ''
        ];
    }

    return [
        'elements' => $result,
        'total_cut_pieces' => $totalBatchCut,
        'has_anatomy_variants' => $hasAnatomyVariants,
        'sleeved_qty' => $sleevedQty,
        'sleeveless_qty' => $sleevelessQty
    ];
}

/**
 * Determine how many garment pieces make up 1 planned set/unit of a product
 * (e.g. Cordset 2pc = 2 pieces [Shirt + Trouser], Cordset 3pc = 3 pieces [Shirt + Trouser + Upper]).
 */
function get_product_set_pieces(string $productType = '', string $productName = ''): int {
    $haystack = strtolower(trim($productType . ' ' . $productName));
    if ($haystack === '') {
        return 1;
    }
    if (preg_match('/\b(3\s*pc|3[\s-]*piece|three[\s-]*piece)\b/i', $haystack)) {
        return 3;
    }
    if (preg_match('/\b(2\s*pc|2[\s-]*piece|two[\s-]*piece|cord\s*set|co-?ord)\b/i', $haystack)) {
        return 2;
    }
    return 1;
}

/**
 * Resolve the effective target piece count for a given (lot, operation) pair.
 * Handles Style Anatomy variants (gersi -> sleeved, sendo -> sleeveless) and
 * multi-piece Cordsets (per-piece Cutting/Safty/Tankay/MallPress = sets * set_pieces).
 *
 * @return array{target:int, unit_note:string}
 */
function get_lot_operation_target(array $lot, array $op): array {
    $base = max(0, (int)($lot['total_pieces'] ?? 0));
    $opCode = strtolower(trim((string)($op['op_code'] ?? $op['code'] ?? '')));
    $opName = strtolower(trim((string)($op['op_name'] ?? $op['name'] ?? '')));
    $opKey = trim($opCode . ' ' . $opName);

    $hasAnatomy = !empty($lot['has_anatomy_variants']) && !empty($lot['anatomy_breakdown']);
    if ($hasAnatomy) {
        $ab = is_array($lot['anatomy_breakdown'])
            ? $lot['anatomy_breakdown']
            : (json_decode((string)$lot['anatomy_breakdown'], true) ?: []);
        $sleevedQty = (int)($ab['with_sleeves'] ?? $ab['sleeved'] ?? 0);
        $sleevelessQty = (int)($ab['sleeveless'] ?? 0);
        if ($sleevedQty > 0 && strpos($opKey, 'gersi') !== false && strpos($opKey, 'sendo') === false) {
            return ['target' => $sleevedQty, 'unit_note' => 'Sleeved'];
        }
        if ($sleevelessQty > 0 && strpos($opKey, 'sendo') !== false) {
            return ['target' => $sleevelessQty, 'unit_note' => 'Sleeveless'];
        }
        if ($sleevelessQty > 0 && ($opCode === 'op-moday' || (preg_match('/\bmoday\b/i', $opName) && strpos($opKey, 'modaygents') === false))) {
            return ['target' => $sleevelessQty, 'unit_note' => 'Sleeveless'];
        }
        $prodStr = strtolower(trim((string)($lot['product_type'] ?? '') . ' ' . (string)($lot['product_name'] ?? '')));
        if ($sleevedQty > 0 && strpos($prodStr, 'shawl') !== false && ($opCode === 'op-tankay' || preg_match('/\btankay\b/i', $opName))) {
            return ['target' => $sleevedQty, 'unit_note' => 'Shawl Bazo'];
        }
    }

    $setPieces = get_product_set_pieces((string)($lot['product_type'] ?? ''), (string)($lot['product_name'] ?? ''));
    if ($setPieces > 1 && $base > 0) {
        $isMultiPieceOp = (
            in_array($opCode, ['op-katai', 'op-cut', 'op-safty', 'op-tankay', 'op-mpress'], true)
            || preg_match('/\b(katai|cutting|safty|safety|overlock|tankay|taanke|mall\s*press|mallpress)\b/i', $opName)
        );
        if ($isMultiPieceOp) {
            return ['target' => $base * $setPieces, 'unit_note' => "{$setPieces}pc Set"];
        }
    }

    return ['target' => $base, 'unit_note' => ''];
}

/**
 * Filter a product's element rows for a specific lot, excluding any optional
 * elements unchecked during lot creation (stored in anatomy_breakdown.excluded_elements).
 */
function filter_lot_included_elements(array $elements, array $lot): array {
    if (empty($elements) || empty($lot['anatomy_breakdown'])) {
        return $elements;
    }
    $ab = is_array($lot['anatomy_breakdown'])
        ? $lot['anatomy_breakdown']
        : (json_decode((string)$lot['anatomy_breakdown'], true) ?: []);
    $excluded = array_map('intval', (array)($ab['excluded_elements'] ?? []));
    if (empty($excluded)) {
        return $elements;
    }
    return array_values(array_filter($elements, function ($el) use ($excluded) {
        $eid = (int)($el['id'] ?? 0);
        return $eid <= 0 || !in_array($eid, $excluded, true);
    }));
}

/**
 * Sequential Workflow Stage Allowance & Capacity Verification
 *
 * Ensures that in any workflow sequence (e.g. Seq 1: Knitting -> Seq 2: Press -> Seq 3: Katai -> Seq 4: Tailor),
 * each subsequent stage can ONLY produce up to the good pieces completed by its preceding workflow stage.
 * If the preceding stage has produced 100 pieces out of a 200-piece lot, the current stage's cumulative
 * good pieces cannot exceed 100 pieces (i.e. maximum available now = 100 - already_done_in_current_stage).
 *
 * @param int $lotId
 * @param int $operationId
 * @return array [
 *   'lot_id' => int,
 *   'operation_id' => int,
 *   'total_pieces' => int,
 *   'current_good' => int,
 *   'pending_balance' => int,
 *   'predecessor' => array|null,
 *   'max_available' => int,
 *   'is_blocked' => bool,
 *   'suggested_qty' => int
 * ]
 */
function get_lot_stage_sequence_allowance(int $lotId, int $operationId): array {
    $db = get_db();

    // 1. Get lot total pieces
    $lotStmt = $db->prepare("SELECT total_pieces FROM lots WHERE id = ?");
    $lotStmt->execute([$lotId]);
    $totalPieces = (int)$lotStmt->fetchColumn();

    // 2. Get current operation sequence in this lot
    $seqStmt = $db->prepare("SELECT sequence FROM lot_workflow_steps WHERE lot_id = ? AND operation_id = ?");
    $seqStmt->execute([$lotId, $operationId]);
    $currSeq = $seqStmt->fetchColumn();

    if ($currSeq === false) {
        // Fallback for sub-operations
        $subStmt = $db->prepare("SELECT lws.sequence FROM operations o JOIN lot_workflow_steps lws ON o.parent_id = lws.operation_id WHERE o.id = ? AND lws.lot_id = ?");
        $subStmt->execute([$operationId, $lotId]);
        $currSeq = $subStmt->fetchColumn();
        if ($currSeq === false) {
            $currSeq = (int)$db->query("SELECT sequence FROM operations WHERE id = " . (int)$operationId)->fetchColumn();
        }
    }
    $currSeq = (float)$currSeq;

    // 3. Find preceding workflow steps with sequence < currSeq
    $prevStepsStmt = $db->prepare("SELECT lws.operation_id, o.name AS op_name, lws.sequence, lws.is_mandatory
                                   FROM lot_workflow_steps lws
                                   JOIN operations o ON lws.operation_id = o.id
                                   WHERE lws.lot_id = ? AND lws.sequence < ?
                                   ORDER BY lws.sequence DESC");
    $prevStepsStmt->execute([$lotId, $currSeq]);
    $prevSteps = $prevStepsStmt->fetchAll();

    // Fallback if no lot_workflow_steps exist
    if (empty($prevSteps) && $currSeq > 1) {
        $prevOpsStmt = $db->prepare("SELECT id AS operation_id, name AS op_name, sequence, 1 AS is_mandatory
                                     FROM operations
                                     WHERE is_active = 1 AND sequence < ?
                                     ORDER BY sequence DESC");
        $prevOpsStmt->execute([$currSeq]);
        $prevSteps = $prevOpsStmt->fetchAll();
    }

    // 4. Current stage good done
    $curGoodStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = ? AND operation_id = ?");
    $curGoodStmt->execute([$lotId, $operationId]);
    $currentGood = (int)$curGoodStmt->fetchColumn();
    $pendingBalance = max(0, $totalPieces - $currentGood);

    // 5. Predecessor calculations
    $predecessor = null;
    if (!empty($prevSteps)) {
        // Immediate preceding step
        $chosenPrev = $prevSteps[0];
        // If immediate preceding step is optional and has 0 output, search for closest preceding mandatory step
        if (isset($chosenPrev['is_mandatory']) && (int)$chosenPrev['is_mandatory'] === 0) {
            $chkImmGood = (int)$db->prepare("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = ? AND operation_id = ?")
                                  ->execute([$lotId, (int)$chosenPrev['operation_id']]) ? $db->query("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = $lotId AND operation_id = {$chosenPrev['operation_id']}")->fetchColumn() : 0;
            if ($chkImmGood === 0) {
                foreach ($prevSteps as $ps) {
                    if (!empty($ps['is_mandatory'])) {
                        $chosenPrev = $ps;
                        break;
                    }
                }
            }
        }

        $prevOpId = (int)$chosenPrev['operation_id'];
        $prevOpName = $chosenPrev['op_name'];
        $prevSeq = (float)$chosenPrev['sequence'];

        $pGoodStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = ? AND operation_id = ?");
        $pGoodStmt->execute([$lotId, $prevOpId]);
        $prevGoodDone = (int)$pGoodStmt->fetchColumn();

        $maxAvailable = max(0, $prevGoodDone - $currentGood);
        $maxAvailable = min($maxAvailable, $pendingBalance);

        $predecessor = [
            'operation_id' => $prevOpId,
            'op_name' => $prevOpName,
            'sequence' => $prevSeq,
            'good_done' => $prevGoodDone,
        ];
    } else {
        // First stage in workflow (e.g. Knitting/Operator) - available capacity is lot remaining pieces
        $prevGoodDone = $totalPieces;
        $maxAvailable = $pendingBalance;
    }

    $isBlocked = ($maxAvailable <= 0 && $pendingBalance > 0);

    return [
        'lot_id' => $lotId,
        'operation_id' => $operationId,
        'total_pieces' => $totalPieces,
        'current_good' => $currentGood,
        'pending_balance' => $pendingBalance,
        'predecessor' => $predecessor,
        'max_available' => $maxAvailable,
        'is_blocked' => $isBlocked,
        'suggested_qty' => min($pendingBalance, $maxAvailable)
    ];
}

/**
 * Ensure production_adjustments tracking table exists (idempotent).
 */
function ensure_production_adjustments_schema(PDO $db): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $db->exec("CREATE TABLE IF NOT EXISTS `production_adjustments` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `lot_id` INT NOT NULL,
        `source_entry_id` INT NULL,
        `source_operation_id` INT NULL,
        `target_entry_id` INT NOT NULL,
        `target_operation_id` INT NOT NULL,
        `worker_id` INT NOT NULL,
        `original_qty` INT NOT NULL,
        `adjusted_qty` INT NOT NULL,
        `qty_diff` INT NOT NULL,
        `original_labour` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `adjusted_labour` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `labour_diff` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `reason` VARCHAR(500) NOT NULL,
        `created_by` INT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (`lot_id`) REFERENCES `lots`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/**
 * Compute Fast Production Desk capacity allowing out-of-order entries when preceding
 * stages haven't reported yet, while honoring any confirmed defective/shortage caps.
 */
function get_fast_desk_stage_cap(int $lotId, int $operationId): array {
    $db = get_db();

    $lotStmt = $db->prepare("SELECT total_pieces FROM lots WHERE id = ?");
    $lotStmt->execute([$lotId]);
    $totalPieces = (int)$lotStmt->fetchColumn();

    $curStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) AS good_done, COALESCE(SUM(rejected_qty), 0) AS rej_done FROM production_entries WHERE lot_id = ? AND operation_id = ?");
    $curStmt->execute([$lotId, $operationId]);
    $curRow = $curStmt->fetch(PDO::FETCH_ASSOC);
    $currentGood = (int)($curRow['good_done'] ?? 0);
    $currentRej = (int)($curRow['rej_done'] ?? 0);
    $pendingBalance = max(0, $totalPieces - ($currentGood + $currentRej));

    $stepsStmt = $db->prepare("SELECT lws.operation_id, lws.sequence, o.name AS op_name
                               FROM lot_workflow_steps lws
                               JOIN operations o ON lws.operation_id = o.id
                               WHERE lws.lot_id = ?
                               ORDER BY lws.sequence ASC, lws.id ASC");
    $stepsStmt->execute([$lotId]);
    $steps = $stepsStmt->fetchAll(PDO::FETCH_ASSOC);

    $currSeq = null;
    foreach ($steps as $s) {
        if ((int)$s['operation_id'] === $operationId) {
            $currSeq = (float)$s['sequence'];
            break;
        }
    }

    $runningCap = $totalPieces;
    $predecessor = null;

    if ($currSeq !== null) {
        $stStatsStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) AS g, COALESCE(SUM(rejected_qty), 0) AS r FROM production_entries WHERE lot_id = ? AND operation_id = ?");
        foreach ($steps as $s) {
            if ((float)$s['sequence'] >= $currSeq) break;
            $sOpId = (int)$s['operation_id'];
            $stStatsStmt->execute([$lotId, $sOpId]);
            $sr = $stStatsStmt->fetch(PDO::FETCH_ASSOC);
            $sGood = (int)($sr['g'] ?? 0);
            $sRej = (int)($sr['r'] ?? 0);

            if ($sGood + $sRej >= $runningCap && ($sGood > 0 || $sRej > 0)) {
                $runningCap = min($runningCap, $sGood);
            } elseif ($sRej > 0) {
                $runningCap = min($runningCap, max(0, $runningCap - $sRej));
            }

            $predecessor = [
                'operation_id' => $sOpId,
                'op_name' => $s['op_name'],
                'sequence' => (float)$s['sequence'],
                'good_done' => $sGood,
                'rejected_done' => $sRej,
            ];
        }
    }

    $maxAvailable = max(0, min($pendingBalance, $runningCap - ($currentGood + $currentRej)));
    $isBlocked = ($maxAvailable <= 0 && $pendingBalance > 0 && $runningCap < $totalPieces && ($currentGood + $currentRej) >= $runningCap);

    if (!$predecessor) {
        $suggestedQty = $maxAvailable;
    } elseif ($predecessor['good_done'] > ($currentGood + $currentRej)) {
        $suggestedQty = min($maxAvailable, $predecessor['good_done'] - ($currentGood + $currentRej));
    } else {
        $suggestedQty = 0;
    }

    return [
        'lot_id' => $lotId,
        'operation_id' => $operationId,
        'total_pieces' => $totalPieces,
        'current_good' => $currentGood,
        'current_rejected' => $currentRej,
        'pending_balance' => $pendingBalance,
        'effective_cap' => $runningCap,
        'predecessor' => $predecessor,
        'max_available' => $maxAvailable,
        'is_blocked' => $isBlocked,
        'suggested_qty' => $suggestedQty,
    ];
}

/**
 * Calculate allowable pieces per variant and per color for a given workflow stage on a lot.
 * Strictly guarantees that if a color had rejections in a preceding stage (e.g., 1 piece of 1192 rejected in Stitching),
 * subsequent stages automatically restrict that exact color to the passed good quantity (e.g., 49 instead of 50),
 * preventing users from shifting defective pieces across colors.
 *
 * @param int $lotId
 * @param int $operationId
 * @return array
 */
function get_lot_variant_stage_allowance(int $lotId, int $operationId): array {
    $db = get_db();

    // 1. Get current operation sequence in this lot
    $seqStmt = $db->prepare("SELECT sequence FROM lot_workflow_steps WHERE lot_id = ? AND operation_id = ?");
    $seqStmt->execute([$lotId, $operationId]);
    $currSeq = $seqStmt->fetchColumn();

    if ($currSeq === false) {
        // Fallback for sub-operations
        $subStmt = $db->prepare("SELECT lws.sequence FROM operations o JOIN lot_workflow_steps lws ON o.parent_id = lws.operation_id WHERE o.id = ? AND lws.lot_id = ?");
        $subStmt->execute([$operationId, $lotId]);
        $currSeq = $subStmt->fetchColumn();
        if ($currSeq === false) {
            $currSeq = (int)$db->query("SELECT sequence FROM operations WHERE id = $operationId")->fetchColumn();
        }
    }
    $currSeq = (float)$currSeq;

    // 2. Fetch all variants planned for this lot
    $vStmt = $db->prepare("SELECT lv.color_id, lv.size_id, lv.quantity AS planned, 
                                  c.name AS color_name, COALESCE(c.color_code, c.name) AS color_code,
                                  s.name AS size_name, s.code AS size_code
                           FROM lot_variants lv
                           JOIN colors c ON lv.color_id = c.id
                           JOIN sizes s ON lv.size_id = s.id
                           WHERE lv.lot_id = ?");
    $vStmt->execute([$lotId]);
    $lotVariants = $vStmt->fetchAll();

    // 3. Find preceding workflow steps with sequence < currSeq
    $prevStepsStmt = $db->prepare("SELECT lws.operation_id, o.name AS op_name, lws.sequence
                                   FROM lot_workflow_steps lws
                                   JOIN operations o ON lws.operation_id = o.id
                                   WHERE lws.lot_id = ? AND lws.sequence < ?
                                   ORDER BY lws.sequence DESC");
    $prevStepsStmt->execute([$lotId, $currSeq]);
    $prevSteps = $prevStepsStmt->fetchAll();

    // Check total output of immediate preceding step (e.g. Operator Entry before Cutting)
    $prevOpTotalGood = null;
    if (!empty($prevSteps)) {
        $immPrevOpId = (int)$prevSteps[0]['operation_id'];
        $totStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = ? AND operation_id = ?");
        $totStmt->execute([$lotId, $immPrevOpId]);
        $prevOpTotalGood = (int)$totStmt->fetchColumn();
    }

    $prevColorOpId = null;
    $prevColorOpName = null;

    // Find the closest preceding step that has color-tracked production entries
    foreach ($prevSteps as $ps) {
        $chkStmt = $db->prepare("SELECT COUNT(*) FROM production_entries WHERE lot_id = ? AND operation_id = ? AND color_id IS NOT NULL");
        $chkStmt->execute([$lotId, $ps['operation_id']]);
        if ((int)$chkStmt->fetchColumn() > 0) {
            $prevColorOpId = (int)$ps['operation_id'];
            $prevColorOpName = $ps['op_name'];
            break;
        }
    }

    // 4. Query already recorded good quantities, rejections, and rework in current operation
    $curDoneStmt = $db->prepare("SELECT color_id, size_id, 
                                        COALESCE(SUM(good_qty), 0) AS good_done, 
                                        COALESCE(SUM(rejected_qty), 0) AS rejected_done,
                                        COALESCE(SUM(rework_qty), 0) AS rework_done
                                 FROM production_entries 
                                 WHERE lot_id = ? AND operation_id = ? AND color_id IS NOT NULL
                                 GROUP BY color_id, size_id");
    $curDoneStmt->execute([$lotId, $operationId]);
    $currentDoneMap = [];
    while ($cd = $curDoneStmt->fetch()) {
        $currentDoneMap[$cd['color_id'] . '_' . $cd['size_id']] = [
            'good_done' => (int)$cd['good_done'],
            'rejected_done' => (int)$cd['rejected_done'],
            'rework_done' => (int)$cd['rework_done']
        ];
    }

    // 5. Query previous operation's outputs per variant if preceding color stage exists
    $prevGoodMap = [];
    $prevColorGoodTotals = [];
    $prevColorRejTotals = [];
    $prevColorRewTotals = [];
    if ($prevColorOpId !== null) {
        $pStmt = $db->prepare("SELECT color_id, size_id, 
                                      COALESCE(SUM(good_qty), 0) AS good_done,
                                      COALESCE(SUM(rejected_qty), 0) AS rejected_done,
                                      COALESCE(SUM(rework_qty), 0) AS rework_done
                               FROM production_entries
                               WHERE lot_id = ? AND operation_id = ? AND color_id IS NOT NULL
                               GROUP BY color_id, size_id");
        $pStmt->execute([$lotId, $prevColorOpId]);
        while ($pRow = $pStmt->fetch()) {
            $k = $pRow['color_id'] . '_' . $pRow['size_id'];
            $prevGoodMap[$k] = [
                'good_done' => (int)$pRow['good_done'],
                'rejected_done' => (int)$pRow['rejected_done'],
                'rework_done' => (int)$pRow['rework_done']
            ];
            $cId = (int)$pRow['color_id'];
            $prevColorGoodTotals[$cId] = ($prevColorGoodTotals[$cId] ?? 0) + (int)$pRow['good_done'];
            $prevColorRejTotals[$cId] = ($prevColorRejTotals[$cId] ?? 0) + (int)$pRow['rejected_done'];
            $prevColorRewTotals[$cId] = ($prevColorRewTotals[$cId] ?? 0) + (int)$pRow['rework_done'];
        }
    }

    // 6. Build allowance matrix
    $variantAllowances = [];
    $colorAllowances = [];

    foreach ($lotVariants as $lv) {
        $cId = (int)$lv['color_id'];
        $sId = (int)$lv['size_id'];
        $k = $cId . '_' . $sId;
        $planned = (int)$lv['planned'];

        $curDone = (int)($currentDoneMap[$k]['good_done'] ?? 0);
        $curRej = (int)($currentDoneMap[$k]['rejected_done'] ?? 0);
        $curRew = (int)($currentDoneMap[$k]['rework_done'] ?? 0);

        if ($prevColorOpId !== null) {
            // Preceding color stage exists: allowable is good pieces passed from prev stage
            $prevGood = (int)($prevGoodMap[$k]['good_done'] ?? 0);
            $prevRej = (int)($prevGoodMap[$k]['rejected_done'] ?? 0);
            $prevRew = (int)($prevGoodMap[$k]['rework_done'] ?? 0);
            $prevUnproduced = max(0, $planned - ($prevGood + $prevRej + $prevRew));
            $allowable = min($planned, $prevGood);
            if ($prevOpTotalGood !== null) {
                $allowable = min($allowable, (int)$prevOpTotalGood);
            }
        } elseif (!empty($prevSteps)) {
            // Preceding stage exists in workflow (e.g. Cutting before Tailoring, Tailoring before Safety)
            // Allowable is strictly bounded by what was completed in immediate preceding stage
            $prevGood = min($planned, (int)$prevOpTotalGood);
            $prevRej = 0;
            $prevRew = 0;
            $prevUnproduced = max(0, $planned - $prevGood);
            $allowable = $prevGood;
            if (empty($prevColorOpName) && !empty($prevSteps[0]['op_name'])) {
                $prevColorOpName = $prevSteps[0]['op_name'];
            }
        } else {
            // First stage in lot workflow: bounded by planned quantity
            $prevGood = $planned;
            $prevRej = 0;
            $prevRew = 0;
            $prevUnproduced = 0;
            $allowable = $planned;
        }

        $pending = max(0, $allowable - $curDone);
        $curUnproduced = max(0, $allowable - ($curDone + $curRej + $curRew));

        $variantAllowances[$k] = [
            'color_id' => $cId,
            'color_name' => $lv['color_name'],
            'color_code' => $lv['color_code'],
            'size_id' => $sId,
            'size_name' => $lv['size_name'],
            'size_code' => $lv['size_code'],
            'planned' => $planned,
            'prev_stage_good' => $prevGood,
            'prev_stage_rejected' => $prevRej,
            'prev_stage_rework' => $prevRew,
            'prev_stage_unproduced' => $prevUnproduced,
            'allowable' => $allowable,
            'current_done' => $curDone,
            'current_rejected' => $curRej,
            'current_rework' => $curRew,
            'pending' => $pending,
            'current_unproduced' => $curUnproduced
        ];

        // Color aggregated allowances
        if (!isset($colorAllowances[$cId])) {
            $colorAllowances[$cId] = [
                'color_id' => $cId,
                'color_name' => $lv['color_name'],
                'color_code' => $lv['color_code'],
                'planned' => 0,
                'prev_stage_good' => 0,
                'prev_stage_rejected' => 0,
                'prev_stage_rework' => 0,
                'prev_stage_unproduced' => 0,
                'allowable' => 0,
                'current_done' => 0,
                'current_rejected' => 0,
                'current_rework' => 0,
                'pending' => 0,
                'current_unproduced' => 0
            ];
        }
        $colorAllowances[$cId]['planned'] += $planned;
        $colorAllowances[$cId]['prev_stage_good'] += $prevGood;
        $colorAllowances[$cId]['prev_stage_rejected'] += $prevRej;
        $colorAllowances[$cId]['prev_stage_rework'] += $prevRew;
        $colorAllowances[$cId]['prev_stage_unproduced'] += $prevUnproduced;
        $colorAllowances[$cId]['allowable'] += $allowable;
        $colorAllowances[$cId]['current_done'] += $curDone;
        $colorAllowances[$cId]['current_rejected'] += $curRej;
        $colorAllowances[$cId]['current_rework'] += $curRew;
        $colorAllowances[$cId]['pending'] += $pending;
        $colorAllowances[$cId]['current_unproduced'] += $curUnproduced;
    }

    return [
        'has_prev_color_stage' => ($prevColorOpId !== null),
        'prev_operation_id' => $prevColorOpId,
        'prev_operation_name' => $prevColorOpName,
        'prev_stage_total_good' => $prevOpTotalGood,
        'prev_stage_total_rejected' => array_sum($prevColorRejTotals),
        'prev_stage_total_rework' => array_sum($prevColorRewTotals),
        'variants' => $variantAllowances,
        'colors' => $colorAllowances
    ];
}

/**
 * Determine the immediate next workflow operation for a lot after a given operation.
 * Supports both signatures: (int $lotId, int $currentOpId) or (PDO $db, int $lotId, int $currentOpId)
 * 
 * @param mixed $arg1 Lot ID or PDO instance
 * @param mixed $arg2 Current Op ID or Lot ID
 * @param int|null $arg3 Current Op ID if $arg1 is PDO
 * @return array|null Next operation info ['operation_id', 'op_name', 'op_code', 'sequence', 'default_mode'] or null if final step.
 */
function get_next_lot_workflow_operation(mixed $arg1, mixed $arg2, ?int $arg3 = null): ?array {
    $db = get_db();
    if ($arg1 instanceof PDO) {
        $lotId = (int)$arg2;
        $currentOpId = (int)$arg3;
    } else {
        $lotId = (int)$arg1;
        $currentOpId = (int)$arg2;
    }

    // Query all applicable operations in chronological sequence for this lot
    $stmt = $db->prepare("SELECT o.id AS operation_id, o.name AS op_name, o.code AS op_code,
                                 COALESCE(lws.sequence, o.sequence) AS sequence,
                                 COALESCE(lws.sequence, (COALESCE(p_op.sequence, 10) + (o.sequence / 100))) AS effective_seq
                          FROM operations o
                          LEFT JOIN lot_workflow_steps lws ON lws.operation_id = o.id AND lws.lot_id = ?
                          LEFT JOIN operations p_op ON o.parent_id = p_op.id
                          WHERE (lws.lot_id = ? OR o.parent_id IN (SELECT operation_id FROM lot_workflow_steps WHERE lot_id = ?))
                            AND o.is_active = 1
                          ORDER BY effective_seq ASC, o.id ASC");
    $stmt->execute([$lotId, $lotId, $lotId]);
    $ops = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $foundCurrent = false;
    foreach ($ops as $op) {
        if ($foundCurrent) {
            $nameLower = strtolower($op['op_name']);
            $code = $op['op_code'] ?? '';
            $mode = 'matrix';
            if (str_contains($nameLower, 'cut') || $code === 'OP-CUT') {
                $mode = 'cutting';
            } elseif (str_contains($nameLower, 'operator') || str_contains($nameLower, 'knitt') || $code === 'OP-OPERATOR') {
                $mode = 'operator_initial';
            }
            $op['default_mode'] = $mode;
            return $op;
        }
        if ((int)$op['operation_id'] === $currentOpId) {
            $foundCurrent = true;
        }
    }
    return null;
}

/**
 * Redirect to the next operation in a lot's workflow or lot overview upon step completion.
 */
function redirect_next_production_step(int $lotId, int $operationId, string $message, string $fallbackMode = 'matrix'): void {
    $nextOp = get_next_lot_workflow_operation($lotId, $operationId);
    if ($nextOp) {
        $nextOpId = (int)$nextOp['operation_id'];
        $nextMode = $nextOp['default_mode'] ?? $fallbackMode;
        $message .= " — Next stage loaded: {$nextOp['op_name']}";
        redirect("modules/production/index.php?lot_id=$lotId&operation_id=$nextOpId&mode=$nextMode", $message);
    } else {
        $message .= " — All workflow stages for this lot are complete!";
        redirect("modules/production/index.php?lot_id=$lotId", $message);
    }
}

/**
 * Fetch a worker's latest ledger running balance, materializing their opening_balance
 * row in worker_ledger if no ledger rows exist yet so SUM(credit)-SUM(debit) stays in sync.
 */
function get_worker_ledger_last_balance(PDO $db, int $workerId): float {
    $balStmt = $db->prepare("SELECT running_balance FROM worker_ledger WHERE worker_id = ? ORDER BY id DESC LIMIT 1");
    $balStmt->execute([$workerId]);
    $lastBal = $balStmt->fetchColumn();
    if ($lastBal !== false) {
        return (float)$lastBal;
    }

    $wStmt = $db->prepare("SELECT opening_balance, joining_date FROM workers WHERE id = ?");
    $wStmt->execute([$workerId]);
    $wRow = $wStmt->fetch();
    $openBal = $wRow ? (float)$wRow['opening_balance'] : 0.00;
    if ($openBal != 0.0) {
        $credit = $openBal > 0 ? $openBal : 0.00;
        $debit = $openBal < 0 ? abs($openBal) : 0.00;
        $txDate = !empty($wRow['joining_date']) ? $wRow['joining_date'] : date('Y-m-d');
        $db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, debit, credit, running_balance, description, created_by)
                      VALUES (?, ?, 'Opening Balance', 'OPENING', ?, ?, ?, 'Initial opening balance', ?)")
           ->execute([$workerId, $txDate, $debit, $credit, $openBal, $_SESSION['user_id'] ?? null]);
    }
    return $openBal;
}

/**
 * Determine whether a Worker, Customer, or Supplier already has actual ledger activity
 * (anything other than an initial Opening Balance row, or linked production/payment/dispatch/purchase rows).
 * Opening balance can only be edited while ledger activity has NOT started yet.
 */
function has_party_ledger_started(PDO $db, string $partyType, int $partyId): bool {
    if ($partyId <= 0) {
        return false;
    }
    if ($partyType === 'worker') {
        $st = $db->prepare("SELECT
            (SELECT COUNT(*) FROM worker_ledger WHERE worker_id = ? AND transaction_type != 'Opening Balance') +
            (SELECT COUNT(*) FROM production_entries WHERE worker_id = ?) +
            (SELECT COUNT(*) FROM worker_payments WHERE worker_id = ?)");
        $st->execute([$partyId, $partyId, $partyId]);
        return ((int)$st->fetchColumn()) > 0;
    }
    if ($partyType === 'customer') {
        $st = $db->prepare("SELECT
            (SELECT COUNT(*) FROM customer_ledger WHERE customer_id = ? AND transaction_type != 'Opening Balance') +
            (SELECT COUNT(*) FROM dispatches WHERE customer_id = ?)");
        $st->execute([$partyId, $partyId]);
        return ((int)$st->fetchColumn()) > 0;
    }
    if ($partyType === 'supplier') {
        $st = $db->prepare("SELECT
            (SELECT COUNT(*) FROM supplier_ledger WHERE supplier_id = ? AND transaction_type != 'Opening Balance') +
            (SELECT COUNT(*) FROM material_purchases WHERE supplier_id = ?)");
        $st->execute([$partyId, $partyId]);
        return ((int)$st->fetchColumn()) > 0;
    }
    return true;
}

/**
 * Update a Worker, Customer, or Supplier opening_balance before any ledger activity exists,
 * keeping any initial Opening Balance ledger row synchronized.
 */
function sync_party_opening_balance(PDO $db, string $partyType, int $partyId, float $newOpeningBalance, ?string $txDate = null): void {
    if ($partyId <= 0) {
        return;
    }
    if (has_party_ledger_started($db, $partyType, $partyId)) {
        throw new RuntimeException('Opening Balance cannot be changed because ledger entries already exist.');
    }

    $bal = round($newOpeningBalance, 2);
    $dateVal = ($txDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $txDate)) ? $txDate : date('Y-m-d');
    $userId = $_SESSION['user_id'] ?? null;

    if ($partyType === 'worker') {
        $db->prepare("UPDATE workers SET opening_balance = ? WHERE id = ?")->execute([$bal, $partyId]);
        $db->prepare("DELETE FROM worker_ledger WHERE worker_id = ? AND transaction_type = 'Opening Balance'")->execute([$partyId]);
        if (abs($bal) > 0.001) {
            $credit = $bal > 0 ? $bal : 0.00;
            $debit  = $bal < 0 ? abs($bal) : 0.00;
            $db->prepare("INSERT INTO worker_ledger
                (worker_id, transaction_date, transaction_type, reference_type, debit, credit, running_balance, description, created_by)
                VALUES (?, ?, 'Opening Balance', 'OPENING', ?, ?, ?, 'Initial opening balance', ?)")
               ->execute([$partyId, $dateVal, $debit, $credit, $bal, $userId]);
        }
        return;
    }

    if ($partyType === 'customer') {
        $db->prepare("UPDATE customers SET opening_balance = ? WHERE id = ?")->execute([$bal, $partyId]);
        $db->prepare("DELETE FROM customer_ledger WHERE customer_id = ? AND transaction_type = 'Opening Balance'")->execute([$partyId]);
        if (abs($bal) > 0.001) {
            $debit  = $bal > 0 ? $bal : 0.00;
            $credit = $bal < 0 ? abs($bal) : 0.00;
            $db->prepare("INSERT INTO customer_ledger
                (customer_id, transaction_date, transaction_type, reference_type, debit, credit, running_balance, description, created_by)
                VALUES (?, ?, 'Opening Balance', 'OPENING', ?, ?, ?, 'Initial opening balance', ?)")
               ->execute([$partyId, $dateVal, $debit, $credit, $bal, $userId]);
        }
        return;
    }

    if ($partyType === 'supplier') {
        $db->prepare("UPDATE suppliers SET opening_balance = ? WHERE id = ?")->execute([$bal, $partyId]);
        // Supplier balance = suppliers.opening_balance + billed - paid, so remove any stray Opening Balance rows
        $db->prepare("DELETE FROM supplier_ledger WHERE supplier_id = ? AND transaction_type = 'Opening Balance'")->execute([$partyId]);
    }
}

/**
 * Fetch a customer's latest ledger running balance, materializing their opening_balance
 * row in customer_ledger if no ledger rows exist yet so SUM(debit)-SUM(credit) stays in sync.
 */
function get_customer_ledger_last_balance(PDO $db, int $customerId): float {
    $balStmt = $db->prepare("SELECT running_balance FROM customer_ledger WHERE customer_id = ? ORDER BY id DESC LIMIT 1");
    $balStmt->execute([$customerId]);
    $lastBal = $balStmt->fetchColumn();
    if ($lastBal !== false) {
        return (float)$lastBal;
    }

    $cStmt = $db->prepare("SELECT opening_balance FROM customers WHERE id = ?");
    $cStmt->execute([$customerId]);
    $openBal = (float)$cStmt->fetchColumn();
    if ($openBal != 0.0) {
        $debit = $openBal > 0 ? $openBal : 0.00;
        $credit = $openBal < 0 ? abs($openBal) : 0.00;
        $db->prepare("INSERT INTO customer_ledger (customer_id, transaction_date, transaction_type, reference_type, debit, credit, running_balance, description, created_by)
                      VALUES (?, CURRENT_DATE(), 'Opening Balance', 'OPENING', ?, ?, ?, 'Initial opening balance', ?)")
           ->execute([$customerId, $debit, $credit, $openBal, $_SESSION['user_id'] ?? null]);
    }
    return $openBal;
}

/**
 * Determine whether an operation row represents a Packing stage (covers OP-P, OP-PC, OP-PACK,
 * operations named *Pack*, and operations inside a Packing department).
 */
function is_packing_operation(?array $opRow): bool {
    if (!$opRow) return false;
    $code = strtoupper(trim((string)($opRow['op_code'] ?? $opRow['code'] ?? '')));
    $name = trim((string)($opRow['op_name'] ?? $opRow['operation_name'] ?? $opRow['name'] ?? ''));
    $dept = trim((string)($opRow['dept_name'] ?? $opRow['department_name'] ?? $opRow['dept'] ?? ''));
    if (in_array($code, ['OP-PACK', 'OP-P', 'OP-PC'], true)) return true;
    if ($name !== '' && stripos($name, 'Pack') !== false) return true;
    if ($dept !== '' && stripos($dept, 'Pack') !== false) return true;
    return false;
}

/**
 * Synchronize Packing workflow production_entries -> packing_entries, finished_goods_stock,
 * inventory_transactions, and lot status ('Partially Packed' / 'Ready Stock').
 */
function sync_lot_packing_inventory(PDO $db, int $lotId, ?int $preferredWhId = null, bool $updateLotStatus = true, bool $allowShrink = false, ?string $entryDate = null): array {
    $lotStmt = $db->prepare("SELECT id, lot_number, product_id, design_id, total_pieces, single_size_id, status FROM lots WHERE id = ?");
    $lotStmt->execute([$lotId]);
    $lot = $lotStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lot) {
        return ['total_packed' => 0, 'total_pieces' => 0, 'new_status' => '', 'warehouse_id' => 0, 'warehouse_name' => '', 'deposited' => 0];
    }

    $lotTotal = (int)$lot['total_pieces'];
    $curStatus = (string)$lot['status'];
    $whId = ($preferredWhId && $preferredWhId > 0) ? $preferredWhId : get_default_warehouse_id('finished');
    if ($whId <= 0) {
        $whId = (int)$db->query("SELECT id FROM warehouses WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
    }
    $whName = '';
    if ($whId > 0) {
        $whQ = $db->prepare("SELECT name FROM warehouses WHERE id = ?");
        $whQ->execute([$whId]);
        $whName = (string)($whQ->fetchColumn() ?: '');
    }

    // Total good pieces recorded across Packing operation(s) in production_entries
    $opSumsStmt = $db->prepare("SELECT pe.operation_id, COALESCE(SUM(pe.good_qty), 0) AS qty
                                FROM production_entries pe
                                JOIN operations o ON pe.operation_id = o.id
                                LEFT JOIN departments dep ON o.department_id = dep.id
                                WHERE pe.lot_id = ?
                                  AND (o.code IN ('OP-PACK', 'OP-P', 'OP-PC') OR o.name LIKE '%Pack%' OR dep.name LIKE '%Pack%')
                                GROUP BY pe.operation_id");
    $opSumsStmt->execute([$lotId]);
    $opSums = $opSumsStmt->fetchAll(PDO::FETCH_ASSOC);
    $prodPackTotal = 0;
    foreach ($opSums as $os) {
        $prodPackTotal = max($prodPackTotal, (int)$os['qty']);
    }
    if ($lotTotal > 0) {
        $prodPackTotal = min($lotTotal, $prodPackTotal);
    }

    // Latest packing production entry metadata
    $metaStmt = $db->prepare("SELECT pe.worker_id, pe.rate, pe.entry_date
                              FROM production_entries pe
                              JOIN operations o ON pe.operation_id = o.id
                              LEFT JOIN departments dep ON o.department_id = dep.id
                              WHERE pe.lot_id = ?
                                AND (o.code IN ('OP-PACK', 'OP-P', 'OP-PC') OR o.name LIKE '%Pack%' OR dep.name LIKE '%Pack%')
                              ORDER BY pe.id DESC LIMIT 1");
    $metaStmt->execute([$lotId]);
    $metaRow = $metaStmt->fetch(PDO::FETCH_ASSOC);
    $pkWorkerId = !empty($metaRow['worker_id']) ? (int)$metaRow['worker_id'] : null;
    $pkRate = (float)($metaRow['rate'] ?? 0.00);
    $pkDate = $entryDate ?: (!empty($metaRow['entry_date']) ? $metaRow['entry_date'] : date('Y-m-d'));

    $pkTotal = (int)$db->query("SELECT COALESCE(SUM(packed_qty), 0) FROM packing_entries WHERE lot_id = " . (int)$lotId)->fetchColumn();
    $deposited = 0;

    if ($prodPackTotal > $pkTotal && $whId > 0) {
        $delta = $prodPackTotal - $pkTotal;
        $deposited = $delta;

        // Fetch lot color+size variants & existing packed breakdown
        $varStmt = $db->prepare("SELECT color_id, size_id, quantity FROM lot_variants WHERE lot_id = ? ORDER BY id ASC");
        $varStmt->execute([$lotId]);
        $variants = $varStmt->fetchAll(PDO::FETCH_ASSOC);

        $alreadyVarStmt = $db->prepare("SELECT color_id, size_id, COALESCE(SUM(packed_qty), 0) AS qty FROM packing_entries WHERE lot_id = ? GROUP BY color_id, size_id");
        $alreadyVarStmt->execute([$lotId]);
        $alreadyVarMap = [];
        foreach ($alreadyVarStmt->fetchAll(PDO::FETCH_ASSOC) as $av) {
            $alreadyVarMap[$av['color_id'] . '_' . $av['size_id']] = (int)$av['qty'];
        }

        $allocations = [];
        $remaining = $delta;
        if (!empty($variants)) {
            foreach ($variants as $v) {
                if ($remaining <= 0) break;
                $cId = (int)$v['color_id'];
                $sId = (int)$v['size_id'];
                $key = $cId . '_' . $sId;
                $availCap = max(0, (int)$v['quantity'] - ($alreadyVarMap[$key] ?? 0));
                if ($availCap > 0) {
                    $take = min($remaining, $availCap);
                    $allocations[] = ['color_id' => $cId, 'size_id' => $sId, 'qty' => $take];
                    $remaining -= $take;
                }
            }
            if ($remaining > 0) {
                $allocations[] = ['color_id' => (int)$variants[0]['color_id'], 'size_id' => (int)$variants[0]['size_id'], 'qty' => $remaining];
                $remaining = 0;
            }
        } else {
            $defColorId = (int)($db->query("SELECT id FROM colors ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
            $defSizeId = !empty($lot['single_size_id']) ? (int)$lot['single_size_id'] : (int)($db->query("SELECT id FROM sizes ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
            $allocations[] = ['color_id' => $defColorId, 'size_id' => $defSizeId, 'qty' => $remaining];
        }

        $insPk = $db->prepare("INSERT INTO packing_entries
            (packing_number, packing_date, lot_id, product_id, design_id, color_id, size_id, packed_qty, packing_worker_id, packing_rate, labour_amount, package_type, package_no, remarks, warehouse_id, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, 'Master Set', ?, 'Workflow Packing Operation', ?, ?)");
        $stkCheck = $db->prepare("SELECT id FROM finished_goods_stock
                                  WHERE product_id = ? AND (design_id = ? OR (design_id IS NULL AND ? IS NULL))
                                    AND color_id = ? AND size_id = ? AND lot_id = ? AND warehouse_id = ? LIMIT 1");
        $insStk = $db->prepare("INSERT INTO finished_goods_stock (product_id, design_id, color_id, size_id, lot_id, warehouse_id, current_stock, dispatched_stock, updated_at)
                                VALUES (?, ?, ?, ?, ?, ?, ?, 0, NOW())");
        $updStk = $db->prepare("UPDATE finished_goods_stock SET current_stock = current_stock + ?, updated_at = NOW() WHERE id = ?");
        $insTx = $db->prepare("INSERT INTO inventory_transactions
            (transaction_date, item_type, product_id, design_id, color_id, size_id, lot_id, warehouse_id, transaction_type, quantity_in, quantity_out, unit_cost, reference_type, reference_id, remarks, created_by)
            VALUES (?, 'Finished Goods', ?, ?, ?, ?, ?, ?, 'Packing', ?, 0.00, 0.00, 'WORKFLOW_PACKING', ?, 'Auto-packed into Finished Goods via Packing Operation', ?)");

        foreach ($allocations as $al) {
            if ($al['qty'] <= 0) continue;
            $packNum = ensure_unique_doc_number($db, 'packing_entries', 'packing_number', generate_doc_number('PKG-', 'packing_entries', 'packing_number'));
            $pkgNo = 'SET-LOT' . $lotId . '-' . $al['color_id'] . '-' . $al['size_id'];
            $insPk->execute([
                $packNum, $pkDate, $lotId, $lot['product_id'], $lot['design_id'],
                $al['color_id'], $al['size_id'], $al['qty'],
                $pkWorkerId, $pkRate, $pkgNo, $whId, $_SESSION['user_id'] ?? null
            ]);
            $packingId = (int)$db->lastInsertId();

            $stkCheck->execute([$lot['product_id'], $lot['design_id'], $lot['design_id'], $al['color_id'], $al['size_id'], $lotId, $whId]);
            $stkId = $stkCheck->fetchColumn();
            if ($stkId) {
                $updStk->execute([$al['qty'], $stkId]);
            } else {
                $insStk->execute([$lot['product_id'], $lot['design_id'], $al['color_id'], $al['size_id'], $lotId, $whId, $al['qty']]);
            }

            $insTx->execute([
                $pkDate, $lot['product_id'], $lot['design_id'], $al['color_id'], $al['size_id'],
                $lotId, $whId, $al['qty'], $packingId, $_SESSION['user_id'] ?? null
            ]);
        }
    } elseif ($allowShrink && $prodPackTotal < $pkTotal) {
        $excess = $pkTotal - $prodPackTotal;
        $wfRowsStmt = $db->prepare("SELECT * FROM packing_entries WHERE lot_id = ? AND remarks LIKE 'Workflow Packing%' ORDER BY id DESC");
        $wfRowsStmt->execute([$lotId]);
        foreach ($wfRowsStmt->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
            if ($excess <= 0) break;
            $rowQty = (int)$pRow['packed_qty'];
            $cut = min($excess, $rowQty);
            if ($cut <= 0) continue;

            if ($cut >= $rowQty) {
                $db->prepare("DELETE FROM packing_entries WHERE id = ?")->execute([(int)$pRow['id']]);
            } else {
                $db->prepare("UPDATE packing_entries SET packed_qty = packed_qty - ? WHERE id = ?")->execute([$cut, (int)$pRow['id']]);
            }

            // Deduct from finished_goods_stock cleanly (preferring row's warehouse first)
            $fgRowsStmt = $db->prepare("SELECT id, warehouse_id, current_stock FROM finished_goods_stock WHERE lot_id = ? AND color_id = ? AND size_id = ? AND current_stock > 0 ORDER BY (warehouse_id = ?) DESC, id DESC");
            $fgRowsStmt->execute([$lotId, (int)$pRow['color_id'], (int)$pRow['size_id'], (int)$pRow['warehouse_id']]);
            $remCut = $cut;
            foreach ($fgRowsStmt->fetchAll(PDO::FETCH_ASSOC) as $fgR) {
                if ($remCut <= 0) break;
                $take = min($remCut, (int)$fgR['current_stock']);
                if ($take <= 0) continue;
                $db->prepare("UPDATE finished_goods_stock SET current_stock = current_stock - ?, updated_at = NOW() WHERE id = ?")->execute([$take, (int)$fgR['id']]);
                $db->prepare("INSERT INTO inventory_transactions
                    (transaction_date, item_type, product_id, design_id, color_id, size_id, lot_id, warehouse_id, transaction_type, quantity_in, quantity_out, unit_cost, reference_type, reference_id, remarks, created_by)
                    VALUES (?, 'Finished Goods', ?, ?, ?, ?, ?, ?, 'Adjustment', 0, ?, 0.00, 'WORKFLOW_PACKING_REVERSAL', ?, 'Packing entry reduced/deleted via Fast Desk', ?)")
                   ->execute([$pkDate, $lot['product_id'], $lot['design_id'], (int)$pRow['color_id'], (int)$pRow['size_id'], $lotId, (int)$fgR['warehouse_id'], $take, (int)$pRow['id'], $_SESSION['user_id'] ?? null]);
                $remCut -= $take;
            }
            $excess -= $cut;
        }
    }

    $finalPacked = (int)$db->query("SELECT COALESCE(SUM(packed_qty), 0) FROM packing_entries WHERE lot_id = " . (int)$lotId)->fetchColumn();
    $newStatus = $curStatus;

    if ($updateLotStatus && !in_array($curStatus, ['Partially Dispatched', 'Dispatched', 'Closed', 'Cancelled'], true)) {
        if ($finalPacked >= $lotTotal && $lotTotal > 0) {
            $newStatus = 'Ready Stock';
        } elseif ($finalPacked > 0) {
            $newStatus = 'Partially Packed';
        } elseif (in_array($curStatus, ['Partially Packed', 'Ready Stock'], true)) {
            $newStatus = 'In Production';
        }

        if ($newStatus !== $curStatus) {
            $db->prepare("UPDATE lots SET status = ? WHERE id = ?")->execute([$newStatus, $lotId]);
            $db->prepare("INSERT INTO lot_status_history (lot_id, old_status, new_status, remarks, changed_by) VALUES (?, ?, ?, ?, ?)")
               ->execute([
                   $lotId,
                   $curStatus,
                   $newStatus,
                   "Auto status updated from workflow Packing operation ({$finalPacked}/{$lotTotal} pcs)",
                   $_SESSION['user_id'] ?? null
               ]);
        }
    }

    return [
        'total_packed' => $finalPacked,
        'total_pieces' => $lotTotal,
        'new_status' => $newStatus,
        'warehouse_id' => $whId,
        'warehouse_name' => $whName,
        'deposited' => $deposited,
    ];
}

/**
 * Ensure soft-delete columns exist on `lots` (`is_deleted`, `deleted_at`, `deleted_by`, `delete_reason`)
 * so linked finished goods, dispatches, and worker wages remain intact while deleted lots stay hidden.
 */
function ensure_lot_soft_delete_columns(PDO $db): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        if (!$db->query("SHOW TABLES LIKE 'lots'")->fetchColumn()) {
            return;
        }
        $cols = $db->query("SHOW COLUMNS FROM `lots`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('is_deleted', $cols, true)) {
            $db->exec("ALTER TABLE `lots` ADD COLUMN `is_deleted` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`");
        }
        if (!in_array('deleted_at', $cols, true)) {
            $db->exec("ALTER TABLE `lots` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `is_deleted`");
        }
        if (!in_array('deleted_by', $cols, true)) {
            $db->exec("ALTER TABLE `lots` ADD COLUMN `deleted_by` INT NULL DEFAULT NULL AFTER `deleted_at`");
        }
        if (!in_array('delete_reason', $cols, true)) {
            $db->exec("ALTER TABLE `lots` ADD COLUMN `delete_reason` VARCHAR(255) NULL DEFAULT NULL AFTER `deleted_by`");
        }
    } catch (Throwable $e) {
        // Non-fatal on pre-install/bootstrap
    }
}

/**
 * Soft-delete one or more production lots safely while preserving all linked
 * finished goods, dispatches, worker wages, and financial ledgers.
 */
function delete_lot_safely(PDO $db, int $lotId, string $reason = ''): array {
    ensure_lot_soft_delete_columns($db);
    $lStmt = $db->prepare("SELECT * FROM lots WHERE id = ? AND COALESCE(is_deleted, 0) = 0");
    $lStmt->execute([$lotId]);
    $lot = $lStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lot) {
        return ['ok' => false, 'message' => 'Lot not found or already deleted.'];
    }

    $lotNum = $lot['lot_number'];
    $userId = $_SESSION['user_id'] ?? null;
    $reasonClean = trim($reason);

    $startedTx = !$db->inTransaction();
    if ($startedTx) {
        $db->beginTransaction();
    }
    try {
        $db->prepare("UPDATE lots SET is_deleted = 1, deleted_at = NOW(), deleted_by = ?, delete_reason = ? WHERE id = ?")
           ->execute([$userId, ($reasonClean !== '' ? $reasonClean : 'Deleted via double confirmation'), $lotId]);

        $histMsg = 'Lot soft-deleted' . ($reasonClean !== '' ? ": $reasonClean" : ' (linked wages, stock & dispatch records preserved)');
        $db->prepare("INSERT INTO lot_status_history (lot_id, old_status, new_status, remarks, changed_by) VALUES (?, ?, ?, ?, ?)")
           ->execute([$lotId, $lot['status'], $lot['status'], $histMsg, $userId]);

        log_audit('SOFT_DELETE_LOT', 'lots', $lotId, $lot, [
            'is_deleted' => 1,
            'reason' => $reasonClean,
        ]);

        if ($startedTx && $db->inTransaction()) {
            $db->commit();
        }
        return ['ok' => true, 'message' => "Lot #$lotNum deleted successfully (soft-deleted; linked finished goods, dispatches & wages safely preserved)."];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'message' => "Failed to delete Lot #$lotNum: " . $e->getMessage()];
    }
}

/**
 * Bulk soft-delete multiple lots after double confirmation.
 *
 * @return array{ok:bool, deleted:int, message:string}
 */
function bulk_soft_delete_lots(PDO $db, array $lotIds, string $reason = ''): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $lotIds), static fn($v) => $v > 0)));
    if (empty($ids)) {
        return ['ok' => false, 'deleted' => 0, 'message' => 'No valid lots selected for deletion.'];
    }
    $deletedNums = [];
    $errors = [];
    foreach ($ids as $lid) {
        $res = delete_lot_safely($db, $lid, $reason);
        if (!empty($res['ok'])) {
            $deletedNums[] = $lid;
        } else {
            $errors[] = $res['message'];
        }
    }
    $cnt = count($deletedNums);
    if ($cnt === 0) {
        return ['ok' => false, 'deleted' => 0, 'message' => implode(' | ', $errors) ?: 'Failed to delete selected lots.'];
    }
    return [
        'ok' => true,
        'deleted' => $cnt,
        'message' => "$cnt lot(s) deleted successfully (soft-deleted; linked wages, finished goods & dispatch records safely preserved).",
    ];
}

/**
 * Safely delete an unused worker (or explain why ledger/production history protects deletion).
 */
function delete_worker_safely(PDO $db, int $workerId): array {
    $wStmt = $db->prepare("SELECT * FROM workers WHERE id = ?");
    $wStmt->execute([$workerId]);
    $worker = $wStmt->fetch(PDO::FETCH_ASSOC);
    if (!$worker) {
        return ['ok' => false, 'message' => 'Worker not found.'];
    }

    $wName = $worker['name'];
    $chkProd = (int)$db->query("SELECT COUNT(*) FROM production_entries WHERE worker_id = " . (int)$workerId)->fetchColumn();
    $chkPay = (int)$db->query("SELECT COUNT(*) FROM worker_payments WHERE worker_id = " . (int)$workerId)->fetchColumn();
    $chkPack = (int)$db->query("SELECT COUNT(*) FROM packing_entries WHERE packing_worker_id = " . (int)$workerId)->fetchColumn();
    $chkLedger = (int)$db->query("SELECT COUNT(*) FROM worker_ledger WHERE worker_id = " . (int)$workerId . " AND COALESCE(reference_type, '') != 'OPENING'")->fetchColumn();

    if ($chkProd > 0 || $chkPay > 0 || $chkPack > 0 || $chkLedger > 0) {
        return ['ok' => false, 'message' => "Cannot delete '$wName' because production entries, payments, or ledger records exist. Edit the worker and turn off 'Active Worker' to deactivate instead."];
    }

    $db->beginTransaction();
    try {
        $db->prepare("UPDATE lots SET operator_id = NULL WHERE operator_id = ?")->execute([$workerId]);
        $db->prepare("UPDATE lots SET night_operator_id = NULL WHERE night_operator_id = ?")->execute([$workerId]);
        $db->prepare("UPDATE lot_operator_element_entries SET operator1_id = NULL WHERE operator1_id = ?")->execute([$workerId]);
        $db->prepare("UPDATE lot_operator_element_entries SET operator2_id = NULL WHERE operator2_id = ?")->execute([$workerId]);
        $db->prepare("DELETE FROM worker_operations WHERE worker_id = ?")->execute([$workerId]);
        $db->prepare("DELETE FROM operation_rates WHERE worker_id = ?")->execute([$workerId]);
        $db->prepare("DELETE FROM worker_ledger WHERE worker_id = ?")->execute([$workerId]);
        if ($db->query("SHOW TABLES LIKE 'worker_element_rates'")->fetchColumn()) {
            $db->prepare("DELETE FROM worker_element_rates WHERE worker_id = ?")->execute([$workerId]);
        }

        $db->prepare("DELETE FROM workers WHERE id = ?")->execute([$workerId]);
        log_audit('DELETE_WORKER', 'workers', $workerId, $worker, null);

        $db->commit();
        return ['ok' => true, 'message' => "Worker '$wName' ({$worker['code']}) deleted successfully."];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'message' => "Failed to delete worker '$wName': " . $e->getMessage()];
    }
}

/**
 * Ensure the reusable garment element catalog table exists and is seeded once.
 */
function ensure_garment_element_catalog(PDO $db): void {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    $db->exec("CREATE TABLE IF NOT EXISTS `garment_element_catalog` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(100) NOT NULL UNIQUE,
        `default_qty` DECIMAL(8,2) NOT NULL DEFAULT 1.00,
        `default_pieces_per_palla` DECIMAL(8,2) NOT NULL DEFAULT 1.00,
        `default_rate_per_palla` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        `default_sam_minutes` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
        `default_press_divisor` DECIMAL(6,2) NULL DEFAULT NULL,
        `default_notes` VARCHAR(255) NULL,
        `sort_order` INT NOT NULL DEFAULT 0,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if (!$db->query("SHOW COLUMNS FROM `garment_element_catalog` LIKE 'default_press_divisor'")->fetch()) {
        $db->exec("ALTER TABLE `garment_element_catalog` ADD COLUMN `default_press_divisor` DECIMAL(6,2) NULL DEFAULT NULL AFTER `default_sam_minutes`");
    }
    if (!$db->query("SHOW COLUMNS FROM `product_elements` LIKE 'press_divisor'")->fetch()) {
        $db->exec("ALTER TABLE `product_elements` ADD COLUMN `press_divisor` DECIMAL(6,2) NULL DEFAULT NULL");
    }

    $count = (int)$db->query("SELECT COUNT(*) FROM garment_element_catalog")->fetchColumn();
    if ($count === 0) {
        $defaults = [
            ['Front Panel', 1, 1, 20, 3.5, '1 panel = 1 front body', 1],
            ['Back Panel', 1, 1, 20, 3.5, '1 panel = 1 back body', 2],
            ['Bazo / Sleeves', 2, 2, 20, 4.0, '1 panel yields 2 sleeves', 3],
            ['Sleeves', 2, 2, 20, 4.0, 'Left & right sleeves', 4],
            ['V-Neck Trim', 1, 1, 10, 1.0, 'V-Gala rib', 5],
            ['Gol Gala', 1, 1, 10, 1.5, 'Round neck rib', 6],
            ['Moday', 2, 2, 10, 1.0, 'Armhole trim (sleeveless/sando only)', 7],
            ['Pockets', 2, 4, 20, 0.5, '1 panel yields 4 pockets', 8],
            ['Single Pocket', 1, 2, 20, 0.5, '1 panel yields 2 pockets', 9],
            ['Bon', 2, 2, 15, 2.0, 'Ribbed bon', 10],
            ['Cuffs', 2, 2, 10, 1.0, 'Sleeve cuffs', 11],
            ['Bottom Hem', 1, 1, 10, 1.0, 'Waist rib', 12],
            ['Stand Collar', 1, 1, 10, 1.5, 'Stand collar', 13],
            ['Hood', 1, 1, 15, 2.0, 'Attached hood', 14],
            ['Zipper Placket', 1, 1, 10, 1.5, 'Front zipper placket', 15],
            ['Button Placket', 1, 1, 10, 1.5, 'Front button placket', 16],
            ['Waistband', 1, 1, 10, 1.0, 'Waistband trim', 17],
            ['Belt', 1, 1, 10, 1.0, 'Waist belt', 18],
            ['Inner Lining', 1, 1, 15, 2.0, 'Inner lining', 19],
            ['Trouser', 1, 1, 20, 3.5, 'Cordset trouser / pajama panel', 20],
            ['Upper Front', 1, 1, 20, 3.5, '3pc Cordset upper front panel', 21],
            ['Upper Back', 1, 1, 20, 3.5, '3pc Cordset upper back panel', 22],
            ['Upper Bazo', 2, 2, 20, 4.0, 'Optional upper sleeves for 3pc Cordset', 23],
        ];
        $ins = $db->prepare("INSERT IGNORE INTO garment_element_catalog
            (name, default_qty, default_pieces_per_palla, default_rate_per_palla, default_sam_minutes, default_notes, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        foreach ($defaults as $d) {
            $ins->execute($d);
        }

        // Also seed any existing distinct element names from product_elements
        $existing = $db->query("SELECT element_name,
                MAX(quantity) AS qty,
                MAX(pieces_per_palla) AS ppp,
                MAX(rate_per_palla) AS rpp,
                MAX(default_sam_minutes) AS sam,
                MAX(notes) AS notes
            FROM product_elements
            WHERE TRIM(element_name) != ''
            GROUP BY element_name
            ORDER BY element_name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $sort = 100;
        foreach ($existing as $row) {
            $ins->execute([
                trim($row['element_name']),
                max(0, (float)($row['qty'] ?? 1)),
                max(0.01, (float)($row['ppp'] ?? 1)),
                max(0, (float)($row['rpp'] ?? 0)),
                max(0, (float)($row['sam'] ?? 0)),
                trim((string)($row['notes'] ?? '')),
                $sort++
            ]);
        }
    }
}

/**
 * Fetch all garment element catalog entries with product usage counts.
 */
function get_garment_element_catalog(PDO $db): array {
    ensure_garment_element_catalog($db);
    $sql = "SELECT c.*, COUNT(DISTINCT pe.product_id) AS product_count
            FROM garment_element_catalog c
            LEFT JOIN product_elements pe ON LOWER(TRIM(pe.element_name)) = LOWER(TRIM(c.name))
            GROUP BY c.id
            ORDER BY c.sort_order ASC, c.name ASC";
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Auto-register newly saved product element names into garment_element_catalog.
 */
function sync_garment_element_catalog_items(PDO $db, array $items): void {
    if (empty($items)) return;
    ensure_garment_element_catalog($db);
    $ins = $db->prepare("INSERT IGNORE INTO garment_element_catalog
        (name, default_qty, default_pieces_per_palla, default_rate_per_palla, default_sam_minutes, default_press_divisor, default_notes, sort_order)
        VALUES (?, ?, ?, ?, ?, ?, ?, 200)");
    $fillDiv = $db->prepare("UPDATE garment_element_catalog
        SET default_press_divisor = ?
        WHERE LOWER(TRIM(name)) = LOWER(?) AND default_press_divisor IS NULL");
    foreach ($items as $item) {
        $name = trim((string)($item['name'] ?? ''));
        if ($name === '') continue;
        $pressDiv = (isset($item['press_divisor']) && $item['press_divisor'] !== '' && $item['press_divisor'] !== null)
            ? max(0, (float)$item['press_divisor'])
            : null;
        $ins->execute([
            $name,
            max(0, (float)($item['qty'] ?? 1)),
            max(0.01, (float)($item['ppp'] ?? 1)),
            max(0, (float)($item['rpp'] ?? 0)),
            max(0, (float)($item['sam'] ?? 0)),
            $pressDiv,
            trim((string)($item['notes'] ?? '')),
        ]);
        if ($pressDiv !== null) {
            $fillDiv->execute([$pressDiv, $name]);
        }
    }
}

/**
 * Ensure `variant_label` exists on `dispatch_items` and `dispatch_return_items`
 * so With Sleeves (Bazo/Gersi) vs Sleeveless (Sendo) lines stay separate even after DB imports.
 */
function ensure_dispatch_variant_column(PDO $db): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    foreach (['dispatch_items', 'dispatch_return_items'] as $tbl) {
        try {
            if (!$db->query("SHOW COLUMNS FROM `$tbl` LIKE 'variant_label'")->fetch()) {
                $db->exec("ALTER TABLE `$tbl` ADD COLUMN `variant_label` VARCHAR(60) NULL DEFAULT NULL AFTER `size_id`");
            }
        } catch (Throwable $e) {
            // Non-fatal if table does not exist yet
        }
    }
}

/**
 * Normalize a variant label string into 'sleeveless', 'sleeved', or ''.
 */
function classify_variant_bucket(?string $variantLabel): string {
    $v = strtolower(trim((string)$variantLabel));
    if ($v === '') return '';
    if (strpos($v, 'sleeveless') !== false || strpos($v, 'sendo') !== false) {
        return 'sleeveless';
    }
    if (strpos($v, 'with sleeves') !== false || strpos($v, 'bazo') !== false || strpos($v, 'sleeved') !== false || strpos($v, 'gersi') !== false) {
        return 'sleeved';
    }
    return '';
}

/**
 * Compute remaining With Sleeves vs Sleeveless ready stock pieces from planned anatomy breakdown,
 * subtracting already-dispatched variant quantities when tracked.
 *
 * @return array{with_sleeves:int, sleeveless:int}
 */
function split_remaining_anatomy_stock(int $avail, int $withSleeves, int $sleeveless, int $lotTotal, int $dispatchedSlv = 0, int $dispatchedSando = 0): array {
    if ($avail <= 0) {
        return ['with_sleeves' => 0, 'sleeveless' => 0];
    }
    $remSlv = max(0, $withSleeves - max(0, $dispatchedSlv));
    $remSando = max(0, $sleeveless - max(0, $dispatchedSando));

    if ($remSlv > 0 && $remSando > 0) {
        $denom = $remSlv + $remSando;
        $slv = (int)round(($remSlv / $denom) * $avail);
        $sando = max(0, $avail - $slv);
        return ['with_sleeves' => $slv, 'sleeveless' => $sando];
    }
    if ($remSlv > 0 && $remSando <= 0) {
        return ['with_sleeves' => $avail, 'sleeveless' => 0];
    }
    if ($remSando > 0 && $remSlv <= 0) {
        return ['with_sleeves' => 0, 'sleeveless' => $avail];
    }
    $plannedTotal = $withSleeves + $sleeveless;
    if ($plannedTotal > 0) {
        $slv = (int)round(($withSleeves / $plannedTotal) * $avail);
        $sando = max(0, $avail - $slv);
        return ['with_sleeves' => $slv, 'sleeveless' => $sando];
    }
    return ['with_sleeves' => 0, 'sleeveless' => 0];
}

/**
 * Duplicate an existing product along with all its structural pattern elements
 * and (optionally) its active raw material BOM recipe.
 *
 * @return array{id:int, name:string, code:string, elements_count:int, bom_items_count:int}
 */
function duplicate_product_with_details(PDO $db, int $sourceProductId, string $newName = '', string $newCode = '', bool $copyRecipe = true): array {
    $srcStmt = $db->prepare("SELECT * FROM products WHERE id = ?");
    $srcStmt->execute([$sourceProductId]);
    $src = $srcStmt->fetch(PDO::FETCH_ASSOC);
    if (!$src) {
        throw new RuntimeException('Source product not found.');
    }

    $name = trim($newName);
    if ($name === '') {
        $name = trim((string)$src['name']) . ' (Copy)';
    }

    // Generate unique product code (max 50 chars)
    $rawCode = strtoupper(trim($newCode));
    if ($rawCode === '') {
        $rawCode = strtoupper(trim((string)$src['code'])) . '-COPY';
    }
    $baseCode = substr(preg_replace('/\s+/', '-', $rawCode), 0, 42);
    if ($baseCode === '') {
        $baseCode = 'PRD-COPY';
    }
    $candidateCode = $baseCode;
    $chkCode = $db->prepare("SELECT COUNT(*) FROM products WHERE UPPER(TRIM(code)) = UPPER(?)");
    $suffix = 2;
    while (true) {
        $chkCode->execute([$candidateCode]);
        if ((int)$chkCode->fetchColumn() === 0) {
            break;
        }
        $candidateCode = substr($baseCode, 0, 44) . '-' . $suffix++;
    }

    $startedTx = !$db->inTransaction();
    if ($startedTx) {
        $db->beginTransaction();
    }
    try {
        $insProd = $db->prepare("INSERT INTO products
            (code, name, category_id, product_type, picture, description, attributes_json, default_workflow_template_id, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)");
        $insProd->execute([
            $candidateCode,
            $name,
            $src['category_id'] ?? null,
            $src['product_type'] ?? 'Coat',
            $src['picture'] ?? null,
            $src['description'] ?? null,
            $src['attributes_json'] ?? null,
            $src['default_workflow_template_id'] ?? null,
        ]);
        $newId = (int)$db->lastInsertId();

        // Copy all structural pattern elements
        $elStmt = $db->prepare("SELECT * FROM product_elements WHERE product_id = ? ORDER BY sort_order ASC, id ASC");
        $elStmt->execute([$sourceProductId]);
        $srcElements = $elStmt->fetchAll(PDO::FETCH_ASSOC);

        $insElem = $db->prepare("INSERT INTO product_elements
            (product_id, element_name, quantity, multiplier, pieces_per_palla, pallas_per_garment, rate_per_palla, tracks_at_operator, default_sam_minutes, press_divisor, notes, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $elemCount = 0;
        foreach ($srcElements as $el) {
            $insElem->execute([
                $newId,
                $el['element_name'],
                $el['quantity'],
                $el['multiplier'] ?? $el['quantity'],
                $el['pieces_per_palla'] ?? 1.00,
                $el['pallas_per_garment'] ?? 1.0000,
                $el['rate_per_palla'] ?? 0.00,
                isset($el['tracks_at_operator']) ? (int)$el['tracks_at_operator'] : 1,
                $el['default_sam_minutes'] ?? 0.00,
                $el['press_divisor'] ?? null,
                $el['notes'] ?? null,
                (int)($el['sort_order'] ?? ($elemCount + 1)),
            ]);
            $elemCount++;
        }

        // Copy active BOM recipe if requested
        $bomItemCount = 0;
        if ($copyRecipe) {
            if (function_exists('ensure_bom_variant_columns')) {
                ensure_bom_variant_columns($db);
            }
            $bhStmt = $db->prepare("SELECT * FROM bom_headers WHERE product_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 1");
            $bhStmt->execute([$sourceProductId]);
            $srcBom = $bhStmt->fetch(PDO::FETCH_ASSOC);
            if ($srcBom) {
                $insBh = $db->prepare("INSERT INTO bom_headers (product_id, description, wastage_percent, is_active) VALUES (?, ?, ?, 1)");
                $insBh->execute([
                    $newId,
                    $srcBom['description'] ?? 'Standard Production Recipe',
                    $srcBom['wastage_percent'] ?? 0.00,
                ]);
                $newBomId = (int)$db->lastInsertId();

                $biStmt = $db->prepare("SELECT * FROM bom_items WHERE bom_id = ? ORDER BY id ASC");
                $biStmt->execute([(int)$srcBom['id']]);
                $insBi = $db->prepare("INSERT INTO bom_items (bom_id, material_id, quantity_per_piece, qty_with_sleeves, qty_sleeveless, match_lot_colors) VALUES (?, ?, ?, ?, ?, ?)");
                foreach ($biStmt->fetchAll(PDO::FETCH_ASSOC) as $bi) {
                    $insBi->execute([
                        $newBomId,
                        $bi['material_id'],
                        $bi['quantity_per_piece'],
                        $bi['qty_with_sleeves'] ?? null,
                        $bi['qty_sleeveless'] ?? null,
                        (int)($bi['match_lot_colors'] ?? 0),
                    ]);
                    $bomItemCount++;
                }
            }
        }

        if ($startedTx && $db->inTransaction()) {
            $db->commit();
        }
        log_audit('DUPLICATE', 'products', $newId, ['source_product_id' => $sourceProductId], [
            'code' => $candidateCode,
            'name' => $name,
            'elements_copied' => $elemCount,
            'bom_items_copied' => $bomItemCount,
        ]);

        return [
            'id' => $newId,
            'name' => $name,
            'code' => $candidateCode,
            'elements_count' => $elemCount,
            'bom_items_count' => $bomItemCount,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}


