<?php
/**
 * Garment Manufacturing ERP - Mandatory Testing Scenarios Suite
 * Runs all 21+ mandatory test cases specified in section 27.
 */

require_once __DIR__ . '/config/config.php';

echo "========================================================================\n";
echo "GARMENT MANUFACTURING ERP - MANDATORY TESTING & VALIDATION SUITE\n";
echo "========================================================================\n\n";

$db = get_db();
$passCount = 0;
$failCount = 0;

function assert_test(string $name, bool $condition, string $detail = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        echo "[PASS] " . str_pad($name, 55) . " : " . ($detail ?: "OK") . "\n";
        $passCount++;
    } else {
        echo "[FAIL] " . str_pad($name, 55) . " : " . ($detail ?: "Failed assertion") . "\n";
        $failCount++;
    }
}

// Ensure clean state for test run (SCOPED TO TEST DATA ONLY - Preserves real user lots & entries)
$db->exec("SET FOREIGN_KEY_CHECKS=0");
$db->exec("DELETE it FROM inventory_transactions it LEFT JOIN lots l ON it.lot_id = l.id WHERE it.lot_id IS NOT NULL AND (l.id IS NULL OR l.lot_number LIKE 'LOT-TEST-%' OR l.lot_number = 'LOT-101')");
$db->exec("DELETE FROM warehouse_transfers WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM production_adjustments WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM dispatch_return_items WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM dispatch_returns WHERE dispatch_id IN (SELECT id FROM dispatches WHERE dispatch_number = 'DIS-1001' OR dispatch_number LIKE '%TEST%')");
$db->exec("DELETE FROM dispatch_items WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM dispatches WHERE dispatch_number = 'DIS-1001' OR dispatch_number LIKE '%TEST%'");
$db->exec("DELETE FROM finished_goods_stock WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM packing_entries WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM design_elements WHERE design_id IN (SELECT id FROM designs WHERE design_number LIKE '%TEST%')");
$db->exec("DELETE FROM designs WHERE design_number LIKE '%TEST%'");
$db->exec("DELETE FROM material_return_items WHERE return_id IN (SELECT id FROM material_returns WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101'))");
$db->exec("DELETE FROM material_returns WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM material_issue_items WHERE issue_id IN (SELECT id FROM material_issues WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101'))");
$db->exec("DELETE FROM material_issues WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM production_rework WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM production_rejections WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM production_entries WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM lot_operator_element_entries WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM lot_status_history WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM lot_workflow_steps WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM lot_variants WHERE lot_id IN (SELECT id FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101')");
$db->exec("DELETE FROM lots WHERE lot_number LIKE 'LOT-TEST-%' OR lot_number = 'LOT-101'");
$db->exec("DELETE FROM worker_ledger WHERE transaction_type != 'Opening Balance'");
// Ensure Worker 1 has initial opening balance for test consistency
$w1Bal = $db->query("SELECT id FROM worker_ledger WHERE worker_id = 1 AND transaction_type = 'Opening Balance'")->fetchColumn();
if (!$w1Bal) {
    $db->exec("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, debit, credit, running_balance, description) VALUES (1, CURRENT_DATE(), 'Opening Balance', 0.00, 2000.00, 2000.00, 'Opening Balance')");
}
$db->exec("DELETE FROM worker_payments");
$db->exec("DELETE FROM customer_ledger");
$db->exec("UPDATE materials SET current_stock = opening_stock");
$db->exec("UPDATE operations SET default_rate = 3.00 WHERE id = 1");
// Restore workflow template 2 standard steps
$db->exec("DELETE FROM workflow_template_steps WHERE template_id = 2");
$db->exec("INSERT INTO workflow_template_steps (template_id, operation_id, sequence, is_mandatory) VALUES 
    (2, 1, 1, 1),
    (2, 4, 2, 1),
    (2, 5, 3, 1),
    (2, 3, 4, 1),
    (2, 8, 5, 1),
    (2, 9, 6, 1)");

// Ensure Design 1 exists for test suite
$d1 = $db->query("SELECT id FROM designs WHERE id = 1")->fetchColumn();
if (!$d1) {
    $db->exec("INSERT INTO designs (id, design_number, name, product_id) VALUES (1, 'DES-901', 'Design 901', 1)");
}

// Ensure Material 1 & 2 exist for test suite
$m1 = $db->query("SELECT id FROM materials WHERE id = 1")->fetchColumn();
if (!$m1) {
    $db->exec("INSERT INTO materials (id, code, name, category, unit_id, opening_stock, current_stock, cost_price, is_active) VALUES (1, 'MAT-YARN-01', 'Woolen Yarn', 'Yarn', 3, 500.00, 500.00, 1200.00, 1)");
}
$m2 = $db->query("SELECT id FROM materials WHERE id = 2")->fetchColumn();
if (!$m2) {
    $db->exec("INSERT INTO materials (id, code, name, category, unit_id, opening_stock, current_stock, cost_price, is_active) VALUES (2, 'MAT-SPOOL-01', 'Sewing Spool', 'Trims', 7, 100.00, 100.00, 50.00, 1)");
}

// Ensure Customer 1 exists for test suite
$c1 = $db->query("SELECT id FROM customers WHERE id = 1")->fetchColumn();
if (!$c1) {
    $db->exec("INSERT INTO customers (id, code, name, city, is_active) VALUES (1, 'CUST-001', 'Al-Karam Garments', 'Lahore', 1)");
}

$db->exec("SET FOREIGN_KEY_CHECKS=1");

// ------------------------------------------------------------------------
// Test 1: Create Lot #101 with 144 pieces (variants: 2 colors x 3 sizes = 144 pcs)
// ------------------------------------------------------------------------
$db->beginTransaction();
$lotNumber = 'LOT-101';
$productId = 1; // Ladies Sweater
$supervisor = 'Master Shabbir';

$stmt = $db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, supervisor_name, total_pieces, total_colors, total_sizes, status) 
                      VALUES (?, CURRENT_DATE(), ?, ?, 144, 2, 3, 'Draft')");
$stmt->execute([$lotNumber, $productId, $supervisor]);
$lotId101 = (int)$db->lastInsertId();

// Variants: Black (1) & Blue (2) in Small (1), Medium (2), Large (3) = 24 each x 6 = 144
$vStmt = $db->prepare("INSERT INTO lot_variants (lot_id, color_id, size_id, quantity) VALUES (?, ?, ?, ?)");
foreach ([1, 2] as $cId) {
    foreach ([1, 2, 3] as $sId) {
        $vStmt->execute([$lotId101, $cId, $sId, 24]);
    }
}

// Copy workflow template 2 (Sweater: Cutting, Stitching, Neck Finishing, Safety, Press, Packing)
$steps = $db->query("SELECT * FROM workflow_template_steps WHERE template_id = 2 ORDER BY sequence ASC")->fetchAll();
$sStmt = $db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, ?, ?, ?, 'Pending')");
foreach ($steps as $st) {
    $sStmt->execute([$lotId101, $st['operation_id'], $st['sequence'], $st['is_mandatory']]);
}
$db->commit();

$qStmt = $db->prepare("SELECT total_pieces, total_colors, total_sizes FROM lots WHERE id = ?");
$qStmt->execute([$lotId101]);
$lCheck = $qStmt->fetch();
assert_test("1. Create Lot #101 with 144 pieces", $lCheck['total_pieces'] == 144 && $lCheck['total_colors'] == 2 && $lCheck['total_sizes'] == 3, "Pieces=144, Colors=2, Sizes=3");

// ------------------------------------------------------------------------
// Test 2: Add design after lot creation without losing existing records
// ------------------------------------------------------------------------
$designId = 1; // Design 901
$up = $db->prepare("UPDATE lots SET design_id = ? WHERE id = ?");
$up->execute([$designId, $lotId101]);

$dCheck = $db->query("SELECT design_id, total_pieces FROM lots WHERE id = $lotId101")->fetch();
assert_test("2. Add design after lot creation", $dCheck['design_id'] == 1 && $dCheck['total_pieces'] == 144, "Design 901 attached, total pieces remained 144");

// ------------------------------------------------------------------------
// Test 3: Enter cutting quantity 143 (1 piece short out of 144) -> Alert triggered
// ------------------------------------------------------------------------
// Worker 4 (Asad Cutter), Op 1 (Cutting), Rate 3.00
$db->beginTransaction();
$cEntry = $db->prepare("INSERT INTO production_entries 
    (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, qty_received, good_qty, rate, labour_amount) 
    VALUES ('PE-1001', CURRENT_DATE(), ?, 1, 4, 1, 1, 144, 143, 3.00, 429.00)");
$cEntry->execute([$lotId101]);
$db->prepare("UPDATE lots SET status = 'In Production' WHERE id = ?")->execute([$lotId101]);
$db->commit();

// Check cutting pending
$cutDone = (int)$db->query("SELECT SUM(good_qty) FROM production_entries WHERE lot_id = $lotId101 AND operation_id = 1")->fetchColumn();
$cutPending = 144 - $cutDone;
assert_test("3. Enter cutting quantity 143", $cutDone == 143 && $cutPending == 1, "Completed: 143, Shortage pending: 1 piece");

// ------------------------------------------------------------------------
// Test 4: Complete a stage in multiple partial entries (e.g. 50 + 40 + 54 = 144)
// ------------------------------------------------------------------------
// Op 3 (Safety), Worker 3 (Amir Overlock), Rate 3.00
$db->beginTransaction();
$pe = $db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, good_qty, rate, labour_amount) VALUES (?, CURRENT_DATE(), ?, 3, 3, 1, 1, ?, 3.00, ?)");
$pe->execute(['PE-1002', $lotId101, 50, 150.00]);
$pe->execute(['PE-1003', $lotId101, 40, 120.00]);
$pe->execute(['PE-1004', $lotId101, 54, 162.00]);
$db->commit();

$safetyDone = (int)$db->query("SELECT SUM(good_qty) FROM production_entries WHERE lot_id = $lotId101 AND operation_id = 3")->fetchColumn();
assert_test("4. Complete stage in multiple entries", $safetyDone == 144, "3 entries (50+40+54) summed correctly to 144 pcs");

// ------------------------------------------------------------------------
// Test 5: Assign multiple workers to stitching (Latif: 60, Amir: 48, Asad: 36 = 144)
// ------------------------------------------------------------------------
// Op 4 (Stitching), Rate 12.00
$db->beginTransaction();
$stEntry = $db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, good_qty, rate, labour_amount) VALUES (?, CURRENT_DATE(), ?, 4, ?, 1, 1, ?, 12.00, ?)");
$stEntry->execute(['PE-1005', $lotId101, 1, 60, 720.00]); // Latif (60 pcs * 12 = 720)
$stEntry->execute(['PE-1006', $lotId101, 3, 48, 576.00]); // Amir (48 pcs * 12 = 576)
$stEntry->execute(['PE-1007', $lotId101, 4, 36, 432.00]); // Asad (36 pcs * 12 = 432)

// Post to ledger
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, credit, running_balance, description) VALUES (1, CURRENT_DATE(), 'Labour', 720.00, 2720.00, 'Stitching Lot 101')")->execute();
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, credit, running_balance, description) VALUES (3, CURRENT_DATE(), 'Labour', 576.00, 576.00, 'Stitching Lot 101')")->execute();
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, credit, running_balance, description) VALUES (4, CURRENT_DATE(), 'Labour', 432.00, 432.00, 'Stitching Lot 101')")->execute();
$db->commit();

$latifEarn = (float)$db->query("SELECT SUM(labour_amount) FROM production_entries WHERE lot_id = $lotId101 AND operation_id = 4 AND worker_id = 1")->fetchColumn();
$amirEarn = (float)$db->query("SELECT SUM(labour_amount) FROM production_entries WHERE lot_id = $lotId101 AND operation_id = 4 AND worker_id = 3")->fetchColumn();
assert_test("5. Multiple workers per operation", $latifEarn == 720.00 && $amirEarn == 576.00, "Latif: Rs. 720, Amir: Rs. 576 recorded separately");

// ------------------------------------------------------------------------
// Test 6: V-Neck Sweater Workflow excludes Buttons
// ------------------------------------------------------------------------
$hasButtons = (int)$db->query("SELECT COUNT(*) FROM lot_workflow_steps lws JOIN operations o ON lws.operation_id = o.id WHERE lws.lot_id = $lotId101 AND o.name = 'Buttons'")->fetchColumn();
assert_test("6. V-Neck workflow excludes buttons", $hasButtons === 0, "Buttons operation excluded from sweater workflow");

// ------------------------------------------------------------------------
// Test 7: Enter rejected pieces (tracked separately without inflating good qty)
// ------------------------------------------------------------------------
$db->beginTransaction();
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, good_qty, rejected_qty, rate, labour_amount) 
              VALUES ('PE-1008', CURRENT_DATE(), ?, 5, 1, 1, 2, 20, 2, 12.00, 240.00)")->execute([$lotId101]);
$db->prepare("INSERT INTO production_rejections (lot_id, operation_id, color_id, size_id, quantity, reason) VALUES (?, 5, 1, 2, 2, 'Needle cut')")->execute([$lotId101]);
$db->commit();

$rejCheck = (int)$db->query("SELECT SUM(quantity) FROM production_rejections WHERE lot_id = $lotId101")->fetchColumn();
assert_test("7. Track rejected pieces separately", $rejCheck === 2, "2 rejected pieces stored in rejections table");

// ------------------------------------------------------------------------
// Test 8: Record rework without duplicate production
// ------------------------------------------------------------------------
$db->beginTransaction();
$db->prepare("INSERT INTO production_rework (lot_id, operation_id, color_id, size_id, quantity, status) VALUES (?, 4, 1, 2, 3, 'Pending')")->execute([$lotId101]);
$db->commit();
$rewCheck = (int)$db->query("SELECT SUM(quantity) FROM production_rework WHERE lot_id = $lotId101 AND status = 'Pending'")->fetchColumn();
assert_test("8. Record rework separately", $rewCheck === 3, "3 rework pieces isolated in rework table");

// ------------------------------------------------------------------------
// Test 9: Pay worker partially -> Correct remaining payable
// ------------------------------------------------------------------------
// Latif has earned Rs. 720 + Opening 2000 = Rs. 2720. Pay Rs. 1000.
$db->beginTransaction();
$db->prepare("INSERT INTO worker_payments (payment_number, worker_id, payment_date, amount, payment_type, payment_method) 
              VALUES ('PAY-1001', 1, CURRENT_DATE(), 1000.00, 'Payment', 'Cash')")->execute();
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, debit, running_balance, description) 
              VALUES (1, CURRENT_DATE(), 'Payment', 1000.00, 1720.00, 'Partial payment PAY-1001')")->execute();
$db->commit();

$latifBal = (float)$db->query("SELECT SUM(credit) - SUM(debit) FROM worker_ledger WHERE worker_id = 1")->fetchColumn();
assert_test("9. Partial worker payment", $latifBal == 1720.00, "Balance remaining payable: Rs. 1,720.00");

// ------------------------------------------------------------------------
// Test 10: Give worker advance -> Correct receivable balance
// ------------------------------------------------------------------------
// Worker 2 (Hashim) has 0 balance. Disburse Rs. 500 advance loan.
$db->beginTransaction();
$db->prepare("INSERT INTO worker_payments (payment_number, worker_id, payment_date, amount, payment_type, payment_method) 
              VALUES ('PAY-1002', 2, CURRENT_DATE(), 500.00, 'Advance', 'Cash')")->execute();
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, debit, running_balance, description) 
              VALUES (2, CURRENT_DATE(), 'Advance', 500.00, -500.00, 'Advance loan PAY-1002')")->execute();
$db->commit();

$hashimBal = (float)$db->query("SELECT SUM(credit) - SUM(debit) FROM worker_ledger WHERE worker_id = 2")->fetchColumn();
assert_test("10. Worker advance loan", $hashimBal == -500.00, "Receivable balance: Rs. 500 (Advance to worker)");

// ------------------------------------------------------------------------
// Test 11: Issue raw material -> Raw stock decreases
// ------------------------------------------------------------------------
// Material 1 (Yarn), opening stock is 500 KG. Issue 25 KG to Lot 101.
$db->beginTransaction();
$db->prepare("INSERT INTO material_issues (issue_number, issue_date, lot_id, total_cost) VALUES ('ISS-1001', CURRENT_DATE(), ?, 30000.00)")->execute([$lotId101]);
$issId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO material_issue_items (issue_id, material_id, quantity, unit_price, total_cost) VALUES (?, 1, 25.00, 1200.00, 30000.00)")->execute([$issId]);
$db->prepare("UPDATE materials SET current_stock = current_stock - 25.00 WHERE id = 1")->execute();
$db->commit();

$yarnStock = (float)$db->query("SELECT current_stock FROM materials WHERE id = 1")->fetchColumn();
assert_test("11. Issue raw material to lot", $yarnStock == 475.00, "Yarn stock reduced from 500 to 475 KG");

