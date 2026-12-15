<?php
/**
 * One-Time Migration: Delete All Lots & All Lot-Related Entries
 * Executed automatically by migrate.php / System Update Manager ONCE and tracked in `system_migrations`.
 *
 * Expects $db (PDO) in scope when included by migrate.php.
 */

if (!isset($db) || !($db instanceof PDO)) {
    throw new RuntimeException('Database handle ($db) is required to run migration.');
}

$counts = [
    'lots'               => (int)$db->query("SELECT COUNT(*) FROM lots")->fetchColumn(),
    'production_entries' => (int)$db->query("SELECT COUNT(*) FROM production_entries")->fetchColumn(),
    'packing_entries'    => (int)$db->query("SELECT COUNT(*) FROM packing_entries")->fetchColumn(),
    'material_issues'    => (int)$db->query("SELECT COUNT(*) FROM material_issues")->fetchColumn(),
];

$startedTx = false;
if (!$db->inTransaction()) {
    $db->beginTransaction();
    $startedTx = true;
}

try {
    // 1. Restore material stock for lot material issues minus returns so raw material stock stays accurate
    $netMatIssued = $db->query("SELECT mii.material_id, SUM(mii.quantity) AS issued_qty
                                FROM material_issue_items mii
                                JOIN material_issues mi ON mii.issue_id = mi.id
                                WHERE mi.lot_id IS NOT NULL
                                GROUP BY mii.material_id")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($netMatIssued)) {
        $retMap = [];
        $retRows = $db->query("SELECT mri.material_id, SUM(mri.quantity) AS returned_qty
                               FROM material_return_items mri
                               JOIN material_returns mr ON mri.return_id = mr.id
                               WHERE mr.lot_id IS NOT NULL
                               GROUP BY mri.material_id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($retRows as $rr) {
            $retMap[(int)$rr['material_id']] = (float)$rr['returned_qty'];
        }
        $updMat = $db->prepare("UPDATE materials SET current_stock = current_stock + ? WHERE id = ?");
        foreach ($netMatIssued as $ir) {
            $mId = (int)$ir['material_id'];
            $netRestore = round((float)$ir['issued_qty'] - ($retMap[$mId] ?? 0.0), 2);
            if ($netRestore > 0) {
                $updMat->execute([$netRestore, $mId]);
            }
        }
    }

    // 2. Clean dispatch items / return items linked to lots and empty dispatches
    $db->exec("DELETE FROM dispatch_return_items WHERE lot_id IS NOT NULL");
    $db->exec("DELETE dr FROM dispatch_returns dr LEFT JOIN dispatch_return_items dri ON dri.return_id = dr.id WHERE dri.id IS NULL");
    $db->exec("DELETE FROM dispatch_items WHERE lot_id IS NOT NULL");
    $db->exec("DELETE d FROM dispatches d LEFT JOIN dispatch_items di ON di.dispatch_id = d.id WHERE di.id IS NULL");

    // 3. Clean inventory movements, transfers, finished stock, and packing entries linked to lots
    $db->exec("DELETE FROM inventory_transactions WHERE lot_id IS NOT NULL OR reference_type IN ('WORKFLOW_PACKING', 'WORKFLOW_PACKING_REVERSAL', 'MATERIAL_ISSUE', 'MATERIAL_RETURN', 'WAREHOUSE_TRANSFER', 'DISPATCH', 'DISPATCH_RETURN')");
    $db->exec("DELETE FROM warehouse_transfers");
    $db->exec("DELETE FROM finished_goods_stock");
    $db->exec("DELETE FROM packing_entries");

    // 4. Clean lot material issues and returns
    $db->exec("DELETE mri FROM material_return_items mri JOIN material_returns mr ON mri.return_id = mr.id WHERE mr.lot_id IS NOT NULL");
    $db->exec("DELETE FROM material_returns WHERE lot_id IS NOT NULL");
    $db->exec("DELETE mii FROM material_issue_items mii JOIN material_issues mi ON mii.issue_id = mi.id WHERE mi.lot_id IS NOT NULL");
    $db->exec("DELETE FROM material_issues WHERE lot_id IS NOT NULL");

    // 5. Clean production & workflow entries (checking table presence safely)
    $optionalTables = ['production_adjustments'];
    foreach ($optionalTables as $optTbl) {
        $hasTbl = $db->query("SHOW TABLES LIKE " . $db->quote($optTbl))->fetchColumn();
        if ($hasTbl) {
            $db->exec("DELETE FROM `$optTbl`");
        }
    }
    $db->exec("DELETE FROM production_rework");
    $db->exec("DELETE FROM production_rejections");
    $db->exec("DELETE FROM production_entries");
    $db->exec("DELETE FROM lot_operator_element_entries");
    $db->exec("DELETE FROM lot_status_history");
    $db->exec("DELETE FROM lot_workflow_steps");
    $db->exec("DELETE FROM lot_variants");

    // 6. Clean lot-generated worker ledger entries and recompute each worker's running balance from opening_balance
    $db->exec("DELETE FROM worker_ledger WHERE lot_id IS NOT NULL OR reference_type = 'PRODUCTION_ENTRY'");
    $workerIds = $db->query("SELECT id, opening_balance FROM workers")->fetchAll(PDO::FETCH_ASSOC);
    $wlRowsStmt = $db->prepare("SELECT id, debit, credit FROM worker_ledger WHERE worker_id = ? ORDER BY transaction_date ASC, id ASC");
    $wlUpdStmt = $db->prepare("UPDATE worker_ledger SET running_balance = ? WHERE id = ?");
    foreach ($workerIds as $wk) {
        $bal = (float)$wk['opening_balance'];
        $wlRowsStmt->execute([(int)$wk['id']]);
        foreach ($wlRowsStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $bal += ((float)$r['credit'] - (float)$r['debit']);
            $wlUpdStmt->execute([round($bal, 2), (int)$r['id']]);
        }
    }

    // 7. Unlink optional lot references in stock adjustments / expenses
    $db->exec("UPDATE stock_adjustments SET lot_id = NULL WHERE lot_id IS NOT NULL");
    $db->exec("UPDATE expenses SET lot_id = NULL WHERE lot_id IS NOT NULL");

    // 8. Delete all lots
    $db->exec("DELETE FROM lots");

    if ($startedTx) {
        $db->commit();
        $startedTx = false;
    }

    // Reset auto-increment counters cleanly (outside transaction because ALTER TABLE causes implicit commit)
    foreach (['lots', 'production_entries', 'packing_entries', 'material_issues', 'material_returns'] as $aiTbl) {
        try {
            $db->exec("ALTER TABLE `$aiTbl` AUTO_INCREMENT = 1");
        } catch (Throwable $ignore) {}
    }

    return "Deleted {$counts['lots']} lots, {$counts['production_entries']} production entries, {$counts['packing_entries']} packing entries, and {$counts['material_issues']} lot material issues cleanly.";
} catch (Throwable $e) {
    if ($startedTx && $db->inTransaction()) {
        $db->rollBack();
    }
    throw $e;
}
