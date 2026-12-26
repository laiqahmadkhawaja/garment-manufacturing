<?php
/**
 * Garment Manufacturing ERP - Finished Goods Inventory Dashboard
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$pageTitle = 'Finished Goods Inventory';
$activeNav = 'finished_goods';
$db = get_db();
ensure_dispatch_variant_column($db);

// Handle Ready Stock / Lot Photo Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_stock_photo') {
    check_csrf();
    $lotId = (int)($_POST['lot_id'] ?? 0);
    if ($lotId > 0) {
        $curStmt = $db->prepare("SELECT sketch_image, lot_number FROM lots WHERE id = ?");
        $curStmt->execute([$lotId]);
        $curLot = $curStmt->fetch(PDO::FETCH_ASSOC);

        if ($curLot) {
            $sketchImagePath = $curLot['sketch_image'] ?? null;
            $updated = false;

            if (!empty($_POST['remove_sketch'])) {
                if (!empty($sketchImagePath) && file_exists(__DIR__ . '/../../' . $sketchImagePath)) {
                    @unlink(__DIR__ . '/../../' . $sketchImagePath);
                }
                $sketchImagePath = null;
                $updated = true;
            } elseif (isset($_FILES['sketch_image']) && $_FILES['sketch_image']['error'] === UPLOAD_ERR_OK) {
                $file = $_FILES['sketch_image'];
                $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
                $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                if (in_array($ext, $allowedExts, true)) {
                    $uploadDir = __DIR__ . '/../../uploads/lots';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0777, true);
                    }
                    $fileName = 'sketch_' . $lotId . '_' . time() . '.' . $ext;
                    if (move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $fileName)) {
                        if (!empty($sketchImagePath) && file_exists(__DIR__ . '/../../' . $sketchImagePath)) {
                            @unlink(__DIR__ . '/../../' . $sketchImagePath);
                        }
                        $sketchImagePath = 'uploads/lots/' . $fileName;
                        $updated = true;
                    }
                } else {
                    set_flash('danger', 'Invalid image format. Allowed: JPG, PNG, WEBP, GIF.');
                }
            }

            if ($updated) {
                $db->prepare("UPDATE lots SET sketch_image = ? WHERE id = ?")->execute([$sketchImagePath, $lotId]);
                log_audit('UPDATE_PHOTO', 'lots', $lotId, null, ['sketch_image' => $sketchImagePath]);
                redirect('modules/inventory/index.php', "Ready stock photo updated for LOT #{$curLot['lot_number']}!");
            }
        }
    }
}

// Filters
$prodFilter = (int)($_GET['product_id'] ?? 0);
$lotFilter = (int)($_GET['lot_id'] ?? 0);
$whFilter = (int)($_GET['warehouse_id'] ?? 0);

$sql = "SELECT fg.*, p.name AS product_name, p.code AS product_code, p.picture AS product_picture,
               d.design_number, c.name AS color_name, c.hex_code, s.name AS size_name, s.code AS size_code,
               l.lot_number, l.sketch_image, l.total_pieces AS lot_total_pieces,
               l.has_anatomy_variants, l.anatomy_breakdown,
               wh.name AS warehouse_name 
        FROM finished_goods_stock fg 
        JOIN products p ON fg.product_id = p.id 
        LEFT JOIN designs d ON fg.design_id = d.id 
        JOIN colors c ON fg.color_id = c.id 
        JOIN sizes s ON fg.size_id = s.id 
        JOIN lots l ON fg.lot_id = l.id 
        LEFT JOIN warehouses wh ON fg.warehouse_id = wh.id 
        WHERE COALESCE(l.is_deleted, 0) = 0";

$params = [];
if ($prodFilter > 0) {
    $sql .= " AND fg.product_id = ?";
    $params[] = $prodFilter;
}
if ($lotFilter > 0) {
    $sql .= " AND fg.lot_id = ?";
    $params[] = $lotFilter;
}
if ($whFilter > 0) {
    $sql .= " AND fg.warehouse_id = ?";
    $params[] = $whFilter;
}

$sql .= " ORDER BY p.name ASC, c.name ASC, s.sort_order ASC";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$stocks = $stmt->fetchAll();

$totalAvailable = 0;
$totalDispatched = 0;
$lotStockGroups = [];
foreach ($stocks as $s) {
    $avail = (int)$s['current_stock'];
    $disp  = (int)$s['dispatched_stock'];
    $totalAvailable += $avail;
    $totalDispatched += $disp;

    $lid = (int)$s['lot_id'];
    if (!isset($lotStockGroups[$lid])) {
        $ab = (!empty($s['has_anatomy_variants']) && !empty($s['anatomy_breakdown']))
            ? (json_decode((string)$s['anatomy_breakdown'], true) ?: [])
            : [];
        $lotStockGroups[$lid] = [
            'lot_id'          => $lid,
            'lot_number'      => $s['lot_number'],
            'product_name'    => $s['product_name'],
            'product_code'    => $s['product_code'],
            'design_number'   => $s['design_number'],
            'sketch_image'    => $s['sketch_image'],
            'product_picture' => $s['product_picture'],
            'lot_total'       => (int)($s['lot_total_pieces'] ?? 0),
            'has_anatomy'     => !empty($s['has_anatomy_variants']) && !empty($ab),
            'with_sleeves'    => (int)($ab['with_sleeves'] ?? $ab['sleeved'] ?? 0),
            'sleeveless'      => (int)($ab['sleeveless'] ?? 0),
            'current_stock'   => 0,
            'dispatched_stock'=> 0,
            'warehouses'      => [],
            'colors'          => [],
            'first_stock_id'  => (int)$s['id'],
        ];
    }
    $lotStockGroups[$lid]['current_stock'] += $avail;
    $lotStockGroups[$lid]['dispatched_stock'] += $disp;
    if (!empty($s['warehouse_name'])) {
        $lotStockGroups[$lid]['warehouses'][$s['warehouse_name']] = true;
    }
    $cKey = $s['color_name'];
    if (!isset($lotStockGroups[$lid]['colors'][$cKey])) {
        $lotStockGroups[$lid]['colors'][$cKey] = ['name' => $s['color_name'], 'hex' => $s['hex_code'], 'qty' => 0];
    }
    $lotStockGroups[$lid]['colors'][$cKey]['qty'] += $avail;
}

$dispatchedByLotVariant = [];
try {
    $dVarRows = $db->query("SELECT lot_id, COALESCE(variant_label, '') AS variant_label, SUM(quantity) AS qty FROM dispatch_items GROUP BY lot_id, COALESCE(variant_label, '')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($dVarRows as $dvr) {
        $b = classify_variant_bucket($dvr['variant_label']);
        if ($b === '') continue;
        $lid = (int)$dvr['lot_id'];
        if (!isset($dispatchedByLotVariant[$lid])) {
            $dispatchedByLotVariant[$lid] = ['sleeved' => 0, 'sleeveless' => 0];
        }
        $dispatchedByLotVariant[$lid][$b] += (int)$dvr['qty'];
    }
} catch (Throwable $e) {}

$products = $db->query("SELECT id, name FROM products ORDER BY name ASC")->fetchAll();
$warehouses = $db->query("SELECT id, name FROM warehouses ORDER BY name ASC")->fetchAll();
$lots = $db->query("SELECT id, lot_number FROM lots WHERE COALESCE(is_deleted, 0) = 0 ORDER BY id DESC")->fetchAll();

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>
    
    <div class="app-content">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-4">
            <div>
                <h4 class="fw-bold mb-1 text-dark">Finished Goods Inventory</h4>
                <p class="text-muted small mb-0">Variant-wise stock traceable to originating production batch, color and size</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= BASE_URL ?>modules/inventory/ledger.php" class="btn btn-outline-secondary btn-sm d-flex align-items-center gap-1">
                    <i class="bi bi-clock-history"></i>
                    <span>Stock Movement Ledger</span>
                </a>
                <a href="<?= BASE_URL ?>modules/inventory/transfer.php" class="btn btn-outline-primary btn-sm d-flex align-items-center gap-1 shadow-sm">
                    <i class="bi bi-arrow-left-right"></i>
                    <span>Transfer Stock</span>
                </a>
                <a href="<?= BASE_URL ?>modules/dispatch/create.php" class="btn btn-primary btn-sm d-flex align-items-center gap-1 shadow-sm">
                    <i class="bi bi-truck me-1"></i>
                    <span>Create Customer Dispatch</span>
                </a>
            </div>
        </div>

        <!-- Metrics Row -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-md-3">
                <div class="p-3 bg-white border rounded-3 shadow-sm">
                    <div class="text-muted small text-uppercase fw-semibold">Available Ready Stock</div>
                    <div class="fs-3 fw-bold text-success"><?= number_format($totalAvailable) ?> <span class="fs-6 fw-normal text-muted">pcs</span></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-3 bg-white border rounded-3 shadow-sm">
                    <div class="text-muted small text-uppercase fw-semibold">Dispatched Goods</div>
                    <div class="fs-3 fw-bold text-dark"><?= number_format($totalDispatched) ?> <span class="fs-6 fw-normal text-muted">pcs</span></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-3 bg-white border rounded-3 shadow-sm">
                    <div class="text-muted small text-uppercase fw-semibold">Active Product Lines</div>
                    <div class="fs-3 fw-bold text-primary"><?= count($products) ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="p-3 bg-white border rounded-3 shadow-sm">
                    <div class="text-muted small text-uppercase fw-semibold">Warehouse Locations</div>
                    <div class="fs-3 fw-bold text-secondary"><?= count($warehouses) ?></div>
                </div>
            </div>
        </div>

        <!-- Filter Card -->
        <div class="card-modern mb-4">
            <div class="card-modern-body py-3">
                <form method="GET" action="" class="row g-2 align-items-center">
                    <div class="col-12 col-md-3">
                        <select name="product_id" class="form-select form-select-sm">
                            <option value="">-- All Products --</option>
                            <?php foreach ($products as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= $prodFilter === $p['id'] ? 'selected' : '' ?>><?= clean($p['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <select name="lot_id" class="form-select form-select-sm">
                            <option value="">-- All Lots --</option>
                            <?php foreach ($lots as $l): ?>
                                <option value="<?= $l['id'] ?>" <?= $lotFilter === $l['id'] ? 'selected' : '' ?>>LOT #<?= clean($l['lot_number']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <select name="warehouse_id" class="form-select form-select-sm">
                            <option value="">-- All Warehouses --</option>
                            <?php foreach ($warehouses as $wh): ?>
                                <option value="<?= $wh['id'] ?>" <?= $whFilter === $wh['id'] ? 'selected' : '' ?>><?= clean($wh['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-3 d-flex gap-2">
                        <button type="submit" class="btn btn-sm btn-secondary w-100">Filter Stock</button>
                        <a href="<?= BASE_URL ?>modules/inventory/index.php" class="btn btn-sm btn-outline-secondary">Reset</a>
                    </div>
                </form>
            </div>
        </div>

        <!-- View Switcher Tabs: Lot-Wise Ready Stock vs Color & Size Matrix -->
        <ul class="nav nav-pills mb-3 gap-2" id="fgStockTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active fw-bold" id="tabLotSummaryBtn" data-bs-toggle="pill" data-bs-target="#paneLotSummary" type="button" role="tab">
                    <i class="bi bi-layers-fill me-1"></i> Lot-Wise Ready Stock (<?= count($lotStockGroups) ?> Lots)
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link fw-semibold" id="tabColorMatrixBtn" data-bs-toggle="pill" data-bs-target="#paneColorMatrix" type="button" role="tab">
                    <i class="bi bi-palette-fill me-1"></i> Color &amp; Size Breakdown (<?= count($stocks) ?> Items)
                </button>
            </li>
        </ul>

        <div class="tab-content">
            <!-- TAB 1: LOT-WISE READY STOCK SUMMARY (Shows Bazo vs Sendo breakdown per lot) -->
            <div class="tab-pane fade show active" id="paneLotSummary" role="tabpanel">
                <div class="card-modern mb-4">
                    <div class="card-modern-header">
                        <h6 class="fw-bold mb-0 text-dark">Lot-Wise Ready Stock Summary (<?= count($lotStockGroups) ?> Lots)</h6>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th style="width: 64px;" class="text-center">Photo</th>
                                        <th>Lot # &amp; Design</th>
                                        <th>Product &amp; Ready Variants (Bazo / Sendo)</th>
                                        <th>Colors Breakdown</th>
                                        <th>Warehouse</th>
                                        <th class="text-end">Available Stock</th>
                                        <th class="text-end">Est. Cost / Pc</th>
                                        <th class="text-end">Dispatched</th>
                                        <th class="text-end">Quick Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($lotStockGroups)): ?>
                                        <tr><td colspan="9" class="text-center py-4 text-muted">No finished goods in stock. Once lots are packed, ready stock appears here automatically.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($lotStockGroups as $lg):
                                            $imgRel = !empty($lg['sketch_image']) ? $lg['sketch_image'] : ($lg['product_picture'] ?? '');
                                            $hasImg = !empty($imgRel) && file_exists(__DIR__ . '/../../' . $imgRel);
                                            $avail = $lg['current_stock'];
                                            $slvReady = 0;
                                            $sandoReady = 0;
                                            $vCosts = calculate_lot_variant_unit_costs($db, (int)$lg['lot_id']);
                                            if ($lg['has_anatomy'] && ($lg['with_sleeves'] > 0 || $lg['sleeveless'] > 0)) {
                                                $lid = (int)$lg['lot_id'];
                                                $splitInv = split_remaining_anatomy_stock(
                                                    $avail,
                                                    $lg['with_sleeves'],
                                                    $lg['sleeveless'],
                                                    $lg['lot_total'],
                                                    $dispatchedByLotVariant[$lid]['sleeved'] ?? 0,
                                                    $dispatchedByLotVariant[$lid]['sleeveless'] ?? 0
                                                );
                                                $slvReady = $splitInv['with_sleeves'];
                                                $sandoReady = $splitInv['sleeveless'];
                                            }
                                        ?>
                                            <tr>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-link p-0 border-0 btn-update-stock-photo"
                                                            data-lot-id="<?= $lg['lot_id'] ?>"
                                                            data-lot-num="<?= clean($lg['lot_number']) ?>"
                                                            data-prod-name="<?= clean($lg['product_name']) ?>"
                                                            data-img="<?= $hasImg ? BASE_URL . clean($imgRel) : '' ?>"
                                                            data-has-sketch="<?= !empty($lg['sketch_image']) ? '1' : '0' ?>"
                                                            title="Click to upload / update ready stock photo">
                                                        <?php if ($hasImg): ?>
                                                            <img src="<?= BASE_URL . clean($imgRel) ?>" alt="Garment" class="rounded border shadow-xs" style="width: 48px; height: 48px; object-fit: cover;">
                                                        <?php else: ?>
                                                            <span class="d-inline-flex align-items-center justify-content-center rounded border bg-light text-muted" style="width: 48px; height: 48px;">
                                                                <i class="bi bi-camera fs-5"></i>
                                                            </span>
                                                        <?php endif; ?>
                                                    </button>
                                                </td>
                                                <td>
                                                    <a href="<?= BASE_URL ?>modules/lots/view.php?id=<?= $lg['lot_id'] ?>" class="fw-bold text-primary text-decoration-none fs-6">
                                                        LOT #<?= clean($lg['lot_number']) ?>
                                                    </a>
                                                    <div class="text-muted small">
                                                        <?= $lg['design_number'] ? 'Design: #' . clean($lg['design_number']) : '—' ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="fw-bold text-dark"><?= clean($lg['product_name']) ?></div>
                                                    <?php if ($lg['has_anatomy'] && ($slvReady > 0 || $sandoReady > 0)): ?>
                                                        <div class="d-flex flex-wrap gap-1 mt-1">
                                                            <?php if ($slvReady > 0): ?>
                                                                <a href="<?= BASE_URL ?>modules/dispatch/create.php?lot_id=<?= $lg['lot_id'] ?>&variant=sleeved"
                                                                   class="badge bg-primary-subtle text-primary border border-primary-subtle text-decoration-none"
                                                                   title="Click to dispatch With Sleeves (Bazo)">
                                                                    <i class="bi bi-truck me-1"></i>With Sleeves (Bazo): <strong><?= number_format($slvReady) ?> pcs</strong>
                                                                </a>
                                                            <?php endif; ?>
                                                            <?php if ($sandoReady > 0): ?>
                                                                <a href="<?= BASE_URL ?>modules/dispatch/create.php?lot_id=<?= $lg['lot_id'] ?>&variant=sleeveless"
                                                                   class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle text-decoration-none"
                                                                   title="Click to dispatch Sleeveless (Sendo)">
                                                                    <i class="bi bi-truck me-1"></i>Sleeveless (Sendo): <strong><?= number_format($sandoReady) ?> pcs</strong>
                                                                </a>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php else: ?>
                                                        <div class="text-muted small"><?= clean($lg['product_code']) ?> · <strong><?= number_format($avail) ?> pcs</strong></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div class="d-flex flex-wrap gap-1">
                                                        <?php foreach ($lg['colors'] as $cInfo): ?>
                                                            <span class="badge bg-light text-dark border fw-normal">
                                                                <span class="d-inline-block rounded-circle border me-1" style="width: 8px; height: 8px; background-color: <?= clean($cInfo['hex']) ?>;"></span>
                                                                <?= clean($cInfo['name']) ?>: <strong><?= number_format($cInfo['qty']) ?></strong>
                                                            </span>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </td>
                                                <td class="small text-muted"><?= clean(implode(', ', array_keys($lg['warehouses'])) ?: 'Main') ?></td>
                                                <td class="text-end fw-bold fs-6 text-success"><?= number_format($avail) ?> pcs</td>
                                                <td class="text-end">
                                                    <?php if (!empty($vCosts['has_anatomy'])): ?>
                                                        <div class="small fw-bold text-primary">Bazo: <?= format_currency($vCosts['bazo_cost_per_pc']) ?></div>
                                                        <div class="small fw-bold text-warning-emphasis">Sendo: <?= format_currency($vCosts['sando_cost_per_pc']) ?></div>
                                                    <?php else: ?>
                                                        <span class="fw-bold text-dark"><?= format_currency($vCosts['avg_cost_per_pc']) ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end text-muted fw-semibold"><?= number_format($lg['dispatched_stock']) ?> pcs</td>
                                                <td class="text-end">
                                                    <div class="btn-group">
                                                        <button type="button" class="btn btn-sm btn-outline-info py-1 px-2 btn-update-stock-photo"
                                                                data-lot-id="<?= $lg['lot_id'] ?>"
                                                                data-lot-num="<?= clean($lg['lot_number']) ?>"
                                                                data-prod-name="<?= clean($lg['product_name']) ?>"
                                                                data-img="<?= $hasImg ? BASE_URL . clean($imgRel) : '' ?>"
                                                                data-has-sketch="<?= !empty($lg['sketch_image']) ? '1' : '0' ?>"
                                                                title="Update Ready Stock Photo">
                                                            <i class="bi bi-camera"></i>
                                                        </button>
                                                        <a href="<?= BASE_URL ?>modules/inventory/transfer.php?stock_id=<?= $lg['first_stock_id'] ?>" class="btn btn-sm btn-outline-secondary py-1 px-2" title="Transfer Stock">
                                                            <i class="bi bi-arrow-left-right"></i>
                                                        </a>
                                                        <a href="<?= BASE_URL ?>modules/dispatch/create.php?lot_id=<?= $lg['lot_id'] ?>" class="btn btn-sm btn-outline-primary py-1 px-2" title="Create Dispatch">
                                                            <i class="bi bi-truck me-1"></i> Dispatch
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

            <!-- TAB 2: COLOR & SIZE BREAKDOWN MATRIX -->
            <div class="tab-pane fade" id="paneColorMatrix" role="tabpanel">
                <div class="card-modern">
            <div class="card-modern-header">
                <h6 class="fw-bold mb-0 text-dark">Finished Products Inventory Matrix (<?= count($stocks) ?> Items)</h6>
            </div>
            <div class="card-modern-body p-0">
                <div class="table-responsive">
                    <table class="table table-modern align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width: 64px;" class="text-center">Photo</th>
                                <th>Product Name</th>
                                <th>Design #</th>
                                <th>Color</th>
                                <th>Size</th>
                                <th>Originating Batch</th>
                                <th>Warehouse Location</th>
                                <th class="text-end">Available Stock</th>
                                <th class="text-end">Dispatched</th>
                                <th class="text-end">Quick Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($stocks)): ?>
                                <tr><td colspan="10" class="text-center py-4 text-muted">No finished goods in stock. Once lots are packed, finished stock appears here automatically.</td></tr>
                            <?php else: ?>
                                <?php foreach ($stocks as $s):
                                    $imgRel = !empty($s['sketch_image']) ? $s['sketch_image'] : ($s['product_picture'] ?? '');
                                    $hasImg = !empty($imgRel) && file_exists(__DIR__ . '/../../' . $imgRel);
                                ?>
                                    <tr>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-link p-0 border-0 btn-update-stock-photo"
                                                    data-lot-id="<?= (int)$s['lot_id'] ?>"
                                                    data-lot-num="<?= clean($s['lot_number']) ?>"
                                                    data-prod-name="<?= clean($s['product_name']) ?>"
                                                    data-img="<?= $hasImg ? BASE_URL . clean($imgRel) : '' ?>"
                                                    data-has-sketch="<?= !empty($s['sketch_image']) ? '1' : '0' ?>"
                                                    title="Click to upload / update ready stock photo">
                                                <?php if ($hasImg): ?>
                                                    <img src="<?= BASE_URL . clean($imgRel) ?>" alt="Garment" class="rounded border shadow-xs" style="width: 44px; height: 44px; object-fit: cover;">
                                                <?php else: ?>
                                                    <span class="d-inline-flex align-items-center justify-content-center rounded border bg-light text-muted" style="width: 44px; height: 44px;">
                                                        <i class="bi bi-camera fs-6"></i>
                                                    </span>
                                                <?php endif; ?>
                                            </button>
                                        </td>
                                        <td>
                                            <span class="fw-bold text-dark"><?= clean($s['product_name']) ?></span>
                                            <div class="text-muted small"><?= clean($s['product_code']) ?></div>
                                        </td>
                                        <td>
                                            <?= $s['design_number'] ? '<span class="fw-semibold text-primary">#' . clean($s['design_number']) . '</span>' : '<span class="text-muted">-</span>' ?>
                                        </td>
                                        <td>
                                            <span class="d-inline-block rounded-circle border me-1 align-middle" style="width: 14px; height: 14px; background-color: <?= clean($s['hex_code']) ?>;"></span>
                                            <?= clean($s['color_name']) ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-light text-dark border"><?= clean($s['size_name']) ?> (<?= clean($s['size_code']) ?>)</span>
                                        </td>
                                        <td>
                                            <a href="<?= BASE_URL ?>modules/lots/view.php?id=<?= $s['lot_id'] ?>" class="fw-semibold text-decoration-none">
                                                LOT #<?= clean($s['lot_number']) ?>
                                            </a>
                                        </td>
                                        <td><?= clean($s['warehouse_name']) ?></td>
                                        <td class="text-end fw-bold fs-6 text-success">
                                            <?= number_format($s['current_stock']) ?> pcs
                                        </td>
                                        <td class="text-end text-muted fw-semibold">
                                            <?= number_format($s['dispatched_stock']) ?> pcs
                                        </td>
                                        <td class="text-end">
                                            <div class="btn-group">
                                                <button type="button" class="btn btn-sm btn-outline-info py-1 px-2 btn-update-stock-photo"
                                                        data-lot-id="<?= (int)$s['lot_id'] ?>"
                                                        data-lot-num="<?= clean($s['lot_number']) ?>"
                                                        data-prod-name="<?= clean($s['product_name']) ?>"
                                                        data-img="<?= $hasImg ? BASE_URL . clean($imgRel) : '' ?>"
                                                        data-has-sketch="<?= !empty($s['sketch_image']) ? '1' : '0' ?>"
                                                        title="Update Ready Stock Photo">
                                                    <i class="bi bi-camera"></i>
                                                </button>
                                                <a href="<?= BASE_URL ?>modules/inventory/transfer.php?stock_id=<?= $s['id'] ?>" class="btn btn-sm btn-outline-secondary py-1 px-2" title="Transfer to Another Warehouse">
                                                    <i class="bi bi-arrow-left-right"></i>
                                                </a>
                                                <a href="<?= BASE_URL ?>modules/dispatch/create.php?lot_id=<?= $s['lot_id'] ?>" class="btn btn-sm btn-outline-primary py-1 px-2" title="Create Dispatch">
                                                    <i class="bi bi-truck me-1"></i> Dispatch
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
            </div> <!-- end paneColorMatrix -->
        </div> <!-- end tab-content -->

    </div>

<!-- UPDATE READY STOCK PHOTO MODAL -->
<div class="modal fade" id="updateStockPhotoModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-primary text-white py-2 px-3">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-camera-fill me-2"></i> Update Ready Stock Picture</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="" enctype="multipart/form-data">
                <input type="hidden" name="action" value="update_stock_photo">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="lot_id" id="sp_lot_id" value="">
                <div class="modal-body p-3">
                    <div class="small text-muted mb-3" id="sp_context"></div>
                    <div id="sp_preview_wrap" class="text-center mb-3 d-none">
                        <img id="sp_preview_img" src="" alt="Preview" class="rounded border shadow-sm" style="max-height: 180px; max-width: 100%; object-fit: contain;">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Select New Finished Garment Photo *</label>
                        <input type="file" name="sketch_image" id="sp_file_input" class="form-control form-control-sm" accept="image/*">
                    </div>
                    <div class="form-check mt-2 d-none" id="sp_remove_wrap">
                        <input class="form-check-input" type="checkbox" name="remove_sketch" id="sp_remove_chk" value="1">
                        <label class="form-check-label small text-danger fw-semibold" for="sp_remove_chk">Remove current photo</label>
                    </div>
                </div>
                <div class="modal-footer bg-light py-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-bold px-3"><i class="bi bi-upload me-1"></i> Save Photo</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const modalEl = document.getElementById('updateStockPhotoModal');
    const modal = modalEl && window.bootstrap ? new bootstrap.Modal(modalEl) : null;
    const lotInp = document.getElementById('sp_lot_id');
    const ctxEl = document.getElementById('sp_context');
    const prevWrap = document.getElementById('sp_preview_wrap');
    const prevImg = document.getElementById('sp_preview_img');
    const fileInp = document.getElementById('sp_file_input');
    const remWrap = document.getElementById('sp_remove_wrap');
    const remChk = document.getElementById('sp_remove_chk');

    document.querySelectorAll('.btn-update-stock-photo').forEach(btn => {
        btn.addEventListener('click', function() {
            lotInp.value = this.dataset.lotId || '';
            ctxEl.innerHTML = `Updating photo for <strong class="text-primary">LOT #${this.dataset.lotNum}</strong> — ${this.dataset.prodName}`;
            if (fileInp) fileInp.value = '';
            if (remChk) remChk.checked = false;
            if (this.dataset.img) {
                prevImg.src = this.dataset.img;
                prevWrap.classList.remove('d-none');
            } else {
                prevImg.src = '';
                prevWrap.classList.add('d-none');
            }
            if (remWrap) remWrap.classList.toggle('d-none', this.dataset.hasSketch !== '1');
            if (modal) modal.show();
        });
    });

    fileInp?.addEventListener('change', function() {
        const f = this.files && this.files[0];
        if (f) {
            prevImg.src = URL.createObjectURL(f);
            prevWrap.classList.remove('d-none');
        }
    });
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
