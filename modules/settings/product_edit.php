<?php
/**
 * Garment Manufacturing ERP - Edit Product & Garment Pattern Elements
 * Manage product specifications and structural pattern elements (Front, Back, Sleeves, Pockets, Collar, etc.)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$pageTitle = 'Edit Product & Pattern Elements';
$activeNav = 'settings_prod';
$db = get_db();

$productId = (int)($_GET['id'] ?? $_POST['product_id'] ?? 0);

if ($productId <= 0) {
    redirect('modules/settings/products.php', 'Invalid product ID provided.', 'danger');
}

// Fetch product
$stmt = $db->prepare("SELECT p.*, c.name AS category_name, wt.name AS template_name 
                      FROM products p 
                      LEFT JOIN product_categories c ON p.category_id = c.id 
                      LEFT JOIN workflow_templates wt ON p.default_workflow_template_id = wt.id 
                      WHERE p.id = ?");
$stmt->execute([$productId]);
$product = $stmt->fetch();

if (!$product) {
    redirect('modules/settings/products.php', 'Product record not found.', 'danger');
}

// Handle Duplicate Product Submission from Edit Page
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'duplicate_product') {
    check_csrf();
    $newName = trim((string)($_POST['name'] ?? ''));
    $newCode = trim((string)($_POST['code'] ?? ''));
    $copyRecipe = !empty($_POST['copy_recipe']);
    try {
        $dup = duplicate_product_with_details($db, $productId, $newName, $newCode, $copyRecipe);
        redirect("modules/settings/product_edit.php?id={$dup['id']}", "Duplicated as '{$dup['name']}' ({$dup['code']}) with {$dup['elements_count']} elements. Ab ismein changes kar ke Save kar dein!");
    } catch (Throwable $e) {
        $error = 'Failed to duplicate product: ' . $e->getMessage();
    }
}

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_product') {
    check_csrf();

    $code = trim($_POST['code'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $categoryId = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
    $productType = trim($_POST['product_type'] ?? 'Coat');
    $desc = trim($_POST['description'] ?? '');
    $templateId = !empty($_POST['default_workflow_template_id']) ? (int)$_POST['default_workflow_template_id'] : null;
    $isActive = isset($_POST['is_active']) ? 1 : 0;

    $elemNames = $_POST['element_name'] ?? [];
    $elemQtys = $_POST['element_qty'] ?? [];
    $elemPiecesPerPalla = $_POST['pieces_per_palla'] ?? [];
    $elemPallasPerGarment = $_POST['pallas_per_garment'] ?? [];
    $elemRatePerPalla = $_POST['rate_per_palla'] ?? [];
    $elemSams = $_POST['element_sam'] ?? [];
    $elemPressDivs = $_POST['press_divisor'] ?? [];
    $elemNotes = $_POST['element_notes'] ?? [];

    if (empty($code) || empty($name)) {
        $error = 'Product code and name are required.';
    } else {
        try {
            $db->beginTransaction();

            // 1. Update Product Master
            $uStmt = $db->prepare("UPDATE products SET code = ?, name = ?, category_id = ?, product_type = ?, description = ?, default_workflow_template_id = ?, is_active = ? WHERE id = ?");
            $uStmt->execute([$code, $name, $categoryId, $productType, $desc, $templateId, $isActive, $productId]);

            // 2. Synchronize Product Elements cleanly without breaking foreign keys on existing lots
            $existingStmt = $db->prepare("SELECT id, element_name FROM product_elements WHERE product_id = ? ORDER BY sort_order ASC, id ASC");
            $existingStmt->execute([$productId]);
            $existingByName = [];
            $existingRows = $existingStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($existingRows as $er) {
                $key = strtolower(trim($er['element_name']));
                if ($key !== '' && !isset($existingByName[$key])) {
                    $existingByName[$key] = (int)$er['id'];
                }
            }

            $updElem = $db->prepare("UPDATE product_elements
                SET element_name = ?, quantity = ?, multiplier = ?, pieces_per_palla = ?, pallas_per_garment = ?, rate_per_palla = ?, default_sam_minutes = ?, press_divisor = ?, notes = ?, sort_order = ?
                WHERE id = ? AND product_id = ?");
            $insElem = $db->prepare("INSERT INTO product_elements 
                (product_id, element_name, quantity, multiplier, pieces_per_palla, pallas_per_garment, rate_per_palla, default_sam_minutes, press_divisor, notes, sort_order) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $savedCount = 0;
            $keptIds = [];
            $catalogSyncItems = [];
            if (is_array($elemNames) && !empty($elemNames)) {
                $sort = 1;
                foreach ($elemNames as $idx => $eName) {
                    $eName = trim($eName);
                    if ($eName === '') continue;
                    $q = max(0, (float)($elemQtys[$idx] ?? 1.0));
                    $ppp = max(0.01, (float)($elemPiecesPerPalla[$idx] ?? 1.0));
                    $ppg = isset($elemPallasPerGarment[$idx]) && $elemPallasPerGarment[$idx] !== '' ? max(0, (float)$elemPallasPerGarment[$idx]) : ($ppp > 0 ? round($q / $ppp, 4) : $q);
                    $rpp = max(0, (float)($elemRatePerPalla[$idx] ?? 0.00));
                    $sam = max(0, (float)($elemSams[$idx] ?? 0.00));
                    $rawDiv = isset($elemPressDivs[$idx]) ? trim((string)$elemPressDivs[$idx]) : '';
                    $pressDiv = ($rawDiv !== '') ? max(0, (float)$rawDiv) : null;
                    $notes = trim($elemNotes[$idx] ?? '');

                    $key = strtolower($eName);
                    if (isset($existingByName[$key]) && !in_array($existingByName[$key], $keptIds, true)) {
                        $elId = $existingByName[$key];
                        $updElem->execute([$eName, $q, $q, $ppp, $ppg, $rpp, $sam, $pressDiv, $notes, $sort++, $elId, $productId]);
                        $keptIds[] = $elId;
                    } else {
                        $insElem->execute([$productId, $eName, $q, $q, $ppp, $ppg, $rpp, $sam, $pressDiv, $notes, $sort++]);
                        $keptIds[] = (int)$db->lastInsertId();
                    }

                    $catalogSyncItems[] = [
                        'name' => $eName,
                        'qty' => $q,
                        'ppp' => $ppp,
                        'rpp' => $rpp,
                        'sam' => $sam,
                        'press_divisor' => $pressDiv,
                        'notes' => $notes,
                    ];
                    $savedCount++;
                }
            }

            // Safely detach/remove only elements removed from the product
            $detachLoe = $db->prepare("UPDATE lot_operator_element_entries SET element_id = NULL, custom_element_name = COALESCE(NULLIF(custom_element_name, ''), ?) WHERE element_id = ?");
            $delWer = $db->prepare("DELETE FROM worker_element_rates WHERE element_id = ?");
            $delElem = $db->prepare("DELETE FROM product_elements WHERE id = ? AND product_id = ?");
            foreach ($existingRows as $er) {
                $erId = (int)$er['id'];
                if (!in_array($erId, $keptIds, true)) {
                    $detachLoe->execute([$er['element_name'], $erId]);
                    $delWer->execute([$erId]);
                    $delElem->execute([$erId, $productId]);
                }
            }

            if ($db->inTransaction()) {
                $db->commit();
            }
            sync_garment_element_catalog_items($db, $catalogSyncItems);
            log_audit('UPDATE', 'products', $productId, null, ['name' => $name, 'code' => $code, 'elements_count' => $savedCount]);
            redirect('modules/settings/products.php', "Product '$name' updated successfully with $savedCount pattern elements!");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            $error = 'Failed to update product: ' . $e->getMessage();
        }
    }
}

// Fetch categories and workflow templates
$categories = $db->query("SELECT * FROM product_categories WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
$templates = $db->query("SELECT * FROM workflow_templates WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

// Fetch current elements
$eStmt = $db->prepare("SELECT * FROM product_elements WHERE product_id = ? ORDER BY sort_order ASC, id ASC");
$eStmt->execute([$productId]);
$elements = $eStmt->fetchAll();

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>
    
    <div class="app-content">
        <!-- Breadcrumb & Top Bar -->
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-4">
            <div>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-1 small">
                        <li class="breadcrumb-item"><a href="<?= BASE_URL ?>modules/settings/products.php" class="text-decoration-none">Products</a></li>
                        <li class="breadcrumb-item active" aria-current="page">Edit <?= clean($product['name']) ?></li>
                    </ol>
                </nav>
                <h4 class="fw-bold mb-1 text-dark">
                    <i class="bi bi-tag-fill text-primary me-2"></i>Edit Product & Garment Elements
                </h4>
                <p class="text-muted small mb-0">Update product specifications and customize structural pattern components (Front, Back, Sleeves, Pockets, Collar, etc.)</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-outline-info btn-sm fw-semibold d-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#duplicateProductModalEdit">
                    <i class="bi bi-copy"></i>
                    <span>Duplicate Product</span>
                </button>
                <a href="<?= BASE_URL ?>modules/settings/products.php" class="btn btn-outline-secondary btn-sm d-flex align-items-center gap-1">
                    <i class="bi bi-arrow-left"></i>
                    <span>Back to Products</span>
                </a>
            </div>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger py-2 small d-flex align-items-center gap-2 mb-4">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <span><?= clean($error) ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" action="" id="editProductForm">
            <input type="hidden" name="action" value="update_product">
            <input type="hidden" name="product_id" value="<?= $product['id'] ?>">
            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">

            <!-- Section 1: Product Master Information -->
            <div class="card-modern shadow-sm mb-4">
                <div class="card-modern-header d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-info-circle-fill text-primary me-2"></i>Product Master Specifications
                    </h6>
                    <span class="badge bg-light text-primary border fw-bold"><?= clean($product['code']) ?></span>
                </div>
                <div class="card-modern-body">
                    <div class="row g-3">
                        <div class="col-12 col-md-3">
                            <label class="form-label fw-semibold">Product Code *</label>
                            <input type="text" name="code" class="form-control text-uppercase fw-bold" value="<?= clean($product['code']) ?>" placeholder="e.g. PRD-SW-01" required>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Product Name *</label>
                            <input type="text" name="name" class="form-control fw-bold" value="<?= clean($product['name']) ?>" placeholder="e.g. Mens Cardigan Sweater" required>
                        </div>
                        <div class="col-12 col-md-3">
                            <label class="form-label fw-semibold">Category</label>
                            <select name="category_id" class="form-select">
                                <option value="">-- Select Category --</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= $cat['id'] ?>" <?= $cat['id'] == $product['category_id'] ? 'selected' : '' ?>>
                                        <?= clean($cat['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-2">
                            <label class="form-label fw-semibold">Product Type</label>
                            <select name="product_type" class="form-select">
                                <?php foreach (['Coat', 'Sweater', 'Cordset 2pc', 'Cordset 3pc', 'Jacket', 'Cardigan', 'Vest', 'Other'] as $pt): ?>
                                    <option value="<?= $pt ?>" <?= $product['product_type'] === $pt ? 'selected' : '' ?>><?= $pt ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Default Workflow Template</label>
                            <select name="default_workflow_template_id" class="form-select">
                                <option value="">-- Select Workflow --</option>
                                <?php foreach ($templates as $tmpl): ?>
                                    <option value="<?= $tmpl['id'] ?>" <?= $tmpl['id'] == $product['default_workflow_template_id'] ? 'selected' : '' ?>>
                                        <?= clean($tmpl['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold">Description / Styling Specifications</label>
                            <input type="text" name="description" class="form-control" value="<?= clean($product['description'] ?? '') ?>" placeholder="Fabric blend, neck type, styling details">
                        </div>
                        <div class="col-12 col-md-2 d-flex align-items-center">
                            <div class="form-check form-switch mt-3">
                                <input class="form-check-input" type="checkbox" name="is_active" id="is_active" value="1" <?= $product['is_active'] ? 'checked' : '' ?>>
                                <label class="form-check-label fw-semibold" for="is_active">Active</label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Section 2: Real-Time Garment Elements / Pattern Components -->
            <div class="card-modern shadow-sm mb-4">
                <div class="card-modern-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-puzzle-fill text-warning me-2"></i>Garment Structural Elements
                        </h6>
                        <span class="text-muted small">Specify garment pieces per unit (e.g. 1 Front, 1 Back, 2 Sleeves, 2 Pockets, 1 Collar) for cutting masters and tailors</span>
                    </div>

                    <!-- Preset Loaders -->
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="small text-muted fw-semibold">Presets:</span>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="btnPresetJacket" title="Standard Jacket with sleeves & pockets">
                            🧥 Jacket
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-warning" id="btnPresetVest" title="Sleeveless Vest">
                            🦺 Sleeveless Vest
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-info" id="btnPresetSweater" title="Full-sleeve Knit Sweater">
                            👕 Sweater
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-success" id="btnPresetCordset2" title="2pc Cordset (Front, Back, Bazo, Trouser)">
                            👖 2pc Cordset
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-dark" id="btnPresetCordset3" title="3pc Cordset (Front, Back, Bazo, Trouser + Upper Front, Upper Back, Upper Bazo)">
                            🧥👖 3pc Cordset
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="btnClearAllElements" title="Clear all rows">
                            <i class="bi bi-trash"></i> Clear All
                        </button>
                    </div>
                </div>

                <div class="card-modern-body">
                    <!-- Quick Add Chips -->
                    <div class="p-3 bg-light border rounded-3 mb-3">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                            <span class="small fw-bold text-dark text-uppercase" style="font-size: 0.75rem;">
                                <i class="bi bi-plus-circle me-1 text-primary"></i> 1-Click Quick Add Common Garment Parts:
                            </span>
                            <div class="d-flex align-items-center gap-2">
                                <span class="small text-muted d-none d-md-inline">Click any chip to add immediately</span>
                                <button type="button" class="btn btn-sm btn-outline-primary fw-semibold py-0 px-2" data-bs-toggle="modal" data-bs-target="#manageElementsCatalogModal">
                                    <i class="bi bi-pencil-square me-1"></i> Manage Elements List (Edit / Delete)
                                </button>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap gap-2" id="quickChipsContainer">
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="Front Panel" data-qty="1" data-ppp="1" data-ppg="1" data-sam="3.5" data-rpp="20" data-notes="1 panel = 1 front body">
                                + Front Panel (1 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="Back Panel" data-qty="1" data-ppp="1" data-ppg="1" data-sam="3.5" data-rpp="20" data-notes="1 panel = 1 back body">
                                + Back Panel (1 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="Bazo / Sleeves" data-qty="2" data-ppp="2" data-ppg="1" data-sam="4.0" data-rpp="20" data-notes="1 panel yields 2 sleeves">
                                + Sleeves (2 pcs · 1 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="Sleeves (3 per Palla)" data-qty="2" data-ppp="3" data-ppg="0.67" data-sam="4.0" data-rpp="20" data-notes="1 panel yields 3 sleeves">
                                + Sleeves (3 pcs · 0.67 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="Pockets" data-qty="2" data-ppp="4" data-ppg="0.5" data-sam="0.5" data-rpp="20" data-notes="1 panel yields 4 pockets (0.5 Palla)">
                                + Pockets (4 pcs/Palla · 0.5 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="Single Pocket" data-qty="1" data-ppp="2" data-ppg="0.5" data-sam="0.5" data-rpp="20" data-notes="1 panel yields 2 pockets (0.5 Palla)">
                                + Single Pocket (2 pcs · 0.5 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="Gol Gala" data-qty="1" data-ppp="1" data-ppg="1" data-sam="1.5" data-rpp="10" data-notes="Ribbed collar / stand neck">
                                + Round Neck (1 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="V-Neck Trim" data-qty="1" data-ppp="1" data-ppg="1" data-sam="1.0" data-rpp="10" data-notes="V-Gala rib (applies to both sleeved & sando)">
                                + V-Neck Trim (1 pc · 1 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="Bon" data-qty="2" data-ppp="2" data-ppg="1" data-sam="2.0" data-rpp="15" data-notes="Ribbed bon">
                                + Bon (2 pcs · 1 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border shadow-xs quick-add-chip" data-name="Moday" data-qty="2" data-ppp="2" data-ppg="1" data-sam="1.0" data-rpp="10" data-notes="Armhole tape (auto-applies to sleeveless/sando only)">
                                + Moday / Armhole (2 pcs · 1 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border border-success-subtle shadow-xs quick-add-chip" data-name="Trouser" data-qty="1" data-ppp="1" data-ppg="1" data-sam="3.5" data-rpp="20" data-notes="Cordset trouser / pajama panel">
                                + Trouser (1 Palla)
                            </button>
                            <button type="button" class="btn btn-sm btn-white border border-warning-subtle shadow-xs quick-add-chip" data-name="Upper Front" data-qty="1" data-ppp="1" data-ppg="1" data-sam="3.5" data-rpp="20" data-notes="3pc Upper front panel">
                                + Upper Front
                            </button>
                            <button type="button" class="btn btn-sm btn-white border border-warning-subtle shadow-xs quick-add-chip" data-name="Upper Back" data-qty="1" data-ppp="1" data-ppg="1" data-sam="3.5" data-rpp="20" data-notes="3pc Upper back panel">
                                + Upper Back
                            </button>
                            <button type="button" class="btn btn-sm btn-white border border-warning-subtle shadow-xs quick-add-chip" data-name="Upper Bazo" data-qty="2" data-ppp="2" data-ppg="1" data-sam="4.0" data-rpp="20" data-notes="Optional 3pc upper sleeves">
                                + Upper Bazo
                            </button>
                        </div>
                    </div>

                    <!-- Concise Guide: Columns & Sleeved vs Sando Auto-Rule -->
                    <div class="alert alert-info py-2 px-3 small d-flex flex-column gap-1 mb-3 border-info-subtle">
                        <div>
                            <i class="bi bi-info-circle-fill me-1"></i>
                            <strong>Column Guide:</strong>
                            <code>Pcs / Garment</code> = 1 sweater ke cut pieces (e.g. 1 Front, 1 V-Neck, 2 Sleeves, 2 Moday) ·
                            <code>Pcs / Palla</code> = 1 knitted Palle se kitne pieces nikalte hain ·
                            <code>Pallas / Garment</code> = khud calculate hota hai (<code>Pcs ÷ Pcs/Palla</code>).
                        </div>
                        <div>
                            <i class="bi bi-diagram-3-fill me-1"></i>
                            <strong>Baazu vs Sando Auto-Rule:</strong>
                            Yahan sab parts ek saath save karein. Naye Lot mein <strong>Style Anatomy Breakdown</strong> ON karne par
                            <strong>Sleeves</strong> sirf <em>With Sleeves</em> par, <strong>Moday</strong> sirf <em>Sleeveless (Sando)</em> par, aur <strong>V-Neck / Front / Back</strong> dono par khud lagte hain.
                        </div>
                    </div>

                    <!-- Elements Table Repeater -->
                    <div class="table-responsive border rounded-3 mb-3">
                        <table class="table table-bordered align-middle mb-0" id="elementsTable">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 40px;" class="text-center">#</th>
                                    <th style="min-width: 195px;">Element / Component Name *</th>
                                    <th style="width: 135px;" class="text-center" title="Number of cut pieces required per finished garment">Pcs / Garment *<br><span class="text-muted fw-normal" style="font-size: 0.72rem;">(1 sweater ke pcs)</span></th>
                                    <th style="width: 135px;" class="text-center" title="How many cut pieces yielded from 1 knitted panel (Yield pieces per Palla)">Pcs / Palla *<br><span class="text-muted fw-normal" style="font-size: 0.72rem;">(1 Palle se pcs)</span></th>
                                    <th style="width: 135px;" class="text-center" title="Knitted panels required per garment = Pcs ÷ Yield">Pallas / Garment<br><span class="text-muted fw-normal" style="font-size: 0.72rem;">(Auto: Pcs ÷ Palla)</span></th>
                                    <th style="width: 140px;" class="text-center" title="Knitting operator rate per Palla">Rate / Palla (Rs.)<br><span class="text-muted fw-normal" style="font-size: 0.72rem;">(Rate / Palla)</span></th>
                                    <th style="width: 105px;" class="text-center">⏱️ Est. SAM<br><span class="text-muted fw-normal" style="font-size: 0.72rem;">(mins)</span></th>
                                    <th style="width: 110px;" class="text-center" title="LALA Panel Press Divisor: e.g. 2.5, 2, 1, 4, 12, or 0 (Skip)">LALA Div (÷)<br><span class="text-muted fw-normal" style="font-size: 0.72rem;">(2.5 / 2 / 1 / 0)</span></th>
                                    <th>Specifications & Notes</th>
                                    <th style="width: 60px;" class="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody id="elementsTbody">
                                <?php if (!empty($elements)): ?>
                                    <?php foreach ($elements as $idx => $el): ?>
                                        <?php 
                                            $pppVal = max(0.01, (float)($el['pieces_per_palla'] ?? 1.0));
                                            $qVal = (float)$el['quantity'];
                                            $ppgVal = isset($el['pallas_per_garment']) ? (float)$el['pallas_per_garment'] : ($pppVal > 0 ? round($qVal / $pppVal, 4) : $qVal);
                                            $rppVal = (float)($el['rate_per_palla'] ?? 0.0);
                                            $pcRate = ($pppVal > 0 && $rppVal > 0) ? round($rppVal / $pppVal, 2) : 0;
                                        ?>
                                        <tr class="element-row">
                                            <td class="text-center fw-bold text-muted row-index"><?= $idx + 1 ?></td>
                                            <td>
                                                <input type="text" name="element_name[]" class="form-control form-control-sm fw-semibold el-name-input" value="<?= clean($el['element_name']) ?>" placeholder="e.g. Front, Sleeves, Pockets" list="garmentElementsDatalist" autocomplete="off" required>
                                                <div class="el-anatomy-badge mt-1"></div>
                                            </td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <button type="button" class="btn btn-outline-secondary btn-qty-minus"><i class="bi bi-dash"></i></button>
                                                    <input type="number" step="any" min="0" name="element_qty[]" class="form-control text-center fw-bold el-qty-input" value="<?= $qVal ?>" placeholder="1" required title="Pieces per garment">
                                                    <button type="button" class="btn btn-outline-secondary btn-qty-plus"><i class="bi bi-plus"></i></button>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <input type="number" step="any" min="0.01" name="pieces_per_palla[]" class="form-control text-center fw-bold el-ppp-input" value="<?= $pppVal ?>" placeholder="1" required title="Cut pieces yielded from 1 Palla">
                                                    <span class="input-group-text px-1 small text-muted">pcs</span>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <input type="number" step="any" min="0" name="pallas_per_garment[]" class="form-control text-center fw-bold text-primary bg-light el-ppg-input" value="<?= round($ppgVal, 3) ?>" placeholder="1.0" title="Pallas required per garment">
                                                    <span class="input-group-text px-1 small text-primary fw-bold">Palla</span>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text px-1 small">Rs</span>
                                                    <input type="number" step="any" min="0" name="rate_per_palla[]" class="form-control text-center fw-bold text-success el-rpp-input" value="<?= $rppVal ?>" placeholder="0.00" title="Rate per knitted Palla">
                                                </div>
                                                <div class="text-muted text-center el-piece-rate-badge" style="font-size: 0.70rem;">
                                                    <?= $pcRate > 0 ? "Rs. " . number_format($pcRate, 2) . "/pc" : "—" ?>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <input type="number" step="any" min="0" name="element_sam[]" class="form-control text-center fw-bold text-primary el-sam-input" value="<?= (float)($el['default_sam_minutes'] ?? 0.0) ?>" placeholder="0.0">
                                                    <span class="input-group-text px-1 small text-muted">m</span>
                                                </div>
                                            </td>
                                            <td>
                                                <?php $elDivVal = (isset($el['press_divisor']) && $el['press_divisor'] !== null && $el['press_divisor'] !== '') ? (float)$el['press_divisor'] : ''; ?>
                                                <input type="number" step="any" min="0" name="press_divisor[]" class="form-control form-control-sm text-center fw-bold text-info-emphasis el-press-div-input" value="<?= $elDivVal ?>" placeholder="Auto" title="LALA Press Divisor (2.5, 2, 1, 4, 12, or 0 = Skip)">
                                            </td>
                                            <td>
                                                <input type="text" name="element_notes[]" class="form-control form-control-sm el-notes-input" value="<?= clean($el['notes'] ?? '') ?>" placeholder="e.g. 1 panel yields 2 sleeves">
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-outline-danger btn-sm py-1 px-2 btn-remove-row" title="Remove this component">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Empty Notice -->
                    <div id="noElementsNotice" class="text-center py-4 text-muted border border-dashed rounded-3 mb-3 <?= !empty($elements) ? 'd-none' : '' ?>">
                        <i class="bi bi-puzzle display-6 text-secondary opacity-50 mb-2 d-block"></i>
                        <h6 class="fw-semibold text-dark mb-1">No garment elements defined yet</h6>
                        <p class="small text-muted mb-3">Add components like Front, Back, Sleeves, Pockets using the quick chips above.</p>
                        <button type="button" class="btn btn-sm btn-primary" id="btnEmptyAdd">
                            <i class="bi bi-plus-lg me-1"></i> Add First Component
                        </button>
                    </div>

                    <!-- Action Bar & Live Statistics -->
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 p-3 bg-light border rounded-3">
                        <button type="button" class="btn btn-outline-primary btn-sm fw-semibold d-inline-flex align-items-center gap-1" id="btnAddRow">
                            <i class="bi bi-plus-circle-fill"></i>
                            <span>+ Add Custom Element Row</span>
                        </button>

                        <!-- Live Summary Counter -->
                        <div class="d-flex align-items-center gap-3 flex-wrap">
                            <div class="text-muted small">
                                Total Components: <strong id="lblTotalElements" class="text-dark">0</strong>
                            </div>
                            <div class="vr"></div>
                            <div class="text-muted small">
                                Pieces/Garment: <strong id="lblTotalPieces" class="text-primary fs-6">0 pcs</strong>
                            </div>
                            <div class="vr"></div>
                            <div class="text-muted small">
                                Pallas/Garment: <strong id="lblTotalPallas" class="text-dark fw-bold fs-6">0.0 Palla</strong>
                            </div>
                            <div class="vr"></div>
                            <div class="text-muted small">
                                Palla Labour Cost: <strong id="lblTotalPallaCost" class="text-success fw-bold fs-6">Rs. 0.00</strong>
                            </div>
                            <div class="vr"></div>
                            <div class="text-muted small">
                                Total SAM: <strong id="lblTotalSam" class="text-info fw-bold">0.0 mins</strong>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Submit Section -->
            <div class="d-flex justify-content-end align-items-center gap-2 mb-5">
                <a href="<?= BASE_URL ?>modules/settings/products.php" class="btn btn-light border px-4">
                    Cancel
                </a>
                <button type="submit" class="btn btn-primary px-5 fw-bold shadow-sm">
                    <i class="bi bi-check2-circle me-1"></i> Save Product & Elements
                </button>
            </div>
        </form>
    </div>

<?php require_once __DIR__ . '/../../includes/element_catalog_modal.php'; ?>

<!-- Duplicate This Product Modal -->
<div class="modal fade" id="duplicateProductModalEdit" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="duplicate_product">
                <input type="hidden" name="product_id" value="<?= $product['id'] ?>">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-dark"><i class="bi bi-copy text-info me-2"></i>Duplicate Product</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info py-2 px-3 small mb-3">
                        <i class="bi bi-info-circle-fill me-1"></i>
                        <strong><?= clean($product['name']) ?></strong> ki copy banegi saare elements aur BOM recipe ke sath. Uske baad aap naye product mein <strong>Upper Bazo</strong> ya koi bhi part add/change kar sakte hain.
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">New Product Name *</label>
                        <input type="text" name="name" class="form-control fw-bold" value="<?= clean($product['name'] . ' (Copy)') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">New Product Code *</label>
                        <input type="text" name="code" class="form-control text-uppercase fw-bold" value="<?= clean($product['code'] . '-COPY') ?>" required>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="copy_recipe" id="dup_edit_copy_recipe" value="1" checked>
                        <label class="form-check-label small fw-semibold" for="dup_edit_copy_recipe">
                            Also copy Raw Material Recipe (BOM) if configured
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-info text-dark fw-bold">
                        <i class="bi bi-copy me-1"></i>Create Duplicate &amp; Edit
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const tbody = document.getElementById('elementsTbody');
    const noNotice = document.getElementById('noElementsNotice');
    const lblElements = document.getElementById('lblTotalElements');
    const lblPieces = document.getElementById('lblTotalPieces');
    const lblPallas = document.getElementById('lblTotalPallas');
    const lblPallaCost = document.getElementById('lblTotalPallaCost');
    const lblSam = document.getElementById('lblTotalSam');
    const btnAddRow = document.getElementById('btnAddRow');
    const btnEmptyAdd = document.getElementById('btnEmptyAdd');
    const btnClearAll = document.getElementById('btnClearAllElements');

    // Preset buttons
    const btnJacket = document.getElementById('btnPresetJacket');
    const btnVest = document.getElementById('btnPresetVest');
    const btnSweater = document.getElementById('btnPresetSweater');
    const btnCordset2 = document.getElementById('btnPresetCordset2');
    const btnCordset3 = document.getElementById('btnPresetCordset3');

    function createRow(name = '', qty = 1, notes = '', sam = 0.0, ppp = 1.0, ppg = null, rpp = 0.0, pressDiv = '') {
        if (ppg === null || ppg === undefined) {
            ppg = (ppp > 0) ? (Math.round((qty / ppp) * 1000) / 1000) : qty;
        }
        if ((pressDiv === '' || pressDiv === null || pressDiv === undefined) && name && typeof window.getCatalogPressDivisor === 'function') {
            pressDiv = window.getCatalogPressDivisor(name);
        }
        const pcRate = (ppp > 0 && rpp > 0) ? (Math.round((rpp / ppp) * 100) / 100) : 0;
        const tr = document.createElement('tr');
        tr.className = 'element-row';
        tr.innerHTML = `
            <td class="text-center fw-bold text-muted row-index">1</td>
            <td>
                <input type="text" name="element_name[]" class="form-control form-control-sm fw-semibold el-name-input" value="${escapeHtml(name)}" placeholder="e.g. Front, Sleeves, Pockets" list="garmentElementsDatalist" autocomplete="off" required>
                <div class="el-anatomy-badge mt-1"></div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <button type="button" class="btn btn-outline-secondary btn-qty-minus"><i class="bi bi-dash"></i></button>
                    <input type="number" step="any" min="0" name="element_qty[]" class="form-control text-center fw-bold el-qty-input" value="${qty}" placeholder="1" required title="Pieces per garment">
                    <button type="button" class="btn btn-outline-secondary btn-qty-plus"><i class="bi bi-plus"></i></button>
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" step="any" min="0.01" name="pieces_per_palla[]" class="form-control text-center fw-bold el-ppp-input" value="${ppp}" placeholder="1" required title="Cut pieces yielded from 1 Palla">
                    <span class="input-group-text px-1 small text-muted">pcs</span>
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" step="any" min="0" name="pallas_per_garment[]" class="form-control text-center fw-bold text-primary bg-light el-ppg-input" value="${ppg}" placeholder="1.0" title="Pallas required per garment">
                    <span class="input-group-text px-1 small text-primary fw-bold">Palla</span>
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <span class="input-group-text px-1 small">Rs</span>
                    <input type="number" step="any" min="0" name="rate_per_palla[]" class="form-control text-center fw-bold text-success el-rpp-input" value="${rpp}" placeholder="0.00" title="Rate per knitted Palla">
                </div>
                <div class="text-muted text-center el-piece-rate-badge" style="font-size: 0.70rem;">
                    ${pcRate > 0 ? "Rs. " + pcRate.toFixed(2) + "/pc" : "—"}
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" step="any" min="0" name="element_sam[]" class="form-control text-center fw-bold text-primary el-sam-input" value="${sam}" placeholder="0.0">
                    <span class="input-group-text px-1 small text-muted">m</span>
                </div>
            </td>
            <td>
                <input type="number" step="any" min="0" name="press_divisor[]" class="form-control form-control-sm text-center fw-bold text-info-emphasis el-press-div-input" value="${escapeHtml(String(pressDiv ?? ''))}" placeholder="Auto" title="LALA Press Divisor (2.5, 2, 1, 4, 12, or 0 = Skip)">
            </td>
            <td>
                <input type="text" name="element_notes[]" class="form-control form-control-sm el-notes-input" value="${escapeHtml(notes)}" placeholder="e.g. Cut 2 sleeves from 1 panel">
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-outline-danger btn-sm py-1 px-2 btn-remove-row" title="Remove this component">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        `;
        tbody.appendChild(tr);
        bindRowEvents(tr);
        recalcTotals();
    }

    function getAnatomyBadgeHtml(name) {
        const trimmed = (name || '').trim();
        if (!trimmed) return '';
        const isSleeve = /(sleeve|بازو|bazu|aasteen|آستین)/i.test(trimmed);
        const isUpperEl = /(upper|اپر)/i.test(trimmed);
        const isModay = !isUpperEl && /(moday|armhole|موڈھ|موڈے)/i.test(trimmed);
        const isNeck = /(neck|gala|collar|گلا|گلہ|\bv\b)/i.test(trimmed);

        if (isSleeve) {
            return '<span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:0.68rem;">With Sleeves Only (Baazu)</span>';
        }
        if (isModay && isNeck) {
            return '<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle" style="font-size:0.68rem;">Neck (All) + Moday (Sando Only)</span>';
        }
        if (isModay) {
            return '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="font-size:0.68rem;">Sleeveless (Sando) Only · No Sleeves</span>';
        }
        return '<span class="badge bg-success-subtle text-success-emphasis border border-success-subtle" style="font-size:0.68rem;">Both (Baazu + Sando)</span>';
    }

    function bindRowEvents(tr) {
        const nameInput = tr.querySelector('.el-name-input');
        const anatomyBadge = tr.querySelector('.el-anatomy-badge');
        const minusBtn = tr.querySelector('.btn-qty-minus');
        const plusBtn = tr.querySelector('.btn-qty-plus');
        const qtyInput = tr.querySelector('.el-qty-input');
        const pppInput = tr.querySelector('.el-ppp-input');
        const ppgInput = tr.querySelector('.el-ppg-input');
        const rppInput = tr.querySelector('.el-rpp-input');
        const samInput = tr.querySelector('.el-sam-input');
        const pressDivInput = tr.querySelector('.el-press-div-input');
        const removeBtn = tr.querySelector('.btn-remove-row');
        const badge = tr.querySelector('.el-piece-rate-badge');

        function updateAnatomyBadge() {
            if (anatomyBadge && nameInput) {
                anatomyBadge.innerHTML = getAnatomyBadgeHtml(nameInput.value);
            }
        }
        updateAnatomyBadge();
        if (nameInput) {
            nameInput.addEventListener('input', function() {
                updateAnatomyBadge();
                if (pressDivInput && pressDivInput.value === '' && typeof window.getCatalogPressDivisor === 'function') {
                    const catDiv = window.getCatalogPressDivisor(this.value);
                    if (catDiv !== '') pressDivInput.value = catDiv;
                }
            });
        }

        function updateRowPallaCalc(skipPpg = false) {
            const q = parseFloat(qtyInput ? qtyInput.value : 1) || 0;
            const ppp = parseFloat(pppInput ? pppInput.value : 1) || 1;
            const rpp = parseFloat(rppInput ? rppInput.value : 0) || 0;

            if (!skipPpg && ppp > 0) {
                ppgInput.value = Math.round((q / ppp) * 1000) / 1000;
            }
            const pcRate = (ppp > 0 && rpp > 0) ? (Math.round((rpp / ppp) * 100) / 100) : 0;
            if (badge) {
                badge.textContent = pcRate > 0 ? "Rs. " + pcRate.toFixed(2) + "/pc" : "—";
            }
            recalcTotals();
        }

        minusBtn.addEventListener('click', function() {
            let v = parseFloat(qtyInput.value) || 0;
            if (v > 1) {
                qtyInput.value = Math.round((v - 1) * 100) / 100;
            } else if (v > 0.5) {
                qtyInput.value = 0.5;
            } else if (v > 0.1) {
                qtyInput.value = Math.max(0, Math.round((v - 0.1) * 100) / 100);
            }
            updateRowPallaCalc();
        });

        plusBtn.addEventListener('click', function() {
            let v = parseFloat(qtyInput.value) || 0;
            if (v >= 0 && v < 1) {
                qtyInput.value = Math.round((v + 0.5) * 100) / 100;
            } else {
                qtyInput.value = Math.round((v + 1) * 100) / 100;
            }
            updateRowPallaCalc();
        });

        qtyInput.addEventListener('input', () => updateRowPallaCalc());
        if (pppInput) pppInput.addEventListener('input', () => updateRowPallaCalc());
        if (rppInput) rppInput.addEventListener('input', () => updateRowPallaCalc());

        if (ppgInput) {
            ppgInput.addEventListener('input', function() {
                const ppg = parseFloat(this.value) || 0;
                const q = parseFloat(qtyInput.value) || 0;
                if (ppg > 0 && q > 0) {
                    pppInput.value = Math.round((q / ppg) * 100) / 100;
                }
                updateRowPallaCalc(true);
            });
        }

        if (samInput) samInput.addEventListener('input', recalcTotals);

        removeBtn.addEventListener('click', function() {
            tr.remove();
            recalcTotals();
        });
    }

    function recalcTotals() {
        const rows = tbody.querySelectorAll('.element-row');
        let totalQty = 0;
        let totalSam = 0;
        let totalPallas = 0;
        let totalPallaCost = 0;
        let count = rows.length;

        rows.forEach((r, idx) => {
            r.querySelector('.row-index').textContent = idx + 1;
            const q = parseFloat(r.querySelector('.el-qty-input').value) || 0;
            const s = parseFloat(r.querySelector('.el-sam-input') ? r.querySelector('.el-sam-input').value : 0) || 0;
            const ppg = parseFloat(r.querySelector('.el-ppg-input') ? r.querySelector('.el-ppg-input').value : 0) || 0;
            const rpp = parseFloat(r.querySelector('.el-rpp-input') ? r.querySelector('.el-rpp-input').value : 0) || 0;

            totalQty += q;
            totalSam += (q * s);
            totalPallas += ppg;
            totalPallaCost += (ppg * rpp);
        });

        if (lblElements) lblElements.textContent = count;
        if (lblPieces) lblPieces.textContent = (Math.round(totalQty * 100) / 100) + ' pcs';
        if (lblPallas) lblPallas.textContent = (Math.round(totalPallas * 100) / 100) + ' Palla';
        if (lblPallaCost) lblPallaCost.textContent = 'Rs. ' + totalPallaCost.toFixed(2);
        if (lblSam) lblSam.textContent = totalSam.toFixed(1) + ' mins';

        if (noNotice) {
            if (count === 0) {
                noNotice.classList.remove('d-none');
            } else {
                noNotice.classList.add('d-none');
            }
        }
    }

    function escapeHtml(text) {
        if (!text) return '';
        return text.replace(/[&<>"']/g, function(m) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[m];
        });
    }

    // Bind existing rows
    tbody.querySelectorAll('.element-row').forEach(bindRowEvents);
    recalcTotals();

    // Add row button
    btnAddRow.addEventListener('click', function() {
        createRow('', 1, '', 0.0, 1.0, 1.0, 0.0);
        const inputs = tbody.querySelectorAll('.el-name-input');
        if (inputs.length) inputs[inputs.length - 1].focus();
    });

    if (btnEmptyAdd) {
        btnEmptyAdd.addEventListener('click', function() {
            createRow('Front Panel', 1, 'Main front body', 3.5, 1.0, 1.0, 20.0);
        });
    }

    // Quick Add Chips
    document.querySelectorAll('.quick-add-chip').forEach(chip => {
        chip.addEventListener('click', function() {
            const name = this.getAttribute('data-name');
            const qty = parseFloat(this.getAttribute('data-qty')) || 1;
            const ppp = parseFloat(this.getAttribute('data-ppp')) || 1;
            const ppg = parseFloat(this.getAttribute('data-ppg')) || null;
            const rpp = parseFloat(this.getAttribute('data-rpp')) || 0;
            const sam = parseFloat(this.getAttribute('data-sam')) || 0.0;
            const notes = this.getAttribute('data-notes') || '';
            createRow(name, qty, notes, sam, ppp, ppg, rpp);
        });
    });

    // Clear All
    btnClearAll.addEventListener('click', function() {
        if (confirm('Clear all garment element rows?')) {
            tbody.innerHTML = '';
            recalcTotals();
        }
    });

    // Presets
    btnJacket.addEventListener('click', function() {
        if (tbody.children.length > 0 && !confirm('Replace current components with Jacket preset?')) return;
        tbody.innerHTML = '';
        createRow('Front Panel', 1, '1 panel = 1 front', 3.5, 1.0, 1.0, 20.0);
        createRow('Back Panel', 1, '1 panel = 1 back', 3.5, 1.0, 1.0, 20.0);
        createRow('Bazo / Sleeves', 2, '1 panel yields 2 sleeves', 4.0, 2.0, 1.0, 20.0);
        createRow('Pockets', 2, '1 panel yields 4 pockets (0.5 Palla)', 0.5, 4.0, 0.5, 20.0);
        createRow('Bon', 2, 'Ribbed bon finish', 2.0, 2.0, 1.0, 15.0);
        createRow('Gol Gala', 1, 'Ribbed neck collar', 1.5, 1.0, 1.0, 10.0);
    });

    btnVest.addEventListener('click', function() {
        if (tbody.children.length > 0 && !confirm('Replace current components with Sleeveless Vest preset?')) return;
        tbody.innerHTML = '';
        createRow('Front Panel', 1, '1 panel = 1 front', 3.5, 1.0, 1.0, 20.0);
        createRow('Back Panel', 1, '1 panel = 1 back', 3.5, 1.0, 1.0, 20.0);
        createRow('Pockets', 2, '1 panel yields 4 pockets (0.5 Palla)', 0.5, 4.0, 0.5, 20.0);
        createRow('Gol Gala', 1, 'V-neck / round collar', 1.5, 1.0, 1.0, 10.0);
        createRow('Moday Tape', 2, 'Armhole ribs', 1.0, 2.0, 1.0, 10.0);
    });

    btnSweater.addEventListener('click', function() {
        if (tbody.children.length > 0 && !confirm('Replace current components with Sweater preset?')) return;
        tbody.innerHTML = '';
        createRow('Front Panel', 1, '1 panel = 1 front', 3.5, 1.0, 1.0, 20.0);
        createRow('Back Panel', 1, '1 panel = 1 back', 3.5, 1.0, 1.0, 20.0);
        createRow('Bazo / Sleeves', 2, '1 panel yields 2 sleeves', 4.0, 2.0, 1.0, 20.0);
        createRow('Gol Gala', 1, 'Round neck rib', 1.5, 1.0, 1.0, 10.0);
        createRow('Bottom Hem', 1, 'Elasticated waist rib', 1.0, 1.0, 1.0, 10.0);
    });

    if (btnCordset2) {
        btnCordset2.addEventListener('click', function() {
            if (tbody.children.length > 0 && !confirm('Replace current components with 2pc Cordset preset?')) return;
            tbody.innerHTML = '';
            const ptSel = document.querySelector('select[name="product_type"]');
            if (ptSel) ptSel.value = 'Cordset 2pc';
            createRow('Front', 1, 'Operator Copy: Front x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createRow('Back', 1, 'Factory Copy: Back x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createRow('Bazo', 2, 'Factory Copy: Bazo x 2', 0.0, 2.0, 1.0, 0.0, 2.5);
            createRow('Trouser', 2, 'Factory Copy: Trouser x 2', 0.0, 2.0, 1.0, 0.0, 2.5);
            createRow('Belt', 1, 'Band Plate Expenses: Belt x 1', 0.0, 1.0, 1.0, 0.0, 0);
            createRow('Golgala', 1, 'Band Plate Expenses: Golgala x 1', 0.0, 1.0, 1.0, 0.0, 0);
        });
    }

    if (btnCordset3) {
        btnCordset3.addEventListener('click', function() {
            if (tbody.children.length > 0 && !confirm('Replace current components with 3pc Cordset preset?')) return;
            tbody.innerHTML = '';
            const ptSel = document.querySelector('select[name="product_type"]');
            if (ptSel) ptSel.value = 'Cordset 3pc';
            createRow('Front', 1, 'Operator Copy: Front x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createRow('Back', 1, 'Factory Copy: Back x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createRow('Bazo', 2, 'Factory Copy: Bazo x 2', 0.0, 2.0, 1.0, 0.0, 2.5);
            createRow('Trouser', 2, 'Factory Copy: Trouser x 2', 0.0, 2.0, 1.0, 0.0, 2.5);
            createRow('Belt', 1, 'Band Plate Expenses: Belt x 1', 0.0, 1.0, 1.0, 0.0, 0);
            createRow('Golgala', 1, 'Band Plate Expenses: Golgala x 1', 0.0, 1.0, 1.0, 0.0, 0);
            createRow('Upper Front', 1, 'Operator Copy: Upper Front x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createRow('Upper Back', 1, 'Operator Copy: Upper Back x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createRow('Upper Gala', 1, 'Band Plate Expenses: Upper Gala x 1', 0.0, 1.0, 1.0, 0.0, 0);
            createRow('Upper Moday', 1, 'Band Plate Expenses: Upper Moday x 1', 0.0, 1.0, 1.0, 0.0, 0);
        });
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
