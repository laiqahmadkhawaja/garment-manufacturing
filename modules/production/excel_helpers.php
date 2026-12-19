<?php
/**
 * Garment Manufacturing ERP - Production Entry Excel-Aligned Helpers
 * Shared schema guard, rate calculators, and ledger reconciliation helpers
 * for Operator Knitting (Order Book), General Work (DarziDetail), and Panel Press (LALA).
 */

if (!function_exists('ensure_production_excel_schema')) {
    function ensure_production_excel_schema(PDO $db): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $colExists = function (string $table, string $column) use ($db): bool {
            $st = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $st->execute([$table, $column]);
            return (int)$st->fetchColumn() > 0;
        };

        $colType = function (string $table, string $column) use ($db): string {
            $st = $db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $st->execute([$table, $column]);
            return strtolower((string)$st->fetchColumn());
        };

        // 1. production_entries extensions & 4-decimal rate precision
        if (strpos($colType('production_entries', 'rate'), 'decimal(12,4)') === false) {
            $db->exec("ALTER TABLE `production_entries` MODIFY COLUMN `rate` DECIMAL(12,4) NOT NULL DEFAULT 0.0000");
        }
        if (strpos($colType('operations', 'default_rate'), 'decimal(12,4)') === false) {
            $db->exec("ALTER TABLE `operations` MODIFY COLUMN `default_rate` DECIMAL(12,4) NOT NULL DEFAULT 0.0000");
        }

        $peCols = [
            'element_id'         => "INT NULL AFTER `operation_id`",
            'element_name'       => "VARCHAR(100) NULL AFTER `element_id`",
            'sub_lot_label'      => "VARCHAR(60) NULL AFTER `size_id`",
            'press_details_json' => "TEXT NULL AFTER `notes`",
        ];
        foreach ($peCols as $col => $def) {
            if (!$colExists('production_entries', $col)) {
                $db->exec("ALTER TABLE `production_entries` ADD COLUMN `$col` $def");
            }
        }

        // 2. lot_operator_element_entries extensions (allow custom per-lot elements + saved SAM time & rates)
        $elNullStmt = $db->prepare("SELECT IS_NULLABLE FROM information_schema.COLUMNS
                                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lot_operator_element_entries' AND COLUMN_NAME = 'element_id'");
        $elNullStmt->execute();
        if ($elNullStmt->fetchColumn() !== 'YES') {
            $db->exec("ALTER TABLE `lot_operator_element_entries` MODIFY COLUMN `element_id` INT NULL");
        }

        $loeCols = [
            'custom_element_name' => "VARCHAR(100) NULL AFTER `element_id`",
            'time_minutes'        => "DECIMAL(8,2) NOT NULL DEFAULT 0.00 AFTER `minutes_spent`",
            'shift1_rate'         => "DECIMAL(8,4) NOT NULL DEFAULT 0.9000 AFTER `time_minutes`",
            'shift2_rate'         => "DECIMAL(8,4) NOT NULL DEFAULT 0.9500 AFTER `shift1_rate`",
            'press_divisor'       => "DECIMAL(6,2) NULL DEFAULT NULL",
        ];
        foreach ($loeCols as $col => $def) {
            if (!$colExists('lot_operator_element_entries', $col)) {
                $db->exec("ALTER TABLE `lot_operator_element_entries` ADD COLUMN `$col` $def");
            }
        }

        if (!$colExists('product_elements', 'press_divisor')) {
            $db->exec("ALTER TABLE `product_elements` ADD COLUMN `press_divisor` DECIMAL(6,2) NULL DEFAULT NULL");
        }

        // 3. Default Excel rate settings in system_settings (insert only if absent)
        $defaults = [
            'operator_single_min_rate'  => '0.90',
            'operator_double_min_rate'  => '0.95',
            'operator_double_threshold' => '10',
            'press_dozen_rate'          => '72.00',
        ];
        $chkSet = $db->prepare("SELECT COUNT(*) FROM system_settings WHERE setting_key = ?");
        $insSet = $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)");
        foreach ($defaults as $k => $v) {
            $chkSet->execute([$k]);
            if ((int)$chkSet->fetchColumn() === 0) {
                $insSet->execute([$k, $v]);
            }
        }
    }
}