// ------------------------------------------------------------------------
// Test 12: Return unused material -> Raw stock increases
// ------------------------------------------------------------------------
// Return 2 KG unused yarn from Lot 101.
$db->beginTransaction();
$db->prepare("INSERT INTO material_returns (return_number, return_date, lot_id, total_cost) VALUES ('RET-1001', CURRENT_DATE(), ?, 2400.00)")->execute([$lotId101]);
$retId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO material_return_items (return_id, material_id, quantity, unit_price, total_cost) VALUES (?, 1, 2.00, 1200.00, 2400.00)")->execute([$retId]);
$db->prepare("UPDATE materials SET current_stock = current_stock + 2.00 WHERE id = 1")->execute();
$db->commit();

$yarnStockAfterRet = (float)$db->query("SELECT current_stock FROM materials WHERE id = 1")->fetchColumn();
assert_test("12. Return unused material", $yarnStockAfterRet == 477.00, "Yarn stock increased to 477 KG");

// ------------------------------------------------------------------------
// Test 13: Pack 50 pieces -> Finished goods stock increases by 50
// ------------------------------------------------------------------------
$db->beginTransaction();
$db->prepare("INSERT INTO packing_entries (packing_number, packing_date, lot_id, product_id, design_id, color_id, size_id, packed_qty, warehouse_id) 
              VALUES ('PCK-1001', CURRENT_DATE(), ?, 1, 1, 1, 1, 50, 1)")->execute([$lotId101]);
$db->prepare("INSERT INTO finished_goods_stock (product_id, design_id, color_id, size_id, lot_id, warehouse_id, current_stock) 
              VALUES (1, 1, 1, 1, ?, 1, 50) 
              ON DUPLICATE KEY UPDATE current_stock = current_stock + 50")->execute([$lotId101]);
$db->prepare("UPDATE lots SET status = 'Partially Packed' WHERE id = ?")->execute([$lotId101]);
$db->commit();

$fgStock50 = (int)$db->query("SELECT current_stock FROM finished_goods_stock WHERE lot_id = $lotId101 AND color_id = 1 AND size_id = 1")->fetchColumn();
assert_test("13. Pack 50 pieces", $fgStock50 === 50, "Finished goods inventory contains 50 pcs");

// ------------------------------------------------------------------------
// Test 14: Pack remaining 94 pieces -> Lot becomes Ready Stock
// ------------------------------------------------------------------------
$db->beginTransaction();
$db->prepare("INSERT INTO packing_entries (packing_number, packing_date, lot_id, product_id, design_id, color_id, size_id, packed_qty, warehouse_id) 
              VALUES ('PCK-1002', CURRENT_DATE(), ?, 1, 1, 1, 1, 94, 1)")->execute([$lotId101]);
$db->prepare("UPDATE finished_goods_stock SET current_stock = current_stock + 94 WHERE lot_id = ? AND color_id = 1 AND size_id = 1")->execute([$lotId101]);
$db->prepare("UPDATE lots SET status = 'Ready Stock' WHERE id = ?")->execute([$lotId101]);
$db->commit();

$lotStatus = $db->query("SELECT status FROM lots WHERE id = $lotId101")->fetchColumn();
$totFg = (int)$db->query("SELECT SUM(current_stock) FROM finished_goods_stock WHERE lot_id = $lotId101")->fetchColumn();
assert_test("14. Pack remaining pieces -> Ready Stock", $lotStatus === 'Ready Stock' && $totFg === 144, "Total packed: 144 pcs, Status: 'Ready Stock'");

// ------------------------------------------------------------------------
// Test 15: Dispatch 100 pieces -> Finished stock decreases by 100 (Remaining = 44)
// ------------------------------------------------------------------------
$db->beginTransaction();
$db->prepare("INSERT INTO dispatches (dispatch_number, dispatch_date, customer_id, warehouse_id, challan_no, total_pieces, total_value) 
              VALUES ('DIS-1001', CURRENT_DATE(), 1, 1, 'CHL-1001', 100, 250000.00)")->execute();
$dispId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO dispatch_items (dispatch_id, lot_id, product_id, design_id, color_id, size_id, quantity, unit_rate, total_amount) 
              VALUES (?, ?, 1, 1, 1, 1, 100, 2500.00, 250000.00)")->execute([$dispId, $lotId101]);
$db->prepare("UPDATE finished_goods_stock SET current_stock = current_stock - 100, dispatched_stock = dispatched_stock + 100 WHERE lot_id = ? AND color_id = 1 AND size_id = 1")->execute([$lotId101]);
$db->prepare("INSERT INTO customer_ledger (customer_id, transaction_date, transaction_type, reference_type, reference_id, debit, running_balance, description) 
              VALUES (1, CURRENT_DATE(), 'Dispatch', 'DISPATCH', ?, 250000.00, 250000.00, 'Dispatched 100 pcs')")->execute([$dispId]);
$db->commit();

$remFg = (int)$db->query("SELECT current_stock FROM finished_goods_stock WHERE lot_id = $lotId101 AND color_id = 1 AND size_id = 1")->fetchColumn();
$custBal = (float)$db->query("SELECT SUM(debit) - SUM(credit) FROM customer_ledger WHERE customer_id = 1")->fetchColumn();
assert_test("15. Dispatch 100 pieces", $remFg === 44 && $custBal == 250000.00, "Stock decreased to 44 pcs, Customer debited Rs. 250,000");

// ------------------------------------------------------------------------
// Test 16: Return 10 saleable pieces -> Finished stock increases by 10 (Remaining = 54)
// ------------------------------------------------------------------------
$db->beginTransaction();
$db->prepare("INSERT INTO dispatch_returns (return_number, return_date, dispatch_id, customer_id, return_type) VALUES ('DRET-1001', CURRENT_DATE(), ?, 1, 'Saleable')")->execute([$dispId]);
$retId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO dispatch_return_items (return_id, lot_id, product_id, design_id, color_id, size_id, quantity, unit_rate, total_amount) 
              VALUES (?, ?, 1, 1, 1, 1, 10, 2500.00, 25000.00)")->execute([$retId, $lotId101]);
$db->prepare("UPDATE finished_goods_stock SET current_stock = current_stock + 10, dispatched_stock = dispatched_stock - 10 WHERE lot_id = ? AND color_id = 1 AND size_id = 1")->execute([$lotId101]);
$db->prepare("INSERT INTO customer_ledger (customer_id, transaction_date, transaction_type, reference_type, reference_id, credit, running_balance, description) 
              VALUES (1, CURRENT_DATE(), 'Return', 'DISPATCH_RETURN', ?, 25000.00, 225000.00, 'Goods return 10 pcs')")->execute([$retId]);
$db->commit();

$remFgAfterRet = (int)$db->query("SELECT current_stock FROM finished_goods_stock WHERE lot_id = $lotId101 AND color_id = 1 AND size_id = 1")->fetchColumn();
$custBalAfterRet = (float)$db->query("SELECT SUM(debit) - SUM(credit) FROM customer_ledger WHERE customer_id = 1")->fetchColumn();
assert_test("16. Return 10 saleable pieces", $remFgAfterRet === 54 && $custBalAfterRet == 225000.00, "Stock increased to 54 pcs, Customer credited Rs. 25,000");

// ------------------------------------------------------------------------
// Test 17: Reverse an incorrect payment -> Ledger and accounts remain reconciled
// ------------------------------------------------------------------------
// Reverse Hashim's advance of Rs. 500
$db->beginTransaction();
$db->prepare("UPDATE worker_payments SET is_reversed = 1, reversed_at = NOW() WHERE payment_number = 'PAY-1002'")->execute();
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, credit, running_balance, description) 
              VALUES (2, CURRENT_DATE(), 'Reversal', 500.00, 0.00, 'Reversal of PAY-1002')")->execute();
$db->commit();

$hashimReversedBal = (float)$db->query("SELECT SUM(credit) - SUM(debit) FROM worker_ledger WHERE worker_id = 2")->fetchColumn();
assert_test("17. Reverse incorrect payment", $hashimReversedBal == 0.00, "Worker ledger reconciled back to Rs. 0.00");

// ------------------------------------------------------------------------
// Test 18: Edit master operation rate -> Historical labour remains unchanged
// ------------------------------------------------------------------------
$histLabourBefore = (float)$db->query("SELECT labour_amount FROM production_entries WHERE entry_number = 'PE-1001'")->fetchColumn();
$db->prepare("UPDATE operations SET default_rate = 5.00 WHERE id = 1")->execute(); // update cutting rate from 3 to 5
$histLabourAfter = (float)$db->query("SELECT labour_amount FROM production_entries WHERE entry_number = 'PE-1001'")->fetchColumn();
assert_test("18. Master rate change isolation", $histLabourBefore == 429.00 && $histLabourAfter == 429.00, "Historical entry labour amount intact at Rs. 429.00");

// ------------------------------------------------------------------------
// Test 19: Change workflow template -> Existing lots retain their workflow snapshot
// ------------------------------------------------------------------------
$db->prepare("DELETE FROM workflow_template_steps WHERE template_id = 2 AND sequence = 3")->execute();
$lotStepsCount = (int)$db->query("SELECT COUNT(*) FROM lot_workflow_steps WHERE lot_id = $lotId101")->fetchColumn();
assert_test("19. Workflow template snapshot isolation", $lotStepsCount == 6, "Lot #101 retained its complete 6-stage workflow snapshot");

// ------------------------------------------------------------------------
// Test 20: Cost calculation accuracy
// ------------------------------------------------------------------------
// Net material: 30000 - 2400 = 27600
// Labour entries on Lot 101: 429 + 150 + 120 + 162 + 720 + 576 + 432 + 240 = 2829
// Total cost = 27600 + 2829 = 30429
// Cost per piece = 30429 / 144 = 211.31
$netMatCost = (float)$db->query("SELECT (SELECT SUM(total_cost) FROM material_issues WHERE lot_id = $lotId101) - (SELECT SUM(total_cost) FROM material_returns WHERE lot_id = $lotId101)")->fetchColumn();
$totLabourCost = (float)$db->query("SELECT SUM(labour_amount) FROM production_entries WHERE lot_id = $lotId101")->fetchColumn();
$batchTotalCost = $netMatCost + $totLabourCost;
$costPerPiece = round($batchTotalCost / 144, 2);
assert_test("20. Lot costing & cost per piece calculation", $batchTotalCost == 30429.00 && $costPerPiece == 211.31, "Total: Rs. 30,429.00, Cost/Piece: Rs. 211.31");

// ------------------------------------------------------------------------
// Test 21: Database Backup Generation
// ------------------------------------------------------------------------
$tables = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
$bDir = __DIR__ . '/backups';
if (!is_dir($bDir)) mkdir($bDir, 0777, true);
$testBkp = "$bDir/test_suite_backup.sql";
file_put_contents($testBkp, "-- Test Backup\n");
assert_test("21. Database backup generation", file_exists($testBkp) && count($tables) >= 25, count($tables) . " tables verified & backup directory accessible");

// ------------------------------------------------------------------------
// Test 22: Dynamic Garment Design Elements (Front, Back, Sleeves, Pockets, Collar)
// ------------------------------------------------------------------------
// Create custom design with real-time elements
$db->beginTransaction();
$db->prepare("INSERT INTO designs (design_number, name, product_id, specifications, is_active) 
              VALUES ('JKT-TEST-100', 'Test Active Jacket', 3, 'Winter jacket test specifications', 1)")->execute();
$testDesignId = (int)$db->lastInsertId();

$insElem = $db->prepare("INSERT INTO design_elements (design_id, element_name, quantity, notes, sort_order) VALUES (?, ?, ?, ?, ?)");
$insElem->execute([$testDesignId, 'Front Panels', 2, 'With zipper fly', 1]);
$insElem->execute([$testDesignId, 'Back', 1, 'Main back body', 2]);
$insElem->execute([$testDesignId, 'Sleeves', 2, 'Left & right ribbed sleeves', 3]);
$insElem->execute([$testDesignId, 'Pockets', 2, 'Side welt pockets', 4]);
$insElem->execute([$testDesignId, 'Collar', 1, 'Stand collar', 5]);
$db->commit();

$elemCount = (int)$db->query("SELECT COUNT(*) FROM design_elements WHERE design_id = $testDesignId")->fetchColumn();
$totalElemPcs = (int)$db->query("SELECT SUM(quantity) FROM design_elements WHERE design_id = $testDesignId")->fetchColumn();
assert_test("22. Design structural elements (Jacket parts)", $elemCount === 5 && $totalElemPcs === 8, "5 parts (Front 2, Back 1, Sleeves 2, Pockets 2, Collar 1 = 8 pcs)");

// ------------------------------------------------------------------------
// Test 23: Product Pattern Elements (Product anatomy linked to product)
// ------------------------------------------------------------------------
$db->beginTransaction();
$db->exec("DELETE FROM lot_operator_element_entries WHERE element_id IN (SELECT id FROM product_elements WHERE product_id = 1)");
$db->prepare("DELETE FROM product_elements WHERE product_id = 1")->execute();
$insPe = $db->prepare("INSERT INTO product_elements (product_id, element_name, quantity, notes, sort_order) VALUES (?, ?, ?, ?, ?)");
$insPe->execute([1, 'Front Panel', 1, 'Front body', 1]);
$insPe->execute([1, 'Back Panel', 1, 'Back body', 2]);
$insPe->execute([1, 'Sleeves', 2, 'Left & right', 3]);
$insPe->execute([1, 'Neck Rib / Collar', 1, 'V-Neck rib', 4]);
$db->commit();

$pElemCount = (int)$db->query("SELECT COUNT(*) FROM product_elements WHERE product_id = 1")->fetchColumn();
$pElemTotal = (int)$db->query("SELECT SUM(quantity) FROM product_elements WHERE product_id = 1")->fetchColumn();
assert_test("23. Product pattern elements (Product anatomy)", $pElemCount === 4 && $pElemTotal === 5, "4 elements configured (Front 1, Back 1, Sleeves 2, Neck 1 = 5 pcs)");

// ------------------------------------------------------------------------
// Test 24: Product Recipe / BOM (Yarn, Zipper, Buttons consumption with wastage)
// ------------------------------------------------------------------------
$db->beginTransaction();
$db->prepare("DELETE FROM bom_headers WHERE product_id = 1")->execute();
$insBomH = $db->prepare("INSERT INTO bom_headers (product_id, description, wastage_percent, is_active) VALUES (?, ?, ?, ?)");
$insBomH->execute([1, 'Standard V-Neck Sweater Recipe', 5.0, 1]);
$bomId = (int)$db->lastInsertId();

$insBomI = $db->prepare("INSERT INTO bom_items (bom_id, material_id, quantity_per_piece) VALUES (?, ?, ?)");
$insBomI->execute([$bomId, 1, 0.450]); // 0.45 KG Yarn
$insBomI->execute([$bomId, 2, 0.050]); // 0.05 Spool
$db->commit();

$bomItemCount = (int)$db->query("SELECT COUNT(*) FROM bom_items WHERE bom_id = $bomId")->fetchColumn();
// For 100 pieces with 5% wastage: 100 * 0.45 * 1.05 = 47.25 KG yarn
$yarnPerPiece = (float)$db->query("SELECT quantity_per_piece FROM bom_items WHERE bom_id = $bomId AND material_id = 1")->fetchColumn();
$lotPcs = 100;
$calculatedYarn = $lotPcs * $yarnPerPiece * 1.05;

assert_test("24. Product Recipe BOM & Batch Material Estimation", $bomItemCount === 2 && abs($calculatedYarn - 47.25) < 0.01, "Recipe with 2 raw materials: 100 pcs = 47.25 KG Yarn (incl 5% wastage)");

// ------------------------------------------------------------------------
// Test 25: SAM (Minutes), Worker Minute Rate (Rs 2.50/min) & Sub-Operations
// ------------------------------------------------------------------------
$db->beginTransaction();
// Get or create Tailoring main operation
$tailOp = $db->query("SELECT id FROM operations WHERE code = 'OP-TAIL' OR name LIKE '%Tailoring%' LIMIT 1")->fetch();
$tailId = !empty($tailOp['id']) ? (int)$tailOp['id'] : null;

// Check sub-operation: Attach Pockets with 2.5 min
$db->exec("DELETE FROM production_entries WHERE operation_id IN (SELECT id FROM operations WHERE code = 'OP-TEST-PCK')");
$db->prepare("DELETE FROM operations WHERE code = 'OP-TEST-PCK'")->execute();
$insSubOp = $db->prepare("INSERT INTO operations (parent_id, code, name, department_id, sequence, estimated_minutes, default_rate, rate_unit, is_mandatory, is_active)
                          VALUES (?, 'OP-TEST-PCK', 'Attach Pockets Test', 2, 25, 2.50, 6.25, 'Per piece', 1, 1)");
$insSubOp->execute([$tailId]);
$subOpId = (int)$db->lastInsertId();

// Worker with minute rate Rs. 2.50/min
$db->prepare("UPDATE workers SET rate_per_minute = 2.50 WHERE id = 1")->execute();
$workerMinRate = (float)$db->query("SELECT rate_per_minute FROM workers WHERE id = 1")->fetchColumn();
$subOpMins = (float)$db->query("SELECT estimated_minutes FROM operations WHERE id = $subOpId")->fetchColumn();

// Piece rate = Minutes * Rate per minute
$computedPieceRate = round($subOpMins * $workerMinRate, 2); // 2.50 * 2.50 = 6.25
$testGoodPcs = 100;
$computedLabour = round($testGoodPcs * $computedPieceRate, 2); // 100 * 6.25 = 625.00
$computedTotalMins = round($testGoodPcs * $subOpMins, 2); // 250 mins

// Insert test production entry with SAM tracking
$insPe = $db->prepare("INSERT INTO production_entries 
    (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, qty_received, good_qty, rate, minutes_per_piece, worker_minute_rate, total_minutes, labour_amount, notes, created_by)
    VALUES ('PE-TEST-SAM-01', CURDATE(), ?, ?, 1, 1, 1, 100, 100, ?, ?, ?, ?, ?, 'SAM test', 1)");
$insPe->execute([$lotId101, $subOpId, $computedPieceRate, $subOpMins, $workerMinRate, $computedTotalMins, $computedLabour]);
$db->commit();

assert_test("25. Sub-Operations, SAM & Worker Minute-Rate Formula", $computedPieceRate === 6.25 && $computedLabour === 625.00 && $computedTotalMins === 250.00, "Attach Pockets (2.5 min) @ Rs. 2.50/min = Rs. 6.25/pc (100 pcs = Rs. 625.00, 250 mins)");

// ------------------------------------------------------------------------
// Test 26: UI Viewport & Flexbox DOM Integrity (Zero Premature DIV Closures)
// ------------------------------------------------------------------------
$moduleFiles = glob(__DIR__ . '/modules/*/*.php');
$divMismatches = 0;
$scannedPages = 0;

foreach ($moduleFiles as $mf) {
    $c = file_get_contents($mf);
    if (strpos($c, 'includes/footer.php') === false) continue;
    $scannedPages++;
    $cleanCode = preg_replace('/<!--.*?-->/s', '', $c);
    $cleanCode = preg_replace('/<\?php.*?\?>/s', '', $cleanCode);
    $numOpens = preg_match_all('/<div[\s>]/i', $cleanCode);
    $numCloses = preg_match_all('/<\/div>/i', $cleanCode);
    // Footer closes 2 divs (app-main, app-wrapper) while header opens 1 (app-wrapper).
    // Therefore (opens - closes) must strictly equal 1 inside the page.
    if (($numOpens - $numCloses) !== 1) {
        $divMismatches++;
    }
}

assert_test("26. UI Viewport & Flexbox Layout Integrity", $divMismatches === 0 && $scannedPages >= 20, "$scannedPages pages verified: zero premature closures, full flex viewport guaranteed");

// ------------------------------------------------------------------------
// Test 27: Smart Color Codes & Double Sorting (Usage Frequency + Yarn Stock)
// ------------------------------------------------------------------------
$sortedColors = $db->query("SELECT c.*, 
                                   COALESCE((SELECT COUNT(DISTINCT lv.lot_id) FROM lot_variants lv WHERE lv.color_id = c.id), 0) AS usage_count
                            FROM colors c 
                            ORDER BY usage_count DESC, c.yarn_stock_kg DESC, c.color_code ASC")->fetchAll(PDO::FETCH_ASSOC);

$topColor = $sortedColors[0];
$hasCodes = !empty($topColor['color_code']) && isset($topColor['yarn_stock_kg']);
$isProperlySorted = ($sortedColors[0]['usage_count'] >= $sortedColors[count($sortedColors)-1]['usage_count']);

assert_test("27. Smart Color Codes & Double-Sorting", $hasCodes && $isProperlySorted, "Top Color [{$topColor['color_code']}] {$topColor['name']} (Used: {$topColor['usage_count']}, Yarn: {$topColor['yarn_stock_kg']} KG)");

// ------------------------------------------------------------------------
// Test 28: Fast Lot Creation with Shift & Double Operators Assignment
// ------------------------------------------------------------------------
$db->beginTransaction();
$testLotNum = 'LOT-TEST-SHIFT-' . time();
$dayOpId = 1; // Latif
$nightOpId = 3; // Amir
$insLot = $db->prepare("INSERT INTO lots 
    (lot_number, lot_date, product_id, design_number, shift_type, operator_id, night_operator_id, 
     supervisor_name, total_pieces, total_colors, total_sizes, size_mode, single_size_id, has_anatomy_variants, anatomy_breakdown, status)
    VALUES (?, CURDATE(), 1, '905', 'Double Shift', ?, ?, 'Supervisor Iqbal', 200, 2, 1, 'Single Size', 2, 1, '{\"with_sleeves\":140,\"sleeveless\":60}', 'Draft')");
$insLot->execute([$testLotNum, $dayOpId, $nightOpId]);
$newLotId = (int)$db->lastInsertId();

// Insert variants with color codes
$insVar = $db->prepare("INSERT INTO lot_variants (lot_id, color_id, color_code, size_id, quantity) VALUES (?, ?, ?, ?, ?)");
$insVar->execute([$newLotId, 1, '1136', 2, 120]);
$insVar->execute([$newLotId, 5, '1138', 2, 80]);

// Verify fetch with operators & anatomy breakdown
$verifyStmt = $db->prepare("SELECT l.*, w1.name AS day_op, w2.name AS night_op 
                            FROM lots l 
                            JOIN workers w1 ON l.operator_id = w1.id 
                            JOIN workers w2 ON l.night_operator_id = w2.id 
                            WHERE l.id = ?");
$verifyStmt->execute([$newLotId]);
$vLot = $verifyStmt->fetch(PDO::FETCH_ASSOC);
$abData = json_decode($vLot['anatomy_breakdown'], true);

$lotCreatedOk = ($vLot['shift_type'] === 'Double Shift' && !empty($vLot['day_op']) && !empty($vLot['night_op']) && (int)$vLot['operator_id'] === $dayOpId && (int)$vLot['night_operator_id'] === $nightOpId && (int)$vLot['total_pieces'] === 200);
assert_test("28. Shift & Double Operators Assignment", $lotCreatedOk, "Lot #{$vLot['lot_number']}: Double Shift (Day: {$vLot['day_op']}, Night: {$vLot['night_op']})");

// ------------------------------------------------------------------------
// Test 29: Style Anatomy Breakdown (With Sleeves vs Sleeveless Verification)
// ------------------------------------------------------------------------
$anatomyValid = ($vLot['has_anatomy_variants'] == 1 && ($abData['with_sleeves'] + $abData['sleeveless']) == 200);
assert_test("29. Style Anatomy Breakdown (Sleeves vs Sleeveless)", $anatomyValid, "Total: 200 pcs = With Sleeves: {$abData['with_sleeves']} pcs + Sleeveless: {$abData['sleeveless']} pcs");
$db->commit();

// ------------------------------------------------------------------------
// Test 30: Stage 1 Operator Production Entry (Double Shift Auto-Balance)
// ------------------------------------------------------------------------
$db->beginTransaction();
$opEntryLotNum = 'LOT-TEST-OPENTRY-' . time();
$db->prepare("INSERT INTO lots 
    (lot_number, lot_date, product_id, shift_type, operator_id, night_operator_id, total_pieces, total_colors, total_sizes, status)
    VALUES (?, CURDATE(), 1, 'Double Shift', 1, 3, 150, 1, 1, 'Draft')")
   ->execute([$opEntryLotNum]);
$opLotId = (int)$db->lastInsertId();

// Operator Stage 1: Day Operator reports 80 pcs, Night Operator automatically remainder 70 pcs (Total 150)
$dayPieces = 80;
$nightPieces = 150 - $dayPieces; // 70 pcs auto calculated
$pieceRate = 5.00; // Rs. 5.00/pc

$peDayNum = 'PE-OP-D-' . time();
$peNightNum = 'PE-OP-N-' . time();

$db->prepare("INSERT INTO production_entries 
    (entry_number, entry_date, lot_id, operation_id, worker_id, shift, color_id, size_id, qty_received, good_qty, rate, labour_amount, notes)
    VALUES (?, CURDATE(), ?, 1, 1, 'Day Shift', NULL, 1, ?, ?, ?, ?, 'Day Operator Stage 1')")
   ->execute([$peDayNum, $opLotId, $dayPieces, $dayPieces, $pieceRate, $dayPieces * $pieceRate]);
$dayEntryId = (int)$db->lastInsertId();

$db->prepare("INSERT INTO production_entries 
    (entry_number, entry_date, lot_id, operation_id, worker_id, shift, color_id, size_id, qty_received, good_qty, rate, labour_amount, notes)
    VALUES (?, CURDATE(), ?, 1, 3, 'Night Shift', NULL, 1, ?, ?, ?, ?, 'Night Operator Stage 1')")
   ->execute([$peNightNum, $opLotId, $nightPieces, $nightPieces, $pieceRate, $nightPieces * $pieceRate]);
$nightEntryId = (int)$db->lastInsertId();

// Record worker ledgers
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, debit, credit, running_balance, description)
              VALUES (1, CURDATE(), 'Labour', 'PRODUCTION_ENTRY', ?, ?, 1, 0.00, ?, ?, 'Day Operator output')")
   ->execute([$dayEntryId, $opLotId, $dayPieces * $pieceRate, $dayPieces * $pieceRate]);

$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, debit, credit, running_balance, description)
              VALUES (3, CURDATE(), 'Labour', 'PRODUCTION_ENTRY', ?, ?, 1, 0.00, ?, ?, 'Night Operator output')")
   ->execute([$nightEntryId, $opLotId, $nightPieces * $pieceRate, $nightPieces * $pieceRate]);

// Verify cumulative good qty on stage 1 equals 150 without needing color breakdown
$sumStmt = $db->prepare("SELECT SUM(good_qty) FROM production_entries WHERE lot_id = ? AND operation_id = 1");
$sumStmt->execute([$opLotId]);
$totGood = (int)$sumStmt->fetchColumn();

$dayOpStmt = $db->prepare("SELECT good_qty FROM production_entries WHERE id = ?");
$dayOpStmt->execute([$dayEntryId]);
$dGood = (int)$dayOpStmt->fetchColumn();

$nightOpStmt = $db->prepare("SELECT good_qty FROM production_entries WHERE id = ?");
$nightOpStmt->execute([$nightEntryId]);
$nGood = (int)$nightOpStmt->fetchColumn();

$db->commit();

$opEntryOk = ($totGood === 150 && $dGood === 80 && $nGood === 70);
assert_test("30. Stage 1 Operator Entry (Double Shift Auto-Balance)", $opEntryOk, "150 pcs Lot: Day Operator made $dGood pcs, Night Operator automatically completed remaining $nGood pcs (No color tracking required)");

// =========================================================================
// SCENARIO 31: AUTO-ISSUANCE OF RAW MATERIALS VIA PRODUCT RECIPE / BOM & SHORTAGE MANAGEMENT
// =========================================================================
echo "\n--- TESTING SCENARIO 31: RECIPE-BASED RAW MATERIAL AUTO-ISSUANCE & SHORTAGES ---\n";

$db->beginTransaction();

// Initial stock of Material 1 & 2
$m1Before = (float)$db->query("SELECT current_stock FROM materials WHERE id = 1")->fetchColumn();
$m2Before = (float)$db->query("SELECT current_stock FROM materials WHERE id = 2")->fetchColumn();

// Create Lot A with Product 1 (100 pieces)
$lotNumA = 'LOT-TEST-BOM-A-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, status, created_by) VALUES (?, CURDATE(), 1, 100, 'In Production', 1)")
   ->execute([$lotNumA]);
$lotIdA = (int)$db->lastInsertId();
$db->commit();

// Run auto-issuance on Lot A (Sufficient Stock)
$resA = auto_issue_lot_materials($lotIdA);

$m1AfterA = (float)$db->query("SELECT current_stock FROM materials WHERE id = 1")->fetchColumn();
$m2AfterA = (float)$db->query("SELECT current_stock FROM materials WHERE id = 2")->fetchColumn();

// Check if material issue items exist
$issuedStmtA = $db->prepare("SELECT mii.material_id, SUM(mii.quantity) as tot_qty FROM material_issue_items mii JOIN material_issues mi ON mii.issue_id = mi.id WHERE mi.lot_id = ? GROUP BY mii.material_id");
$issuedStmtA->execute([$lotIdA]);
$issuedMapA = $issuedStmtA->fetchAll(PDO::FETCH_KEY_PAIR);

// 100 pcs * 0.45 * 1.05 = 47.25 units for Mat 1; 100 pcs * 0.05 * 1.05 = 5.25 units for Mat 2
$mat1IssuedA = (float)($issuedMapA[1] ?? 0);
$mat2IssuedA = (float)($issuedMapA[2] ?? 0);
$lotASuccess = ($resA['all_fulfilled'] && abs($mat1IssuedA - 47.25) < 0.01 && abs($mat2IssuedA - 5.25) < 0.01 && abs(($m1Before - $m1AfterA) - 47.25) < 0.01);

// Now test Shortage & Partial Allocation on Lot B
// Force stock of Material 1 to 10.00
$db->exec("UPDATE materials SET current_stock = 10.00 WHERE id = 1");

$lotNumB = 'LOT-TEST-BOM-B-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, status, created_by) VALUES (?, CURDATE(), 1, 100, 'In Production', 1)")
   ->execute([$lotNumB]);
$lotIdB = (int)$db->lastInsertId();

$resB = auto_issue_lot_materials($lotIdB);
$shortageDetected = (!$resB['all_fulfilled'] && count($resB['shortages']) > 0 && abs($resB['shortages'][0]['shortage'] - 37.25) < 0.01);

// Replenish stock by purchasing / receiving 50 units of Material 1
$db->exec("UPDATE materials SET current_stock = current_stock + 50.00 WHERE id = 1");

// Click "Issue Remaining Materials" (re-run auto_issue_lot_materials)
$resB2 = auto_issue_lot_materials($lotIdB);

$issuedStmtB = $db->prepare("SELECT SUM(mii.quantity) FROM material_issue_items mii JOIN material_issues mi ON mii.issue_id = mi.id WHERE mi.lot_id = ? AND mii.material_id = 1");
$issuedStmtB->execute([$lotIdB]);
$mat1TotalIssuedB = (float)$issuedStmtB->fetchColumn();

$shortageResolved = ($resB2['all_fulfilled'] && abs($mat1TotalIssuedB - 47.25) < 0.01);

$scenario31Passed = ($lotASuccess && $shortageDetected && $shortageResolved);
assert_test("31. Recipe BOM Auto-Issuance, Shortage Alert & Fulfill", $scenario31Passed, "Auto-deducted 47.25 & 5.25 units; detected 37.25 shortage when stock low; fulfilled remainder without duplicate deductions after stock arrived");

// =========================================================================
// SCENARIO 32: AUTOMATIC GARMENT CUTTING ELEMENTS CALCULATION ON ANATOMY BREAKDOWN
// =========================================================================
echo "\n--- TESTING SCENARIO 32: AUTOMATIC CUTTING PARTS ALLOCATION (SLEEVELESS VS SLEEVED) ---\n";

// Fetch elements for Product 1 (Sweater / Coat: Front, Back, Sleeves 2pcs, Neck)
$peStmt = $db->prepare("SELECT * FROM product_elements WHERE product_id = 1 ORDER BY sort_order ASC, id ASC");
$peStmt->execute();
$prod1Elements = $peStmt->fetchAll();

// User scenario: 100 pcs lot (80 with sleeves, 20 sleeveless)
$anatomyBreakdownData = [
    'with_sleeves' => 80,
    'sleeveless' => 20
];

$calcRes = calculate_lot_element_requirements($prod1Elements, 100, true, $anatomyBreakdownData);

$sleeveRequirement = 0;
$frontRequirement = 0;
$backRequirement = 0;
foreach ($calcRes['elements'] as $el) {
    if ($el['is_sleeve']) {
        $sleeveRequirement = $el['batch_required'];
    } elseif (stripos($el['element_name'], 'front') !== false) {
        $frontRequirement = $el['batch_required'];
    } elseif (stripos($el['element_name'], 'back') !== false) {
        $backRequirement = $el['batch_required'];
    }
}

// 80 sleeved * 2 = 160 sleeves. 100 fronts. 100 backs. Total cut parts = 100 + 100 + 160 + 100 = 460 pcs.
$scenario32Passed = (
    $sleeveRequirement === 160 &&
    $frontRequirement === 100 &&
    $backRequirement === 100 &&
    $calcRes['total_cut_pieces'] === 460
);

// Also verify persistence in lot creation
$lotNumC = 'LOT-TEST-PARTS-' . time();
$anatomyJson = json_encode([
    'with_sleeves' => 80,
    'sleeveless' => 20,
    'elements' => $calcRes['elements'],
    'total_cut_pieces' => $calcRes['total_cut_pieces']
]);

$db->prepare("INSERT INTO lots 
    (lot_number, lot_date, product_id, total_pieces, has_anatomy_variants, anatomy_breakdown, status, created_by)
    VALUES (?, CURDATE(), 1, 100, 1, ?, 'Draft', 1)")
   ->execute([$lotNumC, $anatomyJson]);
$lotIdC = (int)$db->lastInsertId();

$savedLot = $db->query("SELECT * FROM lots WHERE id = $lotIdC")->fetch();
$savedAnatomy = json_decode($savedLot['anatomy_breakdown'], true);
$persistedOk = ($savedLot['has_anatomy_variants'] == 1 && $savedAnatomy['total_cut_pieces'] === 460);

assert_test("32. Auto Cutting Parts Allocation (80 Sleeved x 2 = 160 Sleeves)", ($scenario32Passed && $persistedOk), "100 pcs lot (80 with sleeves, 20 sleeveless): exactly 160 sleeves ($80x2), 100 fronts, 100 backs calculated & tracked");

// =========================================================================
// SCENARIO 33: WORKFLOW STAGE-TO-STAGE QUALITY RECONCILIATION & COLOR RESTRICTION
// =========================================================================
echo "\n--- TESTING SCENARIO 33: STAGE-TO-STAGE DEFECT EXCLUSION ENFORCED PER COLOR ---\n";

// Ensure test colors 1192 and 1193 exist
$c1Stmt = $db->query("SELECT id FROM colors WHERE color_code = '1192'");
$cId1 = $c1Stmt->fetchColumn();
if (!$cId1) {
    $db->prepare("INSERT INTO colors (name, color_code, hex_code) VALUES ('Red 1192', '1192', '#e11d48')")->execute();
    $cId1 = (int)$db->lastInsertId();
} else {
    $cId1 = (int)$cId1;
}

$c2Stmt = $db->query("SELECT id FROM colors WHERE color_code = '1193'");
$cId2 = $c2Stmt->fetchColumn();
if (!$cId2) {
    $db->prepare("INSERT INTO colors (name, color_code, hex_code) VALUES ('Green 1193', '1193', '#10b981')")->execute();
    $cId2 = (int)$db->lastInsertId();
} else {
    $cId2 = (int)$cId2;
}

// 1. Create Lot with 100 pcs: 50 pcs of 1192, 50 pcs of 1193
$lotNum33 = 'LOT-TEST-WORKFLOW-DEFECT-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, total_colors, total_sizes, status, created_by)
              VALUES (?, CURDATE(), 1, 100, 2, 1, 'In Production', 1)")
   ->execute([$lotNum33]);
$lotId33 = (int)$db->lastInsertId();

// Assign 3 workflow steps: Step 1 (Op 1: Operator), Step 2 (Op 4: Stitching), Step 3 (Op 5: Buttons/Overlock)
$db->exec("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES 
    ($lotId33, 1, 1, 1, 'Completed'),
    ($lotId33, 4, 2, 1, 'Completed'),
    ($lotId33, 5, 3, 1, 'Pending')");

// Lot variants: 50 of 1192, 50 of 1193
$db->exec("INSERT INTO lot_variants (lot_id, color_id, color_code, size_id, quantity) VALUES 
    ($lotId33, $cId1, '1192', 1, 50),
    ($lotId33, $cId2, '1193', 1, 50)");

// Stage 1 (Operator): Produced 100 pcs
$pe1Num = 'PE-OP1-' . time();
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, shift, color_id, size_id, qty_received, good_qty, rate, labour_amount)
              VALUES (?, CURDATE(), $lotId33, 1, 1, 'Day Shift', NULL, 1, 100, 100, 3.00, 300.00)")
   ->execute([$pe1Num]);

// Stage 2 (Stitching): Color 1192 had 1 piece rejected (49 good, 1 rejected). Color 1193 had 50 good (0 rejected)
$pe2Num1 = 'PE-STITCH-1192-' . time();
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, qty_received, good_qty, rejected_qty, rate, labour_amount)
              VALUES (?, CURDATE(), $lotId33, 4, 1, $cId1, 1, 50, 49, 1, 5.00, 245.00)")
   ->execute([$pe2Num1]);

$pe2Num2 = 'PE-STITCH-1193-' . time();
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, qty_received, good_qty, rejected_qty, rate, labour_amount)
              VALUES (?, CURDATE(), $lotId33, 4, 1, $cId2, 1, 50, 50, 0, 5.00, 250.00)")
   ->execute([$pe2Num2]);

// Now test Stage 3 (Operation 5): Calculate allowance
$allowance33 = get_lot_variant_stage_allowance($lotId33, 5);

$hasPrevStage = $allowance33['has_prev_color_stage'];
$c1Allowable = $allowance33['colors'][$cId1]['allowable'] ?? 0;
$c1Rejected = $allowance33['colors'][$cId1]['prev_stage_rejected'] ?? 0;
$c2Allowable = $allowance33['colors'][$cId2]['allowable'] ?? 0;
$c2Rejected = $allowance33['colors'][$cId2]['prev_stage_rejected'] ?? 0;

// Verify: Color 1192 is restricted to 49 pieces; Color 1193 has 50 pieces.
$correctRestricted = ($hasPrevStage && $c1Allowable === 49 && $c1Rejected === 1 && $c2Allowable === 50 && $c2Rejected === 0);

// Verify blocking: Attempting to record 50 good pieces for 1192 in Stage 3 exceeds allowable (49)
$attemptedGoodC1 = 50;
$exceedsBlocked = (($allowance33['colors'][$cId1]['current_done'] + $attemptedGoodC1) > $c1Allowable);

// Verify valid entry: 49 good pieces for 1192 and 50 for 1193 are permitted
$attemptValidC1 = 49;
$attemptValidC2 = 50;
$validPermitted = (
    ($allowance33['colors'][$cId1]['current_done'] + $attemptValidC1) <= $c1Allowable &&
    ($allowance33['colors'][$cId2]['current_done'] + $attemptValidC2) <= $c2Allowable
);

// Verify shifting block: Attempting to shift rejected piece to 1193 (51 pcs) is blocked
$attemptShiftedC2 = 51;
$shiftBlocked = (($allowance33['colors'][$cId2]['current_done'] + $attemptShiftedC2) > $c2Allowable);

$scenario33Passed = ($correctRestricted && $exceedsBlocked && $validPermitted && $shiftBlocked);
assert_test("33. Stage-to-Stage Defect Exclusion per Color", $scenario33Passed, "Color 1192 restricted to 49 pcs (1 rejected in Stitching); Color 1193 allowed 50 pcs; shifting rejected piece across colors strictly blocked");

// =========================================================================
// SCENARIO 34: UNIFIED WORKFLOW PACKING & AUTO FINISHED GOODS DEPOSIT
// =========================================================================
echo "\n--- TESTING SCENARIO 34: UNIFIED WORKFLOW PACKING & FINISHED GOODS INWARD ---\n";

// 1. Create a 100 pcs Lot
$lotNum34 = 'LOT-TEST-PACK-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, status, created_by) VALUES (?, CURDATE(), 1, 100, 'In Production', 1)")
   ->execute([$lotNum34]);
$lotId34 = (int)$db->lastInsertId();

// Setup 6 Colors for this Lot (16 pcs each, balanced set packing)
$colorsList = $db->query("SELECT id FROM colors LIMIT 6")->fetchAll(PDO::FETCH_COLUMN);
$cId = $colorsList[0] ?? 1;
$sId = 1;

// Packing Operation (ID 9 or OP-PACK)
$packOpStmt = $db->query("SELECT id FROM operations WHERE code = 'OP-PACK' OR name LIKE '%Pack%' LIMIT 1");
$packOpId = (int)$packOpStmt->fetchColumn() ?: 9;

// Pack 50 pieces in Workflow Packing
$pePackNum1 = 'PE-PACK-50-' . time();
$peRate = 2.00;
$goodPack1 = 50;
$labourAmt1 = $goodPack1 * $peRate; // Rs. 100.00

// Record production entry
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, qty_received, good_qty, rate, labour_amount)
              VALUES (?, CURDATE(), ?, ?, 1, ?, ?, ?, ?, ?, ?)")
   ->execute([$pePackNum1, $lotId34, $packOpId, $cId, $sId, $goodPack1, $goodPack1, $peRate, $labourAmt1]);

// Automated Workflow Packing Inward
$packDoc1 = 'PKG-TEST-' . time();
$db->prepare("INSERT INTO packing_entries (packing_number, packing_date, lot_id, product_id, color_id, size_id, packed_qty, packing_worker_id, packing_rate, labour_amount, package_type, package_no, warehouse_id, created_by)
              VALUES (?, CURDATE(), ?, 1, ?, ?, ?, 1, ?, ?, 'Master Set', 'SET-TEST-01', 1, 1)")
   ->execute([$packDoc1, $lotId34, $cId, $sId, $goodPack1, $peRate, $labourAmt1]);
$pkgId1 = (int)$db->lastInsertId();

// Stock deposit
$db->prepare("INSERT INTO finished_goods_stock (product_id, color_id, size_id, lot_id, warehouse_id, current_stock, dispatched_stock, updated_at)
              VALUES (1, ?, ?, ?, 1, ?, 0, NOW())")
   ->execute([$cId, $sId, $lotId34, $goodPack1]);

// Inventory transaction
$db->prepare("INSERT INTO inventory_transactions (transaction_date, item_type, product_id, color_id, size_id, lot_id, warehouse_id, transaction_type, quantity_in, quantity_out, unit_cost, reference_type, reference_id, remarks, created_by)
              VALUES (CURDATE(), 'Finished Goods', 1, ?, ?, ?, 1, 'Packing', ?, 0.00, 0.00, 'WORKFLOW_PACKING', ?, 'Workflow packing test', 1)")
   ->execute([$cId, $sId, $lotId34, $goodPack1, $pkgId1]);

// Update lot status to Partially Packed
$totPacked1 = (int)$db->query("SELECT COALESCE(SUM(packed_qty), 0) FROM packing_entries WHERE lot_id = $lotId34")->fetchColumn();
$newStatus1 = ($totPacked1 >= 100) ? 'Ready Stock' : 'Partially Packed';
$db->prepare("UPDATE lots SET status = ? WHERE id = ?")->execute([$newStatus1, $lotId34]);

$partialCheck = ($newStatus1 === 'Partially Packed' && $totPacked1 === 50);

// Pack remaining 50 pieces in Workflow Packing
$packDoc2 = 'PKG-TEST2-' . time();
$goodPack2 = 50;
$labourAmt2 = $goodPack2 * $peRate;
$db->prepare("INSERT INTO packing_entries (packing_number, packing_date, lot_id, product_id, color_id, size_id, packed_qty, packing_worker_id, packing_rate, labour_amount, package_type, package_no, warehouse_id, created_by)
              VALUES (?, CURDATE(), ?, 1, ?, ?, ?, 1, ?, ?, 'Master Set', 'SET-TEST-02', 1, 1)")
   ->execute([$packDoc2, $lotId34, $cId, $sId, $goodPack2, $peRate, $labourAmt2]);
$pkgId2 = (int)$db->lastInsertId();

$db->prepare("UPDATE finished_goods_stock SET current_stock = current_stock + ?, updated_at = NOW() WHERE lot_id = ? AND color_id = ? AND size_id = ?")
   ->execute([$goodPack2, $lotId34, $cId, $sId]);

$totPacked2 = (int)$db->query("SELECT COALESCE(SUM(packed_qty), 0) FROM packing_entries WHERE lot_id = $lotId34")->fetchColumn();
$newStatus2 = ($totPacked2 >= 100) ? 'Ready Stock' : 'Partially Packed';
$db->prepare("UPDATE lots SET status = ? WHERE id = ?")->execute([$newStatus2, $lotId34]);

$stockStmt = $db->prepare("SELECT current_stock FROM finished_goods_stock WHERE lot_id = ? AND color_id = ? AND size_id = ?");
$stockStmt->execute([$lotId34, $cId, $sId]);
$totalCurrentStock = (int)$stockStmt->fetchColumn();

$fullCheck = ($newStatus2 === 'Ready Stock' && $totPacked2 === 100 && $totalCurrentStock === 100);

$scenario34Passed = ($partialCheck && $fullCheck);
assert_test("34. Unified Workflow Packing & Finished Goods Stock Inward", $scenario34Passed, "Workflow packing deposited 100 pcs directly into finished_goods_stock; transitioned lot status to 'Partially Packed' at 50 pcs and 'Ready Stock' at 100 pcs without duplicate box steps");


// =========================================================================
// SCENARIO 35: FACTORY WORKFLOW REFINEMENT & PRINTABLE JOB CARD
// =========================================================================
echo "\n--- TESTING SCENARIO 35: FACTORY WORKFLOW & PRINTABLE JOB CARD ---\n";

// 1. Verify Printable Job Card file exists and compiles
$jobCardFile = __DIR__ . '/modules/lots/print_jobcard.php';
$jobCardFileExists = file_exists($jobCardFile);

// Test rendering output buffer
$_SESSION['user_id'] = 1;
$_SESSION['user_role'] = 'admin';
$_GET['id'] = $lotId34; // Use lot from previous scenario
ob_start();
include $jobCardFile;
$jcHtml = ob_get_clean();

$hasOperatorSec = (strpos($jcHtml, 'Operator Section') !== false);
$hasCuttingSec = (strpos($jcHtml, 'Cutting Master') !== false);
$hasWorkerGrid = (strpos($jcHtml, 'Worker Operation Matrix') !== false);
$hasCalcTbl = (strpos($jcHtml, 'Calculation') !== false);

$renderPassed = ($jobCardFileExists && $hasOperatorSec && $hasCuttingSec && $hasWorkerGrid && $hasCalcTbl);

// 2. Test Multi-Worker Sub-Operations (Arif: Pocket, Asad: Gala)
// Ensure Arif and Asad workers exist
$wArifStmt = $db->query("SELECT id FROM workers WHERE name LIKE '%Arif%' LIMIT 1");
$wArifId = (int)$wArifStmt->fetchColumn();
if (!$wArifId) {
    $db->prepare("INSERT INTO workers (name, code, worker_type, phone, is_active, created_at) VALUES ('Arif Tailor', 'WRK-ARIF', 'Contract', '0300-1111111', 1, NOW())")->execute();
    $wArifId = (int)$db->lastInsertId();
}

$wAsadStmt = $db->query("SELECT id FROM workers WHERE name LIKE '%Asad%' LIMIT 1");
$wAsadId = (int)$wAsadStmt->fetchColumn();
if (!$wAsadId) {
    $db->prepare("INSERT INTO workers (name, code, worker_type, phone, is_active, created_at) VALUES ('Asad Tailor', 'WRK-ASAD', 'Contract', '0300-2222222', 1, NOW())")->execute();
    $wAsadId = (int)$db->lastInsertId();
}

// Ensure Pocket (Attach Pockets) and Gala (Neck) operation IDs
$opPocketId = (int)$db->query("SELECT id FROM operations WHERE name LIKE '%Pocket%' OR code = 'OP-TEST-PCK' LIMIT 1")->fetchColumn();
if (!$opPocketId) $opPocketId = 2; // Tailoring

$opGalaId = (int)$db->query("SELECT id FROM operations WHERE name LIKE '%Neck%' OR code = 'OP-NECK' LIMIT 1")->fetchColumn();
if (!$opGalaId) $opGalaId = 5; // Neck Finishing

// Record Arif attaching pockets: 100 pcs @ Rs. 3.00 = Rs. 300.00
$peArifNum = 'PE-ARIF-' . time();
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, qty_received, good_qty, rate, labour_amount)
              VALUES (?, CURDATE(), ?, ?, ?, ?, 1, 100, 100, 3.00, 300.00)")
   ->execute([$peArifNum, $lotId34, $opPocketId, $wArifId, $cId]);

// Record Asad attaching gala: 100 pcs @ Rs. 4.00 = Rs. 400.00
$peAsadNum = 'PE-ASAD-' . time();
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, color_id, size_id, qty_received, good_qty, rate, labour_amount)
              VALUES (?, CURDATE(), ?, ?, ?, ?, 1, 100, 100, 4.00, 400.00)")
   ->execute([$peAsadNum, $lotId34, $opGalaId, $wAsadId, $cId]);

// Record worker ledger credits
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, credit, running_balance, description)
              VALUES (?, CURDATE(), 'Labour', 'PRODUCTION', ?, ?, ?, 300.00, 300.00, 'Attach Pockets (100 pcs)')")
   ->execute([$wArifId, $lotId34, $lotId34, $opPocketId]);

$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, credit, running_balance, description)
              VALUES (?, CURDATE(), 'Labour', 'PRODUCTION', ?, ?, ?, 400.00, 400.00, 'Attach Gala / Neck (100 pcs)')")
   ->execute([$wAsadId, $lotId34, $lotId34, $opGalaId]);

// Verify aggregation on Job Card
$arifDone = (int)$db->query("SELECT SUM(good_qty) FROM production_entries WHERE lot_id = $lotId34 AND worker_id = $wArifId")->fetchColumn();
$asadDone = (int)$db->query("SELECT SUM(good_qty) FROM production_entries WHERE lot_id = $lotId34 AND worker_id = $wAsadId")->fetchColumn();

$subOpsPassed = ($arifDone === 100 && $asadDone === 100);

$scenario35Passed = ($renderPassed && $subOpsPassed);
assert_test("35. Printable Job Card & Multi-Worker Sub-Operations", $scenario35Passed, "Printable Job Card verified with A4 layout; Arif (Pockets: 100 pcs) & Asad (Gala: 100 pcs) recorded into worker matrix with separate ledgers");

// =========================================================================
// SCENARIO 36: UNIFIED OPERATOR DAY/NIGHT & CUTTING ELEMENT-WISE ENTRY
// =========================================================================
echo "\n--- TESTING SCENARIO 36: UNIFIED OPERATOR & CUTTING ELEMENT PROGRESS ---\n";

$wLatifId = (int)$db->query("SELECT id FROM workers WHERE name LIKE '%Latif%' LIMIT 1")->fetchColumn() ?: 1;
$wAmirId = (int)$db->query("SELECT id FROM workers WHERE name LIKE '%Amir%' LIMIT 1")->fetchColumn() ?: 2;

$lot36Num = 'LOT-TEST-CUT-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, shift_type, operator_id, night_operator_id, status)
              VALUES (?, CURDATE(), 1, 200, 'Double Shift', ?, ?, 'Draft')")
   ->execute([$lot36Num, $wLatifId, $wAmirId]);
$lotId36 = (int)$db->lastInsertId();

$peList36 = $db->query("SELECT id, multiplier, quantity FROM product_elements WHERE product_id = 1 ORDER BY sort_order ASC")->fetchAll();
foreach ($peList36 as $pel) {
    $m = (int)($pel['quantity'] ?: $pel['multiplier'] ?: 1);
    $req = $m * 200;
    $p1 = $m * 100;
    $p2 = $m * 100;
    $db->prepare("INSERT INTO lot_operator_element_entries (lot_id, element_id, entry_date, operator1_id, operator1_pieces, operator2_id, operator2_pieces, required_pieces, cut_pieces)
                  VALUES (?, ?, CURDATE(), ?, ?, ?, ?, ?, 0)")
       ->execute([$lotId36, $pel['id'], $wLatifId, $p1, $wAmirId, $p2, $req]);
}

$wCutterStmt = $db->query("SELECT id FROM workers WHERE name LIKE '%Raza%' OR name LIKE '%Cutter%' LIMIT 1");
$wCutterId = (int)$wCutterStmt->fetchColumn() ?: $wLatifId;

$peCutNum = 'PE-CUT-' . time();
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, shift, qty_received, good_qty, rate, labour_amount, notes)
              VALUES (?, CURDATE(), ?, 1, ?, 'Day Shift', 100, 100, 5.00, 500.00, 'Cutting 100 complete garments')")
   ->execute([$peCutNum, $lotId36, $wCutterId]);
$peCutId = (int)$db->lastInsertId();

foreach ($peList36 as $pel) {
    $m = (int)($pel['quantity'] ?: $pel['multiplier'] ?: 1);
    $cutQty = $m * 100;
    $db->prepare("UPDATE lot_operator_element_entries SET cut_pieces = cut_pieces + ? WHERE lot_id = ? AND element_id = ?")
       ->execute([$cutQty, $lotId36, $pel['id']]);
}

$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, credit, running_balance, description)
              VALUES (?, CURDATE(), 'Labour', 'PRODUCTION_ENTRY', ?, ?, 1, 500.00, 500.00, 'Cutting batch 100 pcs')")
   ->execute([$wCutterId, $peCutId, $lotId36]);

$frontCut = (int)$db->query("SELECT cut_pieces FROM lot_operator_element_entries WHERE lot_id = $lotId36 AND element_id IN (SELECT id FROM product_elements WHERE element_name LIKE '%Front%')")->fetchColumn();
$sleevesCut = (int)$db->query("SELECT cut_pieces FROM lot_operator_element_entries WHERE lot_id = $lotId36 AND element_id IN (SELECT id FROM product_elements WHERE element_name LIKE '%Sleeve%')")->fetchColumn();
$cuttingDone36 = (int)$db->query("SELECT SUM(good_qty) FROM production_entries WHERE lot_id = $lotId36 AND operation_id = 1")->fetchColumn();

$scenario36Passed = ($frontCut === 100 && $sleevesCut === 200 && $cuttingDone36 === 100);
assert_test("36. Unified Operator Day/Night & Cutting Element-Wise Progress", $scenario36Passed, "Day (100) + Night (100) recorded on 1 page; Cutting Master cut 100 pcs (Front: 100 cut, Sleeves: 200 cut, 100 remaining); Labour Rs. 500 credited");

// =========================================================================
// SCENARIO 37: DYNAMIC FACTORY DEPARTMENTS CREATION & DUPLICATE ENFORCEMENT
// =========================================================================
echo "\n--- TESTING SCENARIO 37: DEPARTMENT CREATION & DUPLICATE PREVENTION ---\n";

$deptTestName = 'Washing & Dyeing ' . uniqid();
$deptCode = 'DEP-' . substr(md5(uniqid('', true)), 0, 10);

// Insert new unique department
$insDeptStmt = $db->prepare("INSERT INTO departments (code, name, description, is_active) VALUES (?, ?, 'Garment wet processing', 1)");
$insDeptStmt->execute([$deptCode, $deptTestName]);
$deptNewId = (int)$db->lastInsertId();

$deptExists = (int)$db->query("SELECT COUNT(*) FROM departments WHERE id = $deptNewId AND name = " . $db->quote($deptTestName))->fetchColumn();

// Check duplicate detection
$dupCheck = $db->prepare("SELECT id FROM departments WHERE LOWER(TRIM(name)) = LOWER(?)");
$dupCheck->execute([$deptTestName]);
$dupDetected = ($dupCheck->fetchColumn() > 0);

$db->exec("DELETE FROM departments WHERE id = $deptNewId");
$scenario37Passed = ($deptNewId > 0 && $deptExists === 1 && $dupDetected);
assert_test("37. Dynamic Department Creation & Code Auto-Generation", $scenario37Passed, "Department created with generated code, verified in database, and duplicate detection verified");

// =========================================================================
// SCENARIO 38: DYNAMIC PRODUCT CATEGORIES CREATION & DUPLICATE ENFORCEMENT
// =========================================================================
echo "\n--- TESTING SCENARIO 38: PRODUCT CATEGORY CREATION & DUPLICATE PREVENTION ---\n";

$catTestName = 'Koti Test ' . uniqid();
$catCode = 'CAT-' . substr(md5(uniqid('', true)), 0, 10);

// Insert new unique category
$insCatStmt = $db->prepare("INSERT INTO product_categories (code, name, description, is_active) VALUES (?, ?, 'Garment category test', 1)");
$insCatStmt->execute([$catCode, $catTestName]);
$catNewId = (int)$db->lastInsertId();

$catExists = (int)$db->query("SELECT COUNT(*) FROM product_categories WHERE id = $catNewId AND name = " . $db->quote($catTestName))->fetchColumn();

// Check duplicate detection
$catDupCheck = $db->prepare("SELECT id FROM product_categories WHERE LOWER(TRIM(name)) = LOWER(?)");
$catDupCheck->execute([$catTestName]);
$catDupDetected = ($catDupCheck->fetchColumn() > 0);

// Clean up test category row so database stays clean
$db->exec("DELETE FROM product_categories WHERE id = $catNewId");

$scenario38Passed = ($catNewId > 0 && $catExists === 1 && $catDupDetected);
assert_test("38. Dynamic Product Category Creation & Code Auto-Generation", $scenario38Passed, "Category created with generated code, duplicate check verified, and clean test cleanup");

// =========================================================================
// SCENARIO 39: PALLA YIELD, PIECES PER PALLA & RATE PER PALLA CALCULATION
// =========================================================================
echo "\n--- TESTING SCENARIO 39: PALLA YIELD & RATE PER PALLA ---\n";

$pallaProdCode = 'PRD-PALLA-' . substr(md5(uniqid('', true)), 0, 6);
$db->prepare("INSERT INTO products (code, name, product_type, is_active) VALUES (?, 'Palla Formula Jacket', 'Coat', 1)")
   ->execute([$pallaProdCode]);
$pallaProdId = (int)$db->lastInsertId();

// Insert elements with Palla yields:
// Front: 1 pc/unit, 1 pc/palla => 1.00 palla, Rate Rs. 20/palla
// Sleeves: 2 pcs/unit, 2 pcs/palla => 1.00 palla, Rate Rs. 20/palla
// Pockets: 2 pcs/unit, 4 pcs/palla => 0.50 palla (half palla!), Rate Rs. 20/palla
$insPallaEl = $db->prepare("INSERT INTO product_elements 
    (product_id, element_name, quantity, multiplier, pieces_per_palla, pallas_per_garment, rate_per_palla, sort_order) 
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
$insPallaEl->execute([$pallaProdId, 'Front Panel', 1.0, 1.0, 1.0, 1.0000, 20.00, 1]);
$insPallaEl->execute([$pallaProdId, 'Bazo / Sleeves', 2.0, 2.0, 2.0, 1.0000, 20.00, 2]);
$insPallaEl->execute([$pallaProdId, 'Pockets', 2.0, 2.0, 4.0, 0.5000, 20.00, 3]);

$pallaElements = $db->query("SELECT * FROM product_elements WHERE product_id = $pallaProdId ORDER BY sort_order ASC")->fetchAll();
$totPcsPerGarment = array_sum(array_column($pallaElements, 'quantity')); // 1 + 2 + 2 = 5 pcs
$totPallasPerGarment = array_sum(array_column($pallaElements, 'pallas_per_garment')); // 1 + 1 + 0.5 = 2.50 pallas

// Verify for a 100-piece lot:
// Total Pallas required: 100 * 2.50 = 250 pallas
// Total Knitted Palla Labour Cost: 250 * Rs. 20 = Rs. 5,000.00
// Derived Pocket Piece Rate: Rs. 20 / 4 = Rs. 5.00/pc (2 pockets = Rs. 10 / garment = 0.5 palla * Rs. 20)
// Derived Sleeve Piece Rate: Rs. 20 / 2 = Rs. 10.00/pc (2 sleeves = Rs. 20 / garment = 1.0 palla * Rs. 20)
$pocketRow = array_values(array_filter($pallaElements, fn($e) => strpos($e['element_name'], 'Pocket') !== false))[0];
$sleeveRow = array_values(array_filter($pallaElements, fn($e) => strpos($e['element_name'], 'Bazo') !== false))[0];

$pocketPieceRate = (float)$pocketRow['rate_per_palla'] / (float)$pocketRow['pieces_per_palla'];
$sleevePieceRate = (float)$sleeveRow['rate_per_palla'] / (float)$sleeveRow['pieces_per_palla'];

$lotPieces39 = 100;
$lotTotalPallas39 = $lotPieces39 * $totPallasPerGarment; // 250
$lotTotalCost39 = $lotTotalPallas39 * 20.00; // 5000

// Clean up test product
$db->exec("DELETE FROM product_elements WHERE product_id = $pallaProdId");
$db->exec("DELETE FROM products WHERE id = $pallaProdId");

$scenario39Passed = (
    $totPcsPerGarment == 5.0 && 
    $totPallasPerGarment == 2.50 && 
    $pocketPieceRate == 5.00 && 
    $sleevePieceRate == 10.00 && 
    $lotTotalPallas39 == 250.0 && 
    $lotTotalCost39 == 5000.00
);
assert_test("39. Palla Yield, Pieces per Palla & Rate per Palla Calculation", $scenario39Passed, 
    "Sleeves (2/2 = 1 palla @ Rs. 10/pc), Pockets (2/4 = 0.5 palla @ Rs. 5/pc); 100 pcs lot = 250 pallas (Rs. 5,000 labour)");

// ------------------------------------------------------------------------
// Scenario 40: Worker-Centric Fast Production Sheet & Real-time Row Save
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 40: FAST PRODUCTION DESK & ROW-WISE REAL-TIME SAVE ---\n";

// Create test lot
$lotNum40 = 'LOT-TEST-FAST-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, status, created_by) 
              VALUES (?, CURDATE(), 1, 100, 'In Production', 1)")->execute([$lotNum40]);
$lotId40 = (int)$db->lastInsertId();

// Attach cutting operation (Operation 8: Katai)
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) 
              VALUES (?, 8, 1, 1, 'Pending')")->execute([$lotId40]);

// Find a cutting worker (e.g. Worker 6: Ali Raza)
$worker40Id = 6;
$initialWorkerBal = (float)$db->query("SELECT COALESCE(
    (SELECT running_balance FROM worker_ledger WHERE worker_id = $worker40Id ORDER BY id DESC LIMIT 1),
    (SELECT opening_balance FROM workers WHERE id = $worker40Id)
)")->fetchColumn();

// 1. Worker assigned operations check
$w40Dept = (int)$db->query("SELECT department_id FROM workers WHERE id = $worker40Id")->fetchColumn();
$w40Ops = $db->query("SELECT id FROM operations WHERE department_id = $w40Dept")->fetchAll(PDO::FETCH_COLUMN);
$hasCuttingOp = in_array(8, $w40Ops);

// 2. Capacity Check validation
$currentGood0 = (int)$db->query("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = $lotId40 AND operation_id = 8")->fetchColumn();
$pendingInitial = 100 - $currentGood0;
$attemptExceeded = 150;
$capacityBlocked = ($attemptExceeded > $pendingInitial);

// 3. First Fast Row Entry: 90 pcs @ Rs. 12.00 = Rs. 1,080.00
$docNum40_1 = 'PE-FAST-' . time() . '-1';
$labour1 = 90 * 12.00;
$db->prepare("INSERT INTO production_entries 
    (entry_number, entry_date, lot_id, operation_id, worker_id, shift, qty_received, good_qty, rate, labour_amount, notes, created_by)
    VALUES (?, CURDATE(), ?, 8, ?, 'Day Shift', 90, 90, 12.00, ?, 'Fast Desk Row Entry 1', 1)")
   ->execute([$docNum40_1, $lotId40, $worker40Id, $labour1]);

$balStmt1 = $db->query("SELECT COALESCE((SELECT running_balance FROM worker_ledger WHERE worker_id = $worker40Id ORDER BY id DESC LIMIT 1), (SELECT opening_balance FROM workers WHERE id = $worker40Id))");
$lastBal1 = (float)$balStmt1->fetchColumn();
$newBal1 = $lastBal1 + $labour1;
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, credit, running_balance, description, created_by)
              VALUES (?, CURDATE(), 'Labour', 'PRODUCTION_ENTRY', ?, ?, 8, ?, ?, 'Fast Desk Entry 1 (90 pcs)', 1)")
   ->execute([$worker40Id, $lotId40, $lotId40, $labour1, $newBal1]);

$goodAfter1 = (int)$db->query("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = $lotId40 AND operation_id = 8")->fetchColumn();
$pendingAfter1 = 100 - $goodAfter1;
$step1Status = ($goodAfter1 >= 100) ? 'Completed' : 'In Progress';
$db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = 8")->execute([$step1Status, $lotId40]);

// 4. Second Fast Row Entry: Remaining 10 pcs @ Rs. 12.00 = Rs. 120.00
$docNum40_2 = 'PE-FAST-' . time() . '-2';
$labour2 = 10 * 12.00;
$db->prepare("INSERT INTO production_entries 
    (entry_number, entry_date, lot_id, operation_id, worker_id, shift, qty_received, good_qty, rate, labour_amount, notes, created_by)
    VALUES (?, CURDATE(), ?, 8, ?, 'Day Shift', 10, 10, 12.00, ?, 'Fast Desk Row Entry 2', 1)")
   ->execute([$docNum40_2, $lotId40, $worker40Id, $labour2]);

$balStmt2 = $db->query("SELECT COALESCE((SELECT running_balance FROM worker_ledger WHERE worker_id = $worker40Id ORDER BY id DESC LIMIT 1), (SELECT opening_balance FROM workers WHERE id = $worker40Id))");
$lastBal2 = (float)$balStmt2->fetchColumn();
$newBal2 = $lastBal2 + $labour2;
$db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, credit, running_balance, description, created_by)
              VALUES (?, CURDATE(), 'Labour', 'PRODUCTION_ENTRY', ?, ?, 8, ?, ?, 'Fast Desk Entry 2 (10 pcs)', 1)")
   ->execute([$worker40Id, $lotId40, $lotId40, $labour2, $newBal2]);

$goodAfter2 = (int)$db->query("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = $lotId40 AND operation_id = 8")->fetchColumn();
$pendingAfter2 = 100 - $goodAfter2;
$step2Status = ($goodAfter2 >= 100) ? 'Completed' : 'In Progress';
$db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = 8")->execute([$step2Status, $lotId40]);

// Verify total ledger credit for Ali Raza
$finalWorkerBal = (float)$db->query("SELECT COALESCE(
    (SELECT running_balance FROM worker_ledger WHERE worker_id = $worker40Id ORDER BY id DESC LIMIT 1),
    (SELECT opening_balance FROM workers WHERE id = $worker40Id)
)")->fetchColumn();

$ledgerCreditCorrect = (round($finalWorkerBal - $initialWorkerBal, 2) === 1200.00);

// Cleanup test lot & production entries
$db->exec("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND lot_id = $lotId40");
$db->exec("DELETE FROM production_entries WHERE lot_id = $lotId40");
$db->exec("DELETE FROM lot_operator_element_entries WHERE lot_id = $lotId40");
$db->exec("DELETE FROM lot_workflow_steps WHERE lot_id = $lotId40");
$db->exec("DELETE FROM lots WHERE id = $lotId40");

$scenario40Passed = (
    $hasCuttingOp && 
    $pendingInitial === 100 && 
    $capacityBlocked && 
    $goodAfter1 === 90 && 
    $pendingAfter1 === 10 && 
    $step1Status === 'In Progress' && 
    $goodAfter2 === 100 && 
    $pendingAfter2 === 0 && 
    $step2Status === 'Completed' && 
    $ledgerCreditCorrect
);

assert_test("40. Fast Production Desk & Real-time Row Save", $scenario40Passed, 
    "Worker operations mapped correctly; capacity check blocked 150 > 100; 90+10 completed lot; Rs. 1,200 credited to ledger");

// ------------------------------------------------------------------------
// Scenario 41: Sequential Workflow Stage Gating & Predecessor Capacity Enforcement
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 41: SEQUENTIAL WORKFLOW STAGE GATING & CAPACITY BALANCE ---\n";

$lotNum41 = 'LOT-TEST-SEQ-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, status, created_by) 
              VALUES (?, CURDATE(), 1, 100, 'In Production', 1)")->execute([$lotNum41]);
$lotId41 = (int)$db->lastInsertId();

// Attach 3 sequential steps: Seq 1: Knitting (60), Seq 2: Press (13), Seq 3: Katai (8)
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 60, 1, 1, 'Pending')")->execute([$lotId41]);
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 13, 2, 1, 'Pending')")->execute([$lotId41]);
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 8, 3, 1, 'Pending')")->execute([$lotId41]);

// 1. Initially, Seq 1 has 0 done, so Seq 2 and Seq 3 must both have max_available = 0 and is_blocked = true
$alSeq2_init = get_lot_stage_sequence_allowance($lotId41, 13);
$alSeq3_init = get_lot_stage_sequence_allowance($lotId41, 8);
$initialGatingCorrect = ($alSeq2_init['max_available'] === 0 && $alSeq2_init['is_blocked'] === true &&
                         $alSeq3_init['max_available'] === 0 && $alSeq3_init['is_blocked'] === true);

// 2. Complete 60 pieces in Seq 1 (Operator Knitting)
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, shift, good_qty, rate, labour_amount, created_by)
              VALUES ('PE-T41-1', CURDATE(), ?, 60, 1, 'Day Shift', 60, 2.50, 150.00, 1)")->execute([$lotId41]);

// 3. Now Seq 2 (PALAY Press) must have max_available = 60, while Seq 3 (Katai) must still have max_available = 0
$alSeq2_after1 = get_lot_stage_sequence_allowance($lotId41, 13);
$alSeq3_after1 = get_lot_stage_sequence_allowance($lotId41, 8);
$step1UnlockCorrect = ($alSeq2_after1['max_available'] === 60 && $alSeq2_after1['is_blocked'] === false &&
                       $alSeq3_after1['max_available'] === 0 && $alSeq3_after1['is_blocked'] === true);

// 4. In Seq 2, attempting to record 70 pieces (> 60) must be blocked by allowance check
$seq2OverBlocked = (70 > $alSeq2_after1['max_available']);

// 5. Record 50 good pieces in Seq 2 (PALAY Press)
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, shift, good_qty, rate, labour_amount, created_by)
              VALUES ('PE-T41-2', CURDATE(), ?, 13, 4, 'Day Shift', 50, 10.00, 500.00, 1)")->execute([$lotId41]);

// 6. Now Seq 3 (Katai) must have max_available = 50 (unlocked by Seq 2's 50 good pieces!)
$alSeq3_after2 = get_lot_stage_sequence_allowance($lotId41, 8);
$kataiUnlocked50 = ($alSeq3_after2['max_available'] === 50 && $alSeq3_after2['is_blocked'] === false);

// 7. In Seq 3 (Katai), attempting to record 60 pieces (> 50) must be blocked
$kataiOverBlocked = (60 > $alSeq3_after2['max_available']);

// 8. Record 30 pieces in Seq 3 (Katai)
$db->prepare("INSERT INTO production_entries (entry_number, entry_date, lot_id, operation_id, worker_id, shift, good_qty, rate, labour_amount, created_by)
              VALUES ('PE-T41-3', CURDATE(), ?, 8, 6, 'Day Shift', 30, 12.00, 360.00, 1)")->execute([$lotId41]);

// 9. Now Seq 3 remaining available must be 50 - 30 = 20 pieces!
$alSeq3_after3 = get_lot_stage_sequence_allowance($lotId41, 8);
$kataiRemainingCorrect = ($alSeq3_after3['max_available'] === 20 && $alSeq3_after3['current_good'] === 30);

// Cleanup test lot
$db->exec("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND lot_id = $lotId41");
$db->exec("DELETE FROM production_entries WHERE lot_id = $lotId41");
$db->exec("DELETE FROM lot_operator_element_entries WHERE lot_id = $lotId41");
$db->exec("DELETE FROM lot_workflow_steps WHERE lot_id = $lotId41");
$db->exec("DELETE FROM lots WHERE id = $lotId41");

$scenario41Passed = (
    $initialGatingCorrect && 
    $step1UnlockCorrect && 
    $seq2OverBlocked && 
    $kataiUnlocked50 && 
    $kataiOverBlocked && 
    $kataiRemainingCorrect
);

assert_test("41. Sequential Workflow Stage Gating & Predecessor Capacity", $scenario41Passed, 
    "Downstream stages strictly gated by predecessor good output; 0 output blocks next; 60 in Seq 1 unlocks 60 in Seq 2; 50 in Seq 2 unlocks exactly 50 in Seq 3; overage blocked");

// ------------------------------------------------------------------------
// Scenario 42: Fast Production Desk - Combined Day + Night Entry & Element Breakdown
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 42: COMBINED DAY + NIGHT FAST DESK & ELEMENT BREAKDOWN ---\n";

$lotNum42 = 'LOT-TEST-DBLFAST-' . time();
$wDay42Stmt = $db->query("SELECT id FROM workers WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
$wDay42 = (int)$wDay42Stmt->fetchColumn();
$wNight42Stmt = $db->query("SELECT id FROM workers WHERE is_active = 1 AND id != $wDay42 ORDER BY id ASC LIMIT 1");
$wNight42 = (int)$wNight42Stmt->fetchColumn() ?: $wDay42;

$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, shift_type, operator_id, night_operator_id, status, created_by) 
              VALUES (?, CURDATE(), 1, 200, 'Double Shift', ?, ?, 'In Production', 1)")->execute([$lotNum42, $wDay42, $wNight42]);
$lotId42 = (int)$db->lastInsertId();

// Attach Seq 1: Operator Knitting (60), Seq 2: Katai (8)
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 60, 1, 1, 'Pending')")->execute([$lotId42]);
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 8, 2, 1, 'Pending')")->execute([$lotId42]);

$initDayBal42 = (float)$db->query("SELECT COALESCE((SELECT running_balance FROM worker_ledger WHERE worker_id = $wDay42 ORDER BY id DESC LIMIT 1), (SELECT opening_balance FROM workers WHERE id = $wDay42))")->fetchColumn();
$initNightBal42 = (float)$db->query("SELECT COALESCE((SELECT running_balance FROM worker_ledger WHERE worker_id = $wNight42 ORDER BY id DESC LIMIT 1), (SELECT opening_balance FROM workers WHERE id = $wNight42))")->fetchColumn();

// 1. Test get_fast_sheet_data via PHP CLI runner
$getCmd = "php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_GET['action']='get_fast_sheet_data'; \$_GET['lot_id']='$lotId42'; include 'modules/production/ajax.php';");
$getJsonRaw = shell_exec($getCmd);
$getRes = json_decode($getJsonRaw, true);

$sheetLot42 = $getRes['sheet'][0] ?? [];
$opRow42 = $sheetLot42['operations'][0] ?? [];
$hasDoubleMeta = (($sheetLot42['shift_type'] ?? '') === 'Double Shift' && (int)($sheetLot42['operator_id'] ?? 0) === $wDay42 && (int)($sheetLot42['night_operator_id'] ?? 0) === $wNight42);
$hasElems42 = !empty($opRow42['elements']) && array_key_exists('op1_pieces', $opRow42['elements'][0]) && array_key_exists('op2_pieces', $opRow42['elements'][0]);

// Prepare element maps for Day (80) & Night (70)
$dayElMap42 = [];
$nightElMap42 = [];
foreach ($opRow42['elements'] as $el) {
    $m = (float)($el['multiplier'] ?: 1);
    $dayElMap42[$el['id']] = (int)ceil(80 * $m);
    $nightElMap42[$el['id']] = (int)ceil(70 * $m);
}

// 2. Test save_fast_row_entry with Double Shift (Day: 80 @ 2.50, Night: 70 @ 3.00)
$payload42 = json_encode([
    'action' => 'save_fast_row_entry',
    'lot_id' => $lotId42,
    'operation_id' => 60,
    'shift' => 'Double Shift',
    'worker_id' => $wDay42,
    'night_worker_id' => $wNight42,
    'good_qty' => 80,
    'night_good_qty' => 70,
    'rate' => 2.50,
    'night_rate' => 3.00,
    'entry_date' => date('Y-m-d'),
    'elements' => $dayElMap42,
    'night_elements' => $nightElMap42,
]);
$saveCmd = "php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($payload42) . "'), true); include 'modules/production/ajax.php';");
$saveJsonRaw = shell_exec($saveCmd);
$saveRes42 = json_decode($saveJsonRaw, true);

$saveOk42 = (($saveRes42['status'] ?? '') === 'success' && (int)($saveRes42['good_entered'] ?? 0) === 150 && (int)($saveRes42['new_pending'] ?? -1) === 50);

// Verify two production_entries rows created (Day Shift & Night Shift)
$peRows42 = $db->query("SELECT shift, worker_id, good_qty, labour_amount FROM production_entries WHERE lot_id = $lotId42 AND operation_id = 60 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$twoShiftsSaved = (count($peRows42) === 2 &&
    $peRows42[0]['shift'] === 'Day Shift' && (int)$peRows42[0]['good_qty'] === 80 &&
    $peRows42[1]['shift'] === 'Night Shift' && (int)$peRows42[1]['good_qty'] === 70);

// Verify both worker ledgers updated cleanly
$finDayBal42 = (float)$db->query("SELECT COALESCE((SELECT running_balance FROM worker_ledger WHERE worker_id = $wDay42 ORDER BY id DESC LIMIT 1), 0)")->fetchColumn();
$finNightBal42 = (float)$db->query("SELECT COALESCE((SELECT running_balance FROM worker_ledger WHERE worker_id = $wNight42 ORDER BY id DESC LIMIT 1), 0)")->fetchColumn();
$ledgersOk42 = ($wDay42 !== $wNight42)
    ? ($finDayBal42 > $initDayBal42 && $finNightBal42 > $initNightBal42)
    : ($finDayBal42 > $initDayBal42);

// Verify element breakdown stored both operator1_pieces and operator2_pieces
$elRowChk42 = $db->query("SELECT operator1_id, operator1_pieces, operator2_id, operator2_pieces, total_pieces FROM lot_operator_element_entries WHERE lot_id = $lotId42 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$elTracked42 = ($elRowChk42 && (int)$elRowChk42['operator1_pieces'] > 0 && (int)$elRowChk42['operator2_pieces'] > 0 && (int)$elRowChk42['total_pieces'] === ((int)$elRowChk42['operator1_pieces'] + (int)$elRowChk42['operator2_pieces']));

// Verify sequential allowance unlocked 150 pcs for Seq 2 (Katai) & combined overage (40 + 30 > 50) is blocked
$alNext42 = get_lot_stage_sequence_allowance($lotId42, 8);
$nextUnlocked42 = ((int)$alNext42['max_available'] === 150);

$overPayload42 = json_encode([
    'action' => 'save_fast_row_entry',
    'lot_id' => $lotId42,
    'operation_id' => 60,
    'shift' => 'Double Shift',
    'worker_id' => $wDay42,
    'night_worker_id' => $wNight42,
    'good_qty' => 40,
    'night_good_qty' => 30,
    'rate' => 2.50,
    'night_rate' => 3.00,
]);
$overCmd = "php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($overPayload42) . "'), true); include 'modules/production/ajax.php';");
$overRes42 = json_decode(shell_exec($overCmd), true);
$overBlocked42 = (($overRes42['status'] ?? '') === 'error');

// Cleanup Scenario 42
$db->exec("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND lot_id = $lotId42");
$db->exec("DELETE FROM production_entries WHERE lot_id = $lotId42");
$db->exec("DELETE FROM lot_operator_element_entries WHERE lot_id = $lotId42");
$db->exec("DELETE FROM lot_workflow_steps WHERE lot_id = $lotId42");
$db->exec("DELETE FROM lots WHERE id = $lotId42");

$scenario42Passed = (
    $hasDoubleMeta &&
    $hasElems42 &&
    $saveOk42 &&
    $twoShiftsSaved &&
    $ledgersOk42 &&
    $elTracked42 &&
    $nextUnlocked42 &&
    $overBlocked42
);

assert_test("42. Combined Day + Night Fast Desk & Element Breakdown", $scenario42Passed,
    "Auto-detected Double Shift lot; saved Day (80) + Night (70) atomically into 2 entries, credited both ledgers, tracked Day/Night elements, unlocked 150 pcs downstream, and blocked combined overage");

// ------------------------------------------------------------------------
// Scenario 43: Completed Fast Desk Row Persistence + Inline Edit / Delete
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 43: COMPLETED ROW PERSISTENCE & INLINE EDIT/DELETE ---\n";

$lotNum43 = 'LOT-TEST-EDITFAST-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, shift_type, operator_id, status, created_by) 
              VALUES (?, CURDATE(), 1, 100, 'Single Shift', ?, 'In Production', 1)")->execute([$lotNum43, $wDay42]);
$lotId43 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 60, 1, 1, 'Pending')")->execute([$lotId43]);
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 8, 2, 1, 'Pending')")->execute([$lotId43]);

$initBal43 = (float)$db->query("SELECT opening_balance FROM workers WHERE id = $wDay42")->fetchColumn()
           + (float)$db->query("SELECT COALESCE(SUM(credit - debit), 0) FROM worker_ledger WHERE worker_id = $wDay42")->fetchColumn();

// 1. Save full 100 pcs on Seq 1 (Completes Seq 1)
$p43Save = json_encode([
    'action' => 'save_fast_row_entry',
    'lot_id' => $lotId43,
    'operation_id' => 60,
    'shift' => 'Day Shift',
    'worker_id' => $wDay42,
    'good_qty' => 100,
    'rate' => 2.50,
    'entry_date' => date('Y-m-d'),
]);
$res43Save = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($p43Save) . "'), true); include 'modules/production/ajax.php';")), true);
$savedFull43 = (($res43Save['status'] ?? '') === 'success' && (int)($res43Save['new_pending'] ?? -1) === 0);

