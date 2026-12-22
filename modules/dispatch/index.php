<?php
/**
 * Garment Manufacturing ERP - Customer Dispatches List
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$pageTitle = 'Customer Dispatches';
$activeNav = 'dispatch';
$db = get_db();
ensure_dispatch_variant_column($db);

// Filters
$custId = (int)($_GET['customer_id'] ?? 0);

$sql = "SELECT d.*, c.name AS customer_name, c.city, wh.name AS warehouse_name,
               (SELECT COUNT(*) FROM dispatch_items WHERE dispatch_id = d.id) AS items_count 
        FROM dispatches d 
        JOIN customers c ON d.customer_id = c.id 
        JOIN warehouses wh ON d.warehouse_id = wh.id 
        WHERE 1=1";

$params = [];
if ($custId > 0) {
    $sql .= " AND d.customer_id = ?";
    $params[] = $custId;
}

$sql .= " ORDER BY d.id DESC";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$dispatches = $stmt->fetchAll();

// Fetch itemized product + variant breakdown per dispatch
$dispItemsMap = [];
if (!empty($dispatches)) {
    $dIds = array_map(static function ($r) { return (int)$r['id']; }, $dispatches);
    $ph = implode(',', array_fill(0, count($dIds), '?'));
    $diStmt = $db->prepare("SELECT di.dispatch_id, l.lot_number, p.name AS product_name,
                                   COALESCE(di.variant_label, '') AS variant_label, SUM(di.quantity) AS qty
                            FROM dispatch_items di
                            JOIN lots l ON di.lot_id = l.id
                            JOIN products p ON di.product_id = p.id
                            WHERE di.dispatch_id IN ($ph)
                            GROUP BY di.dispatch_id, di.lot_id, di.product_id, COALESCE(di.variant_label, '')
                            ORDER BY MIN(di.id) ASC");
    $diStmt->execute($dIds);
    foreach ($diStmt->fetchAll(PDO::FETCH_ASSOC) as $diRow) {
        $dispItemsMap[(int)$diRow['dispatch_id']][] = $diRow;
    }
}

$customers = $db->query("SELECT id, name FROM customers WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>
    
    <div class="app-content">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-4">
            <div>
                <h4 class="fw-bold mb-1 text-dark">Customer Dispatches & Delivery Challans</h4>
                <p class="text-muted small mb-0">Finished stock shipments to parties, delivery notes and vehicle records</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= BASE_URL ?>modules/dispatch/returns.php" class="btn btn-outline-warning btn-sm d-flex align-items-center gap-1">
                    <i class="bi bi-arrow-return-left"></i>
                    <span>Customer Returns</span>
                </a>
                <a href="<?= BASE_URL ?>modules/dispatch/create.php" class="btn btn-primary btn-sm d-flex align-items-center gap-1 shadow-sm">
                    <i class="bi bi-truck me-1"></i>
                    <span>New Dispatch</span>
                </a>
            </div>
        </div>

        <!-- Dispatches Table -->
        <div class="card-modern">
            <div class="card-modern-header d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-dark">Dispatched Shipments (<?= count($dispatches) ?>)</h6>
            </div>
            <div class="card-modern-body p-0">
                <div class="table-responsive">
                    <table class="table table-modern align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Dispatch #</th>
                                <th>Challan #</th>
                                <th>Date</th>
                                <th>Customer / Party</th>
                                <th>Items &amp; Variants</th>
                                <th>Warehouse Source</th>
                                <th>Transport / Vehicle</th>
                                <th class="text-center">Total Pieces</th>
                                <th class="text-end">Value & Payment</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($dispatches)): ?>
                                <tr><td colspan="10" class="text-center py-4 text-muted">No customer dispatches recorded yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($dispatches as $d): ?>
                                    <tr>
                                        <td class="fw-bold text-primary"><?= clean($d['dispatch_number']) ?></td>
                                        <td>
                                            <span class="badge bg-light text-dark border fw-bold"><?= clean($d['challan_no']) ?></span>
                                        </td>
                                        <td><?= format_date($d['dispatch_date']) ?></td>
                                        <td>
                                            <span class="fw-semibold text-dark"><?= clean($d['customer_name']) ?></span>
                                            <div class="text-muted small"><?= clean($d['city'] ?: 'Store') ?></div>
                                        </td>
                                        <td>
                                            <?php $dItems = $dispItemsMap[(int)$d['id']] ?? []; ?>
                                            <?php if (!empty($dItems)): ?>
                                                <div class="d-flex flex-column gap-1">
                                                    <?php foreach ($dItems as $dit): ?>
                                                        <div class="small">
                                                            <span class="badge bg-primary-subtle text-primary border">LOT #<?= clean($dit['lot_number']) ?></span>
                                                            <span class="fw-semibold text-dark"><?= clean($dit['product_name']) ?></span>
                                                            <?php if (!empty($dit['variant_label'])): ?>
                                                                <span class="badge bg-info-subtle text-info-emphasis border"><?= clean($dit['variant_label']) ?></span>
                                                            <?php endif; ?>
                                                            <span class="text-muted fw-bold">(<?= number_format((int)$dit['qty']) ?>)</span>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted small">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= clean($d['warehouse_name']) ?></td>
                                        <td><?= clean($d['vehicle_details'] ?: '-') ?></td>
                                        <td class="text-center fw-bold text-success fs-6"><?= number_format($d['total_pieces']) ?> pcs</td>
                                        <td class="text-end">
                                            <div class="fw-bold text-dark"><?= format_currency($d['total_value']) ?></div>
                                            <?php
                                            $pStat = $d['payment_status'] ?? 'Credit';
                                            $paidAmt = (float)($d['paid_amount'] ?? 0);
                                            $balAmt = (float)($d['balance_amount'] ?? $d['total_value']);
                                            ?>
                                            <?php if ($pStat === 'Paid'): ?>
                                                <span class="badge bg-success-subtle text-success border">
                                                    <i class="bi bi-check-circle-fill me-1"></i>Full Paid
                                                </span>
                                            <?php elseif ($pStat === 'Partial'): ?>
                                                <span class="badge bg-warning-subtle text-warning-emphasis border" title="Paid: Rs. <?= number_format($paidAmt, 2) ?> | Due: Rs. <?= number_format($balAmt, 2) ?>">
                                                    <i class="bi bi-pie-chart-fill me-1"></i>Partial (<?= format_currency($paidAmt) ?>)
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-danger-subtle text-danger border">
                                                    <i class="bi bi-clock-history me-1"></i>Credit
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <div class="btn-group">
                                                <a href="<?= BASE_URL ?>modules/dispatch/challan.php?id=<?= $d['id'] ?>" target="_blank" class="btn btn-sm btn-outline-primary py-1 px-2" title="Print Delivery Challan">
                                                    <i class="bi bi-printer me-1"></i> Challan
                                                </a>
                                                <a href="<?= BASE_URL ?>modules/dispatch/returns.php?dispatch_id=<?= $d['id'] ?>" class="btn btn-sm btn-outline-warning py-1 px-2" title="Process Return">
                                                    <i class="bi bi-arrow-return-left"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