if (!function_exists('get_knitting_rate_settings')) {
    function get_knitting_rate_settings(PDO $db): array {
        $keys = [
            'operator_single_min_rate'  => 0.90,
            'operator_double_min_rate'  => 0.95,
            'operator_double_threshold' => 10,
            'press_dozen_rate'          => 72.00,
        ];
        $st = $db->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('operator_single_min_rate','operator_double_min_rate','operator_double_threshold','press_dozen_rate')");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $k = $row['setting_key'];
            if (array_key_exists($k, $keys) && is_numeric($row['setting_value'])) {
                $keys[$k] = ($k === 'operator_double_threshold') ? (int)$row['setting_value'] : (float)$row['setting_value'];
            }
        }
        return [
            'single_min_rate'  => (float)$keys['operator_single_min_rate'],
            'double_min_rate'  => (float)$keys['operator_double_min_rate'],
            'double_threshold' => (int)$keys['operator_double_threshold'],
            'press_dozen_rate' => (float)$keys['press_dozen_rate'],
        ];
    }
}

if (!function_exists('save_knitting_rate_settings')) {
    function save_knitting_rate_settings(PDO $db, array $data): array {
        $singleRate = max(0.01, round((float)($data['single_min_rate'] ?? 0.90), 4));
        $doubleRate = max(0.01, round((float)($data['double_min_rate'] ?? 0.95), 4));
        $threshold  = max(0, (int)($data['double_threshold'] ?? 10));
        $pressRate  = max(0.00, round((float)($data['press_dozen_rate'] ?? 72.00), 2));

        $pairs = [
            'operator_single_min_rate'  => (string)$singleRate,
            'operator_double_min_rate'  => (string)$doubleRate,
            'operator_double_threshold' => (string)$threshold,
            'press_dozen_rate'          => (string)$pressRate,
        ];
        $upd = $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        foreach ($pairs as $k => $v) {
            $upd->execute([$k, $v]);
        }
        return get_knitting_rate_settings($db);
    }
}

if (!function_exists('calculate_knitting_shift_labour')) {
    /**
     * Implements exact Excel Order Book single vs double shift calculation:
     * - Single shift (cumulative Sh2 <= threshold): Sh1 earns single_min_rate (0.90/min)
     * - Double shift (cumulative Sh2 > threshold): BOTH Sh1 and Sh2 earn double_min_rate (0.95/min)
     * - Sh2 itself always earns double_min_rate (0.95/min) when Sh2 > 0
     */
    function calculate_knitting_shift_labour(
        int $sh1Qty,
        int $sh2Qty,
        float $timeMins,
        array $rateSettings,
        int $prevSh2Qty = 0
    ): array {
        $singleRate = (float)($rateSettings['single_min_rate'] ?? 0.90);
        $doubleRate = (float)($rateSettings['double_min_rate'] ?? 0.95);
        $threshold  = (int)($rateSettings['double_threshold'] ?? 10);

        $cumulativeSh2 = $prevSh2Qty + $sh2Qty;
        $isDoubleBonus = ($cumulativeSh2 > $threshold);

        $sh1EffectiveMinRate = $isDoubleBonus ? $doubleRate : $singleRate;
        $sh2EffectiveMinRate = $doubleRate;

        $sh1PieceRate = round($timeMins * $sh1EffectiveMinRate, 4);
        $sh2PieceRate = round($timeMins * $sh2EffectiveMinRate, 4);

        $sh1Base = round($sh1Qty * $timeMins * $singleRate, 2);
        $sh1Bonus = $isDoubleBonus ? round($sh1Qty * $timeMins * max(0.0, $doubleRate - $singleRate), 2) : 0.00;
        $sh1Amount = round($sh1Qty * $timeMins * $sh1EffectiveMinRate, 2);
        $sh2Amount = round($sh2Qty * $timeMins * $sh2EffectiveMinRate, 2);

        return [
            'is_double_bonus' => $isDoubleBonus,
            'sh1_min_rate'    => $sh1EffectiveMinRate,
            'sh2_min_rate'    => $sh2EffectiveMinRate,
            'sh1_piece_rate'  => $sh1PieceRate,
            'sh2_piece_rate'  => $sh2PieceRate,
            'sh1_base'        => $sh1Base,
            'sh1_rate_diff'   => $sh1Bonus,
            'sh1_amount'      => $sh1Amount,
            'sh2_amount'      => $sh2Amount,
            'total_amount'    => round($sh1Amount + $sh2Amount, 2),
        ];
    }
}