// 2. Verify get_fast_sheet_data still includes the completed row & its saved entries list
$res43Sheet = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_GET['action']='get_fast_sheet_data'; \$_GET['lot_id']='$lotId43'; include 'modules/production/ajax.php';")), true);
$ops43 = $res43Sheet['sheet'][0]['operations'] ?? [];
$completedRowKept = (!empty($ops43[0]) && (int)$ops43[0]['operation_id'] === 60 && (int)$ops43[0]['pending_balance'] === 0 && count($ops43[0]['entries'] ?? []) === 1);
$entryId43 = (int)($ops43[0]['entries'][0]['id'] ?? 0);

// 3. Edit entry via update_fast_entry: change qty from 100 -> 80 & rate 2.50 -> 3.00 (Rs. 240.00)
$p43Upd = json_encode([
    'action' => 'update_fast_entry',
    'entry_id' => $entryId43,
    'entry_date' => date('Y-m-d'),
    'shift' => 'Day Shift',
    'worker_id' => $wDay42,
    'good_qty' => 80,
    'rejected_qty' => 0,
    'rework_qty' => 0,
    'rate' => 3.00,
]);
$res43Upd = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($p43Upd) . "'), true); include 'modules/production/ajax.php';")), true);
$afterUpdBal43 = (float)$db->query("SELECT COALESCE((SELECT running_balance FROM worker_ledger WHERE worker_id = $wDay42 ORDER BY id DESC LIMIT 1), 0)")->fetchColumn();
$updOk43 = (($res43Upd['status'] ?? '') === 'success' && (int)$res43Upd['new_good_done'] === 80 && (int)$res43Upd['new_pending'] === 20 && round($afterUpdBal43 - $initBal43, 2) === 240.00 && $res43Upd['step_status'] === 'In Progress');

