<?php
/**
 * Garment Manufacturing ERP - Printable Customer Delivery Challan
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$dispatchId = (int)($_GET['id'] ?? 0);
$db = get_db();
ensure_dispatch_variant_column($db);

$stmt = $db->prepare("SELECT d.*, c.name AS customer_name, c.code AS customer_code, c.contact_person, c.phone, c.address, c.city,
                             wh.name AS warehouse_name, u.full_name AS issuer_name 
                      FROM dispatches d 
                      JOIN customers c ON d.customer_id = c.id 
                      JOIN warehouses wh ON d.warehouse_id = wh.id 
                      LEFT JOIN users u ON d.created_by = u.id 
                      WHERE d.id = ?");
$stmt->execute([$dispatchId]);
$dispatch = $stmt->fetch();

if (!$dispatch) {
    die("Dispatch not found.");
}

$itemsStmt = $db->prepare("SELECT di.*, p.name AS product_name, p.code AS product_code, d.design_number,
                                  c.name AS color_name, s.name AS size_name, s.code AS size_code, l.lot_number 
                           FROM dispatch_items di 
                           JOIN products p ON di.product_id = p.id 
                           LEFT JOIN designs d ON di.design_id = d.id 
                           JOIN colors c ON di.color_id = c.id 
                           JOIN sizes s ON di.size_id = s.id 
                           JOIN lots l ON di.lot_id = l.id 
                           WHERE di.dispatch_id = ?");
$itemsStmt->execute([$dispatchId]);
$rawItems = $itemsStmt->fetchAll();

// Group dispatch items by Lot + Product + Design + Size + Variant + Rate (no color-by-color splitting on Gate Pass / Delivery Note)
$groupedItemsMap = [];
foreach ($rawItems as $ri) {
    $vLabel = trim((string)($ri['variant_label'] ?? ''));
    $gk = (int)$ri['lot_id'] . '|' . (int)$ri['product_id'] . '|' . (int)($ri['design_id'] ?? 0) . '|' . (int)$ri['size_id'] . '|' . $vLabel . '|' . number_format((float)$ri['unit_rate'], 2, '.', '');
    if (!isset($groupedItemsMap[$gk])) {
        $groupedItemsMap[$gk] = [
            'product_name'  => $ri['product_name'],
            'variant_label' => $vLabel,
            'design_number' => $ri['design_number'],
            'lot_number'    => $ri['lot_number'],
            'size_name'     => $ri['size_name'],
            'size_code'     => $ri['size_code'],
            'unit_rate'     => (float)$ri['unit_rate'],
            'quantity'      => 0,
            'total_amount'  => 0.0,
        ];
    }
    $groupedItemsMap[$gk]['quantity'] += (int)$ri['quantity'];
    $groupedItemsMap[$gk]['total_amount'] += (float)$ri['total_amount'];
}
$items = array_values($groupedItemsMap);

$companyName = get_setting('company_name', 'Ali Garment Manufacturing Ltd.');
$companyAddress = get_setting('company_address', 'Industrial Area, Karachi / Faisalabad, Pakistan');
$companyPhone = get_setting('company_phone', '+92 300 1234567');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Delivery Challan & Gate Pass - <?= clean($dispatch['challan_no']) ?></title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/bootstrap-icons.css">
    <style>
        body { background: #fff !important; color: #000; font-size: 13px; }
        .challan-box { border: 2px solid #000; padding: 25px; max-width: 850px; margin: 0 auto; }
        .table-bordered th, .table-bordered td { border: 1px solid #000 !important; }
        @media print {
            .no-print { display: none !important; }
            .challan-box { border: 2px solid #000; }
        }
    </style>
</head>
<body class="p-4">
    <div class="no-print d-flex justify-content-between align-items-center mb-4 p-3 bg-light border rounded" style="max-width: 850px; margin: 0 auto;">
        <div>
            <h5 class="mb-0 fw-bold">Customer Delivery Challan & Gate Pass (Delivery Challan & Gate Pass)</h5>
            <small class="text-muted">Outward multi-lot stock movement & gate clearance documentation</small>
        </div>
        <div class="d-flex gap-2">
            <button type="button" onclick="window.print()" class="btn btn-primary fw-bold"><i class="bi bi-printer me-1"></i> Print Challan & Gate Pass</button>
            <button type="button" onclick="closePrintView('<?= BASE_URL ?>modules/dispatch/index.php')" class="btn btn-outline-secondary">
                <i class="bi bi-x-circle me-1"></i> Close
            </button>
        </div>
    </div>

    <div class="challan-box">
        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center border-bottom pb-3 mb-3">
            <div>
                <h3 class="fw-bold mb-0 text-uppercase"><?= clean($companyName) ?></h3>
                <div class="small text-muted"><?= clean($companyAddress) ?> · Tel: <?= clean($companyPhone) ?></div>
            </div>
            <div class="text-end">
                <div class="badge bg-dark text-white fs-6 px-3 py-2 mb-1">DELIVERY CHALLAN & GATE PASS</div>
                <div class="small text-muted fw-bold">(Delivery Challan & Gate Pass)</div>
                <div class="fw-bold fs-6 mt-1 text-primary"><?= clean($dispatch['challan_no']) ?></div>
                <div class="small text-muted">Dispatch #: <?= clean($dispatch['dispatch_number']) ?></div>
                <div class="small text-dark fw-semibold">Date: <?= format_date($dispatch['dispatch_date']) ?></div>
            </div>
        </div>

        <!-- Customer & Dispatch Info Table -->
        <table class="table table-bordered mb-4">
            <tbody>
                <tr>
                    <th class="bg-light" style="width: 20%;">Delivered To:</th>
                    <td style="width: 40%;" class="fw-bold fs-6">
                        <?= clean($dispatch['customer_name']) ?>
                        <div class="small text-muted fw-normal"><?= clean($dispatch['address'] ?: 'City Market') ?>, <?= clean($dispatch['city']) ?></div>
                        <div class="small text-muted fw-normal">Attn: <?= clean($dispatch['contact_person'] ?: 'Store Manager') ?> · Tel: <?= clean($dispatch['phone']) ?></div>
                    </td>
                    <th class="bg-light" style="width: 15%;">Transport & Gate:</th>
                    <td style="width: 25%;">
                        <div class="fw-semibold"><?= clean($dispatch['vehicle_details'] ?: 'Direct Factory Pickup') ?></div>
                        <div class="small text-muted">From: <?= clean($dispatch['warehouse_name']) ?></div>
                    </td>
                </tr>
                <?php if ($dispatch['notes']): ?>
                <tr>
                    <th class="bg-light">Special Notes / Gate Instructions:</th>
                    <td colspan="3"><?= clean($dispatch['notes']) ?></td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <!-- Itemized Products Table -->
        <h6 class="fw-bold text-uppercase border-bottom pb-1 mb-2">Dispatched Garment Quantities</h6>
        <table class="table table-bordered align-middle text-center mb-4">
            <thead>
                <tr class="bg-light">
                    <th style="width: 35px;">#</th>
                    <th style="width: 90px;">Qty</th>
                    <th class="text-start">Item</th>
                    <th style="width: 120px;">Size</th>
                    <th style="width: 100px;">Design #</th>
                    <th style="width: 100px;">Lot #</th>
                    <th class="text-end" style="width: 100px;">Unit Rate</th>
                    <th class="text-end" style="width: 120px;">Total Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $idx => $it): ?>
                    <tr>
                        <td><?= $idx + 1 ?></td>
                        <td class="fw-bold fs-6 text-dark"><?= number_format($it['quantity']) ?> pcs</td>
                        <td class="text-start fw-semibold text-dark">
                            <?= clean($it['product_name']) ?>
                            <?php if (!empty($it['variant_label'])): ?>
                                <span class="badge bg-light text-dark border ms-1"><?= clean($it['variant_label']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= clean($it['size_name']) ?> (<?= clean($it['size_code']) ?>)</td>
                        <td class="fw-semibold"><?= $it['design_number'] ? clean($it['design_number']) : 'Std' ?></td>
                        <td class="fw-bold text-primary"><?= clean($it['lot_number']) ?></td>
                        <td class="text-end">Rs. <?= number_format($it['unit_rate'], 2) ?></td>
                        <td class="text-end fw-bold">Rs. <?= number_format($it['total_amount'], 2) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="bg-light fw-bold">
                    <td class="text-end">Total:</td>
                    <td class="fs-6 text-success"><?= number_format($dispatch['total_pieces']) ?> pcs</td>
                    <td colspan="5" class="text-end">Total Value:</td>
                    <td class="text-end fs-6 text-primary">Rs. <?= number_format($dispatch['total_value'], 2) ?></td>
                </tr>
                <?php 
                $pStat = $dispatch['payment_status'] ?? 'Credit';
                $paid = (float)($dispatch['paid_amount'] ?? 0);
                $bal = (float)($dispatch['balance_amount'] ?? 0);
                $badgeClass = ($pStat === 'Paid') ? 'bg-success text-white' : (($pStat === 'Partial') ? 'bg-warning text-dark' : 'bg-danger text-white');
                $urduStatus = ($pStat === 'Paid') ? 'FULL PAID' : (($pStat === 'Partial') ? 'PARTIAL PAID' : 'UNPAID / CREDIT');
                ?>
                <tr class="bg-white">
                    <td colspan="4" class="text-start py-2">
                        <div class="small fw-bold text-dark mb-1">Billing &amp; Settlement Status:</div>
                        <span class="badge <?= $badgeClass ?> fs-6 px-2 py-1">
                            <i class="bi <?= $pStat === 'Paid' ? 'bi-check-circle-fill' : ($pStat === 'Partial' ? 'bi-pie-chart-fill' : 'bi-clock-history') ?> me-1"></i>
                            <?= $urduStatus ?>
                        </span>
                        <div class="small text-muted mt-1">
                            via <?= clean($dispatch['payment_method'] ?? 'Cash') ?>
                            <?= !empty($dispatch['payment_reference']) ? ' · Ref: ' . clean($dispatch['payment_reference']) : '' ?>
                        </div>
                    </td>
                    <td colspan="2" class="text-end py-2">
                        <div class="small text-muted">Amount Received:</div>
                        <div class="fs-6 fw-bold text-success">Rs. <?= number_format($paid, 2) ?></div>
                    </td>
                    <td colspan="2" class="text-end py-2">
                        <div class="small text-muted">Balance Due:</div>
                        <div class="fs-6 fw-bold <?= $bal > 0 ? 'text-danger' : 'text-success' ?>">Rs. <?= number_format($bal, 2) ?></div>
                    </td>
                </tr>
            </tfoot>
        </table>

        <div class="p-2 border bg-light small mb-4">
            <strong>Goods Condition Warranty & Gate Clearance:</strong> All goods dispatched in inspected quality condition. In case of discrepancies, notify factory management within 48 hours.
        </div>

        <!-- Signature Section -->
        <div class="row pt-5 mt-4 border-top text-center">
            <div class="col-3">
                <div class="border-top border-dark pt-1 fw-bold">Prepared / Dispatched By</div>
                <div class="small text-muted" style="font-size: 11px;">(Prepared by Signature)</div>
            </div>
            <div class="col-3">
                <div class="border-top border-dark pt-1 fw-bold">Security / Gate Officer</div>
                <div class="small text-muted" style="font-size: 11px;">(Gate Pass Clearance)</div>
            </div>
            <div class="col-3">
                <div class="border-top border-dark pt-1 fw-bold">Driver / Transport Sign</div>
                <div class="small text-muted" style="font-size: 11px;">(Driver / Carrier Signature)</div>
            </div>
            <div class="col-3">
                <div class="border-top border-dark pt-1 fw-bold">Receiver / Party Stamp & Sign</div>
                <div class="small text-muted" style="font-size: 11px;">(Customer Stamp & Signature)</div>
            </div>
        </div>
    </div>

    <script>
    function closePrintView(fallbackUrl) {
        window.close();
        setTimeout(function() {
            if (!window.closed) {
                window.location.href = fallbackUrl;
            }
        }, 150);
    }
    </script>
</body>
</html>