if (!function_exists('infer_panel_press_divisor')) {
    /**
     * Infers LALA weighted divisor from panel/part name:
     * - Tape / Dori / Patta / Binding => 12.0
     * - Pocket => 4.0
     * - Back 2 / Back2 => 1.0
     * - Everything else (Front, Back, Bazo, Sleeve, Collar, Hood, etc.) => 2.5
     */
    function infer_panel_press_divisor(string $partName): float {
        $n = strtolower(trim($partName));
        if ($n === '') {
            return 2.5;
        }
        if (strpos($n, 'tape') !== false || strpos($n, 'dori') !== false || strpos($n, 'patta') !== false) {
            return 12.0;
        }
        if (strpos($n, 'pocket') !== false) {
            return 4.0;
        }
        if (preg_match('/\bback\s*2\b/', $n) || strpos($n, 'back2') !== false || strpos($n, 'shawl') !== false || strpos($n, 'شال') !== false) {
            return 1.0;
        }
        return 2.5;
    }
}

if (!function_exists('calculate_dynamic_panel_press_totals')) {
    /**
     * Calculates weighted pieces, dozens, and labour amount for an arbitrary list of panels:
     *   weighted_pcs = SUM((qty * colors) / divisor)
     *   dozens       = weighted_pcs / 12
     *   amount       = round(dozens * ratePerDozen, 2)
     */
    function calculate_dynamic_panel_press_totals(int $colors, array $panels, float $ratePerDozen): array {
        $c = max(0, $colors);
        $weightedTotal = 0.0;
        $normalizedPanels = [];

        foreach ($panels as $p) {
            $name = trim((string)($p['name'] ?? 'Part'));
            if ($name === '') {
                $name = 'Part';
            }
            $qty = max(0.0, (float)($p['qty'] ?? 0));
            $div = (isset($p['divisor']) && $p['divisor'] !== '')
                ? max(0.0, (float)$p['divisor'])
                : infer_panel_press_divisor($name);
            $weighted = ($c > 0 && $qty > 0 && $div > 0) ? (($qty * $c) / $div) : 0.0;
            $weightedTotal += $weighted;
            $normalizedPanels[] = [
                'name'     => $name,
                'qty'      => round($qty, 2),
                'divisor'  => round($div, 2),
                'weighted' => round($weighted, 2),
            ];
        }

        $dozens = $weightedTotal / 12.0;
        $amount = round($dozens * $ratePerDozen, 2);
        $perPcEquiv = ($weightedTotal > 0) ? round($amount / $weightedTotal, 4) : 0.0000;

        return [
            'colors'       => $c,
            'panels'       => $normalizedPanels,
            'weighted_pcs' => round($weightedTotal, 2),
            'dozens'       => round($dozens, 4),
            'rate_per_dz'  => round($ratePerDozen, 2),
            'rate_per_pc'  => $perPcEquiv,
            'amount'       => $amount,
        ];
    }
}

if (!function_exists('calculate_panel_press_totals')) {
    /**
     * Exact LALA Panel Press formula (legacy 6-panel signature):
     * Weighted Pcs = (Front + Back + Bazo)*Colors/2.5 + Pocket*Colors/4 + Tape*Colors/12 + Back2*Colors
     * Dozens = Weighted Pcs / 12
     * Amount = Dozens * RatePerDozen (default 72)
     */
    function calculate_panel_press_totals(
        int $colors,
        float $front,
        float $back,
        float $bazo,
        float $pocket,
        float $tape,
        float $back2,
        float $ratePerDozen
    ): array {
        $panels = [
            ['name' => 'Front',  'qty' => $front,  'divisor' => 2.5],
            ['name' => 'Back',   'qty' => $back,   'divisor' => 2.5],
            ['name' => 'Bazo',   'qty' => $bazo,   'divisor' => 2.5],
            ['name' => 'Pocket', 'qty' => $pocket, 'divisor' => 4.0],
            ['name' => 'Tape',   'qty' => $tape,   'divisor' => 12.0],
            ['name' => 'Back 2', 'qty' => $back2,  'divisor' => 1.0],
        ];
        return calculate_dynamic_panel_press_totals($colors, $panels, $ratePerDozen);
    }
}