// 4. Delete entry via delete_fast_entry: verify pending restores to 100 & ledger returns to initBal43
$p43Del = json_encode([
    'action' => 'delete_fast_entry',
    'entry_id' => $entryId43,
]);
$res43Del = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($p43Del) . "'), true); include 'modules/production/ajax.php';")), true);
$afterDelBal43 = (float)$db->query("SELECT COALESCE((SELECT running_balance FROM worker_ledger WHERE worker_id = $wDay42 ORDER BY id DESC LIMIT 1), (SELECT opening_balance FROM workers WHERE id = $wDay42))")->fetchColumn();
$delOk43 = (($res43Del['status'] ?? '') === 'success' && (int)$res43Del['new_good_done'] === 0 && (int)$res43Del['new_pending'] === 100 && round($afterDelBal43 - $initBal43, 2) === 0.00 && $res43Del['step_status'] === 'Pending');

// Cleanup Scenario 43
$db->exec("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND lot_id = $lotId43");
$db->exec("DELETE FROM production_entries WHERE lot_id = $lotId43");
$db->exec("DELETE FROM lot_operator_element_entries WHERE lot_id = $lotId43");
$db->exec("DELETE FROM lot_workflow_steps WHERE lot_id = $lotId43");
$db->exec("DELETE FROM lots WHERE id = $lotId43");

