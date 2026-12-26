<?php
/**
 * Garment Manufacturing ERP - Raw Materials Stock & Registration
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$pageTitle = 'Raw Materials Stock';
$activeNav = 'raw_materials';
$db = get_db();

// Handle Form Submissions: Create Material
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_material') {
    $code = trim($_POST['code'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $category = trim($_POST['category'] ?? 'Yarn');
    $colorId = !empty($_POST['color_id']) ? (int)$_POST['color_id'] : null;
    $unitId = (int)($_POST['unit_id'] ?? 1);
    $minStock = (float)($_POST['min_stock'] ?? 10.00);
    $openingStock = (float)($_POST['opening_stock'] ?? 0.00);
    $costPrice = (float)($_POST['cost_price'] ?? 0.00);
    $supplierId = !empty($_POST['supplier_id']) ? (int)$_POST['supplier_id'] : null;
    $location = trim($_POST['storage_location'] ?? '');

    if (empty($code) || empty($name)) {
        set_flash('danger', 'Material code and name are required.');
    } else {
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("INSERT INTO materials 
                (code, name, category, color_id, unit_id, min_stock, opening_stock, cost_price, current_stock, supplier_id, storage_location, is_active) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
            $stmt->execute([
                $code,
                $name,
                $category,
                $colorId,
                $unitId,
                $minStock,
                $openingStock,
                $costPrice,
                $openingStock, // initial current stock
                $supplierId,
                $location
            ]);
            $matId = (int)$db->lastInsertId();

            // If linked to a yarn color with opening stock, also sync color's yarn_stock_kg
            if ($openingStock > 0 && $colorId > 0) {
                $db->prepare("UPDATE colors SET yarn_stock_kg = yarn_stock_kg + ? WHERE id = ?")->execute([$openingStock, $colorId]);
            }

            // Record initial opening stock in inventory transactions
            if ($openingStock > 0) {
                $whId = get_default_warehouse_id('raw');
                $tx = $db->prepare("INSERT INTO inventory_transactions 
                    (transaction_date, item_type, material_id, color_id, warehouse_id, transaction_type, quantity_in, unit_cost, reference_type, remarks, created_by) 
                    VALUES (CURRENT_DATE(), 'Material', ?, ?, ?, 'Purchase', ?, ?, 'OPENING_STOCK', 'Initial opening stock', ?)");
                $tx->execute([$matId, $colorId, $whId, $openingStock, $costPrice, $_SESSION['user_id'] ?? null]);
            }

            log_audit('CREATE_MATERIAL', 'materials', $matId, null, ['code' => $code, 'name' => $name, 'color_id' => $colorId]);
            $db->commit();
            redirect('modules/raw_materials/index.php', "Material '$name' added successfully!");
        } catch (Exception $e) {
            $db->rollBack();
            set_flash('danger', 'Error adding material: ' . $e->getMessage());
        }
    }
}

// Handle Form Submissions: Update Material (including Unit, Color, Price, Stock)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_material') {
    check_csrf();
    $matId = (int)($_POST['material_id'] ?? 0);
    $code = strtoupper(trim((string)($_POST['code'] ?? '')));
    $name = trim((string)($_POST['name'] ?? ''));
    $category = trim((string)($_POST['category'] ?? 'Yarn'));
    $colorId = !empty($_POST['color_id']) ? (int)$_POST['color_id'] : null;
    $unitId = (int)($_POST['unit_id'] ?? 1);
    $minStock = max(0, (float)($_POST['min_stock'] ?? 10.00));
    $currentStock = max(0, (float)($_POST['current_stock'] ?? 0.00));
    $costPrice = max(0, (float)($_POST['cost_price'] ?? 0.00));
    $supplierId = !empty($_POST['supplier_id']) ? (int)$_POST['supplier_id'] : null;
    $location = trim((string)($_POST['storage_location'] ?? ''));

    if ($matId <= 0 || $code === '' || $name === '') {
        set_flash('danger', 'Material ID, code and name are required.');
    } else {
        $chkDup = $db->prepare("SELECT id FROM materials WHERE UPPER(TRIM(code)) = UPPER(?) AND id != ? LIMIT 1");
        $chkDup->execute([$code, $matId]);
        if ($chkDup->fetch()) {
            set_flash('danger', "Material code '$code' already exists on another item.");
        } else {
            try {
                $oldStmt = $db->prepare("SELECT * FROM materials WHERE id = ?");
                $oldStmt->execute([$matId]);
                $oldRow = $oldStmt->fetch(PDO::FETCH_ASSOC);

                if (!$oldRow) {
                    set_flash('danger', 'Material record not found.');
                } else {
                    $upStmt = $db->prepare("UPDATE materials
                        SET code = ?, name = ?, category = ?, color_id = ?, unit_id = ?,
                            min_stock = ?, current_stock = ?, cost_price = ?, supplier_id = ?, storage_location = ?
                        WHERE id = ?");
                    $upStmt->execute([
                        $code, $name, $category, $colorId, $unitId,
                        $minStock, $currentStock, $costPrice, $supplierId, $location, $matId
                    ]);
                    log_audit('UPDATE_MATERIAL', 'materials', $matId, $oldRow, [
                        'code' => $code,
                        'name' => $name,
                        'category' => $category,
                        'color_id' => $colorId,
                        'unit_id' => $unitId,
                        'current_stock' => $currentStock,
                        'cost_price' => $costPrice,
                    ]);
                    redirect('modules/raw_materials/index.php', "Material '$name' updated successfully!");
                }
            } catch (Throwable $e) {
                set_flash('danger', 'Error updating material: ' . $e->getMessage());
            }
        }
    }
}

// Filters
$categoryFilter = trim($_GET['category'] ?? '');
$filterLow = ($_GET['filter'] ?? '') === 'low_stock';

$sql = "SELECT m.*, u.code AS unit_code, u.name AS unit_name, s.name AS supplier_name,
        c.name AS color_name, c.color_code, c.hex_code, c.yarn_stock_kg
        FROM materials m 
        JOIN units u ON m.unit_id = u.id 
        LEFT JOIN suppliers s ON m.supplier_id = s.id 
        LEFT JOIN colors c ON m.color_id = c.id
        WHERE m.is_active = 1";

$params = [];
if (!empty($categoryFilter)) {
    $sql .= " AND m.category = ?";
    $params[] = $categoryFilter;
}
if ($filterLow) {
    $sql .= " AND m.current_stock <= m.min_stock";
}

$sql .= " ORDER BY m.category ASC, m.name ASC";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$materials = $stmt->fetchAll();

$units = $db->query("SELECT * FROM units ORDER BY name ASC")->fetchAll();
$suppliers = $db->query("SELECT id, name FROM suppliers WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
$allColors = $db->query("SELECT * FROM colors ORDER BY yarn_stock_kg DESC, name ASC")->fetchAll();
$categories = ['Yarn', 'Fabric', 'Thread', 'Buttons', 'Zips', 'Labels', 'Packaging Material', 'Accessories', 'Chemicals'];

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>
    
    <div class="app-content">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-4">
            <div>
                <h4 class="fw-bold mb-1 text-dark">Raw Materials Inventory</h4>
                <p class="text-muted small mb-0">Fabric, yarns, accessories stock levels, purchase costs & minimum stock alerts</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= BASE_URL ?>modules/raw_materials/purchases.php" class="btn btn-outline-primary btn-sm d-flex align-items-center gap-1">
                    <i class="bi bi-cart-plus"></i>
                    <span>Purchase Stock</span>
                </a>
                <a href="<?= BASE_URL ?>modules/raw_materials/issues.php" class="btn btn-primary btn-sm d-flex align-items-center gap-1 shadow-sm">
                    <i class="bi bi-box-arrow-right"></i>
                    <span>Issue to Lot</span>
                </a>
            </div>
        </div>

        <!-- Add Material Inline Form -->
        <div class="card-modern mb-4">
            <div class="card-modern-header">
                <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-plus-circle me-1 text-primary"></i> Register New Raw Material</h6>
            </div>
            <div class="card-modern-body">
                <form method="POST" action="">
                    <input type="hidden" name="action" value="create_material">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">

                    <div class="row g-3">
                        <div class="col-12 col-md-2">
                            <label class="form-label">Material Code *</label>
                            <input type="text" name="code" class="form-control text-uppercase" placeholder="MAT-YARN-02" required>
                        </div>
                        <div class="col-12 col-md-3">
                            <label class="form-label">Material Name *</label>
                            <input type="text" name="name" class="form-control" placeholder="e.g. 100% Cotton Combed Yarn" required>
                        </div>
                        <div class="col-12 col-md-2">
                            <label class="form-label">Category</label>
                            <select name="category" id="matCategory" class="form-select">
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= $cat ?>"><?= $cat ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-3">
                            <label class="form-label">Linked Color (Yarn Color)</label>
                            <select name="color_id" id="matColorId" class="form-select">
                                <option value="">-- Generic / No Color Linked --</option>
                                <?php foreach ($allColors as $c): ?>
                                    <option value="<?= $c['id'] ?>">
                                        [<?= clean($c['color_code'] ?: '-') ?>] <?= clean($c['name']) ?> (<?= (float)$c['yarn_stock_kg'] ?> KG)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-2">
                            <label class="form-label">Stock Unit *</label>
                            <select name="unit_id" class="form-select" required>
                                <?php foreach ($units as $u): ?>
                                    <option value="<?= $u['id'] ?>"><?= clean($u['name']) ?> (<?= clean($u['code']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12 col-md-3">
                            <label class="form-label">Supplier</label>
                            <select name="supplier_id" class="form-select">
                                <option value="">-- Direct Market / None --</option>
                                <?php foreach ($suppliers as $s): ?>
                                    <option value="<?= $s['id'] ?>"><?= clean($s['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label">Opening Stock</label>
                            <input type="number" name="opening_stock" class="form-control" step="0.01" value="0.00">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label">Min Stock Alert</label>
                            <input type="number" name="min_stock" class="form-control" step="0.01" value="10.00">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label">Cost Price (Rs.)</label>
                            <input type="number" name="cost_price" class="form-control" step="0.01" value="0.00">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label">Storage Location / Rack</label>
                            <input type="text" name="storage_location" class="form-control" placeholder="Rack Y-3, Shelf 2">
                        </div>
                        <div class="col-12 d-flex justify-content-end">
                            <button type="submit" class="btn btn-primary px-5 fw-semibold shadow-sm">Save Material</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Materials Table -->
        <div class="card-modern">
            <div class="card-modern-header d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-dark">Raw Materials Catalog (<?= count($materials) ?>)</h6>
                <div class="d-flex gap-2">
                    <?php if ($filterLow): ?>
                        <a href="<?= BASE_URL ?>modules/raw_materials/index.php" class="btn btn-sm btn-outline-secondary">Show All Stock</a>
                    <?php else: ?>
                        <a href="<?= BASE_URL ?>modules/raw_materials/index.php?filter=low_stock" class="btn btn-sm btn-outline-danger">
                            <span class="pulse-indicator me-1"></span> Filter Low Stock
                        </a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-modern-body p-0">
                <div class="table-responsive">
                    <table class="table table-modern align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Material Name</th>
                                <th>Category</th>
                                <th class="text-end">Current Stock</th>
                                <th class="text-end">Min Stock</th>
                                <th class="text-end">Unit Cost</th>
                                <th class="text-end">Total Valuation</th>
                                <th>Supplier / Rack</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($materials)): ?>
                                <tr><td colspan="9" class="text-center py-4 text-muted">No materials found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($materials as $m): 
                                    $curr = (float)$m['current_stock'];
                                    $min = (float)$m['min_stock'];
                                    $cost = (float)$m['cost_price'];
                                    $val = $curr * $cost;
                                    $isLow = ($curr <= $min);
                                ?>
                                    <tr class="<?= $isLow ? 'table-warning bg-opacity-25' : '' ?>">
                                        <td class="fw-bold text-primary"><?= clean($m['code']) ?></td>
                                        <td>
                                            <div class="fw-semibold text-dark"><?= clean($m['name']) ?></div>
                                            <div class="text-muted small">Unit: <?= clean($m['unit_name']) ?></div>
                                            <?php if (!empty($m['color_name'])): ?>
                                                <div class="mt-1 d-flex align-items-center gap-1">
                                                    <span class="d-inline-block rounded-circle border shadow-xs" style="width: 12px; height: 12px; background-color: <?= clean($m['hex_code'] ?: '#ccc') ?>;"></span>
                                                    <span class="badge bg-light text-dark border small fw-normal">
                                                        [<?= clean($m['color_code'] ?: '-') ?>] <?= clean($m['color_name']) ?> (<?= (float)$m['yarn_stock_kg'] ?> KG)
                                                    </span>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td><span class="badge bg-light text-dark border"><?= clean($m['category']) ?></span></td>
                                        <td class="text-end fw-bold fs-6 <?= $isLow ? 'text-danger' : 'text-success' ?>">
                                            <?php if ($isLow): ?><span class="pulse-indicator me-1"></span><?php endif; ?>
                                            <?= number_format($curr, 2) ?> <?= clean($m['unit_code']) ?>
                                        </td>
                                        <td class="text-end text-muted"><?= number_format($min, 2) ?> <?= clean($m['unit_code']) ?></td>
                                        <td class="text-end">Rs. <?= number_format($cost, 2) ?></td>
                                        <td class="text-end fw-bold text-dark"><?= format_currency($val) ?></td>
                                        <td>
                                            <div class="small fw-semibold"><?= clean($m['supplier_name'] ?: 'Local') ?></div>
                                            <div class="text-muted small"><?= clean($m['storage_location'] ?: '-') ?></div>
                                        </td>
                                        <td class="text-end">
                                            <div class="btn-group btn-group-sm">
                                                <button type="button"
                                                        class="btn btn-outline-secondary py-1 px-2 btn-edit-material"
                                                        data-id="<?= $m['id'] ?>"
                                                        data-code="<?= clean($m['code']) ?>"
                                                        data-name="<?= clean($m['name']) ?>"
                                                        data-category="<?= clean($m['category']) ?>"
                                                        data-color-id="<?= (int)($m['color_id'] ?? 0) ?>"
                                                        data-unit-id="<?= (int)$m['unit_id'] ?>"
                                                        data-supplier-id="<?= (int)($m['supplier_id'] ?? 0) ?>"
                                                        data-current-stock="<?= (float)$m['current_stock'] ?>"
                                                        data-min-stock="<?= (float)$m['min_stock'] ?>"
                                                        data-cost-price="<?= (float)$m['cost_price'] ?>"
                                                        data-location="<?= clean($m['storage_location'] ?? '') ?>"
                                                        title="Edit Material (Name, Unit, Color, Stock, Price)">
                                                    <i class="bi bi-pencil"></i> Edit
                                                </button>
                                                <a href="<?= BASE_URL ?>modules/raw_materials/purchases.php?material_id=<?= $m['id'] ?><?= !empty($m['color_id']) ? '&color_id=' . $m['color_id'] : '' ?>" 
                                                   class="btn btn-outline-success py-1 px-2" title="Purchase Stock">
                                                    <i class="bi bi-cart-plus"></i> Buy
                                                </a>
                                                <a href="<?= BASE_URL ?>modules/raw_materials/issues.php?material_id=<?= $m['id'] ?>" 
                                                   class="btn btn-outline-primary py-1 px-2" title="Issue to Production Lot">
                                                    <i class="bi bi-box-arrow-right"></i> Issue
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

<!-- Edit Raw Material Modal -->
<div class="modal fade" id="editMaterialModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_material">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="material_id" id="edit_mat_id">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-dark"><i class="bi bi-pencil-square text-primary me-2"></i>Edit Raw Material &amp; Unit</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12 col-md-4">
                            <label class="form-label small fw-semibold">Material Code *</label>
                            <input type="text" name="code" id="edit_mat_code" class="form-control text-uppercase fw-bold" required>
                        </div>
                        <div class="col-12 col-md-5">
                            <label class="form-label small fw-semibold">Material Name *</label>
                            <input type="text" name="name" id="edit_mat_name" class="form-control fw-bold" required>
                        </div>
                        <div class="col-12 col-md-3">
                            <label class="form-label small fw-semibold">Category</label>
                            <select name="category" id="edit_mat_category" class="form-select">
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= $cat ?>"><?= $cat ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12 col-md-4">
                            <label class="form-label small fw-semibold">Stock Unit *</label>
                            <select name="unit_id" id="edit_mat_unit_id" class="form-select fw-semibold" required>
                                <?php foreach ($units as $u): ?>
                                    <option value="<?= $u['id'] ?>"><?= clean($u['name']) ?> (<?= clean($u['code']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label small fw-semibold">Linked Color (Yarn Color)</label>
                            <select name="color_id" id="edit_mat_color_id" class="form-select">
                                <option value="">-- Generic / No Color Linked --</option>
                                <?php foreach ($allColors as $c): ?>
                                    <option value="<?= $c['id'] ?>">
                                        [<?= clean($c['color_code'] ?: '-') ?>] <?= clean($c['name']) ?> (<?= (float)$c['yarn_stock_kg'] ?> KG)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label small fw-semibold">Supplier</label>
                            <select name="supplier_id" id="edit_mat_supplier_id" class="form-select">
                                <option value="">-- Direct Market / None --</option>
                                <?php foreach ($suppliers as $s): ?>
                                    <option value="<?= $s['id'] ?>"><?= clean($s['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-semibold">Current Stock</label>
                            <input type="number" name="current_stock" id="edit_mat_current_stock" class="form-control fw-bold" step="0.01" min="0" required>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-semibold">Min Stock Alert</label>
                            <input type="number" name="min_stock" id="edit_mat_min_stock" class="form-control" step="0.01" min="0">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-semibold">Cost Price (Rs.)</label>
                            <input type="number" name="cost_price" id="edit_mat_cost_price" class="form-control" step="0.01" min="0">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-semibold">Storage Location / Rack</label>
                            <input type="text" name="storage_location" id="edit_mat_location" class="form-control" placeholder="e.g. Rack Y-3">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary fw-bold">
                        <i class="bi bi-check2-circle me-1"></i> Update Material
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('click', function(e) {
    const btn = e.target.closest('.btn-edit-material');
    if (!btn) return;
    document.getElementById('edit_mat_id').value = btn.getAttribute('data-id') || '';
    document.getElementById('edit_mat_code').value = btn.getAttribute('data-code') || '';
    document.getElementById('edit_mat_name').value = btn.getAttribute('data-name') || '';
    document.getElementById('edit_mat_category').value = btn.getAttribute('data-category') || 'Yarn';
    document.getElementById('edit_mat_unit_id').value = btn.getAttribute('data-unit-id') || '1';
    const colId = btn.getAttribute('data-color-id') || '';
    document.getElementById('edit_mat_color_id').value = (colId && colId !== '0') ? colId : '';
    const supId = btn.getAttribute('data-supplier-id') || '';
    document.getElementById('edit_mat_supplier_id').value = (supId && supId !== '0') ? supId : '';
    document.getElementById('edit_mat_current_stock').value = btn.getAttribute('data-current-stock') || '0';
    document.getElementById('edit_mat_min_stock').value = btn.getAttribute('data-min-stock') || '0';
    document.getElementById('edit_mat_cost_price').value = btn.getAttribute('data-cost-price') || '0';
    document.getElementById('edit_mat_location').value = btn.getAttribute('data-location') || '';

    const modalEl = document.getElementById('editMaterialModal');
    if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