if (!function_exists('resolve_operation_effective_rate')) {
    /**
     * Resolves an operation's per-piece rate:
     * 1. Checks worker-specific override in operation_rates
     * 2. Falls back to operations.default_rate
     * 3. If rate_unit is 'Per dozen' (and not overridden per-piece? Wait: operation_rates also follows unit),
     *    converts dozen rate -> rate / 12 rounded to 4 decimals (e.g. 80/12 = 6.6667).
     */
    function resolve_operation_effective_rate(PDO $db, int $operationId, int $workerId = 0): array {
        $opStmt = $db->prepare("SELECT id, code, name, default_rate, rate_unit FROM operations WHERE id = ?");
        $opStmt->execute([$operationId]);
        $op = $opStmt->fetch(PDO::FETCH_ASSOC);
        if (!$op) {
            return ['per_piece_rate' => 0.0000, 'raw_rate' => 0.0000, 'rate_unit' => 'Per piece', 'is_dozen' => false];
        }

        $rawRate = (float)$op['default_rate'];
        $rateUnit = trim((string)($op['rate_unit'] ?? 'Per piece'));

        if ($workerId > 0) {
            $orStmt = $db->prepare("SELECT rate FROM operation_rates WHERE operation_id = ? AND worker_id = ? ORDER BY id DESC LIMIT 1");
            $orStmt->execute([$operationId, $workerId]);
            $ovr = $orStmt->fetchColumn();
            if ($ovr !== false && $ovr !== null) {
                $rawRate = (float)$ovr;
            }
        }

        $isDozen = (stripos($rateUnit, 'dozen') !== false || stripos($rateUnit, 'dz') !== false);
        $perPieceRate = $isDozen ? round($rawRate / 12.0, 4) : round($rawRate, 4);

        return [
            'per_piece_rate' => $perPieceRate,
            'raw_rate'       => round($rawRate, 4),
            'rate_unit'      => $rateUnit,
            'is_dozen'       => $isDozen,
        ];
    }
}

if (!function_exists('calculate_general_work_amount')) {
    /**
     * Calculates exact labour amount for general work:
     * If the operation is Per dozen and the submitted per-piece rate matches raw_rate/12 (within rounding),
     * computes exact ($qty * $rawRate / 12) so 216 * 80 / 12 = 1440.00 (not 1440.01).
     */
    function calculate_general_work_amount(int $qty, float $submittedRate, array $effRateInfo): float {
        if ($qty <= 0) {
            return 0.00;
        }
        if (!empty($effRateInfo['is_dozen']) && abs($submittedRate - (float)$effRateInfo['per_piece_rate']) < 0.001) {
            return round(($qty * (float)$effRateInfo['raw_rate']) / 12.0, 2);
        }
        return round($qty * $submittedRate, 2);
    }
}

if (!function_exists('recompute_worker_ledger_balances')) {
    function recompute_worker_ledger_balances(PDO $db, int $workerId): void {
        if ($workerId <= 0) {
            return;
        }
        $wStmt = $db->prepare("SELECT opening_balance, joining_date FROM workers WHERE id = ?");
        $wStmt->execute([$workerId]);
        $wRow = $wStmt->fetch(PDO::FETCH_ASSOC);
        $openBal = $wRow ? (float)$wRow['opening_balance'] : 0.00;

        $entriesStmt = $db->prepare("SELECT id, transaction_type, debit, credit FROM worker_ledger WHERE worker_id = ? ORDER BY transaction_date ASC, id ASC");
        $entriesStmt->execute([$workerId]);
        $rows = $entriesStmt->fetchAll(PDO::FETCH_ASSOC);

        $hasOpeningRow = false;
        foreach ($rows as $r) {
            if ($r['transaction_type'] === 'Opening Balance') {
                $hasOpeningRow = true;
                break;
            }
        }

        $balance = $hasOpeningRow ? 0.00 : $openBal;
        $upStmt = $db->prepare("UPDATE worker_ledger SET running_balance = ? WHERE id = ?");
        foreach ($rows as $r) {
            $balance += ((float)$r['credit'] - (float)$r['debit']);
            $upStmt->execute([round($balance, 2), $r['id']]);
        }
    }
}