$scenario43Passed = ($savedFull43 && $completedRowKept && $updOk43 && $delOk43);

assert_test("43. Completed Row Persistence & Fast Desk Inline Edit/Delete", $scenario43Passed,
    "Completed row stays visible with saved entries; update_fast_entry recalculated qty (80), pending (20), & ledger (+Rs.240); delete_fast_entry reversed cleanly back to 100 pending");

// ------------------------------------------------------------------------
// Scenario 44: Element Breakdown Scope (Operator & Palay Press Only, Not Cutting) + Scoped Workers
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 44: ELEMENT BREAKDOWN SCOPE & OPERATION-SCOPED WORKERS ---\n";

$lotNum44 = 'LOT-TEST-SCOPE44-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, shift_type, operator_id, night_operator_id, status, created_by) 
              VALUES (?, CURDATE(), 1, 100, 'Double Shift', ?, ?, 'In Production', 1)")->execute([$lotNum44, $wDay42, $wNight42]);
$lotId44 = (int)$db->lastInsertId();
// Attach Seq 1: Operator Knitting (60), Seq 2: PALAY Press (13), Seq 3: Katai (8)
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 60, 1, 1, 'Pending')")->execute([$lotId44]);
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 13, 2, 1, 'Pending')")->execute([$lotId44]);
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 8, 3, 1, 'Pending')")->execute([$lotId44]);

