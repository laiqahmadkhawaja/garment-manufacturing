<?php
/**
 * Garment Manufacturing ERP - Products, Elements & Recipes Management
 * Features Product Master, Pattern Elements, and Raw Material Consumption Recipes (BOM)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$pageTitle = 'Products & Recipes Management';
$activeNav = 'settings_prod';
$db = get_db();

// Handle Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // =========================================================================
    // 1. CREATE PRODUCT WITH REAL-TIME PATTERN ELEMENTS
    // =========================================================================
    if ($action === 'create_product') {
        $code = trim($_POST['code'] ?? '');
        $name = trim($_POST['name'] ?? '');
        $categoryId = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
        $productType = trim($_POST['product_type'] ?? 'Coat');
        $desc = trim($_POST['description'] ?? '');
        $templateId = !empty($_POST['default_workflow_template_id']) ? (int)$_POST['default_workflow_template_id'] : null;

        $elemNames = $_POST['element_name'] ?? [];
        $elemQtys = $_POST['element_qty'] ?? [];
        $elemNotes = $_POST['element_notes'] ?? [];

        if (empty($code) || empty($name)) {
            set_flash('danger', 'Product code and name are required.');
        } else {
            try {
                $db->beginTransaction();

                $stmt = $db->prepare("INSERT INTO products (code, name, category_id, product_type, description, default_workflow_template_id, is_active) 
                                      VALUES (?, ?, ?, ?, ?, ?, 1)");
                $stmt->execute([$code, $name, $categoryId, $productType, $desc, $templateId]);
                $newProductId = (int)$db->lastInsertId();

                // Save product pattern elements (Front, Back, Sleeves, etc.)
                $savedElemCount = 0;
                $elemPiecesPerPalla = $_POST['pieces_per_palla'] ?? [];
                $elemPallasPerGarment = $_POST['pallas_per_garment'] ?? [];
                $elemRatePerPalla = $_POST['rate_per_palla'] ?? [];
                $elemSams = $_POST['element_sam'] ?? [];
                $elemPressDivs = $_POST['press_divisor'] ?? [];
                $catalogSyncItems = [];
                if (is_array($elemNames) && !empty($elemNames)) {
                    $insElem = $db->prepare("INSERT INTO product_elements 
                        (product_id, element_name, quantity, multiplier, pieces_per_palla, pallas_per_garment, rate_per_palla, default_sam_minutes, press_divisor, notes, sort_order) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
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
                        $insElem->execute([$newProductId, $eName, $q, $q, $ppp, $ppg, $rpp, $sam, $pressDiv, $notes, $sort++]);
                        $catalogSyncItems[] = [
                            'name' => $eName,
                            'qty' => $q,
                            'ppp' => $ppp,
                            'rpp' => $rpp,
                            'sam' => $sam,
                            'press_divisor' => $pressDiv,
                            'notes' => $notes,
                        ];
                        $savedElemCount++;
                    }
                }

                sync_garment_element_catalog_items($db, $catalogSyncItems);
                $db->commit();
                log_audit('CREATE', 'products', $newProductId, null, ['name' => $name, 'code' => $code, 'elements' => $savedElemCount]);
                redirect('modules/settings/products.php#products', "Product '$name' created successfully with $savedElemCount garment elements!");
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                set_flash('danger', 'Error creating product: ' . $e->getMessage());
            }
        }
    }

    // =========================================================================
    // 1B. DUPLICATE / CLONE PRODUCT WITH ELEMENTS & BOM RECIPE
    // =========================================================================
    if ($action === 'duplicate_product') {
        check_csrf();
        $sourceId = (int)($_POST['source_product_id'] ?? 0);
        $newName = trim((string)($_POST['name'] ?? ''));
        $newCode = trim((string)($_POST['code'] ?? ''));
        $copyRecipe = !empty($_POST['copy_recipe']);
        if ($sourceId <= 0) {
            set_flash('danger', 'Invalid source product selected to duplicate.');
        } else {
            try {
                $dup = duplicate_product_with_details($db, $sourceId, $newName, $newCode, $copyRecipe);
                $msg = "Product duplicated as '{$dup['name']}' ({$dup['code']}) with {$dup['elements_count']} elements";
                if ($dup['bom_items_count'] > 0) {
                    $msg .= " & {$dup['bom_items_count']} recipe items";
                }
                $msg .= ". Ab aap ismein apni marzi ke parts add/remove kar sakte hain!";
                redirect("modules/settings/product_edit.php?id={$dup['id']}", $msg);
            } catch (Throwable $e) {
                set_flash('danger', 'Error duplicating product: ' . $e->getMessage());
            }
        }
    }

    // =========================================================================
    // 2. SAVE PRODUCT RECIPE / BOM (RAW MATERIAL CONSUMPTION PER PIECE)
    // =========================================================================
    if ($action === 'save_recipe') {
        $productId = (int)($_POST['product_id'] ?? 0);
        $desc = trim($_POST['description'] ?? '');
        $wastage = (float)($_POST['wastage_percent'] ?? 0.00);
        $materialIds = $_POST['material_id'] ?? [];
        $quantities = $_POST['quantity_per_piece'] ?? [];
        $qtySleevesArr = $_POST['qty_with_sleeves'] ?? [];
        $qtySandoArr = $_POST['qty_sleeveless'] ?? [];
        $matchColorsArr = $_POST['match_lot_colors'] ?? [];

        ensure_bom_variant_columns($db);

        if ($productId <= 0) {
            set_flash('danger', 'Please select a product for the recipe.');
        } else {
            try {
                $db->beginTransaction();

                // Check existing active recipe header
                $bStmt = $db->prepare("SELECT id FROM bom_headers WHERE product_id = ? AND is_active = 1 LIMIT 1");
                $bStmt->execute([$productId]);
                $existingBomId = (int)$bStmt->fetchColumn();

                if ($existingBomId > 0) {
                    $uStmt = $db->prepare("UPDATE bom_headers SET description = ?, wastage_percent = ? WHERE id = ?");
                    $uStmt->execute([$desc ?: 'Standard Production Recipe', $wastage, $existingBomId]);
                    $bomId = $existingBomId;
                    $db->prepare("DELETE FROM bom_items WHERE bom_id = ?")->execute([$bomId]);
                } else {
                    $iStmt = $db->prepare("INSERT INTO bom_headers (product_id, description, wastage_percent, is_active) VALUES (?, ?, ?, 1)");
                    $iStmt->execute([$productId, $desc ?: 'Standard Production Recipe', $wastage]);
                    $bomId = (int)$db->lastInsertId();
                }

                $insItem = $db->prepare("INSERT INTO bom_items (bom_id, material_id, quantity_per_piece, qty_with_sleeves, qty_sleeveless, match_lot_colors) VALUES (?, ?, ?, ?, ?, ?)");
                $savedItems = 0;
                if (is_array($materialIds)) {
                    foreach ($materialIds as $idx => $mId) {
                        $mId = (int)$mId;
                        $q = (float)($quantities[$idx] ?? 0);
                        $qBazo = isset($qtySleevesArr[$idx]) && $qtySleevesArr[$idx] !== '' ? (float)$qtySleevesArr[$idx] : null;
                        $qSando = isset($qtySandoArr[$idx]) && $qtySandoArr[$idx] !== '' ? (float)$qtySandoArr[$idx] : null;
                        $matchCol = !empty($matchColorsArr[$idx]) ? 1 : 0;
                        if ($q <= 0 && ($qBazo > 0 || $qSando > 0)) {
                            $q = $qBazo > 0 ? $qBazo : $qSando;
                        }
                        if ($mId > 0 && $q > 0) {
                            $insItem->execute([$bomId, $mId, $q, $qBazo, $qSando, $matchCol]);
                            $savedItems++;
                        }
                    }
                }

                $db->commit();
                log_audit('SAVE_RECIPE', 'bom_headers', $bomId, null, ['product_id' => $productId, 'items_count' => $savedItems]);
                redirect('modules/settings/products.php#recipes', "Product recipe saved successfully with $savedItems raw material components!");
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                set_flash('danger', 'Error saving recipe: ' . $e->getMessage());
            }
        }
    }

    // =========================================================================
    // 3. CATEGORIES, COLORS & SIZES
    // =========================================================================
    if ($action === 'create_color') {
        check_csrf();
        $name = trim($_POST['name'] ?? '');
        $code = trim($_POST['color_code'] ?? '');
        $hex = trim($_POST['hex_code'] ?? '#2563eb');
        $yarnStock = (float)($_POST['yarn_stock_kg'] ?? 0.00);

        if (empty($name)) {
            set_flash('danger', 'Color name is required.');
        } else {
            try {
                if (empty($code)) {
                    $baseCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name));
                    $code = !empty($baseCode) ? substr($baseCode, 0, 10) : 'COL';
                }

                $chk = $db->prepare("SELECT id, name, yarn_stock_kg FROM colors WHERE LOWER(TRIM(name)) = LOWER(?) OR (color_code = ? AND color_code != '') LIMIT 1");
                $chk->execute([$name, $code]);
                $existing = $chk->fetch();

                if ($existing) {
                    $upStmt = $db->prepare("UPDATE colors SET color_code = ?, hex_code = ?, yarn_stock_kg = yarn_stock_kg + ? WHERE id = ?");
                    $upStmt->execute([$code, $hex, $yarnStock, $existing['id']]);
                    redirect('modules/settings/products.php#variants', "Color '{$existing['name']}' updated! Yarn stock incremented by {$yarnStock} KG.");
                } else {
                    $stmt = $db->prepare("INSERT INTO colors (color_code, name, hex_code, yarn_stock_kg) VALUES (?, ?, ?, ?)");
                    $stmt->execute([$code, $name, $hex, $yarnStock]);
                    $colorId = (int)$db->lastInsertId();
                    log_audit('CREATE_COLOR', 'colors', $colorId, null, ['name' => $name, 'code' => $code, 'yarn_stock' => $yarnStock]);
                    redirect('modules/settings/products.php#variants', "Color '$name' (Code: $code) registered successfully with {$yarnStock} KG yarn stock!");
                }
            } catch (PDOException $e) {
                set_flash('danger', 'Error saving color: ' . $e->getMessage());
            }
        }
    }

    if ($action === 'update_color') {
        check_csrf();
        $colorId = (int)($_POST['color_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $code = trim($_POST['color_code'] ?? '');
        $hex = trim($_POST['hex_code'] ?? '#2563eb');
        $yarnStock = (float)($_POST['yarn_stock_kg'] ?? 0.00);

        if ($colorId > 0 && !empty($name)) {
            try {
                $stmt = $db->prepare("UPDATE colors SET name = ?, color_code = ?, hex_code = ?, yarn_stock_kg = ? WHERE id = ?");
                $stmt->execute([$name, $code, $hex, $yarnStock, $colorId]);
                log_audit('UPDATE_COLOR', 'colors', $colorId, null, ['name' => $name, 'code' => $code, 'yarn_stock' => $yarnStock]);
                redirect('modules/settings/products.php#variants', "Color '$name' updated successfully!");
            } catch (PDOException $e) {
                set_flash('danger', 'Error updating color: ' . $e->getMessage());
            }
        }
    }

    if ($action === 'delete_color') {
        check_csrf();
        $colorId = (int)($_POST['color_id'] ?? 0);
        if ($colorId > 0) {
            $inLot = (int)$db->query("SELECT COUNT(*) FROM lot_variants WHERE color_id = $colorId")->fetchColumn();
            $inPurchases = (int)$db->query("SELECT COUNT(*) FROM material_purchase_items WHERE color_id = $colorId")->fetchColumn();
            if ($inLot > 0 || $inPurchases > 0) {
                set_flash('danger', "Cannot delete this color because it has active lots ($inLot) or purchase records ($inPurchases).");
            } else {
                $db->prepare("DELETE FROM colors WHERE id = ?")->execute([$colorId]);
                redirect('modules/settings/products.php#variants', 'Color deleted successfully.');
            }
        }
    }

    if ($action === 'create_size') {
        check_csrf();
        $name = trim($_POST['name'] ?? '');
        $code = trim($_POST['code'] ?? '');
        $sort = (int)($_POST['sort_order'] ?? 0);

        $plaLen = trim($_POST['pla_length'] ?? '');
        $plaWid = trim($_POST['pla_width'] ?? '');
        $plaBor = trim($_POST['pla_border'] ?? '');
        $plaMins = trim($_POST['pla_mins'] ?? '');

        $bazoLen = trim($_POST['bazo_length'] ?? '');
        $bazoWid = trim($_POST['bazo_width'] ?? '');
        $bazoBor = trim($_POST['bazo_border'] ?? '');
        $bazoMins = trim($_POST['bazo_mins'] ?? '');

        $scheme = [];
        for ($i = 1; $i <= 4; $i++) {
            $scheme[$i] = [
                'length' => trim($_POST["scheme_{$i}_length"] ?? ''),
                'width' => trim($_POST["scheme_{$i}_width"] ?? ''),
                'border' => trim($_POST["scheme_{$i}_border"] ?? ''),
                'mins' => trim($_POST["scheme_{$i}_mins"] ?? '')
            ];
        }

        $measurementsArray = [
            'pla' => ['length' => $plaLen, 'width' => $plaWid, 'border' => $plaBor, 'mins' => $plaMins],
            'bazo' => ['length' => $bazoLen, 'width' => $bazoWid, 'border' => $bazoBor, 'mins' => $bazoMins],
            'scheme' => $scheme
        ];
        $measurementsJson = json_encode($measurementsArray, JSON_UNESCAPED_UNICODE);

        if (!empty($name) && !empty($code)) {
            if ($sort <= 0) {
                $maxSort = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) FROM sizes")->fetchColumn();
                $sort = $maxSort + 1;
            }
            $stmt = $db->prepare("INSERT INTO sizes (name, code, sort_order, measurements_json) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE code = VALUES(code), sort_order = VALUES(sort_order), measurements_json = VALUES(measurements_json)");
            $stmt->execute([$name, $code, $sort, $measurementsJson]);
            redirect('modules/settings/products.php#variants', "Size '$name' with pattern measurements saved successfully!");
        } else {
            set_flash('danger', 'Size name and code are required.');
        }
    }

    if ($action === 'update_size') {
        check_csrf();
        $sizeId = (int)($_POST['size_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $code = trim($_POST['code'] ?? '');
        $sort = (int)($_POST['sort_order'] ?? 0);

        $plaLen = trim($_POST['pla_length'] ?? '');
        $plaWid = trim($_POST['pla_width'] ?? '');
        $plaBor = trim($_POST['pla_border'] ?? '');
        $plaMins = trim($_POST['pla_mins'] ?? '');

        $bazoLen = trim($_POST['bazo_length'] ?? '');
        $bazoWid = trim($_POST['bazo_width'] ?? '');
        $bazoBor = trim($_POST['bazo_border'] ?? '');
        $bazoMins = trim($_POST['bazo_mins'] ?? '');

        $scheme = [];
        for ($i = 1; $i <= 4; $i++) {
            $scheme[$i] = [
                'length' => trim($_POST["scheme_{$i}_length"] ?? ''),
                'width' => trim($_POST["scheme_{$i}_width"] ?? ''),
                'border' => trim($_POST["scheme_{$i}_border"] ?? ''),
                'mins' => trim($_POST["scheme_{$i}_mins"] ?? '')
            ];
        }

        $measurementsArray = [
            'pla' => ['length' => $plaLen, 'width' => $plaWid, 'border' => $plaBor, 'mins' => $plaMins],
            'bazo' => ['length' => $bazoLen, 'width' => $bazoWid, 'border' => $bazoBor, 'mins' => $bazoMins],
            'scheme' => $scheme
        ];
        $measurementsJson = json_encode($measurementsArray, JSON_UNESCAPED_UNICODE);

        if ($sizeId > 0 && !empty($name) && !empty($code)) {
            try {
                $stmt = $db->prepare("UPDATE sizes SET name = ?, code = ?, sort_order = ?, measurements_json = ? WHERE id = ?");
                $stmt->execute([$name, $code, $sort, $measurementsJson, $sizeId]);
                log_audit('UPDATE_SIZE', 'sizes', $sizeId, null, ['name' => $name, 'code' => $code, 'sort_order' => $sort]);
                redirect('modules/settings/products.php#variants', "Size '$name' ($code) with pattern measurements updated successfully!");
            } catch (PDOException $e) {
                set_flash('danger', 'Error updating size: ' . $e->getMessage());
            }
        } else {
            set_flash('danger', 'Size name and code are required.');
        }
    }

    if ($action === 'delete_size') {
        check_csrf();
        $sizeId = (int)($_POST['size_id'] ?? 0);
        if ($sizeId > 0) {
            $inLot = (int)$db->query("SELECT COUNT(*) FROM lot_variants WHERE size_id = $sizeId")->fetchColumn();
            $inSingleLot = (int)$db->query("SELECT COUNT(*) FROM lots WHERE single_size_id = $sizeId")->fetchColumn();
            $inProd = (int)$db->query("SELECT COUNT(*) FROM production_entries WHERE size_id = $sizeId")->fetchColumn();

            $totalUsage = $inLot + $inSingleLot + $inProd;
            if ($totalUsage > 0) {
                set_flash('danger', "Cannot delete size because it is used in " . ($inLot + $inSingleLot) . " lot(s) and $inProd production record(s).");
            } else {
                try {
                    $db->prepare("DELETE FROM sizes WHERE id = ?")->execute([$sizeId]);
                    redirect('modules/settings/products.php#variants', 'Size deleted successfully.');
                } catch (PDOException $e) {
                    set_flash('danger', 'Error deleting size: ' . $e->getMessage());
                }
            }
        }
    }

    if ($action === 'create_category') {
        check_csrf();
        $name = trim($_POST['name'] ?? '');
        $desc = trim($_POST['description'] ?? '');

        if (empty($name)) {
            set_flash('danger', 'Category name is required.');
        } else {
            try {
                // Check if category name already exists
                $chk = $db->prepare("SELECT id FROM product_categories WHERE LOWER(TRIM(name)) = LOWER(?)");
                $chk->execute([$name]);
                if ($chk->fetch()) {
                    set_flash('danger', "Category '$name' already exists.");
                } else {
                    // Generate clean unique category code
                    $baseCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name));
                    $code = !empty($baseCode) ? substr($baseCode, 0, 20) : 'CAT';
                    $cChk = $db->prepare("SELECT id FROM product_categories WHERE code = ?");
                    $cChk->execute([$code]);
                    if ($cChk->fetch()) {
                        $code = substr($code, 0, 15) . '-' . time();
                    }

                    $stmt = $db->prepare("INSERT INTO product_categories (code, name, description, is_active) VALUES (?, ?, ?, 1)");
                    $stmt->execute([$code, $name, $desc]);
                    log_audit('CREATE', 'product_categories', (int)$db->lastInsertId(), null, ['name' => $name, 'code' => $code]);
                    redirect('modules/settings/products.php#categories', "Category '$name' created successfully!");
                }
            } catch (PDOException $e) {
                set_flash('danger', 'Error saving category: ' . $e->getMessage());
            }
        }
    }
}

// =============================================================================
// FETCH ALL DATA
// =============================================================================
$products = $db->query("SELECT p.*, c.name AS category_name, wt.name AS template_name,
                        (SELECT COUNT(*) FROM bom_headers WHERE product_id = p.id AND is_active = 1) AS recipe_count
                        FROM products p
                        LEFT JOIN product_categories c ON p.category_id = c.id
                        LEFT JOIN workflow_templates wt ON p.default_workflow_template_id = wt.id
                        ORDER BY p.id DESC")->fetchAll();

// Product Elements Map
$allProductElements = $db->query("SELECT * FROM product_elements ORDER BY product_id ASC, sort_order ASC, id ASC")->fetchAll();
$productElementsMap = [];
foreach ($allProductElements as $el) {
    $productElementsMap[$el['product_id']][] = $el;
}

// Active Raw Materials
$materials = $db->query("SELECT m.*, u.code AS unit_of_measure, u.code AS unit_code, u.name AS unit_name 
                         FROM materials m 
                         JOIN units u ON m.unit_id = u.id 
                         WHERE m.is_active = 1 
                         ORDER BY m.name ASC")->fetchAll();

ensure_bom_variant_columns($db);
// Product Recipes / BOMs
$recipes = $db->query("SELECT b.*, p.name AS product_name, p.code AS product_code, p.product_type,
                       (SELECT COUNT(*) FROM bom_items WHERE bom_id = b.id) AS material_count
                       FROM bom_headers b
                       JOIN products p ON b.product_id = p.id
                       WHERE b.is_active = 1
                       ORDER BY p.name ASC")->fetchAll();

// Recipe Items Map
$recipeItems = $db->query("SELECT bi.*, m.name AS material_name, m.code AS material_code, u.code AS unit_of_measure, u.code AS unit_code, m.cost_price 
                           FROM bom_items bi 
                           JOIN materials m ON bi.material_id = m.id 
                           JOIN units u ON m.unit_id = u.id 
                           ORDER BY bi.bom_id ASC, m.name ASC")->fetchAll();
$recipeItemsMap = [];
foreach ($recipeItems as $ri) {
    $recipeItemsMap[$ri['bom_id']][] = $ri;
}

$recipesByProduct = [];
foreach ($recipes as $r) {
    $recipesByProduct[(int)$r['product_id']] = [
        'id' => (int)$r['id'],
        'product_id' => (int)$r['product_id'],
        'description' => $r['description'] ?: 'Standard Production Recipe',
        'wastage_percent' => (float)$r['wastage_percent'],
        'items' => $recipeItemsMap[$r['id']] ?? []
    ];
}

$categories = $db->query("SELECT c.*, (SELECT COUNT(*) FROM products WHERE category_id = c.id) AS product_count FROM product_categories c ORDER BY c.name ASC")->fetchAll();
$templates = $db->query("SELECT * FROM workflow_templates WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
$colors = $db->query("SELECT c.*, 
    (SELECT COUNT(*) FROM lot_variants WHERE color_id = c.id) AS lot_usage,
    (SELECT COUNT(*) FROM material_purchase_items WHERE color_id = c.id) AS purchase_usage 
    FROM colors c ORDER BY c.yarn_stock_kg DESC, c.name ASC")->fetchAll();
$sizes = $db->query("SELECT s.*, 
    (SELECT COUNT(*) FROM lot_variants WHERE size_id = s.id) + (SELECT COUNT(*) FROM lots WHERE single_size_id = s.id) AS lot_usage,
    (SELECT COUNT(*) FROM production_entries WHERE size_id = s.id) AS prod_usage
    FROM sizes s ORDER BY s.sort_order ASC, s.id ASC")->fetchAll();

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>
    
    <div class="app-content">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-4">
            <div>
                <h4 class="fw-bold mb-1 text-dark">Products, Pattern Elements & Recipes</h4>
                <p class="text-muted small mb-0">Define products, structural cutting components, and raw material consumption recipes (BOM)</p>
            </div>
        </div>

        <!-- Navigation Tabs -->
        <ul class="nav nav-pills mb-4 gap-2" id="prodTabs" role="tablist">
            <li class="nav-item">
                <button class="nav-link active fw-semibold" data-bs-toggle="pill" data-bs-target="#productsTab" type="button">
                    <i class="bi bi-tag-fill me-1"></i> Products & Elements (<?= count($products) ?>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="pill" data-bs-target="#recipesTab" type="button">
                    <i class="bi bi-file-earmark-spreadsheet-fill text-warning me-1"></i> Product Recipes / BOM (<?= count($recipes) ?>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="pill" data-bs-target="#categoriesTab" type="button">
                    <i class="bi bi-folder-fill me-1"></i> Categories (<?= count($categories) ?>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="pill" data-bs-target="#variantsTab" type="button">
                    <i class="bi bi-palette-fill me-1"></i> Colors & Sizes
                </button>
            </li>
        </ul>

        <div class="tab-content">
            <!-- =============================================================== -->
            <!-- TAB 1: PRODUCTS & REAL-TIME PATTERN ELEMENTS                    -->
            <!-- =============================================================== -->
            <div class="tab-pane fade show active" id="productsTab">
                <!-- Add New Product Form with Elements Builder -->
                <div class="card-modern mb-4">
                    <div class="card-modern-header">
                        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-plus-circle me-1 text-primary"></i> Add New Product & Garment Elements</h6>
                    </div>
                    <div class="card-modern-body">
                        <form method="POST" action="" id="newProductForm">
                            <input type="hidden" name="action" value="create_product">
                            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                            
                            <!-- Master Attributes -->
                            <div class="row g-3 mb-4">
                                <div class="col-12 col-md-3">
                                    <label class="form-label fw-semibold">Product Code *</label>
                                    <input type="text" name="code" class="form-control text-uppercase fw-bold" placeholder="e.g. PRD-JK-02" required>
                                </div>
                                <div class="col-12 col-md-4">
                                    <label class="form-label fw-semibold">Product Name *</label>
                                    <input type="text" name="name" class="form-control fw-bold" placeholder="e.g. Mens Quilted Winter Jacket" required>
                                </div>
                                <div class="col-12 col-md-3">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <label class="form-label mb-0 fw-semibold">Category</label>
                                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none fw-semibold" data-bs-toggle="modal" data-bs-target="#addCategoryModal">
                                            <i class="bi bi-plus-circle"></i> New
                                        </button>
                                    </div>
                                    <select name="category_id" class="form-select">
                                        <option value="">-- Select Category --</option>
                                        <?php foreach ($categories as $cat): ?>
                                            <option value="<?= $cat['id'] ?>"><?= clean($cat['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12 col-md-2">
                                    <label class="form-label fw-semibold">Product Type</label>
                                    <select name="product_type" class="form-select">
                                        <option value="Coat">Coat</option>
                                        <option value="Sweater">Sweater</option>
                                        <option value="Cordset 2pc">Cordset 2pc</option>
                                        <option value="Cordset 3pc">Cordset 3pc</option>
                                        <option value="Jacket" selected>Jacket</option>
                                        <option value="Cardigan">Cardigan</option>
                                        <option value="Vest">Vest</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </div>
                                <div class="col-12 col-md-4">
                                    <label class="form-label fw-semibold">Default Workflow Template</label>
                                    <select name="default_workflow_template_id" class="form-select">
                                        <option value="">-- Select Workflow --</option>
                                        <?php foreach ($templates as $tmpl): ?>
                                            <option value="<?= $tmpl['id'] ?>"><?= clean($tmpl['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12 col-md-8">
                                    <label class="form-label fw-semibold">Description / Styling Specifications</label>
                                    <input type="text" name="description" class="form-control" placeholder="Fabric blend, styling details, pockets, collar type">
                                </div>
                            </div>

                            <!-- Real-Time Pattern Elements / Components Builder -->
                            <div class="border rounded-3 p-3 bg-white mb-4">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 pb-2 border-bottom">
                                    <div>
                                        <h6 class="fw-bold mb-0 text-dark">
                                            <i class="bi bi-puzzle-fill text-warning me-1"></i> Garment Elements / Pattern Breakdown
                                        </h6>
                                        <span class="text-muted small">Specify garment pieces per unit (e.g. 1 Front, 1 Back, 2 Sleeves, 2 Pockets, 1 Collar) for floor artisans</span>
                                    </div>
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <span class="small text-muted fw-semibold">Presets:</span>
                                        <button type="button" class="btn btn-xs btn-outline-primary py-1 px-2" id="btnProductPresetJacket">🧥 Jacket</button>
                                        <button type="button" class="btn btn-xs btn-outline-warning py-1 px-2" id="btnProductPresetVest">🦺 Vest (No Sleeves)</button>
                                        <button type="button" class="btn btn-xs btn-outline-info py-1 px-2" id="btnProductPresetSweater">👕 Sweater</button>
                                        <button type="button" class="btn btn-xs btn-outline-success py-1 px-2" id="btnProductPresetCordset2">👖 2pc Cordset</button>
                                        <button type="button" class="btn btn-xs btn-outline-dark py-1 px-2" id="btnProductPresetCordset3">🧥👖 3pc Cordset</button>
                                        <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2" id="btnProductClearElements">Clear</button>
                                    </div>
                                </div>

                                <!-- Quick Add 1-Click Chips -->
                                <div class="p-2 bg-light border rounded-2 mb-3">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                        <span class="small fw-bold text-dark text-uppercase" style="font-size: 0.72rem;">
                                            <i class="bi bi-plus-circle me-1 text-primary"></i> 1-Click Quick Add Common Garment Parts:
                                        </span>
                                        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold py-0 px-2" data-bs-toggle="modal" data-bs-target="#manageElementsCatalogModal">
                                            <i class="bi bi-pencil-square me-1"></i> Manage Elements List (Edit / Delete)
                                        </button>
                                    </div>
                                    <div class="d-flex flex-wrap gap-1" id="prodQuickChips">
                                        <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 prod-quick-chip" data-name="Front Panel" data-qty="1" data-ppp="1" data-ppg="1" data-rpp="20" data-sam="3.5" data-notes="1 panel = 1 front body">+ Front (1 Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 prod-quick-chip" data-name="Back Panel" data-qty="1" data-ppp="1" data-ppg="1" data-rpp="20" data-sam="3.5" data-notes="1 panel = 1 back body">+ Back (1 Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 prod-quick-chip" data-name="Bazo / Sleeves" data-qty="2" data-ppp="2" data-ppg="1" data-rpp="20" data-sam="4.0" data-notes="1 panel yields 2 sleeves">+ Bazo (2 pcs · 1 Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 prod-quick-chip" data-name="Bazo (3 per Palla)" data-qty="2" data-ppp="3" data-ppg="0.67" data-rpp="20" data-sam="4.0" data-notes="1 panel yields 3 sleeves">+ Sleeves (3 per Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 prod-quick-chip" data-name="Pockets" data-qty="2" data-ppp="4" data-ppg="0.5" data-rpp="20" data-sam="0.5" data-notes="1 panel yields 4 pockets (0.5 Palla)">+ Pockets (4 pcs/Palla · 0.5 Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 prod-quick-chip" data-name="Pocket (Single)" data-qty="1" data-ppp="2" data-ppg="0.5" data-rpp="20" data-sam="0.5" data-notes="1 panel yields 2 pockets (0.5 Palla)">+ Single Pocket (0.5 Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 prod-quick-chip" data-name="Gol Gala" data-qty="1" data-ppp="1" data-ppg="1" data-rpp="10" data-sam="1.5" data-notes="Ribbed collar / stand neck">+ Gol Gala (1 Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 prod-quick-chip" data-name="Bon" data-qty="2" data-ppp="2" data-ppg="1" data-rpp="15" data-sam="2.0" data-notes="Ribbed bon">+ Bon (2 pcs · 1 Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 prod-quick-chip" data-name="Moday Tape" data-qty="2" data-ppp="2" data-ppg="1" data-rpp="10" data-sam="1.0" data-notes="Armhole tape">+ Moday (1 Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border border-success-subtle shadow-xs py-1 px-2 prod-quick-chip" data-name="Trouser" data-qty="1" data-ppp="1" data-ppg="1" data-rpp="20" data-sam="3.5" data-notes="Cordset trouser / pajama">+ Trouser (1 Palla)</button>
                                        <button type="button" class="btn btn-sm btn-white border border-warning-subtle shadow-xs py-1 px-2 prod-quick-chip" data-name="Upper Front" data-qty="1" data-ppp="1" data-ppg="1" data-rpp="20" data-sam="3.5" data-notes="3pc Upper front panel">+ Upper Front</button>
                                        <button type="button" class="btn btn-sm btn-white border border-warning-subtle shadow-xs py-1 px-2 prod-quick-chip" data-name="Upper Back" data-qty="1" data-ppp="1" data-ppg="1" data-rpp="20" data-sam="3.5" data-notes="3pc Upper back panel">+ Upper Back</button>
                                        <button type="button" class="btn btn-sm btn-white border border-warning-subtle shadow-xs py-1 px-2 prod-quick-chip" data-name="Upper Bazo" data-qty="2" data-ppp="2" data-ppg="1" data-rpp="20" data-sam="4.0" data-notes="Optional 3pc upper sleeves">+ Upper Bazo</button>
                                    </div>
                                </div>

                                <!-- Dynamic Elements Repeater Table -->
                                <div class="table-responsive border rounded-2 mb-2">
                                    <table class="table table-bordered align-middle mb-0" id="prodElementsTable">
                                        <thead class="table-light small">
                                            <tr>
                                                <th style="width: 40px;" class="text-center">#</th>
                                                <th style="min-width: 170px;">Element / Component Name *</th>
                                                <th style="width: 120px;" class="text-center" title="Pieces per garment">Pcs / Garment *</th>
                                                <th style="width: 125px;" class="text-center" title="Pieces from 1 Palla">Pcs / Palla *</th>
                                                <th style="width: 125px;" class="text-center" title="Pallas required per garment">Pallas / Unit</th>
                                                <th style="width: 130px;" class="text-center" title="Rate per knitted Palla">Rate / Palla (Rs.)</th>
                                                <th style="width: 100px;" class="text-center">⏱️ SAM</th>
                                                <th style="width: 105px;" class="text-center" title="LALA Panel Press Divisor (2.5, 2, 1, 4, 12, or 0 = Skip)">LALA Div (÷)</th>
                                                <th>Pattern / Fabric Notes</th>
                                                <th style="width: 50px;" class="text-center">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="prodElementsTbody">
                                            <!-- Dynamically filled -->
                                        </tbody>
                                    </table>
                                </div>

                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2">
                                    <button type="button" class="btn btn-outline-primary btn-sm fw-semibold" id="btnAddProdElementRow">
                                        <i class="bi bi-plus-circle me-1"></i> + Add Custom Element Row
                                    </button>
                                    <div class="d-flex align-items-center gap-3 small text-muted flex-wrap">
                                        <span>Components: <strong id="lblProdElementsCount" class="text-dark">0</strong></span>
                                        <span class="vr"></span>
                                        <span>Total Pieces: <strong id="lblProdPiecesCount" class="text-primary fw-bold">0 pcs</strong></span>
                                        <span class="vr"></span>
                                        <span>Total Pallas: <strong id="lblProdPallasCount" class="text-dark fw-bold">0.0 Palla</strong></span>
                                        <span class="vr"></span>
                                        <span>Palla Cost: <strong id="lblProdPallaCost" class="text-success fw-bold">Rs. 0.00</strong></span>
                                        <span class="vr"></span>
                                        <span>Total SAM: <strong id="lblProdTotalSam" class="text-info fw-bold">0.0 mins</strong></span>
                                    </div>
                                </div>
                            </div>

                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-primary px-5 py-2 fw-bold shadow-sm">
                                    <i class="bi bi-check2-circle me-1"></i> Save Product with Elements
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Configured Products Table -->
                <div class="card-modern">
                    <div class="card-modern-header d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-dark">Configured Products & Pattern Elements</h6>
                        <span class="badge bg-light text-secondary border"><?= count($products) ?> Products</span>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Code</th>
                                        <th>Product Name</th>
                                        <th>Category / Type</th>
                                        <th>Garment Elements / Pattern Parts</th>
                                        <th>Default Workflow</th>
                                        <th>Recipe Status</th>
                                        <th class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($products as $p): 
                                        $pElems = $productElementsMap[$p['id']] ?? [];
                                        $elemSum = array_sum(array_column($pElems, 'quantity'));
                                    ?>
                                        <tr>
                                            <td class="fw-bold text-primary"><?= clean($p['code']) ?></td>
                                            <td>
                                                <div class="fw-semibold text-dark"><?= clean($p['name']) ?></div>
                                                <?php if ($p['description']): ?>
                                                    <div class="small text-muted"><?= clean($p['description']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="badge bg-light text-dark border"><?= clean($p['product_type']) ?></span>
                                                <div class="small text-muted mt-1"><?= clean($p['category_name'] ?? 'General') ?></div>
                                            </td>
                                            <td>
                                                <?php if (empty($pElems)): ?>
                                                    <span class="text-muted small fst-italic">No elements specified</span>
                                                <?php else: ?>
                                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                                        <?php foreach ($pElems as $pe): ?>
                                                            <?php 
                                                                $ppp = (float)($pe['pieces_per_palla'] ?? 1);
                                                                $ppg = (float)($pe['pallas_per_garment'] ?? $pe['quantity']);
                                                                $pallaBadge = ($ppp != 1) ? " (" . round($ppg, 2) . " Palla)" : "";
                                                            ?>
                                                            <span class="badge bg-light text-dark border" style="font-size: 0.73rem;" title="<?= clean($pe['notes'] ?? '') ?> · 1 Palla yields <?= $ppp ?> pcs">
                                                                <?= clean($pe['element_name']) ?> <strong class="text-primary">×<?= (float)$pe['quantity'] ?></strong><span class="text-secondary"><?= $pallaBadge ?></span>
                                                            </span>
                                                        <?php endforeach; ?>
                                                    </div>
                                                    <?php 
                                                        $totalPallasSum = array_sum(array_map(fn($e) => (float)($e['pallas_per_garment'] ?? $e['quantity']), $pElems));
                                                    ?>
                                                    <div class="small text-muted mt-1" style="font-size: 0.72rem;">
                                                        <?= count($pElems) ?> components (<?= (float)$elemSum ?> pcs · <strong class="text-dark"><?= round($totalPallasSum, 2) ?> Pallas</strong> / unit)
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="small text-muted"><?= clean($p['template_name'] ?? 'Standard') ?></td>
                                            <td>
                                                <?php if ($p['recipe_count'] > 0): ?>
                                                    <span class="badge bg-success-subtle text-success border fw-semibold">
                                                        <i class="bi bi-check-circle me-1"></i>Recipe Configured
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge bg-warning-subtle text-warning-emphasis border fw-semibold">
                                                        <i class="bi bi-exclamation-circle me-1"></i>No Recipe
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <div class="btn-group btn-group-sm">
                                                    <a href="<?= BASE_URL ?>modules/settings/product_edit.php?id=<?= $p['id'] ?>" class="btn btn-outline-primary" title="Edit Product & Elements">
                                                        <i class="bi bi-pencil-square me-1"></i>Edit
                                                    </a>
                                                    <button type="button"
                                                            class="btn btn-outline-info btn-duplicate-product"
                                                            data-id="<?= $p['id'] ?>"
                                                            data-name="<?= clean($p['name']) ?>"
                                                            data-code="<?= clean($p['code']) ?>"
                                                            data-has-recipe="<?= $p['recipe_count'] > 0 ? '1' : '0' ?>"
                                                            title="Duplicate this product (with all elements & recipe) to make a variant">
                                                        <i class="bi bi-copy me-1"></i>Duplicate
                                                    </button>
                                                    <button type="button" class="btn btn-outline-warning btn-recipe-trigger" data-product-id="<?= $p['id'] ?>" data-product-name="<?= clean($p['name']) ?>" title="Configure Raw Material Recipe (BOM)">
                                                        <i class="bi bi-receipt me-1"></i>Recipe
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- =============================================================== -->
            <!-- TAB 2: PRODUCT RECIPES / BOM (RAW MATERIAL CONSUMPTION)        -->
            <!-- =============================================================== -->
            <div class="tab-pane fade" id="recipesTab">
                <!-- Configure Recipe Form -->
                <div class="card-modern mb-4">
                    <div class="card-modern-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <h6 class="fw-bold mb-0 text-dark">
                                <i class="bi bi-file-earmark-spreadsheet-fill text-warning me-1"></i> Product Recipe / Bill of Materials (BOM)
                            </h6>
                            <span class="text-muted small">Define required raw materials (Yarn, Buttons, Zipper, Thread, Lining) & estimated quantity per 1 piece</span>
                        </div>
                    </div>
                    <div class="card-modern-body">
                        <form method="POST" action="" id="recipeForm">
                            <input type="hidden" name="action" value="save_recipe">
                            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">

                            <div class="row g-3 mb-4">
                                <div class="col-12 col-md-4">
                                    <label class="form-label fw-semibold">Select Target Product *</label>
                                    <select name="product_id" id="recipe_product_id" class="form-select fw-bold text-primary" required>
                                        <option value="">-- Choose Product --</option>
                                        <?php foreach ($products as $p): ?>
                                            <option value="<?= $p['id'] ?>">
                                                <?= clean($p['name']) ?> (<?= clean($p['code']) ?>) [<?= clean($p['product_type']) ?>]
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12 col-md-5">
                                    <label class="form-label fw-semibold">Recipe Name / Description</label>
                                    <input type="text" name="description" id="recipe_description" class="form-control" placeholder="e.g. Standard Production Recipe (Buttons, Yarn, Lining)">
                                </div>
                                <div class="col-12 col-md-3">
                                    <label class="form-label fw-semibold">Wastage / Buffer Allowance (%)</label>
                                    <div class="input-group">
                                        <input type="number" name="wastage_percent" id="recipe_wastage" class="form-control" step="0.5" min="0" max="30" value="3.0">
                                        <span class="input-group-text">%</span>
                                    </div>
                                    <div class="form-text small">Estimated cutting/stitching wastage</div>
                                </div>
                            </div>

                            <!-- Raw Materials Consumption Table -->
                            <div class="border rounded-3 p-3 bg-white mb-3">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2 pb-2 border-bottom">
                                    <h6 class="fw-bold mb-0 text-dark">
                                        <i class="bi bi-boxes text-primary me-1"></i> Raw Material Components Per Finished Garment Unit
                                    </h6>
                                    <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2" id="btnClearRecipeRows">Clear</button>
                                </div>

                                <!-- 1-Click Quick Material Chips -->
                                <div class="p-2 bg-light border rounded-2 mb-3">
                                    <div class="small fw-bold text-dark text-uppercase mb-2" style="font-size: 0.72rem;">
                                        <i class="bi bi-plus-circle me-1 text-primary"></i> 1-Click Quick Add Common Raw Materials:
                                    </div>
                                    <div class="d-flex flex-wrap gap-1" id="matQuickChips">
                                        <?php foreach ($materials as $m): ?>
                                            <button type="button" class="btn btn-sm btn-white border shadow-xs py-1 px-2 mat-quick-chip" 
                                                    data-id="<?= $m['id'] ?>" 
                                                    data-name="<?= clean($m['name']) ?>" 
                                                    data-unit="<?= clean($m['unit_of_measure']) ?>">
                                                + <?= clean($m['name']) ?> (<?= clean($m['unit_of_measure']) ?>)
                                            </button>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <div class="table-responsive border rounded-2 mb-2">
                                    <table class="table table-bordered align-middle mb-0" id="recipeTable">
                                        <thead class="table-light small">
                                            <tr>
                                                <th style="width: 45px;" class="text-center">#</th>
                                                <th style="min-width: 220px;">Raw Material *</th>
                                                <th style="width: 90px;" class="text-center">Unit</th>
                                                <th style="width: 145px;" class="text-center">Default / Pc *</th>
                                                <th style="width: 145px;" class="text-center">Bazo (Sleeves)</th>
                                                <th style="width: 145px;" class="text-center">Sendo (Sleeveless)</th>
                                                <th style="width: 145px;" class="text-center">Lot Color Match</th>
                                                <th style="width: 60px;" class="text-center">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="recipeTbody">
                                            <!-- Dynamically added rows -->
                                        </tbody>
                                    </table>
                                </div>

                                <div class="d-flex justify-content-between align-items-center pt-2">
                                    <button type="button" class="btn btn-outline-primary btn-sm fw-semibold" id="btnAddRecipeRow">
                                        <i class="bi bi-plus-circle me-1"></i> + Add Material Component
                                    </button>
                                    <span class="small text-muted">Total Recipe Materials: <strong id="lblRecipeMatCount" class="text-dark">0</strong></span>
                                </div>
                            </div>

                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-warning px-5 py-2 fw-bold shadow-sm text-dark">
                                    <i class="bi bi-check2-circle me-1"></i> Save Product Recipe (BOM)
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Configured Recipes Table -->
                <div class="card-modern">
                    <div class="card-modern-header d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-dark">Configured Product Recipes / BOMs</h6>
                        <span class="badge bg-light text-secondary border"><?= count($recipes) ?> Recipes</span>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Product</th>
                                        <th>Recipe Description</th>
                                        <th class="text-center">Wastage %</th>
                                        <th>Raw Material Components & Consumption / Piece</th>
                                        <th class="text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($recipes)): ?>
                                        <tr><td colspan="5" class="text-center py-4 text-muted">No product recipes configured yet.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($recipes as $r): 
                                            $items = $recipeItemsMap[$r['id']] ?? [];
                                        ?>
                                            <tr>
                                                <td>
                                                    <span class="fw-bold text-dark"><?= clean($r['product_name']) ?></span>
                                                    <div class="small text-muted"><?= clean($r['product_code']) ?> • <?= clean($r['product_type']) ?></div>
                                                </td>
                                                <td><?= clean($r['description'] ?: 'Standard BOM') ?></td>
                                                <td class="text-center">
                                                    <span class="badge bg-light text-dark border"><?= (float)$r['wastage_percent'] ?>%</span>
                                                </td>
                                                <td>
                                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                                        <?php foreach ($items as $it): ?>
                                                            <span class="badge bg-light text-dark border" style="font-size: 0.75rem;">
                                                                <?= clean($it['material_name']) ?>:
                                                                <?php if (!empty($it['qty_with_sleeves']) || !empty($it['qty_sleeveless'])): ?>
                                                                    <strong class="text-primary">Bazo: <?= (float)($it['qty_with_sleeves'] ?: $it['quantity_per_piece']) ?></strong> /
                                                                    <strong class="text-warning-emphasis">Sendo: <?= (float)($it['qty_sleeveless'] ?: $it['quantity_per_piece']) ?></strong>
                                                                    <?= clean($it['unit_of_measure']) ?>
                                                                <?php else: ?>
                                                                    <strong class="text-primary"><?= (float)$it['quantity_per_piece'] ?> <?= clean($it['unit_of_measure']) ?></strong>
                                                                <?php endif; ?>
                                                                <?php if (!empty($it['match_lot_colors'])): ?>
                                                                    <span class="badge bg-info-subtle text-info-emphasis border ms-1">Color Match</span>
                                                                <?php endif; ?>
                                                            </span>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </td>
                                                <td class="text-end">
                                                    <button type="button" class="btn btn-sm btn-outline-warning btn-edit-recipe" 
                                                            data-product-id="<?= $r['product_id'] ?>" 
                                                            data-desc="<?= clean($r['description']) ?>" 
                                                            data-wastage="<?= (float)$r['wastage_percent'] ?>" 
                                                            data-items='<?= json_encode($items) ?>'>
                                                        <i class="bi bi-pencil-square me-1"></i>Edit Recipe
                                                    </button>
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

            <!-- =============================================================== -->
            <!-- TAB 3: CATEGORIES                                              -->
            <!-- =============================================================== -->
            <div class="tab-pane fade" id="categoriesTab">
                <div class="card-modern mb-4">
                    <div class="card-modern-header">
                        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-plus-circle me-1 text-primary"></i> Add Product Category</h6>
                    </div>
                    <div class="card-modern-body">
                        <form method="POST" action="">
                            <input type="hidden" name="action" value="create_category">
                            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                            
                            <div class="row g-3 align-items-end">
                                <div class="col-12 col-md-4">
                                    <label class="form-label">Category Name *</label>
                                    <input type="text" name="name" class="form-control" placeholder="e.g. Knitwear & Sweaters" required>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label">Description</label>
                                    <input type="text" name="description" class="form-control" placeholder="Brief description of category">
                                </div>
                                <div class="col-12 col-md-2">
                                    <button type="submit" class="btn btn-primary w-100 fw-semibold">
                                        Save Category
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card-modern">
                    <div class="card-modern-header">
                        <h6 class="fw-bold mb-0 text-dark">Configured Product Categories</h6>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th style="width: 60px;">ID</th>
                                        <th>Category Name</th>
                                        <th>Description</th>
                                        <th>Associated Products</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($categories as $cat): ?>
                                        <tr>
                                            <td class="text-muted fw-bold">#<?= $cat['id'] ?></td>
                                            <td class="fw-bold text-dark"><i class="bi bi-folder2 text-primary me-1"></i><?= clean($cat['name']) ?></td>
                                            <td class="text-muted"><?= clean($cat['description'] ?: '—') ?></td>
                                            <td><span class="badge bg-primary-subtle text-primary fw-semibold"><?= $cat['product_count'] ?? 0 ?> products</span></td>
                                            <td><span class="badge bg-success-subtle text-success fw-semibold">Active</span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- =============================================================== -->
            <!-- TAB 4: VARIANTS: COLORS & SIZES                                 -->
            <!-- =============================================================== -->
            <div class="tab-pane fade" id="variantsTab">
                <div class="row g-4">
                    <!-- Colors Column -->
                    <div class="col-12 col-lg-7">
                        <div class="card-modern mb-3">
                            <div class="card-modern-header d-flex justify-content-between align-items-center">
                                <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-palette text-primary me-2"></i>Add Factory Color / Yarn Shade</h6>
                                <span class="badge bg-primary-subtle text-primary"><?= count($colors) ?> Colors Configured</span>
                            </div>
                            <div class="card-modern-body">
                                <form method="POST" action="">
                                    <input type="hidden" name="action" value="create_color">
                                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                    <div class="row g-2 align-items-end">
                                        <div class="col-12 col-sm-3">
                                            <label class="form-label small fw-semibold">Color Code *</label>
                                            <input type="text" name="color_code" class="form-control form-control-sm text-uppercase" placeholder="e.g. 1136" required>
                                        </div>
                                        <div class="col-12 col-sm-4">
                                            <label class="form-label small fw-semibold">Color Name *</label>
                                            <input type="text" name="name" class="form-control form-control-sm" placeholder="e.g. Black" required>
                                        </div>
                                        <div class="col-6 col-sm-2">
                                            <label class="form-label small fw-semibold">Shade</label>
                                            <input type="color" name="hex_code" class="form-control form-control-sm form-control-color w-100" value="#1a1a1a" title="Choose color">
                                        </div>
                                        <div class="col-6 col-sm-3">
                                            <label class="form-label small fw-semibold">Opening Yarn (KG)</label>
                                            <input type="number" name="yarn_stock_kg" class="form-control form-control-sm text-end" step="0.01" min="0" value="0.00">
                                        </div>
                                        <div class="col-12 d-flex justify-content-end pt-2">
                                            <button type="submit" class="btn btn-primary btn-sm fw-semibold px-4 shadow-sm">
                                                <i class="bi bi-plus-circle me-1"></i> Save Color & Yarn Stock
                                            </button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <div class="card-modern">
                            <div class="card-modern-header d-flex justify-content-between align-items-center">
                                <h6 class="fw-bold mb-0 text-dark">Configured Colors & Live Yarn Balances</h6>
                                <a href="<?= BASE_URL ?>modules/raw_materials/purchases.php" class="btn btn-xs btn-outline-primary py-1 px-2">
                                    <i class="bi bi-cart-plus me-1"></i> Inward Yarn Purchases
                                </a>
                            </div>
                            <div class="card-modern-body p-0">
                                <div class="table-responsive">
                                    <table class="table table-modern align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th style="width: 45px;">Shade</th>
                                                <th>Code</th>
                                                <th>Color Name</th>
                                                <th class="text-end">Yarn Stock</th>
                                                <th class="text-end" style="width: 130px;">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (empty($colors)): ?>
                                                <tr><td colspan="5" class="text-center py-4 text-muted">No colors configured yet. Add your first color above!</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($colors as $c): 
                                                    $stk = (float)($c['yarn_stock_kg'] ?? 0);
                                                    $hex = $c['hex_code'] ?: '#cccccc';
                                                ?>
                                                    <tr>
                                                        <td>
                                                            <span class="d-inline-block rounded-circle border shadow-xs" style="width: 24px; height: 24px; background-color: <?= clean($hex) ?>;"></span>
                                                        </td>
                                                        <td>
                                                            <span class="badge bg-light text-dark border font-monospace fw-bold"><?= clean($c['color_code'] ?: '-') ?></span>
                                                        </td>
                                                        <td class="fw-semibold text-dark">
                                                            <?= clean($c['name']) ?>
                                                            <?php if (!empty($c['lot_usage'])): ?>
                                                                <span class="badge bg-secondary-subtle text-secondary small ms-1" title="Used in lots"><?= $c['lot_usage'] ?> lots</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-end">
                                                            <?php if ($stk > 20): ?>
                                                                <span class="badge bg-success-subtle text-success fs-6 fw-bold"><?= number_format($stk, 2) ?> KG</span>
                                                            <?php elseif ($stk > 0): ?>
                                                                <span class="badge bg-warning-subtle text-warning-emphasis fs-6 fw-bold"><?= number_format($stk, 2) ?> KG</span>
                                                            <?php else: ?>
                                                                <span class="badge bg-danger-subtle text-danger fw-semibold">0.00 KG (Empty)</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-end">
                                                            <div class="btn-group btn-group-sm">
                                                                <a href="<?= BASE_URL ?>modules/raw_materials/purchases.php?color_id=<?= $c['id'] ?>" 
                                                                   class="btn btn-outline-success py-1 px-2" title="Purchase Yarn for this Color">
                                                                    <i class="bi bi-cart-plus"></i> Buy
                                                                </a>
                                                                <button type="button" class="btn btn-outline-secondary py-1 px-2 btn-edit-color"
                                                                        data-bs-toggle="modal"
                                                                        data-bs-target="#editColorModal"
                                                                        data-id="<?= $c['id'] ?>"
                                                                        data-code="<?= clean($c['color_code'] ?? '') ?>"
                                                                        data-name="<?= clean($c['name']) ?>"
                                                                        data-hex="<?= clean($hex) ?>"
                                                                        data-yarn="<?= $stk ?>"
                                                                        title="Edit Color">
                                                                    <i class="bi bi-pencil"></i>
                                                                </button>
                                                                <?php if ((int)($c['lot_usage'] ?? 0) === 0 && (int)($c['purchase_usage'] ?? 0) === 0): ?>
                                                                    <form method="POST" action="" class="d-inline" onsubmit="return confirm('Delete color \'<?= clean($c['name']) ?>\'?');">
                                                                        <input type="hidden" name="action" value="delete_color">
                                                                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                                                        <input type="hidden" name="color_id" value="<?= $c['id'] ?>">
                                                                        <button type="submit" class="btn btn-outline-danger py-1 px-2" title="Delete Color">
                                                                            <i class="bi bi-trash"></i>
                                                                        </button>
                                                                    </form>
                                                                <?php else: ?>
                                                                    <button type="button" class="btn btn-outline-secondary py-1 px-2 opacity-50" disabled 
                                                                            title="Cannot delete: used in <?= (int)$c['lot_usage'] ?> lot(s) / <?= (int)$c['purchase_usage'] ?> purchase(s)">
                                                                        <i class="bi bi-trash"></i>
                                                                    </button>
                                                                <?php endif; ?>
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

                    <!-- Sizes Column -->
                    <div class="col-12 col-lg-5">
                        <div class="card-modern mb-3">
                            <div class="card-modern-header d-flex justify-content-between align-items-center">
                                <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-rulers text-primary me-2"></i>Add Garment Size</h6>
                                <span class="badge bg-primary-subtle text-primary"><?= count($sizes) ?> Sizes</span>
                            </div>
                            <div class="card-modern-body">
                                <form method="POST" action="">
                                    <input type="hidden" name="action" value="create_size">
                                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                    <div class="row g-2">
                                        <div class="col-5">
                                            <input type="text" name="name" class="form-control" placeholder="Size Name (XX-Large)" required>
                                        </div>
                                        <div class="col-4">
                                            <input type="text" name="code" class="form-control" placeholder="Code (3XL)" required>
                                        </div>
                                        <div class="col-3">
                                            <button type="submit" class="btn btn-primary w-100 fw-semibold">Add</button>
                                        </div>
                                    </div>

                                    <div class="mt-2">
                                        <a class="small text-decoration-none text-primary fw-semibold d-inline-flex align-items-center" data-bs-toggle="collapse" href="#addSizeMeasurementsCollapse" role="button" aria-expanded="false">
                                            <i class="bi bi-rulers me-1"></i> + Default Measurements (Pattern Measurements - Optional)
                                        </a>
                                        <div class="collapse mt-2" id="addSizeMeasurementsCollapse">
                                            <div class="p-2 border rounded bg-light">
                                                <div class="row g-2 mb-2">
                                                    <div class="col-6">
                                                        <span class="badge bg-primary text-white d-block mb-1 text-center py-1">Panel Specs</span>
                                                        <div class="row g-1">
                                                            <div class="col-6"><input type="text" name="pla_length" class="form-control form-control-sm text-center" placeholder="Length"></div>
                                                            <div class="col-6"><input type="text" name="pla_width" class="form-control form-control-sm text-center" placeholder="Width"></div>
                                                            <div class="col-6"><input type="text" name="pla_border" class="form-control form-control-sm text-center" placeholder="Border"></div>
                                                            <div class="col-6"><input type="text" name="pla_mins" class="form-control form-control-sm text-center" placeholder="mins"></div>
                                                        </div>
                                                    </div>
                                                    <div class="col-6">
                                                        <span class="badge bg-info text-dark d-block mb-1 text-center py-1">Sleeves Specs</span>
                                                        <div class="row g-1">
                                                            <div class="col-6"><input type="text" name="bazo_length" class="form-control form-control-sm text-center" placeholder="Length"></div>
                                                            <div class="col-6"><input type="text" name="bazo_width" class="form-control form-control-sm text-center" placeholder="Width"></div>
                                                            <div class="col-6"><input type="text" name="bazo_border" class="form-control form-control-sm text-center" placeholder="Border"></div>
                                                            <div class="col-6"><input type="text" name="bazo_mins" class="form-control form-control-sm text-center" placeholder="mins"></div>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="text-muted" style="font-size: 0.72rem;">
                                                    <i class="bi bi-info-circle me-1"></i> Scheme columns 1-4 can also be updated later by clicking the "Edit" button.
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <div class="card-modern">
                            <div class="card-modern-header">
                                <h6 class="fw-bold mb-0 text-dark">Configured Sizes</h6>
                            </div>
                            <div class="card-modern-body p-0">
                                <div class="table-responsive">
                                    <table class="table table-modern mb-0">
                                        <thead>
                                            <tr>
                                                <th style="width: 60px;">Sort</th>
                                                <th>Size Name</th>
                                                <th style="width: 100px;">Code</th>
                                                <th class="text-end" style="width: 110px;">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (empty($sizes)): ?>
                                                <tr><td colspan="4" class="text-center py-4 text-muted">No sizes configured yet. Add your first size above!</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($sizes as $s): ?>
                                                    <tr>
                                                        <td><span class="badge bg-light text-dark border"><?= $s['sort_order'] ?></span></td>
                                                        <td class="fw-semibold text-dark">
                                                            <?= clean($s['name']) ?>
                                                            <?php if (!empty($s['measurements_json'])): ?>
                                                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle small ms-1" title="Pattern measurements configured"><i class="bi bi-rulers"></i></span>
                                                            <?php endif; ?>
                                                            <?php if (!empty($s['lot_usage'])): ?>
                                                                <span class="badge bg-secondary-subtle text-secondary small ms-1" title="Used in lots"><?= $s['lot_usage'] ?> lots</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td><span class="badge bg-primary-subtle text-primary font-monospace fw-bold"><?= clean($s['code']) ?></span></td>
                                                        <td class="text-end">
                                                            <div class="btn-group btn-group-sm">
                                                                <button type="button" class="btn btn-outline-secondary py-1 px-2 btn-edit-size"
                                                                        data-bs-toggle="modal"
                                                                        data-bs-target="#editSizeModal"
                                                                        data-id="<?= $s['id'] ?>"
                                                                        data-name="<?= clean($s['name']) ?>"
                                                                        data-code="<?= clean($s['code']) ?>"
                                                                        data-sort="<?= (int)$s['sort_order'] ?>"
                                                                        data-measurements='<?= htmlspecialchars($s['measurements_json'] ?: '{}') ?>'
                                                                        title="Edit Size">
                                                                    <i class="bi bi-pencil"></i>
                                                                </button>
                                                                <?php if ((int)($s['lot_usage'] ?? 0) === 0 && (int)($s['prod_usage'] ?? 0) === 0): ?>
                                                                    <form method="POST" action="" class="d-inline" onsubmit="return confirm('Delete size \'<?= clean($s['name']) ?>\'?');">
                                                                        <input type="hidden" name="action" value="delete_size">
                                                                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                                                        <input type="hidden" name="size_id" value="<?= $s['id'] ?>">
                                                                        <button type="submit" class="btn btn-outline-danger py-1 px-2" title="Delete Size">
                                                                            <i class="bi bi-trash"></i>
                                                                        </button>
                                                                    </form>
                                                                <?php else: ?>
                                                                    <button type="button" class="btn btn-outline-secondary py-1 px-2 opacity-50" disabled 
                                                                            title="Cannot delete: used in <?= (int)$s['lot_usage'] ?> lot(s)">
                                                                        <i class="bi bi-trash"></i>
                                                                    </button>
                                                                <?php endif; ?>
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
                </div>
            </div>
        </div>

    </div>

<!-- Duplicate Product Modal -->
<div class="modal fade" id="duplicateProductModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="duplicate_product">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="source_product_id" id="dup_source_product_id">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-dark"><i class="bi bi-copy text-info me-2"></i>Duplicate Product</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info py-2 px-3 small mb-3">
                        <i class="bi bi-info-circle-fill me-1"></i>
                        Copying <strong id="dup_source_label">Product</strong> with all its elements, rates, SAM &amp; LALA divisors. Duplicate bante hi Edit page khul jayega jahan aap naya part (jaise <strong>Upper Bazo</strong>) add ya change kar sakte hain.
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">New Product Name *</label>
                        <input type="text" name="name" id="dup_product_name" class="form-control fw-bold" placeholder="e.g. 3pc Cordset (Upper Bazo)" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">New Product Code *</label>
                        <input type="text" name="code" id="dup_product_code" class="form-control text-uppercase fw-bold" placeholder="e.g. PRD-CORD-3PC-BAZO" required>
                        <div class="form-text small">Auto-uniquified if this code already exists.</div>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="copy_recipe" id="dup_copy_recipe" value="1" checked>
                        <label class="form-check-label small fw-semibold" for="dup_copy_recipe">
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

<!-- Quick Add Category Modal -->
<div class="modal fade" id="addCategoryModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="create_category">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-dark"><i class="bi bi-folder-plus text-primary me-2"></i>Add Product Category</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Category Name *</label>
                        <input type="text" name="name" class="form-control" placeholder="e.g. Knitwear & Sweaters" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-control" rows="3" placeholder="Category notes or details..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary fw-semibold">Save Category</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Quick Edit Color Modal -->
<div class="modal fade" id="editColorModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_color">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="color_id" id="edit_color_id">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-dark"><i class="bi bi-pencil-square text-primary me-2"></i>Edit Color & Live Stock</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold">Color Code *</label>
                            <input type="text" name="color_code" id="edit_color_code" class="form-control text-uppercase" required>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold">Color Name *</label>
                            <input type="text" name="name" id="edit_color_name" class="form-control" required>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold">Color Shade Hex</label>
                            <div class="input-group">
                                <input type="color" name="hex_code" id="edit_color_hex" class="form-control form-control-color" value="#1a1a1a">
                                <input type="text" id="edit_color_hex_txt" class="form-control font-monospace" readonly>
                            </div>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold">Available Yarn Stock (KG)</label>
                            <input type="number" name="yarn_stock_kg" id="edit_color_yarn" class="form-control text-end fw-bold" step="0.01" min="0" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary fw-semibold">Update Color</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Quick Edit Size Modal -->
<div class="modal fade" id="editSizeModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_size">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="size_id" id="edit_size_id">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-dark"><i class="bi bi-pencil-square text-primary me-2"></i>Edit Garment Size & Pattern Measurements</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4 bg-light">
                    <div class="row g-3 mb-3 bg-white p-3 border rounded shadow-sm">
                        <div class="col-12 col-sm-5">
                            <label class="form-label small fw-semibold">Size Name *</label>
                            <input type="text" name="name" id="edit_size_name" class="form-control" placeholder="e.g. Medium (M)" required>
                        </div>
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-semibold">Short Code *</label>
                            <input type="text" name="code" id="edit_size_code" class="form-control text-uppercase" placeholder="e.g. M" required>
                        </div>
                        <div class="col-12 col-sm-3">
                            <label class="form-label small fw-semibold">Sort Order</label>
                            <input type="number" name="sort_order" id="edit_size_sort" class="form-control" min="1" required>
                        </div>
                    </div>

                    <!-- Measurements Section -->
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <h6 class="fw-bold text-dark mb-0"><i class="bi bi-rulers text-warning me-1"></i> Pattern Size & Cutting Measurements</h6>
                        <span class="badge bg-warning-subtle text-dark border">Lot Creation Default</span>
                    </div>
                    <p class="text-muted small mb-3">These measurements will automatically populate when this size is selected during lot creation.</p>

                    <!-- Body Panel & Sleeves -->
                    <div class="row g-2 mb-3">
                        <!-- Body Panel -->
                        <div class="col-12 col-md-6">
                            <div class="card border shadow-sm">
                                <div class="card-header bg-primary text-white py-1 small fw-bold">
                                    <i class="bi bi-square me-1"></i> Palla Measurements
                                </div>
                                <div class="card-body p-2 bg-white">
                                    <div class="row g-2">
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Length</label>
                                            <input type="text" name="pla_length" id="edit_size_pla_length" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="41">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Width</label>
                                            <input type="text" name="pla_width" id="edit_size_pla_width" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="15">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Border</label>
                                            <input type="text" name="pla_border" id="edit_size_pla_border" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="46">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">mins</label>
                                            <input type="text" name="pla_mins" id="edit_size_pla_mins" class="form-control form-control-sm text-center font-monospace fw-bold text-success" placeholder="7">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Sleeves -->
                        <div class="col-12 col-md-6">
                            <div class="card border shadow-sm">
                                <div class="card-header bg-info text-white py-1 small fw-bold">
                                    <i class="bi bi-diagram-2 me-1"></i> Sleeves Specs
                                </div>
                                <div class="card-body p-2 bg-white">
                                    <div class="row g-2">
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Length</label>
                                            <input type="text" name="bazo_length" id="edit_size_bazo_length" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="48">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Width</label>
                                            <input type="text" name="bazo_width" id="edit_size_bazo_width" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="14">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Border</label>
                                            <input type="text" name="bazo_border" id="edit_size_bazo_border" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="42">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">mins</label>
                                            <input type="text" name="bazo_mins" id="edit_size_bazo_mins" class="form-control form-control-sm text-center font-monospace fw-bold text-success" placeholder="7">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Scheme Columns 1-4 -->
                    <div class="card border shadow-sm">
                        <div class="card-header bg-warning text-dark py-1 small fw-bold d-flex justify-content-between align-items-center">
                            <span><i class="bi bi-palette me-1"></i> Size & Scheme Columns 1-4</span>
                        </div>
                        <div class="card-body p-2 bg-white">
                            <div class="table-responsive">
                                <table class="table table-bordered table-sm align-middle text-center mb-0" style="font-size: 0.8rem;">
                                    <thead class="table-light">
                                        <tr>
                                            <th style="width: 20%;">Measurements</th>
                                            <th style="width: 20%;">Col 1</th>
                                            <th style="width: 20%;">Col 2</th>
                                            <th style="width: 20%;">Col 3</th>
                                            <th style="width: 20%;">Col 4</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td class="fw-bold text-start ps-2">Length</td>
                                            <?php for ($i = 1; $i <= 4; $i++): ?>
                                                <td><input type="text" name="scheme_<?= $i ?>_length" id="edit_size_scheme_<?= $i ?>_length" class="form-control form-control-sm text-center font-monospace" placeholder="—"></td>
                                            <?php endfor; ?>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-start ps-2">Width</td>
                                            <?php for ($i = 1; $i <= 4; $i++): ?>
                                                <td><input type="text" name="scheme_<?= $i ?>_width" id="edit_size_scheme_<?= $i ?>_width" class="form-control form-control-sm text-center font-monospace" placeholder="—"></td>
                                            <?php endfor; ?>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-start ps-2">Border</td>
                                            <?php for ($i = 1; $i <= 4; $i++): ?>
                                                <td><input type="text" name="scheme_<?= $i ?>_border" id="edit_size_scheme_<?= $i ?>_border" class="form-control form-control-sm text-center font-monospace" placeholder="—"></td>
                                            <?php endfor; ?>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-start ps-2">mins</td>
                                            <?php for ($i = 1; $i <= 4; $i++): ?>
                                                <td><input type="text" name="scheme_<?= $i ?>_mins" id="edit_size_scheme_<?= $i ?>_mins" class="form-control form-control-sm text-center font-monospace text-success" placeholder="—"></td>
                                            <?php endfor; ?>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-circle me-1"></i> Update Size & Measurements</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/element_catalog_modal.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // 1. URL Hash-based Tab Switching (#products, #recipes, #variants, #categories)
    const hash = window.location.hash;
    if (hash) {
        const cleanHash = hash.replace('#', '');
        const triggerEl = document.querySelector(`button[data-bs-target="#${cleanHash}Tab"]`);
        if (triggerEl) {
            bootstrap.Tab.getOrCreateInstance(triggerEl).show();
        }
    }

    // 2. Real-Time Dynamic Garment Elements Repeater (Product Form)
    const pTbody = document.getElementById('prodElementsTbody');
    const lblCount = document.getElementById('lblProdElementsCount');
    const lblPcs = document.getElementById('lblProdPiecesCount');
    const lblPallas = document.getElementById('lblProdPallasCount');
    const lblPallaCost = document.getElementById('lblProdPallaCost');
    const lblSam = document.getElementById('lblProdTotalSam');
    const btnAddProdRow = document.getElementById('btnAddProdElementRow');

    function createProdRow(name = '', qty = 1, notes = '', sam = 0.0, ppp = 1.0, ppg = null, rpp = 0.0, pressDiv = '') {
        if (ppg === null || ppg === undefined) {
            ppg = (ppp > 0) ? (Math.round((qty / ppp) * 1000) / 1000) : qty;
        }
        if ((pressDiv === '' || pressDiv === null || pressDiv === undefined) && name && typeof window.getCatalogPressDivisor === 'function') {
            pressDiv = window.getCatalogPressDivisor(name);
        }
        const pcRate = (ppp > 0 && rpp > 0) ? (Math.round((rpp / ppp) * 100) / 100) : 0;
        const tr = document.createElement('tr');
        tr.className = 'prod-element-row';
        tr.innerHTML = `
            <td class="text-center fw-bold text-muted p-row-idx">1</td>
            <td>
                <input type="text" name="element_name[]" class="form-control form-control-sm fw-semibold" value="${escapeHtml(name)}" placeholder="e.g. Front, Sleeves, Pockets" list="garmentElementsDatalist" autocomplete="off" required>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <button type="button" class="btn btn-outline-secondary btn-pel-minus"><i class="bi bi-dash"></i></button>
                    <input type="number" step="any" min="0" name="element_qty[]" class="form-control text-center fw-bold pel-qty-val" value="${qty}" placeholder="1" required title="Pieces per garment">
                    <button type="button" class="btn btn-outline-secondary btn-pel-plus"><i class="bi bi-plus"></i></button>
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" step="any" min="0.01" name="pieces_per_palla[]" class="form-control text-center fw-bold pel-ppp-val" value="${ppp}" placeholder="1" required title="Cut pieces yielded from 1 Palla">
                    <span class="input-group-text px-1 small text-muted">pcs</span>
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" step="any" min="0" name="pallas_per_garment[]" class="form-control text-center fw-bold text-primary bg-light pel-ppg-val" value="${ppg}" placeholder="1.0" title="Pallas required per garment">
                    <span class="input-group-text px-1 small text-primary fw-bold">Palla</span>
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <span class="input-group-text px-1 small">Rs</span>
                    <input type="number" step="any" min="0" name="rate_per_palla[]" class="form-control text-center fw-bold text-success pel-rpp-val" value="${rpp}" placeholder="0.00" title="Rate per knitted Palla">
                </div>
                <div class="text-muted text-center pel-piece-rate-badge" style="font-size: 0.70rem;">
                    ${pcRate > 0 ? "Rs. " + pcRate.toFixed(2) + "/pc" : "—"}
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" step="any" min="0" name="element_sam[]" class="form-control text-center fw-bold text-primary pel-sam-val" value="${sam}" placeholder="0.0">
                    <span class="input-group-text px-1 small text-muted">m</span>
                </div>
            </td>
            <td>
                <input type="number" step="any" min="0" name="press_divisor[]" class="form-control form-control-sm text-center fw-bold text-info-emphasis el-press-div-input" value="${escapeHtml(String(pressDiv ?? ''))}" placeholder="Auto" title="LALA Press Divisor (2.5, 2, 1, 4, 12, or 0 = Skip)">
            </td>
            <td>
                <input type="text" name="element_notes[]" class="form-control form-control-sm" value="${escapeHtml(notes)}" placeholder="e.g. Cut 2 panels, ribbed cuffs, welt finish">
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-outline-danger btn-sm py-1 px-2 btn-pel-remove" title="Remove component">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        `;
        pTbody.appendChild(tr);
        bindProdRowEvents(tr);
        recalcProdTotals();
    }

    function bindProdRowEvents(tr) {
        const nameInp = tr.querySelector('input[name="element_name[]"]');
        const pressDivInp = tr.querySelector('.el-press-div-input');
        const minus = tr.querySelector('.btn-pel-minus');
        const plus = tr.querySelector('.btn-pel-plus');
        const qty = tr.querySelector('.pel-qty-val');
        const pppInput = tr.querySelector('.pel-ppp-val');
        const ppgInput = tr.querySelector('.pel-ppg-val');
        const rppInput = tr.querySelector('.pel-rpp-val');
        const sam = tr.querySelector('.pel-sam-val');
        const remove = tr.querySelector('.btn-pel-remove');
        const badge = tr.querySelector('.pel-piece-rate-badge');

        if (nameInp && pressDivInp) {
            nameInp.addEventListener('input', function() {
                if (pressDivInp.value === '' && typeof window.getCatalogPressDivisor === 'function') {
                    const catDiv = window.getCatalogPressDivisor(this.value);
                    if (catDiv !== '') pressDivInp.value = catDiv;
                }
            });
        }

        function updateRowPallaCalc(skipPpg = false) {
            const q = parseFloat(qty ? qty.value : 1) || 0;
            const ppp = parseFloat(pppInput ? pppInput.value : 1) || 1;
            const rpp = parseFloat(rppInput ? rppInput.value : 0) || 0;

            if (!skipPpg && ppp > 0) {
                ppgInput.value = Math.round((q / ppp) * 1000) / 1000;
            }
            const pcRate = (ppp > 0 && rpp > 0) ? (Math.round((rpp / ppp) * 100) / 100) : 0;
            if (badge) {
                badge.textContent = pcRate > 0 ? "Rs. " + pcRate.toFixed(2) + "/pc" : "—";
            }
            recalcProdTotals();
        }

        minus.addEventListener('click', function() {
            let v = parseFloat(qty.value) || 0;
            if (v > 1) {
                qty.value = Math.round((v - 1) * 100) / 100;
            } else if (v > 0.5) {
                qty.value = 0.5;
            } else if (v > 0.1) {
                qty.value = Math.max(0, Math.round((v - 0.1) * 100) / 100);
            }
            updateRowPallaCalc();
        });

        plus.addEventListener('click', function() {
            let v = parseFloat(qty.value) || 0;
            if (v >= 0 && v < 1) {
                qty.value = Math.round((v + 0.5) * 100) / 100;
            } else {
                qty.value = Math.round((v + 1) * 100) / 100;
            }
            updateRowPallaCalc();
        });

        qty.addEventListener('input', () => updateRowPallaCalc());
        if (pppInput) pppInput.addEventListener('input', () => updateRowPallaCalc());
        if (rppInput) rppInput.addEventListener('input', () => updateRowPallaCalc());

        if (ppgInput) {
            ppgInput.addEventListener('input', function() {
                const ppg = parseFloat(this.value) || 0;
                const q = parseFloat(qty.value) || 0;
                if (ppg > 0 && q > 0) {
                    pppInput.value = Math.round((q / ppg) * 100) / 100;
                }
                updateRowPallaCalc(true);
            });
        }

        if (sam) sam.addEventListener('input', recalcProdTotals);

        remove.addEventListener('click', function() {
            tr.remove();
            recalcProdTotals();
        });
    }

    function recalcProdTotals() {
        const rows = pTbody.querySelectorAll('.prod-element-row');
        let totalPcs = 0;
        let totalSam = 0;
        let totalPallas = 0;
        let totalPallaCost = 0;

        rows.forEach((r, i) => {
            r.querySelector('.p-row-idx').textContent = i + 1;
            const q = parseFloat(r.querySelector('.pel-qty-val').value) || 0;
            const s = parseFloat(r.querySelector('.pel-sam-val') ? r.querySelector('.pel-sam-val').value : 0) || 0;
            const ppg = parseFloat(r.querySelector('.pel-ppg-val') ? r.querySelector('.pel-ppg-val').value : 0) || 0;
            const rpp = parseFloat(r.querySelector('.pel-rpp-val') ? r.querySelector('.pel-rpp-val').value : 0) || 0;

            totalPcs += q;
            totalSam += (q * s);
            totalPallas += ppg;
            totalPallaCost += (ppg * rpp);
        });
        if (lblCount) lblCount.textContent = rows.length;
        if (lblPcs) lblPcs.textContent = (Math.round(totalPcs * 100) / 100) + ' pcs';
        if (lblPallas) lblPallas.textContent = (Math.round(totalPallas * 100) / 100) + ' Palla';
        if (lblPallaCost) lblPallaCost.textContent = 'Rs. ' + totalPallaCost.toFixed(2);
        if (lblSam) lblSam.textContent = totalSam.toFixed(1) + ' mins';
    }

    function escapeHtml(text) {
        if (!text) return '';
        return text.replace(/[&<>"']/g, function(m) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m];
        });
    }

    if (btnAddProdRow) {
        btnAddProdRow.addEventListener('click', function() {
            createProdRow('', 1, '', 0.0, 1.0, 1.0, 0.0);
            const inputs = pTbody.querySelectorAll('input[name="element_name[]"]');
            if (inputs.length) inputs[inputs.length - 1].focus();
        });
    }

    // Quick Add Chips for Products
    document.querySelectorAll('.prod-quick-chip').forEach(btn => {
        btn.addEventListener('click', function() {
            const name = this.getAttribute('data-name');
            const qty = parseFloat(this.getAttribute('data-qty')) || 1;
            const ppp = parseFloat(this.getAttribute('data-ppp')) || 1;
            const ppg = parseFloat(this.getAttribute('data-ppg')) || null;
            const rpp = parseFloat(this.getAttribute('data-rpp')) || 0;
            const sam = parseFloat(this.getAttribute('data-sam')) || 0.0;
            const notes = this.getAttribute('data-notes') || '';
            createProdRow(name, qty, notes, sam, ppp, ppg, rpp);
        });
    });

    // Clear Elements
    const btnClearProd = document.getElementById('btnProductClearElements');
    if (btnClearProd) {
        btnClearProd.addEventListener('click', function() {
            pTbody.innerHTML = '';
            recalcProdTotals();
        });
    }

    // Presets
    const pJacket = document.getElementById('btnProductPresetJacket');
    if (pJacket) {
        pJacket.addEventListener('click', function() {
            pTbody.innerHTML = '';
            createProdRow('Front Panel', 1, '1 panel = 1 front', 3.5, 1.0, 1.0, 20.0);
            createProdRow('Back Panel', 1, '1 panel = 1 back', 3.5, 1.0, 1.0, 20.0);
            createProdRow('Bazo / Sleeves', 2, '1 panel yields 2 sleeves', 4.0, 2.0, 1.0, 20.0);
            createProdRow('Pockets', 2, '1 panel yields 4 pockets (0.5 Palla)', 0.5, 4.0, 0.5, 20.0);
            createProdRow('Bon', 2, 'Ribbed bon finish', 2.0, 2.0, 1.0, 15.0);
            createProdRow('Gol Gala', 1, 'Ribbed neck collar', 1.5, 1.0, 1.0, 10.0);
        });
    }

    const pVest = document.getElementById('btnProductPresetVest');
    if (pVest) {
        pVest.addEventListener('click', function() {
            pTbody.innerHTML = '';
            createProdRow('Front Panel', 1, '1 panel = 1 front', 3.5, 1.0, 1.0, 20.0);
            createProdRow('Back Panel', 1, '1 panel = 1 back', 3.5, 1.0, 1.0, 20.0);
            createProdRow('Pockets', 2, '1 panel yields 4 pockets (0.5 Palla)', 0.5, 4.0, 0.5, 20.0);
            createProdRow('Gol Gala', 1, 'V-neck / round collar', 1.5, 1.0, 1.0, 10.0);
            createProdRow('Moday Tape', 2, 'Armhole ribs', 1.0, 2.0, 1.0, 10.0);
        });
    }

    const pSweater = document.getElementById('btnProductPresetSweater');
    if (pSweater) {
        pSweater.addEventListener('click', function() {
            pTbody.innerHTML = '';
            createProdRow('Front Panel', 1, '1 panel = 1 front', 3.5, 1.0, 1.0, 20.0);
            createProdRow('Back Panel', 1, '1 panel = 1 back', 3.5, 1.0, 1.0, 20.0);
            createProdRow('Bazo / Sleeves', 2, '1 panel yields 2 sleeves', 4.0, 2.0, 1.0, 20.0);
            createProdRow('Gol Gala', 1, 'Round neck rib', 1.5, 1.0, 1.0, 10.0);
            createProdRow('Bottom Hem', 1, 'Elasticated waist rib', 1.0, 1.0, 1.0, 10.0);
        });
    }

    const pCordset2 = document.getElementById('btnProductPresetCordset2');
    if (pCordset2) {
        pCordset2.addEventListener('click', function() {
            pTbody.innerHTML = '';
            const ptSel = document.querySelector('#createProductForm select[name="product_type"]');
            if (ptSel) ptSel.value = 'Cordset 2pc';
            createProdRow('Front', 1, 'Operator Copy: Front x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createProdRow('Back', 1, 'Factory Copy: Back x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createProdRow('Bazo', 2, 'Factory Copy: Bazo x 2', 0.0, 2.0, 1.0, 0.0, 2.5);
            createProdRow('Trouser', 2, 'Factory Copy: Trouser x 2', 0.0, 2.0, 1.0, 0.0, 2.5);
            createProdRow('Belt', 1, 'Band Plate Expenses: Belt x 1', 0.0, 1.0, 1.0, 0.0, 0);
            createProdRow('Golgala', 1, 'Band Plate Expenses: Golgala x 1', 0.0, 1.0, 1.0, 0.0, 0);
        });
    }

    const pCordset3 = document.getElementById('btnProductPresetCordset3');
    if (pCordset3) {
        pCordset3.addEventListener('click', function() {
            pTbody.innerHTML = '';
            const ptSel = document.querySelector('#createProductForm select[name="product_type"]');
            if (ptSel) ptSel.value = 'Cordset 3pc';
            createProdRow('Front', 1, 'Operator Copy: Front x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createProdRow('Back', 1, 'Factory Copy: Back x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createProdRow('Bazo', 2, 'Factory Copy: Bazo x 2', 0.0, 2.0, 1.0, 0.0, 2.5);
            createProdRow('Trouser', 2, 'Factory Copy: Trouser x 2', 0.0, 2.0, 1.0, 0.0, 2.5);
            createProdRow('Belt', 1, 'Band Plate Expenses: Belt x 1', 0.0, 1.0, 1.0, 0.0, 0);
            createProdRow('Golgala', 1, 'Band Plate Expenses: Golgala x 1', 0.0, 1.0, 1.0, 0.0, 0);
            createProdRow('Upper Front', 1, 'Operator Copy: Upper Front x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createProdRow('Upper Back', 1, 'Operator Copy: Upper Back x 1', 0.0, 1.0, 1.0, 0.0, 2.5);
            createProdRow('Upper Gala', 1, 'Band Plate Expenses: Upper Gala x 1', 0.0, 1.0, 1.0, 0.0, 0);
            createProdRow('Upper Moday', 1, 'Band Plate Expenses: Upper Moday x 1', 0.0, 1.0, 1.0, 0.0, 0);
        });
    }

    // Load initial default rows for product
    if (pTbody && pTbody.children.length === 0) {
        createProdRow('Front Panel', 1, 'Main front body', 3.5, 1.0, 1.0, 20.0);
        createProdRow('Back Panel', 1, 'Main back body', 3.5, 1.0, 1.0, 20.0);
        createProdRow('Bazo / Sleeves', 2, '1 panel yields 2 sleeves', 4.0, 2.0, 1.0, 20.0);
        createProdRow('Pockets', 2, '1 panel yields 4 pockets (0.5 Palla)', 0.5, 4.0, 0.5, 20.0);
    }

    // =========================================================================
    // 3. PRODUCT RECIPE / BOM BUILDER SCRIPT
    // =========================================================================
    const rawMaterialsList = <?= json_encode($materials) ?>;
    const recipesByProduct = <?= json_encode($recipesByProduct) ?>;
    const rTbody = document.getElementById('recipeTbody');
    const lblMatCount = document.getElementById('lblRecipeMatCount');
    const btnAddRecipeRow = document.getElementById('btnAddRecipeRow');
    const btnClearRecipe = document.getElementById('btnClearRecipeRows');
    const recipeProdSelect = document.getElementById('recipe_product_id');

    function createRecipeRow(matId = '', qty = '', unit = '', qtyBazo = '', qtySando = '', matchColors = 0) {
        const tr = document.createElement('tr');
        tr.className = 'recipe-row';

        if (!unit && matId) {
            const foundMat = rawMaterialsList.find(m => String(m.id) === String(matId));
            if (foundMat) {
                unit = foundMat.unit_of_measure;
            }
        }

        let matOptions = '<option value="">-- Choose Raw Material --</option>';
        rawMaterialsList.forEach(m => {
            const sel = (matId && String(matId) === String(m.id)) ? 'selected' : '';
            matOptions += `<option value="${m.id}" data-unit="${escapeHtml(m.unit_of_measure)}" ${sel}>${escapeHtml(m.name)} (${escapeHtml(m.unit_of_measure)}) [Stock: ${m.current_stock}]</option>`;
        });

        tr.innerHTML = `
            <td class="text-center fw-bold text-muted r-idx">1</td>
            <td>
                <select name="material_id[]" class="form-select form-select-sm fw-semibold sel-recipe-mat" required>
                    ${matOptions}
                </select>
            </td>
            <td class="text-center">
                <span class="badge bg-light text-dark border lbl-mat-unit">${unit || '—'}</span>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" name="quantity_per_piece[]" class="form-control text-center fw-bold inp-recipe-qty" value="${qty}" step="0.0001" min="0.0001" placeholder="e.g. 0.600" required>
                    <span class="input-group-text small lbl-input-unit">${unit || 'Qty'}</span>
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" name="qty_with_sleeves[]" class="form-control text-center fw-semibold text-primary" value="${qtyBazo ?? ''}" step="0.0001" min="0" placeholder="e.g. 0.600">
                    <span class="input-group-text small lbl-input-unit">${unit || 'Qty'}</span>
                </div>
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" name="qty_sleeveless[]" class="form-control text-center fw-semibold text-warning-emphasis" value="${qtySando ?? ''}" step="0.0001" min="0" placeholder="e.g. 0.500">
                    <span class="input-group-text small lbl-input-unit">${unit || 'Qty'}</span>
                </div>
            </td>
            <td>
                <select name="match_lot_colors[]" class="form-select form-select-sm">
                    <option value="0" ${!Number(matchColors) ? 'selected' : ''}>Fixed Material</option>
                    <option value="1" ${Number(matchColors) ? 'selected' : ''}>Match Lot Colors</option>
                </select>
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-outline-danger btn-sm py-1 px-2 btn-remove-recipe" title="Remove material">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        `;

        rTbody.appendChild(tr);
        bindRecipeRowEvents(tr);
        recalcRecipeTotals();
    }

    function bindRecipeRowEvents(tr) {
        const sel = tr.querySelector('.sel-recipe-mat');
        const unitBadge = tr.querySelector('.lbl-mat-unit');
        const inputUnit = tr.querySelector('.lbl-input-unit');
        const remove = tr.querySelector('.btn-remove-recipe');

        sel.addEventListener('change', function() {
            const selectedOpt = this.options[this.selectedIndex];
            const u = selectedOpt.getAttribute('data-unit') || '—';
            unitBadge.textContent = u;
            inputUnit.textContent = u;
        });

        remove.addEventListener('click', function() {
            tr.remove();
            recalcRecipeTotals();
        });
    }

    function recalcRecipeTotals() {
        const rows = rTbody.querySelectorAll('.recipe-row');
        rows.forEach((r, i) => {
            r.querySelector('.r-idx').textContent = i + 1;
        });
        if (lblMatCount) lblMatCount.textContent = rows.length;
    }

    if (btnAddRecipeRow) {
        btnAddRecipeRow.addEventListener('click', function() {
            createRecipeRow();
        });
    }

    if (btnClearRecipe) {
        btnClearRecipe.addEventListener('click', function() {
            rTbody.innerHTML = '';
            recalcRecipeTotals();
        });
    }

    // Material quick chips in Recipe tab
    document.querySelectorAll('.mat-quick-chip').forEach(btn => {
        btn.addEventListener('click', function() {
            const mId = this.getAttribute('data-id');
            const unit = this.getAttribute('data-unit');
            createRecipeRow(mId, '', unit);
        });
    });

    /**
     * Unified recipe loader: switches to Recipe tab, populates existing BOM if present,
     * or prepares a new BOM form for the given product.
     */
    function openRecipeForProduct(productId, productName = '') {
        if (!productId) return;

        // Switch to recipes tab
        const recipeTabBtn = document.querySelector('button[data-bs-target="#recipesTab"]');
        if (recipeTabBtn) {
            bootstrap.Tab.getOrCreateInstance(recipeTabBtn).show();
        }

        if (recipeProdSelect) {
            recipeProdSelect.value = productId;
        }

        const descInput = document.getElementById('recipe_description');
        const wastageInput = document.getElementById('recipe_wastage');

        const existing = recipesByProduct[productId];
        if (existing) {
            if (descInput) descInput.value = existing.description || (productName ? `Production Recipe for ${productName}` : 'Standard Production Recipe');
            if (wastageInput) wastageInput.value = existing.wastage_percent !== undefined ? existing.wastage_percent : 3.0;

            rTbody.innerHTML = '';
            if (existing.items && existing.items.length > 0) {
                existing.items.forEach(it => {
                    createRecipeRow(
                        it.material_id,
                        it.quantity_per_piece,
                        it.unit_of_measure,
                        it.qty_with_sleeves || '',
                        it.qty_sleeveless || '',
                        it.match_lot_colors || 0
                    );
                });
            } else {
                createRecipeRow();
            }
        } else {
            if (descInput) descInput.value = productName ? `Production Recipe for ${productName}` : 'Standard Production Recipe';
            if (wastageInput) wastageInput.value = 3.0;

            rTbody.innerHTML = '';
            createRecipeRow();
        }

        const recipeForm = document.getElementById('recipeForm');
        if (recipeForm) {
            recipeForm.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    // Row-wise Recipe trigger button on Product table
    document.querySelectorAll('.btn-recipe-trigger').forEach(btn => {
        btn.addEventListener('click', function() {
            const pId = this.getAttribute('data-product-id');
            const pName = this.getAttribute('data-product-name');
            openRecipeForProduct(pId, pName);
        });
    });

    // When product is changed in Recipe form dropdown
    if (recipeProdSelect) {
        recipeProdSelect.addEventListener('change', function() {
            const pId = this.value;
            if (pId) {
                const optText = this.options[this.selectedIndex] ? this.options[this.selectedIndex].text : '';
                const pName = optText.split('(')[0].trim();
                openRecipeForProduct(pId, pName);
            } else {
                const descInput = document.getElementById('recipe_description');
                const wastageInput = document.getElementById('recipe_wastage');
                if (descInput) descInput.value = '';
                if (wastageInput) wastageInput.value = 3.0;
                rTbody.innerHTML = '';
                recalcRecipeTotals();
            }
        });
    }

    // Action button on Recipe table: "Edit Recipe"
    document.querySelectorAll('.btn-edit-recipe').forEach(btn => {
        btn.addEventListener('click', function() {
            const pId = this.getAttribute('data-product-id');
            const row = this.closest('tr');
            const pName = row ? (row.querySelector('td .fw-bold') ? row.querySelector('td .fw-bold').textContent.trim() : '') : '';
            openRecipeForProduct(pId, pName);
        });
    });

    // Helper function to populate Color Edit Modal
    function populateColorEdit(btn) {
        if (!btn) return;
        const id = btn.getAttribute('data-id') || '';
        const code = btn.getAttribute('data-code') || '';
        const name = btn.getAttribute('data-name') || '';
        const hex = btn.getAttribute('data-hex') || '#2563eb';
        const yarn = btn.getAttribute('data-yarn') || '0';

        const elId = document.getElementById('edit_color_id');
        const elCode = document.getElementById('edit_color_code');
        const elName = document.getElementById('edit_color_name');
        const elHex = document.getElementById('edit_color_hex');
        const elHexTxt = document.getElementById('edit_color_hex_txt');
        const elYarn = document.getElementById('edit_color_yarn');

        if (elId) elId.value = id;
        if (elCode) elCode.value = code;
        if (elName) elName.value = name;
        if (elHex) elHex.value = hex;
        if (elHexTxt) elHexTxt.value = hex;
        if (elYarn) elYarn.value = yarn;
    }

    // Color edit modal handler
    const editColorModalEl = document.getElementById('editColorModal');
    if (editColorModalEl) {
        editColorModalEl.addEventListener('show.bs.modal', function(event) {
            const btn = event.relatedTarget || document.activeElement;
            if (btn && btn.classList && btn.classList.contains('btn-edit-color')) {
                populateColorEdit(btn);
            }
        });

        const hexInp = document.getElementById('edit_color_hex');
        if (hexInp) {
            hexInp.addEventListener('input', function() {
                const hexTxt = document.getElementById('edit_color_hex_txt');
                if (hexTxt) hexTxt.value = this.value;
            });
        }
    }

    // Size edit modal helper
    function populateSizeEdit(btn) {
        if (!btn) return;
        const elId = document.getElementById('edit_size_id');
        const elName = document.getElementById('edit_size_name');
        const elCode = document.getElementById('edit_size_code');
        const elSort = document.getElementById('edit_size_sort');

        if (elId) elId.value = btn.getAttribute('data-id') || '';
        if (elName) elName.value = btn.getAttribute('data-name') || '';
        if (elCode) elCode.value = btn.getAttribute('data-code') || '';
        if (elSort) elSort.value = btn.getAttribute('data-sort') || '1';

        // Populate pattern measurements
        try {
            const raw = btn.getAttribute('data-measurements') || '';
            const m = raw ? JSON.parse(raw) : {};
            const pla = m.pla || {};
            const bazo = m.bazo || {};
            const scheme = m.scheme || {};

            const setVal = (id, val) => {
                const el = document.getElementById(id);
                if (el) el.value = (val !== undefined && val !== null) ? val : '';
            };

            setVal('edit_size_pla_length', pla.length);
            setVal('edit_size_pla_width', pla.width);
            setVal('edit_size_pla_border', pla.border);
            setVal('edit_size_pla_mins', pla.mins);

            setVal('edit_size_bazo_length', bazo.length);
            setVal('edit_size_bazo_width', bazo.width);
            setVal('edit_size_bazo_border', bazo.border);
            setVal('edit_size_bazo_mins', bazo.mins);

            for (let i = 1; i <= 4; i++) {
                const col = scheme[i] || {};
                setVal(`edit_size_scheme_${i}_length`, col.length);
                setVal(`edit_size_scheme_${i}_width`, col.width);
                setVal(`edit_size_scheme_${i}_border`, col.border);
                setVal(`edit_size_scheme_${i}_mins`, col.mins);
            }
        } catch (e) {
            console.error('Error parsing size measurements', e);
        }
    }

    // Size edit modal handler
    const editSizeModalEl = document.getElementById('editSizeModal');
    if (editSizeModalEl) {
        editSizeModalEl.addEventListener('show.bs.modal', function(event) {
            const btn = event.relatedTarget || document.activeElement;
            if (btn && btn.classList && btn.classList.contains('btn-edit-size')) {
                populateSizeEdit(btn);
            }
        });
    }

    // Global click delegation as bulletproof fallback for both buttons
    document.addEventListener('click', function(e) {
        const colorBtn = e.target.closest('.btn-edit-color');
        if (colorBtn) {
            populateColorEdit(colorBtn);
            if (editColorModalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(editColorModalEl).show();
            }
            return;
        }

        const sizeBtn = e.target.closest('.btn-edit-size');
        if (sizeBtn) {
            populateSizeEdit(sizeBtn);
            if (editSizeModalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(editSizeModalEl).show();
            }
            return;
        }

        const dupBtn = e.target.closest('.btn-duplicate-product');
        if (dupBtn) {
            const srcId = dupBtn.getAttribute('data-id') || '';
            const srcName = dupBtn.getAttribute('data-name') || '';
            const srcCode = dupBtn.getAttribute('data-code') || '';
            const hasRecipe = dupBtn.getAttribute('data-has-recipe') === '1';

            const idEl = document.getElementById('dup_source_product_id');
            const lblEl = document.getElementById('dup_source_label');
            const nameEl = document.getElementById('dup_product_name');
            const codeEl = document.getElementById('dup_product_code');
            const recEl = document.getElementById('dup_copy_recipe');
            if (idEl) idEl.value = srcId;
            if (lblEl) lblEl.textContent = srcName + ' (' + srcCode + ')';
            if (nameEl) nameEl.value = srcName + ' (Copy)';
            if (codeEl) codeEl.value = (srcCode ? srcCode + '-COPY' : 'PRD-COPY');
            if (recEl) recEl.checked = hasRecipe;

            const dupModalEl = document.getElementById('duplicateProductModal');
            if (dupModalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(dupModalEl).show();
                setTimeout(() => { if (nameEl) { nameEl.focus(); nameEl.select(); } }, 200);
            }
            return;
        }
    });
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
