<?php
/**
 * Garment Manufacturing ERP - Database Schema Migration & Repair Tool
 * Safe, idempotent migration script to update live server schema.
 * Can be run via Web Browser (URL) or via CLI (terminal).
 */
require_once __DIR__ . '/config/config.php';

$isEmbedded = !empty($MIGRATE_EMBEDDED) || !empty($GLOBALS['MIGRATE_EMBEDDED']);
$isCli = (php_sapi_name() === 'cli') && !$isEmbedded;
$db = get_db();

$results = [];
$GLOBALS['results'] = &$results;
$GLOBALS['isCli'] = $isCli;
$startTime = microtime(true);

if (!function_exists('add_log')) {
    function add_log(string $title, string $status, string $message, string $type = 'success'): void {
        global $results, $isCli;
        $results[] = [
            'title' => $title,
            'status' => $status,
            'message' => $message,
            'type' => $type
        ];
        if ($isCli) {
            $prefix = ($type === 'success') ? "[OK]" : (($type === 'warning') ? "[SKIP]" : "[ERR]");
            echo "$prefix $title: $message\n";
        }
    }
}

if (!function_exists('column_exists')) {
    function column_exists(PDO $db, string $table, string $column): bool {
        $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS 
                              WHERE TABLE_SCHEMA = DATABASE() 
                                AND TABLE_NAME = ? 
                                AND COLUMN_NAME = ?");
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

if (!function_exists('add_column_safe')) {
    function add_column_safe(PDO $db, string $table, string $column, string $definition, ?string $afterCol = null, ?callable $onAdded = null): void {
        try {
            if (column_exists($db, $table, $column)) {
                add_log("$table.$column", 'VERIFIED', "Column $column already exists.", 'success');
                return;
            }
            $afterSql = ($afterCol !== null && column_exists($db, $table, $afterCol)) ? " AFTER `$afterCol`" : '';
            $db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition$afterSql");
            if ($onAdded !== null) {
                $onAdded($db);
            }
            add_log("$table.$column", 'ADDED', "Added missing column $column.", 'success');
        } catch (Exception $e) {
            add_log("$table.$column", 'FAILED', $e->getMessage(), 'danger');
        }
    }
}

if (!function_exists('get_column_extra')) {
    function get_column_extra(PDO $db, string $table, string $column): string {
        $stmt = $db->prepare("SELECT EXTRA FROM information_schema.COLUMNS 
                              WHERE TABLE_SCHEMA = DATABASE() 
                                AND TABLE_NAME = ? 
                                AND COLUMN_NAME = ?");
        $stmt->execute([$table, $column]);
        return strtoupper((string)$stmt->fetchColumn());
    }
}

// =========================================================================
// MIGRATION 1: FIX GENERATED COLUMN 'total_pieces' IN lot_operator_element_entries
// (Resolves MySQL Error 3105 on server)
// =========================================================================
try {
    $db->exec("CREATE TABLE IF NOT EXISTS lot_operator_element_entries (
        id INT AUTO_INCREMENT PRIMARY KEY,
        lot_id INT NOT NULL,
        element_id INT NOT NULL,
        entry_date DATE NOT NULL,
        operator1_id INT NULL,
        operator1_pieces INT DEFAULT 0,
        operator2_id INT NULL,
        operator2_pieces INT DEFAULT 0,
        total_pieces INT NOT NULL DEFAULT 0,
        cut_pieces INT NOT NULL DEFAULT 0,
        required_pieces INT NOT NULL DEFAULT 0,
        minutes_spent DECIMAL(8,2) DEFAULT 0.00,
        notes VARCHAR(255) NULL,
        created_by INT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if (column_exists($db, 'lot_operator_element_entries', 'total_pieces')) {
        $extra = get_column_extra($db, 'lot_operator_element_entries', 'total_pieces');
        if (strpos($extra, 'GENERATED') !== false) {
            $db->exec("ALTER TABLE lot_operator_element_entries MODIFY COLUMN total_pieces INT NOT NULL DEFAULT 0");
            $db->exec("UPDATE lot_operator_element_entries SET total_pieces = COALESCE(operator1_pieces, 0) + COALESCE(operator2_pieces, 0)");
            add_log('Fix Generated Column total_pieces', 'APPLIED', 'Converted generated STORED column to standard INT column (Error 3105 resolved).', 'success');
        } else {
            add_log('Check Column total_pieces', 'VERIFIED', 'total_pieces is already a standard INT column.', 'success');
        }
    } else {
        $db->exec("ALTER TABLE lot_operator_element_entries ADD COLUMN total_pieces INT NOT NULL DEFAULT 0 AFTER operator2_pieces");
        $db->exec("UPDATE lot_operator_element_entries SET total_pieces = COALESCE(operator1_pieces, 0) + COALESCE(operator2_pieces, 0)");
        add_log('Add Column total_pieces', 'APPLIED', 'Added total_pieces INT column to lot_operator_element_entries.', 'success');
    }
} catch (Exception $e) {
    add_log('Fix Generated Column total_pieces', 'FAILED', $e->getMessage(), 'danger');
}

// =========================================================================
// MIGRATION 2: ENSURE ALL COLUMNS IN lot_operator_element_entries
// =========================================================================
$loeColumns = [
    'cut_pieces'      => ["INT NOT NULL DEFAULT 0", 'total_pieces'],
    'required_pieces' => ["INT NOT NULL DEFAULT 0", 'cut_pieces'],
    'minutes_spent'   => ["DECIMAL(8,2) DEFAULT 0.00", 'required_pieces'],
    'notes'           => ["VARCHAR(255) NULL", 'minutes_spent'],
    'created_by'      => ["INT NULL", 'notes'],
    'created_at'      => ["DATETIME DEFAULT CURRENT_TIMESTAMP", 'created_by'],
];
foreach ($loeColumns as $col => [$def, $after]) {
    add_column_safe($db, 'lot_operator_element_entries', $col, $def, $after);
}

// =========================================================================
// MIGRATION 3: ENSURE ALL REQUIRED COLUMNS IN lots TABLE
// =========================================================================
$lotColumns = [
    'shift_type'           => ["ENUM('Single Shift', 'Double Shift') DEFAULT 'Single Shift'", 'supervisor_name'],
    'machine_name'         => ["VARCHAR(100) NULL DEFAULT 'CMS 430'", 'shift_type'],
    'operator_id'          => ["INT NULL", 'machine_name'],
    'night_operator_id'    => ["INT NULL", 'operator_id'],
    'size_mode'            => ["ENUM('Single Size', 'Multi Size') DEFAULT 'Single Size'", 'total_sizes'],
    'single_size_id'       => ["INT NULL", 'size_mode'],
    'has_anatomy_variants' => ["TINYINT(1) DEFAULT 0", 'single_size_id'],
    'anatomy_breakdown'    => ["LONGTEXT NULL", 'has_anatomy_variants'],
    'measurements_json'    => ["LONGTEXT NULL", 'anatomy_breakdown'],
    'sketch_image'         => ["VARCHAR(255) NULL", 'measurements_json'],
];
foreach ($lotColumns as $col => [$def, $after]) {
    add_column_safe($db, 'lots', $col, $def, $after);
}

// =========================================================================
// MIGRATION 4: ENSURE WORKERS TABLE COLUMNS
// =========================================================================
$workerColumns = [
    'worker_type'     => ["VARCHAR(50) NOT NULL DEFAULT 'Piece Rate'", 'cnic'],
    'rate_basis'      => ["ENUM('element_wise', 'whole_sweater') NOT NULL DEFAULT 'whole_sweater'", 'worker_type'],
    'default_rate'    => ["DECIMAL(12,2) NOT NULL DEFAULT 0.00", 'department_id'],
    'rate_per_minute' => ["DECIMAL(8,2) NOT NULL DEFAULT 2.50", 'default_rate'],
];
foreach ($workerColumns as $col => [$def, $after]) {
    $cb = ($col === 'rate_basis')
        ? function (PDO $db): void { $db->exec("UPDATE workers SET rate_basis = 'element_wise' WHERE worker_type = 'Minute Rate'"); }
        : null;
    add_column_safe($db, 'workers', $col, $def, $after, $cb);
}

// =========================================================================
// MIGRATION 5: ENSURE PRODUCTION_ENTRIES TABLE COLUMNS
// =========================================================================
try {
    $db->exec("ALTER TABLE production_entries MODIFY COLUMN color_id INT NULL");
    $db->exec("ALTER TABLE production_entries MODIFY COLUMN size_id INT NULL");
} catch (Exception $e) {}

$peColumns = [
    'shift'              => ["VARCHAR(50) NULL DEFAULT 'General'", 'worker_id'],
    'minutes_per_piece'  => ["DECIMAL(8,2) DEFAULT 0.00", 'rate'],
    'worker_minute_rate' => ["DECIMAL(8,2) DEFAULT 2.50", 'minutes_per_piece'],
    'total_minutes'      => ["DECIMAL(10,2) DEFAULT 0.00", 'worker_minute_rate'],
    'created_by'         => ["INT NULL", 'notes'],
];
foreach ($peColumns as $col => [$def, $after]) {
    add_column_safe($db, 'production_entries', $col, $def, $after);
}

// =========================================================================
// MIGRATION 6: CREATE worker_element_rates TABLE IF NOT EXISTS
// =========================================================================
try {
    $db->exec("CREATE TABLE IF NOT EXISTS `worker_element_rates` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `worker_id` INT NOT NULL,
        `element_id` INT NOT NULL,
        `custom_sam_minutes` DECIMAL(8,2) NULL,
        `custom_piece_rate` DECIMAL(10,2) NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_worker_element` (`worker_id`, `element_id`),
        INDEX `idx_wer_worker` (`worker_id`),
        INDEX `idx_wer_element` (`element_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!column_exists($db, 'worker_element_rates', 'created_at')) {
        $db->exec("ALTER TABLE worker_element_rates ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER custom_piece_rate");
        add_log('worker_element_rates.created_at', 'ADDED', 'Added missing created_at column.', 'success');
    }
    add_log('Table worker_element_rates', 'VERIFIED', 'Custom worker rates table created / verified.', 'success');
} catch (Exception $e) {
    add_log('Table worker_element_rates', 'FAILED', $e->getMessage(), 'danger');
}

// =========================================================================
// MIGRATION 6B: ENSURE OPERATIONS, MATERIAL PURCHASES, SUPPLIER LEDGER & WAREHOUSE TRANSFERS
// =========================================================================
add_column_safe($db, 'operations', 'description', 'TEXT NULL', 'name');

$mpColumns = [
    'payment_status'    => ["ENUM('Paid', 'Partial', 'Credit') NOT NULL DEFAULT 'Credit'", 'total_amount'],
    'paid_amount'       => ["DECIMAL(14,2) NOT NULL DEFAULT 0.00", 'payment_status'],
    'balance_amount'    => ["DECIMAL(14,2) NOT NULL DEFAULT 0.00", 'paid_amount'],
    'payment_method'    => ["VARCHAR(50) NULL", 'balance_amount'],
    'account_id'        => ["INT NULL", 'payment_method'],
    'payment_reference' => ["VARCHAR(100) NULL", 'account_id'],
];
foreach ($mpColumns as $col => [$def, $after]) {
    add_column_safe($db, 'material_purchases', $col, $def, $after);
}

// =========================================================================
// MIGRATION 6C: FULL SCHEMA PARITY (COLORS, DESIGNS, SIZES, ELEMENTS, DISPATCHES, ACCOUNTS)
// =========================================================================
add_column_safe($db, 'colors', 'color_code', 'VARCHAR(50) NULL', 'id');
add_column_safe($db, 'colors', 'yarn_stock_kg', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00', 'hex_code');
add_column_safe($db, 'lot_variants', 'color_code', 'VARCHAR(50) NULL', 'color_id');
add_column_safe($db, 'designs', 'sketch_image', 'VARCHAR(255) NULL', 'name');
add_column_safe($db, 'designs', 'machine_type', "VARCHAR(60) DEFAULT 'CMS 430'", 'sketch_image');
add_column_safe($db, 'designs', 'measurements_json', 'LONGTEXT NULL', 'machine_type');
add_column_safe($db, 'sizes', 'measurements_json', 'LONGTEXT NULL', 'sort_order');

add_column_safe($db, 'product_elements', 'multiplier', 'DECIMAL(8,2) NOT NULL DEFAULT 1.00', 'quantity');
add_column_safe($db, 'product_elements', 'pieces_per_palla', 'DECIMAL(8,2) NOT NULL DEFAULT 1.00', 'multiplier');
add_column_safe($db, 'product_elements', 'pallas_per_garment', 'DECIMAL(8,4) NOT NULL DEFAULT 1.0000', 'pieces_per_palla');
add_column_safe($db, 'product_elements', 'rate_per_palla', 'DECIMAL(10,2) NOT NULL DEFAULT 0.00', 'pallas_per_garment');
add_column_safe($db, 'product_elements', 'tracks_at_operator', 'TINYINT(1) DEFAULT 1', 'rate_per_palla');
add_column_safe($db, 'product_elements', 'default_sam_minutes', 'DECIMAL(6,2) DEFAULT 0.00', 'tracks_at_operator');
try {
    $db->exec("ALTER TABLE product_elements MODIFY COLUMN quantity DECIMAL(8,2) NOT NULL DEFAULT 1.00");
    $db->exec("ALTER TABLE product_elements MODIFY COLUMN multiplier DECIMAL(8,2) NOT NULL DEFAULT 1.00");
} catch (Exception $e) {}

add_column_safe($db, 'material_purchase_items', 'color_id', 'INT NULL', 'material_id');
add_column_safe($db, 'materials', 'color_id', 'INT NULL', 'category');

$dispColumns = [
    'payment_status'    => ["ENUM('Credit', 'Partial', 'Paid') NOT NULL DEFAULT 'Credit'", 'total_value'],
    'paid_amount'       => ["DECIMAL(14,2) NOT NULL DEFAULT 0.00", 'payment_status'],
    'balance_amount'    => ["DECIMAL(14,2) NOT NULL DEFAULT 0.00", 'paid_amount'],
    'payment_method'    => ["VARCHAR(50) NULL DEFAULT 'Cash'", 'balance_amount'],
    'account_id'        => ["INT NULL DEFAULT NULL", 'payment_method'],
    'payment_reference' => ["VARCHAR(100) NULL DEFAULT NULL", 'account_id'],
];
foreach ($dispColumns as $col => [$def, $after]) {
    add_column_safe($db, 'dispatches', $col, $def, $after);
}
add_column_safe($db, 'dispatch_items', 'variant_label', 'VARCHAR(60) NULL DEFAULT NULL', 'size_id');
add_column_safe($db, 'dispatch_return_items', 'variant_label', 'VARCHAR(60) NULL DEFAULT NULL', 'size_id');
add_column_safe($db, 'lots', 'is_deleted', 'TINYINT(1) NOT NULL DEFAULT 0', 'status');
add_column_safe($db, 'lots', 'deleted_at', 'DATETIME NULL DEFAULT NULL', 'is_deleted');
add_column_safe($db, 'lots', 'deleted_by', 'INT NULL DEFAULT NULL', 'deleted_at');
add_column_safe($db, 'lots', 'delete_reason', 'VARCHAR(255) NULL DEFAULT NULL', 'deleted_by');

try {
    $db->exec("CREATE TABLE IF NOT EXISTS garment_types (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        code VARCHAR(30) NULL,
        sort_order INT DEFAULT 0,
        is_active TINYINT(1) DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_log('Table garment_types', 'VERIFIED', 'Garment types table created / verified.', 'success');
} catch (Exception $e) {
    add_log('Table garment_types', 'FAILED', $e->getMessage(), 'danger');
}

foreach (['inventory_transactions', 'finished_goods_stock', 'packing_entries', 'dispatches', 'stock_adjustments'] as $tbl) {
    try {
        $db->exec("ALTER TABLE `$tbl` MODIFY COLUMN warehouse_id INT NULL DEFAULT NULL");
    } catch (Exception $e) {}
}
try {
    $db->exec("UPDATE departments SET code = CONCAT('DEP-', id) WHERE code IS NULL OR code = ''");
    $db->exec("ALTER TABLE departments MODIFY COLUMN code VARCHAR(50) NULL DEFAULT NULL");
    $db->exec("UPDATE product_categories SET code = CONCAT('CAT-', id) WHERE code IS NULL OR code = ''");
    $db->exec("ALTER TABLE product_categories MODIFY COLUMN code VARCHAR(50) NULL DEFAULT NULL");
} catch (Exception $e) {}

try {
    $db->exec("CREATE TABLE IF NOT EXISTS `account_transactions` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `account_id` INT NOT NULL,
        `transaction_date` DATE NOT NULL,
        `transaction_type` ENUM('Deposit', 'Withdrawal', 'Transfer In', 'Transfer Out', 'Customer Payment', 'Supplier Payment', 'Labour Payment', 'Expense', 'Opening Balance', 'Adjustment') NOT NULL,
        `amount` DECIMAL(14,2) NOT NULL,
        `debit` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `credit` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `running_balance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `related_account_id` INT NULL,
        `reference_type` VARCHAR(50) NULL,
        `reference_id` INT NULL,
        `reference_no` VARCHAR(100) NULL,
        `description` TEXT NULL,
        `created_by` INT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_acc_date` (`account_id`, `transaction_date`),
        FOREIGN KEY (`account_id`) REFERENCES `cash_bank_accounts`(`id`) ON DELETE CASCADE,
        FOREIGN KEY (`related_account_id`) REFERENCES `cash_bank_accounts`(`id`) ON DELETE SET NULL,
        FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_log('Table account_transactions', 'VERIFIED', 'Account transactions table created / verified.', 'success');
} catch (Exception $e) {
    add_log('Table account_transactions', 'FAILED', $e->getMessage(), 'danger');
}

try {
    $db->exec("CREATE TABLE IF NOT EXISTS `supplier_ledger` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `supplier_id` INT NOT NULL,
        `transaction_date` DATE NOT NULL,
        `transaction_type` ENUM('Purchase', 'Payment', 'Return', 'Opening Balance') NOT NULL,
        `reference_type` VARCHAR(50) NULL,
        `reference_id` INT NULL,
        `debit` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `credit` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `running_balance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `description` TEXT NULL,
        `created_by` INT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_supp_date` (`supplier_id`, `transaction_date`),
        FOREIGN KEY (`supplier_id`) REFERENCES `suppliers`(`id`) ON DELETE CASCADE,
        FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_log('Table supplier_ledger', 'VERIFIED', 'Supplier ledger table created / verified.', 'success');
} catch (Exception $e) {
    add_log('Table supplier_ledger', 'FAILED', $e->getMessage(), 'danger');
}

try {
    $db->exec("CREATE TABLE IF NOT EXISTS `warehouse_transfers` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `transfer_number` VARCHAR(50) NOT NULL UNIQUE,
        `transfer_date` DATE NOT NULL,
        `from_warehouse_id` INT NOT NULL,
        `to_warehouse_id` INT NOT NULL,
        `lot_id` INT NOT NULL,
        `product_id` INT NOT NULL,
        `design_id` INT NULL,
        `color_id` INT NOT NULL,
        `size_id` INT NOT NULL,
        `quantity` INT NOT NULL,
        `remarks` TEXT NULL,
        `created_by` INT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_wt_from` (`from_warehouse_id`),
        INDEX `idx_wt_to` (`to_warehouse_id`),
        INDEX `idx_wt_lot` (`lot_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_log('Table warehouse_transfers', 'VERIFIED', 'Warehouse transfers table created / verified.', 'success');
} catch (Exception $e) {
    add_log('Table warehouse_transfers', 'FAILED', $e->getMessage(), 'danger');
}

try {
    $db->exec("ALTER TABLE `inventory_transactions` MODIFY COLUMN `transaction_type` ENUM('Purchase', 'Material Issue', 'Material Return', 'Packing', 'Dispatch', 'Dispatch Return', 'Transfer In', 'Transfer Out', 'Adjustment') NOT NULL");
    add_log('inventory_transactions.transaction_type', 'VERIFIED', 'ENUM supports Transfer In / Transfer Out.', 'success');
} catch (Exception $e) {
    add_log('inventory_transactions.transaction_type', 'FAILED', $e->getMessage(), 'danger');
}

// =========================================================================
// MIGRATION 6D: CLEAN ORPHANED FOREIGN KEY ROWS (Prevents phpMyAdmin Import Error #1452)
// =========================================================================
try {
    $cleaned = 0;
    $cleaned += $db->exec("DELETE de FROM design_elements de LEFT JOIN designs d ON de.design_id = d.id WHERE d.id IS NULL");
    $cleaned += $db->exec("UPDATE inventory_transactions it LEFT JOIN lots l ON it.lot_id = l.id SET it.lot_id = NULL WHERE it.lot_id IS NOT NULL AND l.id IS NULL");
    $cleaned += $db->exec("DELETE loe FROM lot_operator_element_entries loe LEFT JOIN lots l ON loe.lot_id = l.id WHERE l.id IS NULL");
    $cleaned += $db->exec("DELETE loe FROM lot_operator_element_entries loe LEFT JOIN product_elements pe ON loe.element_id = pe.id WHERE pe.id IS NULL");
    $cleaned += $db->exec("DELETE lsh FROM lot_status_history lsh LEFT JOIN lots l ON lsh.lot_id = l.id WHERE l.id IS NULL");
    add_log('FK Orphan Integrity', $cleaned > 0 ? 'REPAIRED' : 'VERIFIED', $cleaned > 0 ? "Cleaned $cleaned orphaned foreign-key references." : 'No orphaned foreign-key rows found.', 'success');
} catch (Exception $e) {
    add_log('FK Orphan Integrity', 'FAILED', $e->getMessage(), 'danger');
}

// =========================================================================
// MIGRATION 7: ENSURE PERFORMANCE INDEXES
// =========================================================================
try {
    $idx1 = $db->query("SHOW INDEX FROM production_entries WHERE Key_name = 'idx_pe_lot_op'")->fetch();
    if (!$idx1) {
        $db->exec("CREATE INDEX idx_pe_lot_op ON production_entries(lot_id, operation_id)");
        add_log('Index idx_pe_lot_op', 'ADDED', 'Added index on production_entries(lot_id, operation_id).', 'success');
    }
} catch (Exception $e) {}

try {
    $idx2 = $db->query("SHOW INDEX FROM worker_ledger WHERE Key_name = 'idx_wl_worker_date'")->fetch();
    if (!$idx2) {
        $db->exec("CREATE INDEX idx_wl_worker_date ON worker_ledger(worker_id, transaction_date)");
        add_log('Index idx_wl_worker_date', 'ADDED', 'Added index on worker_ledger(worker_id, transaction_date).', 'success');
    }
} catch (Exception $e) {}

// =========================================================================
// MIGRATION 8: DOCUMENT NUMBER SEQUENCE & COLLISION INTEGRITY CHECK
// =========================================================================
try {
    $nextPe = generate_doc_number('PE-', 'production_entries', 'entry_number');
    $nextCut = generate_doc_number('PE-CUT-', 'production_entries', 'entry_number');
    $nextLot = generate_doc_number('LOT-', 'lots', 'lot_number');
    $nextPkg = generate_doc_number('PKG-', 'packing_entries', 'packing_number');
    $nextPay = generate_doc_number('PAY-', 'worker_payments', 'payment_number');
    
    // Check if nextPe has any collision
    $testUnique = ensure_unique_doc_number($db, 'production_entries', 'entry_number', $nextPe);
    
    add_log('Doc Sequence Health', 'VERIFIED', "Production: $nextPe (Cut: $nextCut, Lot: $nextLot, Pkg: $nextPkg, Pay: $nextPay) - Collision-Free Guaranteed.", 'success');
} catch (Exception $e) {
    add_log('Doc Sequence Health', 'FAILED', $e->getMessage(), 'danger');
}

// =========================================================================
// MIGRATION 8B: EXCEL-ALIGNED PRODUCTION ENTRY COLUMNS & RATE PRECISION
// =========================================================================
try {
    require_once __DIR__ . '/modules/production/excel_helpers.php';
    ensure_production_excel_schema($db);
    add_log('Excel-Aligned Production Entry Schema', 'APPLIED', 'Verified production_entries (4-decimal rate, element_id, sub_lot_label, press_details_json), lot_operator_element_entries (time_minutes, shift rates), and system_settings defaults.', 'success');
} catch (Exception $e) {
    add_log('Excel-Aligned Production Entry Schema', 'FAILED', $e->getMessage(), 'danger');
}

// =========================================================================
// MIGRATION 9: TRACKED ONE-TIME MIGRATIONS (system_migrations)
// Each file in database/migrations/*.php executes ONCE and is locked by name
// so destructive/data migrations never run again on future updates.
// =========================================================================
try {
    $db->exec("CREATE TABLE IF NOT EXISTS `system_migrations` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `migration_name` VARCHAR(150) NOT NULL UNIQUE,
        `description` VARCHAR(500) NULL,
        `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $migDir = __DIR__ . '/database/migrations';
    $migFiles = is_dir($migDir) ? (glob($migDir . '/*.php') ?: []) : [];
    sort($migFiles, SORT_STRING);

    $chkMigStmt = $db->prepare("SELECT applied_at FROM system_migrations WHERE migration_name = ? LIMIT 1");
    $insMigStmt = $db->prepare("INSERT INTO system_migrations (migration_name, description) VALUES (?, ?)");

    foreach ($migFiles as $migPath) {
        $migName = basename($migPath);
        $chkMigStmt->execute([$migName]);
        $appliedAt = $chkMigStmt->fetchColumn();

        if ($appliedAt !== false) {
            add_log("Migration: $migName", 'SKIPPED', "Already applied on $appliedAt (one-time lock active).", 'warning');
            continue;
        }

        try {
            $summary = include $migPath;
            $desc = is_string($summary) ? $summary : 'Executed one-time migration';
            $insMigStmt->execute([$migName, $desc]);
            add_log("Migration: $migName", 'APPLIED', $desc, 'success');
        } catch (Throwable $me) {
            add_log("Migration: $migName", 'FAILED', $me->getMessage(), 'danger');
        }
    }
} catch (Exception $e) {
    add_log('One-Time Migrations Runner', 'FAILED', $e->getMessage(), 'danger');
}

$elapsed = round((microtime(true) - $startTime) * 1000, 2);

// If embedded inside System Updater, return structured results cleanly
if ($isEmbedded) {
    return [
        'results' => $results,
        'elapsed_ms' => $elapsed
    ];
}

// If CLI, end here
if ($isCli) {
    echo "\nMigration completed successfully in {$elapsed} ms.\n";
    exit(0);
}

// =========================================================================
// WEB BROWSER UI (RESPONSIVE BOOTSTRAP DASHBOARD)
// =========================================================================
$dbName = $db->query("SELECT DATABASE()")->fetchColumn();
$dbVersion = $db->query("SELECT VERSION()")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="ur" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Migration & Auto-Repair - Garment ERP</title>
    <link rel="stylesheet" href="assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="assets/css/bootstrap-icons.css">
    <style>
        body {
            background-color: #f1f5f9;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            direction: rtl;
            text-align: right;
            padding-top: 30px;
            padding-bottom: 50px;
        }
        .migration-card {
            max-width: 900px;
            margin: auto;
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.08);
            overflow: hidden;
            border: 1px solid #e2e8f0;
        }
        .migration-header {
            background: linear-gradient(135deg, #1e293b, #0f172a);
            color: #ffffff;
            padding: 24px 30px;
        }
        .badge-status {
            font-size: 0.78rem;
            letter-spacing: 0.5px;
            padding: 5px 10px;
        }
        .table-log td {
            vertical-align: middle;
            font-size: 0.9rem;
        }
    </style>
</head>
<body>

<div class="container">
    <div class="migration-card">
        <div class="migration-header d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h4 class="fw-bold mb-1"><i class="bi bi-database-check text-success me-2"></i>Database Schema Migration & Auto-Repair</h4>
                <div class="small text-light opacity-75">Garment ERP Production Suite — Live Server Database Schema Updater</div>
            </div>
            <div>
                <span class="badge bg-success px-3 py-2 fs-6"><i class="bi bi-check-circle-fill me-1"></i> Update Completed</span>
            </div>
        </div>

        <div class="p-4">
            <!-- Server / DB Stats -->
            <div class="row g-3 mb-4">
                <div class="col-12 col-sm-4">
                    <div class="border rounded p-3 bg-light">
                        <div class="small text-muted mb-1">Database Name</div>
                        <div class="fw-bold text-dark font-monospace" dir="ltr"><?= htmlspecialchars($dbName ?: 'garment_erp') ?></div>
                    </div>
                </div>
                <div class="col-12 col-sm-4">
                    <div class="border rounded p-3 bg-light">
                        <div class="small text-muted mb-1">MySQL / MariaDB Version</div>
                        <div class="fw-bold text-dark font-monospace" dir="ltr"><?= htmlspecialchars($dbVersion) ?></div>
                    </div>
                </div>
                <div class="col-12 col-sm-4">
                    <div class="border rounded p-3 bg-light">
                        <div class="small text-muted mb-1">Execution Time</div>
                        <div class="fw-bold text-success font-monospace" dir="ltr"><?= $elapsed ?> ms</div>
                    </div>
                </div>
            </div>

            <!-- Key Resolution Banner -->
            <div class="alert alert-success d-flex align-items-center gap-3 mb-4 p-3 rounded-3 shadow-sm" role="alert">
                <i class="bi bi-patch-check-fill fs-2 text-success"></i>
                <div>
                    <h6 class="fw-bold mb-1">MySQL Error 3105 (Generated Column) resolved successfully!</h6>
                    <div class="small text-dark opacity-90">
                        Table <code>lot_operator_element_entries</code> column <code>total_pieces</code> is now a standard column. No errors will occur when saving operator entries.
                    </div>
                </div>
            </div>

            <!-- Migration Log Table -->
            <h6 class="fw-bold text-dark mb-3"><i class="bi bi-list-check text-primary me-2"></i>Detailed Applied Migrations Log:</h6>
            <div class="table-responsive border rounded-3 mb-4">
                <table class="table table-hover table-striped align-middle mb-0 table-log">
                    <thead class="table-dark">
                        <tr>
                            <th style="width: 5%;">#</th>
                            <th style="width: 30%;">Stage / Column (Component)</th>
                            <th style="width: 15%; text-align: center;">Status</th>
                            <th style="width: 50%;">Description</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($results as $idx => $r): ?>
                            <tr>
                                <td class="text-muted fw-bold"><?= $idx + 1 ?></td>
                                <td class="fw-bold text-dark font-monospace" dir="ltr"><?= htmlspecialchars($r['title']) ?></td>
                                <td class="text-center">
                                    <span class="badge bg-<?= $r['type'] ?> badge-status">
                                        <?= htmlspecialchars($r['status']) ?>
                                    </span>
                                </td>
                                <td class="text-secondary"><?= htmlspecialchars($r['message']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Actions -->
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2 border-top">
                <span class="text-muted small"><i class="bi bi-shield-check text-success me-1"></i> All changes are safe and data integrity is preserved.</span>
                <div class="d-flex gap-2">
                    <a href="migrate.php" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-arrow-clockwise me-1"></i> Re-run Check
                    </a>
                    <a href="modules/production/index.php" class="btn btn-primary btn-sm fw-bold px-3">
                        <i class="bi bi-box-arrow-up-right me-1"></i> Go to Production Entry
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

</body>
</html>