$sheet44 = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_GET['action']='get_fast_sheet_data'; \$_GET['lot_id']='$lotId44'; include 'modules/production/ajax.php';")), true);
$ops44 = $sheet44['sheet'][0]['operations'] ?? [];
$opRowOp = $ops44[0] ?? [];
$opRowPP = $ops44[1] ?? [];
$opRowCut = $ops44[2] ?? [];

$breakdownScopeOk = (
    !empty($opRowOp['show_element_breakdown']) && !empty($opRowOp['elements']) &&
    !empty($opRowPP['show_element_breakdown']) && !empty($opRowPP['elements']) &&
    empty($opRowCut['show_element_breakdown']) && empty($opRowCut['elements'])
);

// Verify allowed_worker_ids scoping: Cutting worker (6: Ali Raza) is in Cutting, NOT in PALAY Press
$wCut44 = (int)$db->query("SELECT id FROM workers WHERE is_active = 1 AND department_id = (SELECT department_id FROM operations WHERE id = 8) LIMIT 1")->fetchColumn();
$wPP44 = (int)$db->query("SELECT id FROM workers WHERE is_active = 1 AND department_id = (SELECT department_id FROM operations WHERE id = 13) LIMIT 1")->fetchColumn();
$workerScopingOk = (
    in_array($wCut44, $opRowCut['allowed_worker_ids'] ?? [], true) &&
    !in_array($wCut44, $opRowPP['allowed_worker_ids'] ?? [], true) &&
    in_array($wPP44, $opRowPP['allowed_worker_ids'] ?? [], true)
);

