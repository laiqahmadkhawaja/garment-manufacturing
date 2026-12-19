<?php
/**
 * Garment Manufacturing ERP - Thursday Payment & Expense Sheet
 * Simple paper-style weekly payroll & same-day expense sheet:
 *   1. Worker sequence: Operator -> Stitching Unit (Darzi / Others) -> Salary Person
 *   2. Shows each worker's payable ledger balance ("how much is due") + editable Pay Amount + 1-click Pay button
 *   3. Side-by-side Thursday Expenses column (save directly into `expenses` table)
 *   4. Cash Received / Total Expenses / Cash In Hand reconciliation + A4 printable layout
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$pageTitle = 'Thursday Payment Sheet';
$activeNav = 'thursday_sheet';
$db = get_db();

$sheetDate = trim($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sheetDate)) {
    $sheetDate = date('Y-m-d');
}

// Helper: ensure at least one expense category exists for quick Thursday expenses
function get_or_create_thursday_expense_category(PDO $db): int {
    $id = (int)$db->query("SELECT id FROM expense_categories WHERE LOWER(name) LIKE '%thursday%' OR LOWER(name) LIKE '%general%' OR LOWER(name) LIKE '%daily%' ORDER BY id ASC LIMIT 1")->fetchColumn();
    if ($id > 0) return $id;
    $id = (int)$db->query("SELECT id FROM expense_categories ORDER BY id ASC LIMIT 1")->fetchColumn();
    if ($id > 0) return $id;
    $db->exec("INSERT INTO expense_categories (name, description) VALUES ('Thursday Expenses', 'Daily/Thursday factory expenses entered from Payment Sheet')");
    return (int)$db->lastInsertId();
}

// Handle AJAX / POST actions for Thursday Expenses & Cash Received
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sheet_action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $sAction = trim($_POST['sheet_action']);
    try {
        if ($sAction === 'add_expense') {
            $name = trim($_POST['exp_name'] ?? '');
            $amount = (float)($_POST['exp_amount'] ?? 0);
            $expDate = trim($_POST['exp_date'] ?? $sheetDate);
            $accountId = !empty($_POST['account_id']) ? (int)$_POST['account_id'] : null;
            if ($name === '' || $amount <= 0) {
                throw new Exception('Please enter both expense name and amount greater than 0.');
            }
            $catId = get_or_create_thursday_expense_category($db);
            $db->beginTransaction();
            $ins = $db->prepare("INSERT INTO expenses (expense_date, category_id, amount, payment_method, account_id, reference_no, notes, created_by)
                                 VALUES (?, ?, ?, 'Cash', ?, 'THU-SHEET', ?, ?)");
            $ins->execute([$expDate, $catId, $amount, $accountId, $name, $_SESSION['user_id'] ?? null]);
            $expId = (int)$db->lastInsertId();

            if ($accountId) {
                record_account_transaction(
                    $accountId,
                    $expDate,
                    'Expense',
                    $amount,
                    'outflow',
                    "Thursday Expense: $name",
                    'EXPENSE',
                    $expId,
                    'EXP-' . $expId,
                    null,
                    $_SESSION['user_id'] ?? null
                );
            }
            $db->commit();
            echo json_encode([
                'status' => 'success',
                'expense' => ['id' => $expId, 'notes' => $name, 'amount' => round($amount, 2), 'account_id' => $accountId],
            ]);
            exit;
        }

        if ($sAction === 'delete_expense') {
            $expId = (int)($_POST['exp_id'] ?? 0);
            if ($expId <= 0) throw new Exception('Invalid expense ID.');
            $row = $db->prepare("SELECT * FROM expenses WHERE id = ?");
            $row->execute([$expId]);
            $exp = $row->fetch(PDO::FETCH_ASSOC);
            if (!$exp) throw new Exception('Expense not found.');

            $db->beginTransaction();
            if (!empty($exp['account_id']) && function_exists('reverse_account_transaction')) {
                reverse_account_transaction($db, 'EXPENSE', $expId);
            } elseif (!empty($exp['account_id'])) {
                $db->prepare("UPDATE cash_bank_accounts SET current_balance = current_balance + ? WHERE id = ?")->execute([(float)$exp['amount'], (int)$exp['account_id']]);
            }
            $db->prepare("DELETE FROM expenses WHERE id = ?")->execute([$expId]);
            $db->commit();
            echo json_encode(['status' => 'success']);
            exit;
        }

        if ($sAction === 'save_cash_received') {
            $key = 'thursday_cash_received_' . $sheetDate;
            $val = max(0, (float)($_POST['cash_received'] ?? 0));
            $upd = $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $upd->execute([$key, (string)$val]);
            echo json_encode(['status' => 'success', 'cash_received' => $val]);
            exit;
        }

        if ($sAction === 'save_draft_plan') {
            $key = 'thursday_planned_labour_' . $sheetDate;
            $planJson = $_POST['plan_json'] ?? '{}';
            $decoded = json_decode($planJson, true);
            if (!is_array($decoded)) {
                throw new Exception('Invalid draft payload.');
            }
            $cleanPlan = [];
            foreach ($decoded as $wId => $amt) {
                $wIdInt = (int)$wId;
                $amtFloat = max(0, round((float)$amt, 2));
                if ($wIdInt > 0) {
                    $cleanPlan[(string)$wIdInt] = $amtFloat;
                }
            }
            $upd = $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $upd->execute([$key, json_encode($cleanPlan)]);
            echo json_encode(['status' => 'success', 'count' => count($cleanPlan), 'plan' => $cleanPlan]);
            exit;
        }

        throw new Exception('Unknown action.');
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit;
    }
}

$accounts = $db->query("SELECT id, account_name, current_balance FROM cash_bank_accounts WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$defaultAccountId = !empty($accounts) ? (int)$accounts[0]['id'] : 0;

$opOperatorId = (int)$db->query("SELECT id FROM operations WHERE code = 'OP-OPERATOR' OR name LIKE '%Operator%' OR name LIKE '%Knitt%' ORDER BY sequence ASC, id ASC LIMIT 1")->fetchColumn();

// Fetch all active workers with live ledger balance & same-day payment sum
$wStmt = $db->prepare("SELECT w.id, w.code, w.name, w.worker_type, w.default_rate, w.opening_balance,
                              d.name AS dept_name,
                              COALESCE((SELECT SUM(credit) - SUM(debit) FROM worker_ledger WHERE worker_id = w.id), w.opening_balance) AS current_balance,
                              COALESCE((SELECT SUM(amount) FROM worker_payments WHERE worker_id = w.id AND payment_date = ? AND is_reversed = 0), 0.00) AS paid_today,
                              (SELECT payment_number FROM worker_payments WHERE worker_id = w.id AND payment_date = ? AND is_reversed = 0 ORDER BY id DESC LIMIT 1) AS last_voucher,
                              EXISTS (SELECT 1 FROM worker_operations wo WHERE wo.worker_id = w.id AND wo.operation_id = ?) AS is_op_knit
                       FROM workers w
                       LEFT JOIN departments d ON w.department_id = d.id
                       WHERE w.is_active = 1
                       ORDER BY w.name ASC");
$wStmt->execute([$sheetDate, $sheetDate, $opOperatorId]);
$allWorkers = $wStmt->fetchAll(PDO::FETCH_ASSOC);

// Exact required sequence: 1. Operator -> 2. Stitching Unit (Darzi / Others) -> 3. Salary Person
$groups = [
    'Operator' => [],
    'Stitching Unit' => [],
    'Salary Person' => [],
];
foreach ($allWorkers as $w) {
    $dLow = strtolower((string)($w['dept_name'] ?? ''));
    $tLow = strtolower((string)($w['worker_type'] ?? ''));
    if (strpos($tLow, 'month') !== false || strpos($tLow, 'salary') !== false) {
        $groups['Salary Person'][] = $w;
    } elseif (strpos($dLow, 'operator') !== false || strpos($dLow, 'knitt') !== false || strpos($tLow, 'minute') !== false || (!empty($w['is_op_knit']) && strpos($dLow, 'tailor') === false && strpos($dLow, 'accessor') === false)) {
        $groups['Operator'][] = $w;
    } else {
        $groups['Stitching Unit'][] = $w;
    }
}

// Fetch expenses recorded for this date
$expStmt = $db->prepare("SELECT id, notes, amount, account_id FROM expenses WHERE expense_date = ? ORDER BY id ASC");
$expStmt->execute([$sheetDate]);
$dayExpenses = $expStmt->fetchAll(PDO::FETCH_ASSOC);

// Saved cash received for this date
$cashKey = 'thursday_cash_received_' . $sheetDate;
$cashStmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
$cashStmt->execute([$cashKey]);
$cashReceived = (float)($cashStmt->fetchColumn() ?: 0);

// Saved draft planned labour amounts for this date
$planKey = 'thursday_planned_labour_' . $sheetDate;
$planStmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
$planStmt->execute([$planKey]);
$rawPlan = $planStmt->fetchColumn();
$savedDraftPlan = $rawPlan ? (json_decode((string)$rawPlan, true) ?: []) : [];
$hasSavedDraft = !empty($savedDraftPlan);

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>
<style>
@media print {
    @page { size: A4 portrait; margin: 5mm; }
    .app-sidebar, .app-topbar, .no-print, .app-footer, #toastContainer { display: none !important; }
    .app-wrapper, .app-main, .app-content { margin: 0 !important; padding: 0 !important; width: 100% !important; max-width: 100% !important; display: block !important; background: #fff !important; }
    body { background: #fff !important; font-size: 9.5px !important; line-height: 1.15 !important; color: #000 !important; }
    .print-header-bar { padding: 3px 6px !important; margin-bottom: 4px !important; font-size: 10.5px !important; border: 1px solid #000 !important; background: #f3f4f6 !important; }
    .print-grid-row { display: flex !important; flex-direction: row !important; flex-wrap: nowrap !important; gap: 4px !important; margin: 0 !important; align-items: flex-start !important; }
    .print-col-left { flex: 0 0 60% !important; max-width: 60% !important; width: 60% !important; padding: 0 !important; }
    .print-col-right { flex: 0 0 39.2% !important; max-width: 39.2% !important; width: 39.2% !important; padding: 0 !important; }
    .sheet-card { border: 1px solid #000 !important; box-shadow: none !important; border-radius: 0 !important; margin-bottom: 4px !important; page-break-inside: avoid !important; }
    .sheet-card .card-modern-header { padding: 2px 5px !important; background: #e5e7eb !important; border-bottom: 1px solid #000 !important; }
    .sheet-card .card-modern-header h6 { font-size: 10px !important; margin: 0 !important; }
    .sheet-card .card-modern-header .badge { font-size: 8px !important; padding: 1px 4px !important; }
    .table-responsive { overflow: visible !important; }
    .sheet-table { margin: 0 !important; font-size: 9px !important; line-height: 1.1 !important; border-collapse: collapse !important; width: 100% !important; }
    .sheet-table th, .sheet-table td { border: 1px solid #000 !important; padding: 1.5px 4px !important; vertical-align: middle !important; height: auto !important; }
    .sheet-table thead th { background: #f3f4f6 !important; font-size: 8.5px !important; font-weight: 700 !important; }
    .sheet-table tfoot td { background: #f3f4f6 !important; font-size: 9px !important; font-weight: 700 !important; }
    .group-header-row td { background: #dbeafe !important; font-size: 8.5px !important; padding: 1.5px 4px !important; font-weight: 700 !important; color: #000 !important; }
    .sheet-input { border: none !important; background: transparent !important; padding: 0 !important; margin: 0 !important; font-size: 9px !important; font-weight: 700 !important; text-align: right !important; width: 100% !important; height: auto !important; min-height: 0 !important; line-height: 1.1 !important; box-shadow: none !important; -moz-appearance: textfield !important; }
    .sheet-input::-webkit-outer-spin-button, .sheet-input::-webkit-inner-spin-button { -webkit-appearance: none !important; margin: 0 !important; }
    .print-col-hide { display: none !important; }
    .worker-pay-row td { background: #fff !important; }
    .fs-6 { font-size: 9.5px !important; }
    * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
}
.group-header-row td {
    background: #eef2ff !important;
    font-weight: 700;
    color: #1e3a8a;
    text-transform: uppercase;
    font-size: 0.78rem;
    letter-spacing: 0.03em;
}
</style>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>

    <div class="app-content">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-3 no-print">
            <div>
                <h4 class="fw-bold mb-1 text-dark">
                    <i class="bi bi-calendar2-check-fill text-primary me-1"></i> Thursday Payment &amp; Expense Sheet
                </h4>
                <p class="text-muted small mb-0">Prepare worker payouts (Operator &rarr; Stitching Unit &rarr; Salary Person), record Thursday expenses, and click <strong>Pay</strong> per row.</p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <form method="GET" action="" class="d-flex align-items-center gap-2">
                    <label class="small fw-semibold text-muted mb-0">Date:</label>
                    <input type="date" name="date" class="form-control form-control-sm fw-bold" value="<?= clean($sheetDate) ?>" onchange="this.form.submit()" style="width: 150px;">
                </form>
                <select id="sheetAccountId" class="form-select form-select-sm fw-semibold" style="width: auto; min-width: 140px;" title="Cash/Bank account to deduct payouts & expenses">
                    <option value="" data-balance="0">-- No Account --</option>
                    <?php foreach ($accounts as $acc): ?>
                        <option value="<?= (int)$acc['id'] ?>" data-name="<?= clean($acc['account_name']) ?>" data-balance="<?= (float)$acc['current_balance'] ?>" <?= (int)$acc['id'] === $defaultAccountId ? 'selected' : '' ?>>
                            <?= clean($acc['account_name']) ?> (Rs. <?= number_format((float)$acc['current_balance'], 0) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="button" id="btnSaveDraftPlan" class="btn btn-primary btn-sm fw-bold shadow-sm">
                    <i class="bi bi-save2-fill me-1"></i> Save Draft
                </button>
                <button type="button" onclick="window.print()" class="btn btn-success btn-sm fw-bold shadow-sm">
                    <i class="bi bi-printer-fill me-1"></i> Print Sheet
                </button>
                <a href="<?= BASE_URL ?>modules/payments/weekly.php" class="btn btn-outline-secondary btn-sm">
                    Detailed Weekly View
                </a>
            </div>
        </div>

        <div id="sheetAlertBox" class="no-print"></div>

        <!-- PRINT HEADER -->
        <div class="d-none d-print-flex justify-content-between align-items-center fw-bold print-header-bar">
            <div>Date: <?= date('d-m-Y', strtotime($sheetDate)) ?></div>
            <div>Weekly Payment &amp; Thursday Expense Sheet</div>
            <div><?= clean(get_setting('company_name', 'Garment ERP')) ?></div>
        </div>

        <div class="row g-3 print-grid-row">
            <!-- LEFT COLUMN: WORKER LABOUR SHEET (Operator -> Stitching Unit -> Salary Person) -->
            <div class="col-12 col-lg-7 print-col-left">
                <div class="card-modern shadow-sm sheet-card">
                    <div class="card-modern-header py-2 px-3 bg-light d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-dark">
                            Labour Sheet (Date: <?= date('d M Y', strtotime($sheetDate)) ?>)
                            <?php if ($hasSavedDraft): ?>
                                <span class="badge bg-info-subtle text-info-emphasis border ms-1 no-print" id="lblDraftSavedBadge" style="font-size: 0.72rem;">Draft Saved</span>
                            <?php else: ?>
                                <span class="badge bg-secondary-subtle text-secondary border ms-1 no-print d-none" id="lblDraftSavedBadge" style="font-size: 0.72rem;">Draft Saved</span>
                            <?php endif; ?>
                        </h6>
                        <span class="badge bg-primary-subtle text-primary border" id="lblWorkerCount"><?= count($allWorkers) ?> Workers</span>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered align-middle mb-0 sheet-table" style="font-size: 0.85rem;">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 30%;">Name</th>
                                        <th class="text-end" style="width: 18%;">Due Balance</th>
                                        <th class="text-end" style="width: 22%;">Labour / To Pay</th>
                                        <th class="text-end" style="width: 15%;">Paid Today</th>
                                        <th class="text-center print-col-hide" style="width: 15%;">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="labourTbody">
                                    <?php foreach ($groups as $gName => $gWorkers): ?>
                                        <tr class="group-header-row">
                                            <td colspan="5"><?= clean($gName) ?> (<?= count($gWorkers) ?>)</td>
                                        </tr>
                                        <?php if (empty($gWorkers)): ?>
                                            <tr><td colspan="5" class="text-center text-muted small py-2 fst-italic">No workers in this group</td></tr>
                                        <?php else: foreach ($gWorkers as $w):
                                            $bal = (float)$w['current_balance'];
                                            $paidToday = (float)$w['paid_today'];
                                            $wKey = (string)(int)$w['id'];
                                            if (array_key_exists($wKey, $savedDraftPlan)) {
                                                $defaultPay = (float)$savedDraftPlan[$wKey];
                                            } else {
                                                $defaultPay = $bal > 0 ? round($bal, 2) : 0;
                                            }
                                        ?>
                                            <tr class="worker-pay-row <?= $paidToday > 0 ? 'table-success bg-opacity-25' : '' ?>"
                                                data-worker-id="<?= (int)$w['id'] ?>"
                                                data-worker-name="<?= clean($w['name']) ?>">
                                                <td>
                                                    <div class="fw-bold text-dark"><?= clean($w['name']) ?></div>
                                                    <div class="text-muted small print-col-hide" style="font-size: 0.72rem;"><?= clean($w['dept_name'] ?: $w['worker_type']) ?></div>
                                                </td>
                                                <td class="text-end font-monospace fw-semibold bal-cell <?= $bal > 0 ? 'text-danger' : ($bal < 0 ? 'text-info' : 'text-muted') ?>">
                                                    <?= number_format($bal, 0) ?>
                                                </td>
                                                <td class="text-end">
                                                    <input type="number" class="form-control form-control-sm text-end fw-bold pay-amt-inp sheet-input"
                                                           min="0" step="1" value="<?= $defaultPay > 0 ? (int)round($defaultPay) : '' ?>" placeholder="0">
                                                </td>
                                                <td class="text-end font-monospace fw-bold text-success paid-today-cell">
                                                    <?= $paidToday > 0 ? number_format($paidToday, 0) : '—' ?>
                                                    <?php if (!empty($w['last_voucher'])): ?>
                                                        <div class="text-muted fw-normal print-col-hide" style="font-size: 0.65rem;"><?= clean($w['last_voucher']) ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center print-col-hide">
                                                    <button type="button" class="btn btn-sm <?= $paidToday > 0 ? 'btn-outline-success' : 'btn-success' ?> py-0 px-3 fw-bold btn-pay-worker">
                                                        <?= $paidToday > 0 ? 'Pay +' : 'Pay' ?>
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot class="table-light fw-bold">
                                    <tr>
                                        <td>Total Kharcha (Labour)</td>
                                        <td class="text-end font-monospace text-danger" id="totDueBal">0</td>
                                        <td class="text-end font-monospace text-primary" id="totPlannedLabour">0</td>
                                        <td class="text-end font-monospace text-success" id="totPaidLabour">0</td>
                                        <td class="print-col-hide"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RIGHT COLUMN: THURSDAY EXPENSES + CASH RECONCILIATION -->
            <div class="col-12 col-lg-5 print-col-right">
                <!-- Thursday Expenses Card -->
                <div class="card-modern shadow-sm sheet-card mb-3">
                    <div class="card-modern-header py-2 px-3 bg-light d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-dark">Thursday Expenses</h6>
                        <span class="badge bg-warning-subtle text-warning-emphasis border" id="lblExpCount"><?= count($dayExpenses) ?> items</span>
                    </div>
                    <div class="card-modern-body p-2 no-print border-bottom bg-light">
                        <div class="row g-2 align-items-center">
                            <div class="col-6">
                                <input type="text" id="newExpName" class="form-control form-control-sm" placeholder="Expense name (e.g. Chai, Petrol)">
                            </div>
                            <div class="col-4">
                                <input type="number" id="newExpAmount" class="form-control form-control-sm text-end fw-bold" min="1" step="1" placeholder="Amount">
                            </div>
                            <div class="col-2 d-grid">
                                <button type="button" id="btnAddExp" class="btn btn-sm btn-primary fw-bold">Add</button>
                            </div>
                        </div>
                    </div>
                    <div class="card-modern-body p-0">
                        <table class="table table-sm table-bordered align-middle mb-0 sheet-table" style="font-size: 0.85rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Expense Name</th>
                                    <th class="text-end" style="width: 110px;">Amount</th>
                                    <th class="text-center print-col-hide" style="width: 48px;"></th>
                                </tr>
                            </thead>
                            <tbody id="expTbody">
                                <?php if (empty($dayExpenses)): ?>
                                    <tr id="expEmptyRow"><td colspan="3" class="text-center text-muted small py-3">No expenses added for this date.</td></tr>
                                <?php else: foreach ($dayExpenses as $ex): ?>
                                    <tr class="exp-row" data-exp-id="<?= (int)$ex['id'] ?>" data-amount="<?= (float)$ex['amount'] ?>">
                                        <td class="fw-semibold text-dark"><?= clean($ex['notes']) ?></td>
                                        <td class="text-end font-monospace fw-bold"><?= number_format((float)$ex['amount'], 0) ?></td>
                                        <td class="text-center print-col-hide">
                                            <button type="button" class="btn btn-xs btn-outline-danger py-0 px-1 btn-del-exp" title="Remove"><i class="bi bi-x-lg"></i></button>
                                        </td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                            <tfoot class="table-light fw-bold">
                                <tr>
                                    <td>Total Expenses</td>
                                    <td class="text-end font-monospace text-danger" id="totExpAmt">0</td>
                                    <td class="print-col-hide"></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <!-- Cash Reconciliation Summary (Exact match to client sheet) -->
                <div class="card-modern shadow-sm sheet-card">
                    <div class="card-modern-header py-2 px-3 bg-light">
                        <h6 class="fw-bold mb-0 text-dark">Cash Reconciliation</h6>
                    </div>
                    <div class="card-modern-body p-0">
                        <table class="table table-sm table-bordered align-middle mb-0 sheet-table" style="font-size: 0.9rem;">
                            <tbody>
                                <tr>
                                    <td class="fw-semibold">
                                        Cash Received for Payment
                                        <div class="small text-muted fw-normal" id="lblCashSourceNote" style="font-size: 0.72rem;"></div>
                                    </td>
                                    <td style="width: 150px;">
                                        <input type="number" id="cashReceivedInp" class="form-control form-control-sm text-end fw-bold sheet-input"
                                               min="0" step="100" value="<?= $cashReceived > 0 ? (int)round($cashReceived) : '' ?>" placeholder="Auto (Account)">
                                    </td>
                                </tr>
                                <tr>
                                    <td class="fw-semibold">Total Labour (Planned / Paid)</td>
                                    <td class="text-end font-monospace fw-bold" id="sumLabourLine">0 / 0</td>
                                </tr>
                                <tr>
                                    <td class="fw-semibold">Total Expenses</td>
                                    <td class="text-end font-monospace fw-bold text-danger" id="sumExpLine">0</td>
                                </tr>
                                <tr class="table-light">
                                    <td class="fw-bold">Cash In Hand (After Paid)</td>
                                    <td class="text-end font-monospace fw-bold fs-6 text-primary" id="sumCashInHand">0</td>
                                </tr>
                                <tr>
                                    <td class="fw-semibold">Enter Cash you have &gt;&gt;</td>
                                    <td>
                                        <input type="number" id="cashActualInp" class="form-control form-control-sm text-end fw-bold sheet-input"
                                               min="0" step="1" placeholder="0">
                                    </td>
                                </tr>
                                <tr id="cashStatusRow">
                                    <td class="fw-bold">Difference / Status</td>
                                    <td class="text-end font-monospace fw-bold" id="sumCashStatus">CLEAR</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const SHEET_DATE = <?= json_encode($sheetDate) ?>;
    const PAY_URL = `${window.BASE_URL}modules/payments/weekly_ajax.php`;
    const SELF_URL = `${window.BASE_URL}modules/payments/thursday_sheet.php?date=${encodeURIComponent(SHEET_DATE)}`;

    function showMsg(type, text) {
        const box = document.getElementById('sheetAlertBox');
        if (!box) return;
        box.innerHTML = `<div class="alert alert-${type} alert-dismissible fade show py-2 px-3 small mb-3 shadow-sm">
            ${text}
            <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
        </div>`;
    }

    function num(v) { return parseFloat(String(v || '0').replace(/,/g, '')) || 0; }
    function fmt(v) { return Math.round(v).toLocaleString('en-US'); }

    function recalcAll() {
        let totDue = 0, totPlan = 0, totPaid = 0, totExp = 0;
        document.querySelectorAll('tr.worker-pay-row').forEach(tr => {
            totDue += num(tr.querySelector('.bal-cell')?.textContent);
            totPlan += num(tr.querySelector('.pay-amt-inp')?.value);
            const pt = tr.querySelector('.paid-today-cell')?.childNodes[0]?.textContent || '';
            totPaid += num(pt);
        });
        document.querySelectorAll('tr.exp-row').forEach(tr => {
            totExp += num(tr.dataset.amount);
        });

        document.getElementById('totDueBal').textContent = fmt(totDue);
        document.getElementById('totPlannedLabour').textContent = fmt(totPlan);
        document.getElementById('totPaidLabour').textContent = fmt(totPaid);
        document.getElementById('totExpAmt').textContent = fmt(totExp);
        document.getElementById('lblExpCount').textContent = document.querySelectorAll('tr.exp-row').length + ' items';

        const accSel = document.getElementById('sheetAccountId');
        const selOpt = accSel?.options[accSel.selectedIndex];
        const accBal = selOpt && selOpt.value ? num(selOpt.dataset.balance) : 0;
        const cashRecRaw = document.getElementById('cashReceivedInp').value.trim();
        const useManualCash = (cashRecRaw !== '' && num(cashRecRaw) > 0);
        const cashRec = useManualCash ? num(cashRecRaw) : accBal;
        // When using selected account balance, backend already deducted paid amounts, so remaining IS account balance
        const cashInHand = useManualCash ? (cashRec - (totPaid + totExp)) : accBal;

        const srcNote = document.getElementById('lblCashSourceNote');
        if (srcNote) {
            srcNote.textContent = useManualCash
                ? 'Using entered Thursday cash'
                : (selOpt && selOpt.value ? `Using ${selOpt.dataset.name || 'Account'} live balance` : 'No cash account selected');
        }

        document.getElementById('sumLabourLine').textContent = `${fmt(totPlan)} / ${fmt(totPaid)}`;
        document.getElementById('sumExpLine').textContent = fmt(totExp);
        document.getElementById('sumCashInHand').textContent = fmt(cashInHand);

        function updateAccountBalanceBy(delta) {
            if (!selOpt || !selOpt.value) return;
            const nb = num(selOpt.dataset.balance) + delta;
            selOpt.dataset.balance = String(nb);
            selOpt.textContent = `${selOpt.dataset.name || 'Account'} (Rs. ${fmt(nb)})`;
        }
        window.__updateSheetAccBal = updateAccountBalanceBy;

        const actualVal = document.getElementById('cashActualInp').value;
        const statusCell = document.getElementById('sumCashStatus');
        const statusRow = document.getElementById('cashStatusRow');
        if (actualVal === '') {
            statusCell.textContent = cashInHand === 0 ? 'CLEAR' : (cashInHand > 0 ? `+${fmt(cashInHand)}` : fmt(cashInHand));
            statusRow.className = cashInHand === 0 ? 'table-success' : '';
        } else {
            const diff = num(actualVal) - cashInHand;
            statusCell.textContent = diff === 0 ? 'CLEAR (0)' : (diff > 0 ? `+${fmt(diff)} Extra` : `${fmt(diff)} Short`);
            statusRow.className = diff === 0 ? 'table-success' : 'table-danger';
        }
    }

    document.addEventListener('input', function(e) {
        if (e.target.matches('.pay-amt-inp, #cashReceivedInp, #cashActualInp')) {
            recalcAll();
        }
    });
    document.getElementById('sheetAccountId')?.addEventListener('change', recalcAll);

    // Save Draft Planned Labour Amounts (persisted per date)
    async function persistDraftPlan(silent = false) {
        const plan = {};
        document.querySelectorAll('tr.worker-pay-row').forEach(tr => {
            const wId = tr.dataset.workerId;
            const raw = tr.querySelector('.pay-amt-inp')?.value.trim() || '';
            plan[wId] = raw === '' ? 0 : num(raw);
        });
        const fd = new FormData();
        fd.append('sheet_action', 'save_draft_plan');
        fd.append('plan_json', JSON.stringify(plan));
        const res = await fetch(SELF_URL, { method: 'POST', body: fd });
        const data = await res.json();
        if (data.status !== 'success') throw new Error(data.message || 'Failed to save draft');
        const badge = document.getElementById('lblDraftSavedBadge');
        if (badge) {
            badge.classList.remove('d-none');
            badge.className = 'badge bg-info-subtle text-info-emphasis border ms-1 no-print';
            badge.textContent = 'Draft Saved';
        }
        if (!silent) {
            const totPlanTxt = document.getElementById('totPlannedLabour')?.textContent || '0';
            showMsg('success', `Draft saved! Planned Total Labour: <strong>Rs. ${totPlanTxt}</strong> (${SHEET_DATE}).`);
        }
    }

    document.getElementById('btnSaveDraftPlan')?.addEventListener('click', async function() {
        this.disabled = true;
        try {
            await persistDraftPlan(false);
        } catch (err) {
            showMsg('danger', err.message);
        } finally {
            this.disabled = false;
        }
    });

    // Save Cash Received per date
    let cashTimer = null;
    document.getElementById('cashReceivedInp')?.addEventListener('input', function() {
        clearTimeout(cashTimer);
        const val = this.value;
        cashTimer = setTimeout(() => {
            const fd = new FormData();
            fd.append('sheet_action', 'save_cash_received');
            fd.append('cash_received', val || '0');
            fetch(SELF_URL, { method: 'POST', body: fd });
        }, 400);
    });

    // 1-Click Pay Worker
    document.querySelectorAll('.btn-pay-worker').forEach(btn => {
        btn.addEventListener('click', async function() {
            const tr = this.closest('tr.worker-pay-row');
            const wId = tr.dataset.workerId;
            const wName = tr.dataset.workerName;
            const amt = num(tr.querySelector('.pay-amt-inp').value);
            if (amt <= 0) {
                showMsg('warning', `Enter amount > 0 for <strong>${wName}</strong> first.`);
                tr.querySelector('.pay-amt-inp').focus();
                return;
            }
            const accId = document.getElementById('sheetAccountId').value;
            this.disabled = true;
            try {
                const fd = new FormData();
                fd.append('action', 'pay_single');
                fd.append('worker_id', wId);
                fd.append('amount', amt);
                fd.append('payment_date', SHEET_DATE);
                fd.append('payment_method', 'Cash');
                if (accId) fd.append('account_id', accId);
                fd.append('notes', 'Thursday Payment Sheet');

                const res = await fetch(PAY_URL, { method: 'POST', body: fd });
                const data = await res.json();
                if (data.status !== 'success') throw new Error(data.message || 'Payment failed');

                const balCell = tr.querySelector('.bal-cell');
                const newBal = num(balCell.textContent) - amt;
                balCell.textContent = fmt(newBal);
                balCell.className = 'text-end font-monospace fw-semibold bal-cell ' + (newBal > 0 ? 'text-danger' : (newBal < 0 ? 'text-info' : 'text-muted'));

                const paidCell = tr.querySelector('.paid-today-cell');
                const oldPaid = num(paidCell.childNodes[0]?.textContent || '');
                paidCell.innerHTML = `${fmt(oldPaid + amt)}<div class="text-muted fw-normal print-col-hide" style="font-size:0.65rem;">${data.payment_number || ''}</div>`;

                tr.querySelector('.pay-amt-inp').value = newBal > 0 ? Math.round(newBal) : '';
                tr.classList.add('table-success', 'bg-opacity-25');
                this.className = 'btn btn-sm btn-outline-success py-0 px-3 fw-bold btn-pay-worker';
                this.textContent = 'Pay +';
                if (accId && window.__updateSheetAccBal) window.__updateSheetAccBal(-amt);
                recalcAll();
                persistDraftPlan(true).catch(() => {});
                showMsg('success', `Paid <strong>Rs. ${fmt(amt)}</strong> to <strong>${wName}</strong> (${data.payment_number || ''}).`);
            } catch (err) {
                showMsg('danger', err.message);
            } finally {
                this.disabled = false;
            }
        });
    });

    // Add Thursday Expense
    document.getElementById('btnAddExp')?.addEventListener('click', async function() {
        const nameInp = document.getElementById('newExpName');
        const amtInp = document.getElementById('newExpAmount');
        const name = nameInp.value.trim();
        const amt = num(amtInp.value);
        if (!name || amt <= 0) {
            showMsg('warning', 'Enter both expense name and amount.');
            return;
        }
        this.disabled = true;
        try {
            const fd = new FormData();
            fd.append('sheet_action', 'add_expense');
            fd.append('exp_name', name);
            fd.append('exp_amount', amt);
            fd.append('exp_date', SHEET_DATE);
            const accId = document.getElementById('sheetAccountId').value;
            if (accId) fd.append('account_id', accId);

            const res = await fetch(SELF_URL, { method: 'POST', body: fd });
            const data = await res.json();
            if (data.status !== 'success') throw new Error(data.message || 'Failed to add expense');

            document.getElementById('expEmptyRow')?.remove();
            const ex = data.expense;
            document.getElementById('expTbody').insertAdjacentHTML('beforeend', `
                <tr class="exp-row" data-exp-id="${ex.id}" data-amount="${ex.amount}">
                    <td class="fw-semibold text-dark">${name.replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]))}</td>
                    <td class="text-end font-monospace fw-bold">${fmt(ex.amount)}</td>
                    <td class="text-center print-col-hide">
                        <button type="button" class="btn btn-xs btn-outline-danger py-0 px-1 btn-del-exp" title="Remove"><i class="bi bi-x-lg"></i></button>
                    </td>
                </tr>`);
            nameInp.value = '';
            amtInp.value = '';
            nameInp.focus();
            if (accId && window.__updateSheetAccBal) window.__updateSheetAccBal(-amt);
            recalcAll();
        } catch (err) {
            showMsg('danger', err.message);
        } finally {
            this.disabled = false;
        }
    });

    // Delete Expense
    document.getElementById('expTbody')?.addEventListener('click', async function(e) {
        const btn = e.target.closest('.btn-del-exp');
        if (!btn) return;
        const tr = btn.closest('tr.exp-row');
        if (!confirm('Remove this expense?')) return;
        const fd = new FormData();
        fd.append('sheet_action', 'delete_expense');
        fd.append('exp_id', tr.dataset.expId);
        const res = await fetch(SELF_URL, { method: 'POST', body: fd });
        const data = await res.json();
        if (data.status === 'success') {
            const delAmt = num(tr.dataset.amount);
            tr.remove();
            if (!document.querySelector('tr.exp-row')) {
                document.getElementById('expTbody').innerHTML = `<tr id="expEmptyRow"><td colspan="3" class="text-center text-muted small py-3">No expenses added for this date.</td></tr>`;
            }
            if (window.__updateSheetAccBal && delAmt > 0) window.__updateSheetAccBal(delAmt);
            recalcAll();
        } else {
            showMsg('danger', data.message || 'Failed to delete expense');
        }
    });

    recalcAll();
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