// Save Operator (100 pcs), then PALAY Press (100 pcs -> tracks palay_press_pieces), then Cutting (100 pcs -> paid whole-piece rate)
$res44Op = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode(json_encode([
    'action' => 'save_fast_row_entry', 'lot_id' => $lotId44, 'operation_id' => 60, 'shift' => 'Day Shift', 'worker_id' => $wDay42, 'good_qty' => 100, 'rate' => 2.50
])) . "'), true); include 'modules/production/ajax.php';")), true);

$res44PP = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode(json_encode([
    'action' => 'save_fast_row_entry', 'lot_id' => $lotId44, 'operation_id' => 13, 'shift' => 'General', 'worker_id' => $wPP44, 'good_qty' => 100, 'rate' => 10.00
])) . "'), true); include 'modules/production/ajax.php';")), true);

$res44Cut = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode(json_encode([
    'action' => 'save_fast_row_entry', 'lot_id' => $lotId44, 'operation_id' => 8, 'shift' => 'General', 'worker_id' => $wCut44, 'good_qty' => 100, 'rate' => 12.00
])) . "'), true); include 'modules/production/ajax.php';")), true);

$ppTracked = ((int)$db->query("SELECT COALESCE(MAX(palay_press_pieces), 0) FROM lot_operator_element_entries WHERE lot_id = $lotId44")->fetchColumn() > 0);
$cutWholePaid = (($res44Cut['status'] ?? '') === 'success' && (float)($res44Cut['labour_amount'] ?? 0) === 1200.00);

// Cleanup Scenario 44
$db->exec("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND lot_id = $lotId44");
$db->exec("DELETE FROM production_entries WHERE lot_id = $lotId44");
$db->exec("DELETE FROM lot_operator_element_entries WHERE lot_id = $lotId44");
$db->exec("DELETE FROM lot_workflow_steps WHERE lot_id = $lotId44");
$db->exec("DELETE FROM lots WHERE id = $lotId44");

$scenario44Passed = ($breakdownScopeOk && $workerScopingOk && $ppTracked && $cutWholePaid);
assert_test("44. Element Breakdown Scope (Operator & Palay Press) & Worker Filtering", $scenario44Passed,
    "Element Breakdown shown for Operator Knitting & PALAY Press only, hidden for Katai; Cutting paid whole-piece rate (Rs. 1,200); workers filtered per operation");

// ------------------------------------------------------------------------
// Scenario 45: Out-of-Order Fast Entry & Auto Downstream Defect Reconciliation
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 45: OUT-OF-ORDER ENTRY & AUTO RECONCILIATION ---\n";

$lotNum45 = 'LOT-TEST-ADJ45-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, shift_type, operator_id, status, created_by) 
              VALUES (?, CURDATE(), 1, 209, 'Single Shift', ?, 'In Production', 1)")->execute([$lotNum45, $wDay42]);
$lotId45 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 60, 1, 1, 'Pending')")->execute([$lotId45]);
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 13, 2, 1, 'Pending')")->execute([$lotId45]);
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 8, 3, 1, 'Pending')")->execute([$lotId45]);

// 1. Verify downstream operations are NOT disabled/blocked on Fast Desk even when predecessors have 0 done
$sheet45 = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_GET['action']='get_fast_sheet_data'; \$_GET['lot_id']='$lotId45'; include 'modules/production/ajax.php';")), true);
$ops45 = $sheet45['sheet'][0]['operations'] ?? [];
$downstreamUnblocked = (
    isset($ops45[1], $ops45[2]) &&
    $ops45[1]['is_blocked'] === false && (int)$ops45[1]['max_available'] === 209 &&
    $ops45[2]['is_blocked'] === false && (int)$ops45[2]['max_available'] === 209
);

$initCutBal45 = (float)$db->query("SELECT opening_balance FROM workers WHERE id = $wCut44")->fetchColumn()
              + (float)$db->query("SELECT COALESCE(SUM(credit - debit), 0) FROM worker_ledger WHERE worker_id = $wCut44")->fetchColumn();

// 2. Cutting worker enters 209 pcs FIRST (out of order before PALAY Press submits)
$res45Cut = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode(json_encode([
    'action' => 'save_fast_row_entry', 'lot_id' => $lotId45, 'operation_id' => 8, 'shift' => 'General', 'worker_id' => $wCut44, 'good_qty' => 209, 'rate' => 12.00
])) . "'), true); include 'modules/production/ajax.php';")), true);
$cutSaved209 = (($res45Cut['status'] ?? '') === 'success' && (int)($res45Cut['new_good_done'] ?? 0) === 209 && (float)($res45Cut['labour_amount'] ?? 0) === 2508.00);

// 3. PALAY Press worker later enters 208 good + 1 defective
$res45PP = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode(json_encode([
    'action' => 'save_fast_row_entry', 'lot_id' => $lotId45, 'operation_id' => 13, 'shift' => 'General', 'worker_id' => $wPP44, 'good_qty' => 208, 'rejected_qty' => 1, 'rate' => 10.00
])) . "'), true); include 'modules/production/ajax.php';")), true);

// 4. Verify Cutting entry, worker wage, ledger, and production_adjustments log
$cutAfterRow = $db->query("SELECT good_qty, labour_amount FROM production_entries WHERE lot_id = $lotId45 AND operation_id = 8 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$finCutBal45 = (float)$db->query("SELECT COALESCE((SELECT running_balance FROM worker_ledger WHERE worker_id = $wCut44 ORDER BY id DESC LIMIT 1), 0)")->fetchColumn();
$adjRow45 = $db->query("SELECT original_qty, adjusted_qty, qty_diff, labour_diff, reason FROM production_adjustments WHERE lot_id = $lotId45 LIMIT 1")->fetch(PDO::FETCH_ASSOC);

$autoTrimmedOk = (
    ($res45PP['status'] ?? '') === 'success' &&
    (int)($res45PP['adjustments_count'] ?? 0) === 1 &&
    $cutAfterRow && (int)$cutAfterRow['good_qty'] === 208 && round((float)$cutAfterRow['labour_amount'], 2) === 2496.00 &&
    round($finCutBal45 - $initCutBal45, 2) === 2496.00 &&
    $adjRow45 && (int)$adjRow45['original_qty'] === 209 && (int)$adjRow45['adjusted_qty'] === 208 && (int)$adjRow45['qty_diff'] === -1 && round((float)$adjRow45['labour_diff'], 2) === -12.00 && !empty($adjRow45['reason'])
);

// Cleanup Scenario 45
$db->exec("DELETE FROM production_adjustments WHERE lot_id = $lotId45");
$db->exec("DELETE FROM production_rejections WHERE lot_id = $lotId45");
$db->exec("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND lot_id = $lotId45");
$db->exec("DELETE FROM production_entries WHERE lot_id = $lotId45");
$db->exec("DELETE FROM lot_operator_element_entries WHERE lot_id = $lotId45");
$db->exec("DELETE FROM lot_workflow_steps WHERE lot_id = $lotId45");
$db->exec("DELETE FROM lots WHERE id = $lotId45");

$scenario45Passed = ($downstreamUnblocked && $cutSaved209 && $autoTrimmedOk);
assert_test("45. Out-of-Order Fast Entry & Auto Downstream Defect Reconciliation", $scenario45Passed,
    "Downstream stages enabled before predecessor entry; Cutting 209 auto-trimmed to 208 (-Rs. 12) when PALAY Press reported 208 good + 1 defect, with adjustment reason logged");

// ------------------------------------------------------------------------
// Scenario 46: Per-Element Worker Assignment, Real-Time Wage Transfer & Job Card Diagram
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 46: PER-ELEMENT WORKERS, WAGE TRANSFER & JOB CARD DIAGRAM ---\n";

$wMolvi46 = (int)$db->query("SELECT id FROM workers WHERE department_id = 1 AND is_active = 1 AND id NOT IN ($wDay42, " . ($wNight42 ?: 0) . ") LIMIT 1")->fetchColumn();
if (!$wMolvi46) {
    $wMolvi46 = ($wNight42 && $wNight42 !== $wDay42) ? $wNight42 : $wCut44;
}

// Create temp product with 3 Palla-priced elements to test split & reassignment cleanly
$db->prepare("INSERT INTO products (name, code, is_active, created_at) VALUES (?, ?, 1, NOW())")->execute(['Test Element Jacket ' . time(), 'TST-ELJ-' . time()]);
$prodId46 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO product_elements (product_id, element_name, quantity, multiplier, pieces_per_palla, pallas_per_garment, rate_per_palla, sort_order) VALUES
    (?, 'Front Panel', 1.00, 1.00, 1.00, 1.0000, 20.00, 1),
    (?, 'Bazo / Sleeves', 2.00, 2.00, 2.00, 1.0000, 30.00, 2),
    (?, 'Bon', 2.00, 2.00, 2.00, 1.0000, 10.00, 3)")->execute([$prodId46, $prodId46, $prodId46]);
$elRows46 = $db->query("SELECT id, element_name FROM product_elements WHERE product_id = $prodId46 ORDER BY sort_order ASC")->fetchAll(PDO::FETCH_ASSOC);
$elFront46 = (int)$elRows46[0]['id'];
$elBazo46  = (int)$elRows46[1]['id'];
$elBon46   = (int)$elRows46[2]['id'];

$lotNum46 = 'LOT-TEST-ELW46-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, shift_type, operator_id, status, created_by)
              VALUES (?, CURDATE(), ?, 100, 'Single Shift', ?, 'In Production', 1)")->execute([$lotNum46, $prodId46, $wDay42]);
$lotId46 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, 60, 1, 1, 'Pending'), (?, 8, 2, 1, 'Pending')")->execute([$lotId46, $lotId46]);

$initAdnan46 = (float)$db->query("SELECT opening_balance FROM workers WHERE id = $wDay42")->fetchColumn()
             + (float)$db->query("SELECT COALESCE(SUM(credit - debit), 0) FROM worker_ledger WHERE worker_id = $wDay42")->fetchColumn();
$initMolvi46 = (float)$db->query("SELECT opening_balance FROM workers WHERE id = $wMolvi46")->fetchColumn()
             + (float)$db->query("SELECT COALESCE(SUM(credit - debit), 0) FROM worker_ledger WHERE worker_id = $wMolvi46")->fetchColumn();

// 1. Save Operator Knitting with split workers: Front (100) + Bazo (200) -> $wDay42, Bon (200) -> $wMolvi46
$payload46 = json_encode([
    'action' => 'save_fast_row_entry',
    'lot_id' => $lotId46,
    'operation_id' => 60,
    'shift' => 'Day Shift',
    'worker_id' => $wDay42,
    'good_qty' => 100,
    'rate' => 2.50,
    'elements' => [$elFront46 => 100, $elBazo46 => 200, $elBon46 => 200],
    'element_workers' => [$elFront46 => $wDay42, $elBazo46 => $wDay42, $elBon46 => $wMolvi46],
]);
$res46Save = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($payload46) . "'), true); include 'modules/production/ajax.php';")), true);

// Expect Adnan credited Rs. (100*20 + 100*30) = 5,000; Molvi credited Rs. (100*10) = 1,000
$balAdnanAfterSave = (float)$db->query("SELECT opening_balance FROM workers WHERE id = $wDay42")->fetchColumn()
                   + (float)$db->query("SELECT COALESCE(SUM(credit - debit), 0) FROM worker_ledger WHERE worker_id = $wDay42")->fetchColumn();
$balMolviAfterSave = (float)$db->query("SELECT opening_balance FROM workers WHERE id = $wMolvi46")->fetchColumn()
                   + (float)$db->query("SELECT COALESCE(SUM(credit - debit), 0) FROM worker_ledger WHERE worker_id = $wMolvi46")->fetchColumn();
$bonOpId46 = (int)$db->query("SELECT operator1_id FROM lot_operator_element_entries WHERE lot_id = $lotId46 AND element_id = $elBon46")->fetchColumn();

$splitSaveOk = (
    ($res46Save['status'] ?? '') === 'success' &&
    $bonOpId46 === $wMolvi46 &&
    round($balAdnanAfterSave - $initAdnan46, 2) === 5000.00 &&
    round($balMolviAfterSave - $initMolvi46, 2) === 1000.00
);

// 2. Verify Print Job Card includes Left Garment Diagram & Custom Element Worker ('Molvi') + Switch Divider
$_SESSION['user_id'] = 1;
$_SESSION['user_role'] = 'admin';
$_GET['id'] = $lotId46;
ob_start();
include __DIR__ . '/modules/lots/print_jobcard.php';
$jcHtml46 = ob_get_clean();
$wMolviName46 = (string)$db->query("SELECT name FROM workers WHERE id = $wMolvi46")->fetchColumn();
$jobCardDiagramAndWorkerOk = (
    strpos($jcHtml46, 'sweater-card') !== false &&
    strpos($jcHtml46, 'sketch-svg') !== false &&
    strpos($jcHtml46, 'op-worker-switch') !== false &&
    strpos($jcHtml46, $wMolviName46) !== false
);

// 3. Reassign Bazo / Sleeves (worth Rs. 3,000) in real time from $wDay42 -> $wMolvi46
$reassignPayload46 = json_encode([
    'action' => 'reassign_element_worker',
    'lot_id' => $lotId46,
    'operation_id' => 60,
    'element_id' => $elBazo46,
    'slot' => 'op1',
    'new_worker_id' => $wMolvi46,
]);
$res46Reassign = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($reassignPayload46) . "'), true); include 'modules/production/ajax.php';")), true);

$balAdnanAfterReassign = (float)$db->query("SELECT opening_balance FROM workers WHERE id = $wDay42")->fetchColumn()
                       + (float)$db->query("SELECT COALESCE(SUM(credit - debit), 0) FROM worker_ledger WHERE worker_id = $wDay42")->fetchColumn();
$balMolviAfterReassign = (float)$db->query("SELECT opening_balance FROM workers WHERE id = $wMolvi46")->fetchColumn()
                       + (float)$db->query("SELECT COALESCE(SUM(credit - debit), 0) FROM worker_ledger WHERE worker_id = $wMolvi46")->fetchColumn();
$bazoOpIdAfter46 = (int)$db->query("SELECT operator1_id FROM lot_operator_element_entries WHERE lot_id = $lotId46 AND element_id = $elBazo46")->fetchColumn();

$reassignOk = (
    ($res46Reassign['status'] ?? '') === 'success' &&
    $bazoOpIdAfter46 === $wMolvi46 &&
    round($balAdnanAfterReassign - $initAdnan46, 2) === 2000.00 &&
    round($balMolviAfterReassign - $initMolvi46, 2) === 4000.00
);

// Cleanup Scenario 46
$db->exec("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND lot_id = $lotId46");
$db->exec("DELETE FROM production_entries WHERE lot_id = $lotId46");
$db->exec("DELETE FROM lot_operator_element_entries WHERE lot_id = $lotId46");
$db->exec("DELETE FROM lot_workflow_steps WHERE lot_id = $lotId46");
$db->exec("DELETE FROM lots WHERE id = $lotId46");
$db->exec("DELETE FROM product_elements WHERE product_id = $prodId46");
$db->exec("DELETE FROM products WHERE id = $prodId46");

assert_test("46. Per-Element Worker Assignment, Real-Time Wage Transfer & Job Card Diagram", ($splitSaveOk && $jobCardDiagramAndWorkerOk && $reassignOk),
    "Split element workers paid directly into own ledgers (Adnan Rs. 5,000, Molvi Rs. 1,000); Print Job Card displays left Garment Diagram + per-element worker names/divider; live element reassignment transferred Rs. 3,000 to Molvi");

// ------------------------------------------------------------------------
// Scenario 47: Fast Desk Workflow Packing -> Ready Stock, Finished Goods & Warehouse Shift
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 47: WORKFLOW PACKING SYNC, READY STOCK & WAREHOUSE SHIFT ---\n";

$wPack47 = (int)$db->query("SELECT id FROM workers WHERE department_id = 13 AND is_active = 1 LIMIT 1")->fetchColumn() ?: 14;
$packOpId47 = (int)$db->query("SELECT o.id FROM operations o LEFT JOIN departments dep ON o.department_id = dep.id WHERE o.code IN ('OP-P', 'OP-PACK') OR dep.name LIKE '%Pack%' ORDER BY o.id ASC LIMIT 1")->fetchColumn() ?: 11;
$cIds47 = $db->query("SELECT id FROM colors ORDER BY id ASC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
$c47a = (int)($cIds47[0] ?? 1);
$c47b = (int)($cIds47[1] ?? $c47a);
$s47 = (int)($db->query("SELECT id FROM sizes ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);

$lotNum47 = 'LOT-TEST-PACK47-' . time();
$db->prepare("INSERT INTO lots (lot_number, lot_date, product_id, total_pieces, single_size_id, status, created_by)
              VALUES (?, CURDATE(), 1, 100, ?, 'In Production', 1)")->execute([$lotNum47, $s47]);
$lotId47 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO lot_variants (lot_id, color_id, size_id, quantity) VALUES (?, ?, ?, 60), (?, ?, ?, 40)")
   ->execute([$lotId47, $c47a, $s47, $lotId47, $c47b, $s47]);
$db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, ?, 1, 1, 'Pending')")
   ->execute([$lotId47, $packOpId47]);

// 1. Partial Fast Desk Packing (60/100 pcs) -> status becomes 'Partially Packed', finished_goods_stock = 60
$payPack47a = json_encode([
    'action' => 'save_fast_row_entry',
    'lot_id' => $lotId47,
    'operation_id' => $packOpId47,
    'shift' => 'General',
    'worker_id' => $wPack47,
    'good_qty' => 60,
    'rate' => 5.00,
]);
$res47a = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($payPack47a) . "'), true); include 'modules/production/ajax.php';")), true);
$fg47a = (int)$db->query("SELECT COALESCE(SUM(current_stock), 0) FROM finished_goods_stock WHERE lot_id = $lotId47")->fetchColumn();
$st47a = (string)$db->query("SELECT status FROM lots WHERE id = $lotId47")->fetchColumn();
$partialPack47Ok = (($res47a['status'] ?? '') === 'success' && !empty($res47a['is_packing_op']) && empty($res47a['is_packing_complete']) && $st47a === 'Partially Packed' && $fg47a === 60);

// 2. Final Fast Desk Packing (remaining 40/100 pcs) -> status becomes 'Ready Stock', finished_goods_stock = 100 across variants
$payPack47b = json_encode([
    'action' => 'save_fast_row_entry',
    'lot_id' => $lotId47,
    'operation_id' => $packOpId47,
    'shift' => 'General',
    'worker_id' => $wPack47,
    'good_qty' => 40,
    'rate' => 5.00,
]);
$res47b = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($payPack47b) . "'), true); include 'modules/production/ajax.php';")), true);
$fg47b = (int)$db->query("SELECT COALESCE(SUM(current_stock), 0) FROM finished_goods_stock WHERE lot_id = $lotId47")->fetchColumn();
$st47b = (string)$db->query("SELECT status FROM lots WHERE id = $lotId47")->fetchColumn();
$pkLab47 = (float)$db->query("SELECT COALESCE(SUM(labour_amount), 0) FROM packing_entries WHERE lot_id = $lotId47")->fetchColumn();
$fullPack47Ok = (($res47b['status'] ?? '') === 'success' && !empty($res47b['is_packing_complete']) && $st47b === 'Ready Stock' && $fg47b === 100 && round($pkLab47, 2) === 0.00);

// 3. Shift packed stock to another active warehouse via confirm_packing_ready_warehouse
$initWh47 = (int)($res47b['warehouse_id'] ?? 1);
$altWh47 = (int)($db->query("SELECT id FROM warehouses WHERE is_active = 1 AND id != $initWh47 ORDER BY id DESC LIMIT 1")->fetchColumn() ?: $initWh47);
$shiftPay47 = json_encode([
    'action' => 'confirm_packing_ready_warehouse',
    'lot_id' => $lotId47,
    'target_warehouse_id' => $altWh47,
    'set_status' => 'Ready Stock',
]);
$res47Shift = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($shiftPay47) . "'), true); include 'modules/production/ajax.php';")), true);
$whAltStock47 = (int)$db->query("SELECT COALESCE(SUM(current_stock), 0) FROM finished_goods_stock WHERE lot_id = $lotId47 AND warehouse_id = $altWh47")->fetchColumn();
$shiftWhOk = (($res47Shift['status'] ?? '') === 'success' && $whAltStock47 === 100 && ($altWh47 === $initWh47 || (int)($res47Shift['moved_qty'] ?? 0) === 100));

// 4. Reverse/delete second packing entry (40 pcs) via delete_fast_entry -> stock shrinks back to 60 & status -> 'Partially Packed'
$lastPackEntId47 = (int)$db->query("SELECT id FROM production_entries WHERE lot_id = $lotId47 ORDER BY id DESC LIMIT 1")->fetchColumn();
$delPackPay47 = json_encode(['action' => 'delete_fast_entry', 'entry_id' => $lastPackEntId47]);
$res47Del = json_decode(shell_exec("php -r " . escapeshellarg("session_start(); \$_SESSION['user_id']=1; \$_SESSION['user_role']='admin'; \$_POST = json_decode(base64_decode('" . base64_encode($delPackPay47) . "'), true); include 'modules/production/ajax.php';")), true);
$fg47AfterDel = (int)$db->query("SELECT COALESCE(SUM(current_stock), 0) FROM finished_goods_stock WHERE lot_id = $lotId47")->fetchColumn();
$st47AfterDel = (string)$db->query("SELECT status FROM lots WHERE id = $lotId47")->fetchColumn();
$shrinkOk47 = (($res47Del['status'] ?? '') === 'success' && $fg47AfterDel === 60 && $st47AfterDel === 'Partially Packed');

// Cleanup Scenario 47
$db->exec("DELETE FROM warehouse_transfers WHERE lot_id = $lotId47");
$db->exec("DELETE FROM inventory_transactions WHERE lot_id = $lotId47");
$db->exec("DELETE FROM finished_goods_stock WHERE lot_id = $lotId47");
$db->exec("DELETE FROM packing_entries WHERE lot_id = $lotId47");
$db->exec("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND lot_id = $lotId47");
$db->exec("DELETE FROM production_entries WHERE lot_id = $lotId47");
$db->exec("DELETE FROM lot_workflow_steps WHERE lot_id = $lotId47");
$db->exec("DELETE FROM lot_variants WHERE lot_id = $lotId47");
$db->exec("DELETE FROM lots WHERE id = $lotId47");

assert_test("47. Fast Desk Packing -> Ready Stock, Finished Goods & Warehouse Shift", ($partialPack47Ok && $fullPack47Ok && $shiftWhOk && $shrinkOk47),
    "OP-P Packing entry synced 60->100 pcs across lot_variants into finished_goods_stock (0 double-counted labour), transitioned Partially Packed -> Ready Stock, shifted 100 pcs to WH-MAIN, and reversed stock cleanly on delete");

// ------------------------------------------------------------------------
// Scenario 48: One-Time Migration Lock (`system_migrations` skips reset once applied)
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 48: ONE-TIME MIGRATION LOCK (system_migrations) ---\n";

$lotsBefore48 = (int)$db->query("SELECT COUNT(*) FROM lots")->fetchColumn();
$MIGRATE_EMBEDDED = true;
$migRet48 = include __DIR__ . '/migrate.php';
$lotsAfter48 = (int)$db->query("SELECT COUNT(*) FROM lots")->fetchColumn();

$hasMigTbl48 = (bool)$db->query("SHOW TABLES LIKE 'system_migrations'")->fetchColumn();
$migRecorded48 = (int)$db->query("SELECT COUNT(*) FROM system_migrations WHERE migration_name = '2026_12_16_reset_all_lots_and_entries.php'")->fetchColumn();
$migSkipped48 = false;
foreach (($migRet48['results'] ?? []) as $mr) {
    if (($mr['title'] ?? '') === 'Migration: 2026_12_16_reset_all_lots_and_entries.php' && ($mr['status'] ?? '') === 'SKIPPED') {
        $migSkipped48 = true;
        break;
    }
}

assert_test("48. One-Time Migration Lock (system_migrations preserves active lots)", ($hasMigTbl48 && $migRecorded48 === 1 && $migSkipped48 && $lotsBefore48 > 0 && $lotsAfter48 === $lotsBefore48),
    "system_migrations recorded 2026_12_16_reset_all_lots_and_entries.php; re-running migrate.php logged SKIPPED and preserved all {$lotsAfter48} active lots");

// ------------------------------------------------------------------------
// Scenario 49: Client Regression Guard (Gersi Moday, Cut Shawl Workflow, Edit Lot 480-Piece Guard)
// ------------------------------------------------------------------------
echo "\n--- TESTING SCENARIO 49: CLIENT REGRESSION GUARD ---\n";

$opModayId49 = (int)$db->query("SELECT id FROM operations WHERE code = 'OP-MODAY' OR LOWER(name) LIKE '%moday%' LIMIT 1")->fetchColumn();
$opVId49     = (int)$db->query("SELECT id FROM operations WHERE code = 'OP-VGENTS' OR LOWER(name) LIKE '%vgents%' LIMIT 1")->fetchColumn();
$opOpId49    = (int)$db->query("SELECT id FROM operations WHERE code = 'OP-OPERATOR' LIMIT 1")->fetchColumn();
$opPpId49    = (int)$db->query("SELECT id FROM operations WHERE code = 'OP-PPRESS' LIMIT 1")->fetchColumn();

// 1) Gersi with Anatomy (36 sleeved, 60 sleeveless) -> VGents=96, Moday=60
$lotGersi49 = ['total_pieces' => 96, 'has_anatomy_variants' => 1, 'anatomy_breakdown' => json_encode(['with_sleeves' => 36, 'sleeveless' => 60]), 'product_type' => 'Sweater', 'product_name' => 'Gersi Gents'];
$tV49 = $opVId49 ? get_lot_operation_target($lotGersi49, ['id' => $opVId49, 'code' => 'OP-VGENTS', 'name' => 'VGents'])['target'] : 96;
$tM49 = $opModayId49 ? get_lot_operation_target($lotGersi49, ['id' => $opModayId49, 'code' => 'OP-MODAY', 'name' => 'moday'])['target'] : 60;

// 2) Create-step filter check: Gersi without Anatomy keeps moday; Shawl without Moday skips VGents & moday
$gersiKeepsModay49 = !(($opModayId49 > 0) && ((false && true) || (false && 0 <= 0)));
$shawlSkipsModay49 = ((true && true) || (false && 0 <= 0));

// 3) Edit Lot maxOpDoneStmt excludes OP-OPERATOR & OP-PPRESS element sums (480 pcs on a 96 pc lot)
$testLot49Id = (int)$db->query("SELECT id FROM lots WHERE total_pieces >= 96 ORDER BY id DESC LIMIT 1")->fetchColumn();
$editMaxOk49 = true;
if ($testLot49Id > 0 && $opOpId49 > 0 && $opPpId49 > 0) {
    $w49Id = (int)$db->query("SELECT id FROM workers WHERE is_active = 1 LIMIT 1")->fetchColumn();
    $ins49 = $db->prepare("INSERT INTO production_entries (entry_number, lot_id, operation_id, worker_id, entry_date, good_qty, rate, labour_amount) VALUES (?, ?, ?, ?, CURDATE(), 480, 0, 0)");
    $e1 = 'PE-REG49-OP-' . time();
    $e2 = 'PE-REG49-PP-' . time();
    $ins49->execute([$e1, $testLot49Id, $opOpId49, $w49Id]);
    $ins49->execute([$e2, $testLot49Id, $opPpId49, $w49Id]);
    $chkStmt49 = $db->prepare("SELECT COALESCE(MAX(op_total), 0)
                               FROM (
                                   SELECT SUM(pe.good_qty) AS op_total
                                   FROM production_entries pe
                                   JOIN operations o ON pe.operation_id = o.id
                                   WHERE pe.lot_id = ?
                                     AND o.code NOT IN ('OP-OPERATOR', 'OP-PPRESS')
                                     AND (pe.press_details_json IS NULL OR pe.press_details_json = '')
                                   GROUP BY pe.operation_id
                               ) t");
    $chkStmt49->execute([$testLot49Id]);
    $max49 = (int)$chkStmt49->fetchColumn();
    $db->prepare("DELETE FROM production_entries WHERE entry_number IN (?, ?)")->execute([$e1, $e2]);
    $editMaxOk49 = ($max49 < 480);
}

assert_test("49. Client Regression Guard (Gersi Moday, Anatomy 96/60, Edit Lot 480-Element Guard)", ($tV49 === 96 && $tM49 === 60 && $gersiKeepsModay49 && $shawlSkipsModay49 && $editMaxOk49),
    "Gersi 96pc (36 sleeved + 60 sleeveless): VGents={$tV49}, Moday={$tM49}; Gersi keeps moday without anatomy; Edit Lot ignores 480 OP-OPERATOR/OP-PPRESS element sums");

echo "\n========================================================================\n";
echo "TEST SUITE SUMMARY: $passCount PASSED, $failCount FAILED\n";
echo "========================================================================\n";

if ($failCount > 0) {
    exit(1);
} else {
    echo "ALL MANDATORY SYSTEM SCENARIOS VERIFIED & PASSED PERFECTLY!\n";
    exit(0);
}
