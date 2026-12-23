<?php
/**
 * Garment Manufacturing ERP - Create New Production Lot
 * Includes: Shift Types (Single/Double), Operator Assignments, Unique Lot Number Validation,
 * Smart Color Codes (Double-Sorted by Frequency + Available Yarn Stock),
 * Fast Single-Size vs Multi-Size Mode, and Style Anatomy Breakdown (With Sleeves vs Sleeveless).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$pageTitle = 'Create New Lot';
$activeNav = 'create_lot';
$db = get_db();

// Auto-generated Unique Lot Number suggestion
$suggestedLotNumber = generate_doc_number('LOT-', 'lots', 'lot_number');

// Fetch products
$products = $db->query("SELECT p.*, c.name AS category_name, wt.name AS template_name 
                        FROM products p 
                        LEFT JOIN product_categories c ON p.category_id = c.id 
                        LEFT JOIN workflow_templates wt ON p.default_workflow_template_id = wt.id
                        WHERE p.is_active = 1 ORDER BY p.name ASC")->fetchAll();

// Fetch ONLY Machine Operators for Lot Assignment
$operatorSql = "SELECT DISTINCT w.id, w.code, w.name, w.worker_type, w.rate_per_minute 
                FROM workers w 
                LEFT JOIN departments d ON w.department_id = d.id 
                WHERE w.is_active = 1 
                  AND (
                      d.name LIKE '%Operator%' 
                      OR d.name LIKE '%Knitt%' 
                      OR d.code = 'DEP-KNIT'
                      OR w.id IN (
                          SELECT wo.worker_id 
                          FROM worker_operations wo 
                          JOIN operations o ON wo.operation_id = o.id 
                          WHERE o.code = 'OP-OPERATOR' OR o.name LIKE '%Operator%'
                      )
                      OR w.name LIKE '%Operator%'
                      OR w.worker_type LIKE '%Operator%'
                  )
                ORDER BY w.name ASC";
$operators = $db->query($operatorSql)->fetchAll();

// Fallback to all active workers only if no specific operator is configured yet
if (empty($operators)) {
    $operators = $db->query("SELECT id, code, name, worker_type, rate_per_minute FROM workers WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
}

// Fetch Colors double-sorted: 1st by Historical Lot Frequency, 2nd by Available Yarn Stock, 3rd by Code
$colorSql = "SELECT c.*, 
                    COALESCE((SELECT COUNT(DISTINCT lv.lot_id) FROM lot_variants lv WHERE lv.color_id = c.id), 0) AS usage_count
             FROM colors c 
             ORDER BY usage_count DESC, c.yarn_stock_kg DESC, c.color_code ASC";
$colors = $db->query($colorSql)->fetchAll();

// Fetch Sizes
$sizes = $db->query("SELECT * FROM sizes ORDER BY sort_order ASC, id ASC")->fetchAll();

// Prefetch all product elements for instant real-time anatomy and cutting calculation
$allProductElements = $db->query("SELECT * FROM product_elements ORDER BY product_id ASC, sort_order ASC, id ASC")->fetchAll();
$productElementsMap = [];
foreach ($allProductElements as $pe) {
    $productElementsMap[$pe['product_id']][] = [
        'id' => (int)$pe['id'],
        'name' => $pe['element_name'],
        'quantity' => (float)$pe['quantity'],
        'notes' => $pe['notes'] ?? ''
    ];
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $lotNumber = trim($_POST['lot_number'] ?? '');
    $lotDate = trim($_POST['lot_date'] ?? date('Y-m-d'));
    $productId = (int)($_POST['product_id'] ?? 0);
    $designNumber = trim($_POST['design_number'] ?? '');
    $designId = !empty($_POST['design_id']) ? (int)$_POST['design_id'] : null;
    
    // Operator & Shift assignment
    $shiftType = in_array($_POST['shift_type'] ?? '', ['Single Shift', 'Double Shift']) ? $_POST['shift_type'] : 'Single Shift';
    $operatorId = !empty($_POST['operator_id']) ? (int)$_POST['operator_id'] : null;
    $nightOperatorId = ($shiftType === 'Double Shift' && !empty($_POST['night_operator_id'])) ? (int)$_POST['night_operator_id'] : null;
    $supervisor = trim($_POST['supervisor_name'] ?? '');
    $expectedDate = !empty($_POST['expected_date']) ? trim($_POST['expected_date']) : null;
    $instructions = trim($_POST['instructions'] ?? '');

    // Sizing Mode
    $sizeMode = ($_POST['size_mode'] ?? 'Single Size') === 'Multi Size' ? 'Multi Size' : 'Single Size';
    $singleSizeId = !empty($_POST['single_size_id']) ? (int)$_POST['single_size_id'] : null;

    // Style Anatomy Breakdown (With Sleeves vs Sleeveless)
    $hasAnatomyVariants = !empty($_POST['has_anatomy_variants']) ? 1 : 0;
    $sleevedQty = (int)($_POST['with_sleeves_qty'] ?? 0);
    $sleevelessQty = (int)($_POST['sleeveless_qty'] ?? 0);
    $anatomyBreakdown = null;
    if ($hasAnatomyVariants) {
        $anatomyBreakdown = json_encode([
            'with_sleeves' => $sleevedQty,
            'sleeveless' => $sleevelessQty,
            'notes' => trim($_POST['anatomy_notes'] ?? '')
        ]);
    }

    $entryMode = trim($_POST['entry_mode'] ?? 'single_fast');
    $matrixRows = $_POST['matrix_rows'] ?? [];
    $items = $_POST['items'] ?? [];
    $singleColors = $_POST['single_colors'] ?? [];

    if (empty($lotNumber) || $productId <= 0) {
        $error = 'Lot number and product are required.';
    } else {
        // Enforce strict uniqueness of lot_number
        $stmt = $db->prepare("SELECT id FROM lots WHERE lot_number = ?");
        $stmt->execute([$lotNumber]);
        if ($stmt->fetch()) {
            $error = "Lot number '$lotNumber' already exists! Please choose or generate a unique lot number.";
        } else {
            $totalPieces = 0;
            $usedColors = [];
            $usedSizes = [];
            $aggregated = [];

            // 1. Process Itemized Rows (Color Dropdown + Size Dropdown per row)
            if (!empty($items) && is_array($items)) {
                foreach ($items as $item) {
                    $cId = (int)($item['color_id'] ?? 0);
                    $sId = (int)($item['size_id'] ?? 0);
                    $q = (int)($item['quantity'] ?? 0);
                    $cCode = trim($item['color_code'] ?? '');

                    if ($cId > 0 && $sId > 0 && $q > 0) {
                        $key = $cId . '_' . $sId;
                        if (isset($aggregated[$key])) {
                            $aggregated[$key]['quantity'] += $q;
                        } else {
                            $aggregated[$key] = [
                                'color_id' => $cId,
                                'color_code' => $cCode,
                                'size_id' => $sId,
                                'quantity' => $q
                            ];
                        }
                        $usedColors[$cId] = true;
                        $usedSizes[$sId] = true;
                        $totalPieces += $q;
                    }
                }
            }

            // 2. Fallback: Process Single Colors (if items was empty)
            if (empty($aggregated) && !empty($singleColors) && is_array($singleColors)) {
                $fallbackSizeId = !empty($singleSizeId) ? $singleSizeId : (!empty($sizes) ? (int)$sizes[0]['id'] : 1);
                foreach ($singleColors as $sc) {
                    $cId = (int)($sc['color_id'] ?? 0);
                    $q = (int)($sc['quantity'] ?? 0);
                    $cCode = trim($sc['color_code'] ?? '');
                    if ($cId > 0 && $q > 0) {
                        $key = $cId . '_' . $fallbackSizeId;
                        if (isset($aggregated[$key])) {
                            $aggregated[$key]['quantity'] += $q;
                        } else {
                            $aggregated[$key] = [
                                'color_id' => $cId,
                                'color_code' => $cCode,
                                'size_id' => $fallbackSizeId,
                                'quantity' => $q
                            ];
                        }
                        $usedColors[$cId] = true;
                        $usedSizes[$fallbackSizeId] = true;
                        $totalPieces += $q;
                    }
                }
            }

            // 3. Fallback: Process Dynamic Matrix Rows (if items was empty)
            if (empty($aggregated) && !empty($matrixRows) && is_array($matrixRows)) {
                foreach ($matrixRows as $row) {
                    $cId = (int)($row['color_id'] ?? 0);
                    $cCode = trim($row['color_code'] ?? '');
                    $sizesArr = $row['sizes'] ?? [];
                    if ($cId > 0 && is_array($sizesArr)) {
                        foreach ($sizesArr as $sId => $q) {
                            $sId = (int)$sId;
                            $q = (int)$q;
                            if ($sId > 0 && $q > 0) {
                                $key = $cId . '_' . $sId;
                                if (isset($aggregated[$key])) {
                                    $aggregated[$key]['quantity'] += $q;
                                } else {
                                    $aggregated[$key] = [
                                        'color_id' => $cId,
                                        'color_code' => $cCode,
                                        'size_id' => $sId,
                                        'quantity' => $q
                                    ];
                                }
                                $usedColors[$cId] = true;
                                $usedSizes[$sId] = true;
                                $totalPieces += $q;
                            }
                        }
                    }
                }
            }

            $validVariants = array_values($aggregated);
            $totalColors = count($usedColors);
            $totalSizes = count($usedSizes);
            if ($totalSizes === 1) {
                $sizeMode = 'Single Size';
                $singleSizeId = (int)array_key_first($usedSizes);
            } else {
                $sizeMode = 'Multi Size';
                $singleSizeId = null;
            }

            // Optional elements filter (if user unchecked optional components like Pocket)
            $includedElementIds = array_map('intval', (array)($_POST['included_elements'] ?? []));
            $hasElementSelection = !empty($_POST['elements_configured']);
            $excludedElementIds = [];
            $prodElementsAll = $productElementsMap[$productId] ?? [];
            $prodElementsActive = $prodElementsAll;
            if ($hasElementSelection && !empty($prodElementsAll)) {
                $prodElementsActive = [];
                foreach ($prodElementsAll as $peItem) {
                    $peIdInt = (int)($peItem['id'] ?? 0);
                    if ($peIdInt > 0 && !in_array($peIdInt, $includedElementIds, true)) {
                        $excludedElementIds[] = $peIdInt;
                    } else {
                        $prodElementsActive[] = $peItem;
                    }
                }
            }

            if ($totalPieces <= 0 || empty($validVariants)) {
                $error = 'Please enter valid planned quantities for at least one color.';
            } elseif ($hasAnatomyVariants && ($sleevedQty + $sleevelessQty) !== $totalPieces) {
                $error = "Style Anatomy breakdown sum (" . ($sleevedQty + $sleevelessQty) . " pcs) must match Total Planned Pieces ($totalPieces pcs).";
            } else {
                // Compute calculated element requirements for permanent lot tracking
                if ($hasAnatomyVariants || !empty($excludedElementIds)) {
                    $effSleeved = $hasAnatomyVariants ? $sleevedQty : $totalPieces;
                    $effSleeveless = $hasAnatomyVariants ? $sleevelessQty : 0;
                    $calcReq = calculate_lot_element_requirements(
                        $prodElementsActive,
                        $totalPieces,
                        (bool)$hasAnatomyVariants,
                        ['with_sleeves' => $effSleeved, 'sleeveless' => $effSleeveless]
                    );
                    $anatomyBreakdown = json_encode([
                        'with_sleeves' => $effSleeved,
                        'sleeveless' => $effSleeveless,
                        'excluded_elements' => $excludedElementIds,
                        'notes' => trim($_POST['anatomy_notes'] ?? ''),
                        'elements' => $calcReq['elements'],
                        'total_cut_pieces' => $calcReq['total_cut_pieces']
                    ], JSON_UNESCAPED_UNICODE);
                }

                $db->beginTransaction();
                try {
                    $totalColors = count($usedColors);
                    $totalSizes = count($usedSizes);

                    $machineName = trim($_POST['machine_name'] ?? 'CMS 430');

                    // Collect Pattern Measurements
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

                    // Insert Lot Master
                    $stmt = $db->prepare("INSERT INTO lots 
                        (lot_number, lot_date, product_id, design_number, design_id, shift_type, machine_name, operator_id, night_operator_id, 
                         supervisor_name, expected_date, instructions, total_pieces, total_colors, total_sizes, 
                         size_mode, single_size_id, has_anatomy_variants, anatomy_breakdown, measurements_json, status, created_by) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Draft', ?)");
                    $stmt->execute([
                        $lotNumber,
                        $lotDate,
                        $productId,
                        $designNumber ?: null,
                        $designId,
                        $shiftType,
                        $machineName,
                        $operatorId,
                        $nightOperatorId,
                        $supervisor,
                        $expectedDate,
                        $instructions,
                        $totalPieces,
                        $totalColors,
                        $totalSizes,
                        $sizeMode,
                        $singleSizeId,
                        $hasAnatomyVariants,
                        $anatomyBreakdown,
                        $measurementsJson,
                        $_SESSION['user_id'] ?? null
                    ]);
                    $lotId = (int)$db->lastInsertId();

                    // Optional Garment Photo / Sketch Upload
                    if (isset($_FILES['sketch_image']) && $_FILES['sketch_image']['error'] === UPLOAD_ERR_OK) {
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
                                $db->prepare("UPDATE lots SET sketch_image = ? WHERE id = ?")
                                   ->execute(['uploads/lots/' . $fileName, $lotId]);
                            }
                        }
                    }

                    // Purge any stale/orphaned variants for this lot ID
                    $db->prepare("DELETE FROM lot_variants WHERE lot_id = ?")->execute([$lotId]);

                    // Insert Lot Variants with Color Code
                    $vStmt = $db->prepare("INSERT INTO lot_variants (lot_id, color_id, color_code, size_id, quantity) 
                                           VALUES (?, ?, ?, ?, ?) 
                                           ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity), color_code = VALUES(color_code)");
                    foreach ($validVariants as $var) {
                        // resolve color_code if blank
                        $cCode = $var['color_code'];
                        if (empty($cCode)) {
                            foreach ($colors as $cItem) {
                                if ($cItem['id'] == $var['color_id']) {
                                    $cCode = $cItem['color_code'] ?: $cItem['name'];
                                    break;
                                }
                            }
                        }
                        $vStmt->execute([$lotId, $var['color_id'], $cCode, $var['size_id'], $var['quantity']]);
                    }

                    // Assign Workflow Snapshot (Design override > Product default > Standard template 1)
                    $templateId = 0;
                    if ($designId) {
                        $dStmt = $db->prepare("SELECT workflow_template_id FROM designs WHERE id = ?");
                        $dStmt->execute([$designId]);
                        $tId = (int)$dStmt->fetchColumn();
                        if ($tId > 0) $templateId = $tId;
                    }
                    if ($templateId <= 0) {
                        $pStmt = $db->prepare("SELECT default_workflow_template_id FROM products WHERE id = ?");
                        $pStmt->execute([$productId]);
                        $tId = (int)$pStmt->fetchColumn();
                        if ($tId > 0) $templateId = $tId;
                    }
                    $pRow = null;
                    $pTypeStmt = $db->prepare("SELECT p.product_type, p.name, p.code, pc.name AS category_name FROM products p LEFT JOIN product_categories pc ON p.category_id = pc.id WHERE p.id = ?");
                    $pTypeStmt->execute([$productId]);
                    $pRow = $pTypeStmt->fetch();

                    if ($templateId <= 0 && $pRow) {
                        if (!empty($pRow['product_type'])) {
                            $wtStmt = $db->prepare("SELECT id FROM workflow_templates WHERE is_active = 1 AND LOWER(product_type) = LOWER(?) ORDER BY id ASC LIMIT 1");
                            $wtStmt->execute([trim($pRow['product_type'])]);
                            $tId = (int)$wtStmt->fetchColumn();
                            if ($tId > 0) $templateId = $tId;
                        }
                        if ($templateId <= 0) {
                            $prodText = strtolower(trim(($pRow['name'] ?? '') . ' ' . ($pRow['code'] ?? '') . ' ' . ($pRow['product_type'] ?? '') . ' ' . ($pRow['category_name'] ?? '')));
                            $matchKeywords = ['shawl' => 'shawl', 'coati' => 'coati', 'fulzip' => 'fulzip', 'zipper' => 'fulzip', 'cordset' => 'cordset', 'sando' => 'sando'];
                            foreach ($matchKeywords as $needle => $wtNeedle) {
                                if (strpos($prodText, $needle) !== false) {
                                    $wtStmt = $db->prepare("SELECT id FROM workflow_templates WHERE is_active = 1 AND (LOWER(name) LIKE ? OR LOWER(product_type) LIKE ?) ORDER BY id ASC LIMIT 1");
                                    $wtStmt->execute(['%' . $wtNeedle . '%', '%' . $wtNeedle . '%']);
                                    $tId = (int)$wtStmt->fetchColumn();
                                    if ($tId > 0) {
                                        $templateId = $tId;
                                        break;
                                    }
                                }
                            }
                        }
                    }
                    if ($templateId <= 0) {
                        $templateId = 1;
                    }

                    // Get template steps
                    $stepQuery = $db->prepare("SELECT * FROM workflow_template_steps WHERE template_id = ? ORDER BY sequence ASC");
                    $stepQuery->execute([$templateId]);
                    $templateSteps = $stepQuery->fetchAll();

                    // Purge any pre-existing or orphaned workflow steps for this lot ID
                    $db->prepare("DELETE FROM lot_workflow_steps WHERE lot_id = ?")->execute([$lotId]);

                    $insertStep = $db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) 
                                                VALUES (?, ?, ?, ?, 'Pending') 
                                                ON DUPLICATE KEY UPDATE sequence = VALUES(sequence), is_mandatory = VALUES(is_mandatory)");
                    $insertedOps = [];

                    if (empty($templateSteps)) {
                        $allOps = $db->query("SELECT id, sequence, is_mandatory FROM operations ORDER BY sequence ASC")->fetchAll();
                        foreach ($allOps as $op) {
                            $opId = (int)$op['id'];
                            if (isset($insertedOps[$opId])) continue;
                            $insertedOps[$opId] = true;
                            $insertStep->execute([$lotId, $opId, $op['sequence'], $op['is_mandatory']]);
                        }
                    } else {
                        // Filter out irrelevant neck/moday steps when product elements explicitly exclude them (e.g. Cut Shawl)
                        $prodTextForFilter = strtolower(trim(($pRow['name'] ?? '') . ' ' . ($pRow['code'] ?? '') . ' ' . ($pRow['category_name'] ?? '')));
                        $isShawlProduct = (strpos($prodTextForFilter, 'shawl') !== false);
                        $hasModayEl = false;
                        $hasVGalaEl = false;
                        foreach ($prodElementsActive as $peChk) {
                            $enChk = (string)($peChk['element_name'] ?? '');
                            if (preg_match('/(moday|armhole|موڈھ|موڈے)/iu', $enChk)) $hasModayEl = true;
                            if (preg_match('/(\bv\b|vgents|gala|neck|collar|گلا|گلہ)/iu', $enChk)) $hasVGalaEl = true;
                        }

                        // Load operation codes/names for smart filtering
                        $opMetaRows = $db->query("SELECT id, code, name FROM operations")->fetchAll(PDO::FETCH_ASSOC);
                        $opMetaMap = [];
                        foreach ($opMetaRows as $om) {
                            $opMetaMap[(int)$om['id']] = $om;
                        }

                        foreach ($templateSteps as $step) {
                            $opId = (int)$step['operation_id'];
                            if (isset($insertedOps[$opId])) continue;

                            $opMeta = $opMetaMap[$opId] ?? null;
                            if ($opMeta && !empty($prodElementsActive)) {
                                $opCodeL = strtolower(trim($opMeta['code'] ?? ''));
                                $opNameL = strtolower(trim($opMeta['name'] ?? ''));
                                // Skip VGents on Shawl products without V/Gala elements
                                if ($isShawlProduct && !$hasVGalaEl && (strpos($opCodeL, 'vgents') !== false || strpos($opNameL, 'vgents') !== false)) {
                                    continue;
                                }
                                // Skip moday only on Shawl products without a Moday element, or when Anatomy is ON with 0 sleeveless pieces
                                if ((($isShawlProduct && !$hasModayEl) || ($hasAnatomy && $sleevelessQty <= 0)) && (strpos($opCodeL, 'moday') !== false || strpos($opNameL, 'moday') !== false)) {
                                    continue;
                                }
                            }

                            $insertedOps[$opId] = true;
                            $insertStep->execute([$lotId, $opId, $step['sequence'], $step['is_mandatory']]);
                        }
                    }

                    // Status History Initial Entry
                    $hStmt = $db->prepare("INSERT INTO lot_status_history (lot_id, old_status, new_status, remarks, changed_by) VALUES (?, 'Draft', 'Draft', 'Lot created with smart operators and color codes', ?)");
                    $hStmt->execute([$lotId, $_SESSION['user_id'] ?? null]);

                    log_audit('CREATE', 'lots', $lotId, null, [
                        'lot_number' => $lotNumber,
                        'total_pieces' => $totalPieces,
                        'shift_type' => $shiftType,
                        'operator_id' => $operatorId,
                        'night_operator_id' => $nightOperatorId
                    ]);

                    $db->commit();

                    // Automatically issue / allocate raw materials based on product recipe
                    $autoResult = auto_issue_lot_materials($lotId);
                    $flashMsg = "Production Lot #$lotNumber created successfully ($totalPieces pieces)!";
                    if (!empty($autoResult['shortages'])) {
                        $flashMsg .= " ⚠️ Note: Raw material stock shortage detected. Please review required materials.";
                        redirect("modules/lots/view.php?id=$lotId", $flashMsg, 'warning');
                    } else {
                        redirect("modules/lots/view.php?id=$lotId", $flashMsg);
                    }
                } catch (Exception $e) {
                    $db->rollBack();
                    $error = 'Error creating lot: ' . $e->getMessage();
                }
            }
        }
    }
}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>
    
    <div class="app-content">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-4">
            <div>
                <h4 class="fw-bold mb-1 text-dark">
                    <i class="bi bi-layers-fill text-primary me-2"></i>Create New Production Lot
                </h4>
                <p class="text-muted small mb-0">High-speed batch setup with operator assignment, shift management, and yarn-sorted color codes</p>
            </div>
            <a href="<?= BASE_URL ?>modules/lots/index.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back to Lots
            </a>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger py-2 small d-flex align-items-center gap-2 mb-4 shadow-sm">
                <i class="bi bi-exclamation-triangle-fill fs-5"></i>
                <span class="fw-semibold"><?= clean($error) ?></span>
            </div>
        <?php endif; ?>

        <!-- Draft Auto-Recovery Alert Banner -->
        <div id="draftRestoreBanner" class="alert alert-primary border-primary d-none align-items-center justify-content-between p-3 mb-4 shadow-sm rounded-3">
            <div class="d-flex align-items-center gap-3">
                <div class="rounded-circle bg-primary-subtle p-2 text-primary d-flex align-items-center justify-content-center" style="width: 42px; height: 42px;">
                    <i class="bi bi-clock-history fs-4"></i>
                </div>
                <div>
                    <strong class="text-dark d-block">Unsaved Lot Draft Found!</strong>
                    <span class="small text-muted" id="draftInfoText">A previous in-progress lot entry was auto-saved.</span>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-primary btn-sm fw-semibold shadow-xs" id="btnRestoreDraft">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> Continue Draft
                </button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnDiscardDraft">
                    <i class="bi bi-trash me-1"></i> Discard
                </button>
            </div>
        </div>

        <form method="POST" action="" id="lotForm" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
            <input type="hidden" name="entry_mode" id="entry_mode" value="single_fast">

            <!-- ========================================== -->
            <!-- 1. LOT MASTER & OPERATOR ASSIGNMENT CARD -->
            <!-- ========================================== -->
            <div class="card-modern mb-4 shadow-sm">
                <div class="card-modern-header d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-info-circle-fill text-primary me-1"></i> 1. Lot Master, Shift & Operator Assignment
                    </h6>
                    <span class="badge bg-light text-secondary border">Single or Double Shift Handling</span>
                </div>
                <div class="card-modern-body">
                    <div class="row g-3">
                        <!-- Lot Number with Instant Unique Feedback -->
                        <div class="col-12 col-md-3">
                            <label class="form-label fw-semibold d-flex justify-content-between align-items-center">
                                <span>Lot Number *</span>
                                <span id="lotUniquenessBadge" class="small fw-semibold text-muted">Checking...</span>
                            </label>
                            <div class="input-group">
                                <input type="text" name="lot_number" id="lot_number" 
                                       class="form-control fw-bold text-primary font-monospace" 
                                       value="<?= clean($_POST['lot_number'] ?? $suggestedLotNumber) ?>" 
                                       required placeholder="LOT-2026-0001">
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnGenLot" title="Generate New Unique Number">
                                    <i class="bi bi-arrow-clockwise"></i>
                                </button>
                            </div>
                            <div class="form-text small" style="font-size: 11px;">Unique factory batch code (Never duplicated).</div>
                        </div>

                        <!-- Lot Date -->
                        <div class="col-12 col-md-3">
                            <label class="form-label fw-semibold">Lot Date *</label>
                            <input type="date" name="lot_date" class="form-control" value="<?= clean($_POST['lot_date'] ?? date('Y-m-d')) ?>" required>
                        </div>

                        <!-- Product Selector -->
                        <div class="col-12 col-md-3">
                            <label class="form-label fw-semibold">Product *</label>
                            <select name="product_id" id="product_id" class="form-select fw-semibold" required>
                                <option value="">-- Select Product --</option>
                                <?php foreach ($products as $p): ?>
                                    <option value="<?= $p['id'] ?>" <?= (isset($_POST['product_id']) && $_POST['product_id'] == $p['id']) ? 'selected' : '' ?>>
                                        <?= clean($p['name']) ?> (<?= clean($p['product_type']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Design Number (Optional / Text field) -->
                        <div class="col-12 col-md-3">
                            <label class="form-label fw-semibold">
                                Design Number <span class="badge bg-light text-secondary border fw-normal">Optional</span>
                            </label>
                            <input type="text" name="design_number" id="lot_design_number" class="form-control" 
                                   placeholder="e.g. 904 or D-101" 
                                   value="<?= clean($_POST['design_number'] ?? '') ?>">
                            <div class="form-text small" style="font-size: 11px;">Article/Design reference (editable anytime).</div>
                        </div>

                        <!-- Live Product Cutting Elements & Recipe Preview -->
                        <div class="col-12 d-none" id="productSpecsPreview">
                            <div class="row g-2">
                                <div class="col-12 col-lg-6">
                                    <div class="p-3 bg-light border border-primary-subtle rounded-3 h-100">
                                        <div class="d-flex align-items-center justify-content-between mb-2">
                                            <span class="small fw-bold text-dark"><i class="bi bi-puzzle-fill text-primary me-1"></i> Product Cutting Elements:</span>
                                            <span class="small text-muted" id="lblProdElementsBadge">0 parts</span>
                                        </div>
                                        <div class="d-flex flex-wrap gap-1 align-items-center" id="prodElementsBadges"></div>
                                    </div>
                                </div>
                                <div class="col-12 col-lg-6">
                                    <div class="p-3 bg-light border border-warning-subtle rounded-3 h-100">
                                        <div class="d-flex align-items-center justify-content-between mb-2">
                                            <span class="small fw-bold text-dark"><i class="bi bi-file-earmark-spreadsheet-fill text-warning me-1"></i> Recipe / Raw Materials Consumption:</span>
                                            <span class="small text-muted" id="lblRecipeStatus"></span>
                                        </div>
                                        <div id="prodRecipeDetails">
                                            <span class="text-muted small fst-italic">Select a product to view recipe</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Shift Type (Single vs Double Shift) -->
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Shift Handling *</label>
                            <div class="d-flex gap-2">
                                <div class="form-check form-check-inline border rounded-3 px-3 py-2 flex-grow-1 bg-light cursor-pointer">
                                    <input class="form-check-input" type="radio" name="shift_type" id="shiftSingle" value="Single Shift" <?= (!isset($_POST['shift_type']) || $_POST['shift_type'] === 'Single Shift') ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-bold text-dark cursor-pointer" for="shiftSingle">
                                        ☀️ Single Shift (Day)
                                    </label>
                                </div>
                                <div class="form-check form-check-inline border rounded-3 px-3 py-2 flex-grow-1 bg-light cursor-pointer">
                                    <input class="form-check-input" type="radio" name="shift_type" id="shiftDouble" value="Double Shift" <?= (isset($_POST['shift_type']) && $_POST['shift_type'] === 'Double Shift') ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-bold text-dark cursor-pointer" for="shiftDouble">
                                        🌙 Double Shift (Day & Night)
                                    </label>
                                </div>
                            </div>
                        </div>

                        <!-- Day Shift Operator -->
                        <div class="col-12 col-md-4" id="dayOperatorContainer">
                            <label class="form-label fw-semibold">
                                <span class="text-warning">☀️</span> Day Shift Operator
                            </label>
                            <select name="operator_id" id="operator_id" class="form-select fw-semibold">
                                <option value="">-- Choose Operator --</option>
                                <?php foreach ($operators as $op): ?>
                                    <option value="<?= $op['id'] ?>" <?= (isset($_POST['operator_id']) && $_POST['operator_id'] == $op['id']) ? 'selected' : '' ?>>
                                        <?= clean($op['name']) ?> (<?= clean($op['code']) ?> - <?= clean($op['worker_type']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text small" style="font-size: 11px;">Primary operator in charge of batch.</div>
                        </div>

                        <!-- Night Shift Operator (Shown when Double Shift is selected) -->
                        <div class="col-12 col-md-4 <?= (isset($_POST['shift_type']) && $_POST['shift_type'] === 'Double Shift') ? '' : 'd-none' ?>" id="nightOperatorContainer">
                            <label class="form-label fw-semibold">
                                <span class="text-primary">🌙</span> Night Shift Operator
                            </label>
                            <select name="night_operator_id" id="night_operator_id" class="form-select fw-semibold">
                                <option value="">-- Choose Night Operator --</option>
                                <?php foreach ($operators as $op): ?>
                                    <option value="<?= $op['id'] ?>" <?= (isset($_POST['night_operator_id']) && $_POST['night_operator_id'] == $op['id']) ? 'selected' : '' ?>>
                                        <?= clean($op['name']) ?> (<?= clean($op['code']) ?> - <?= clean($op['worker_type']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text small" style="font-size: 11px;">Operator handling the night shift.</div>
                        </div>

                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Assigned Supervisor</label>
                            <input type="text" name="supervisor_name" class="form-control" placeholder="e.g. Master Shabbir" value="<?= clean($_POST['supervisor_name'] ?? '') ?>">
                        </div>

                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Machine(s)</label>
                            <input type="text" name="machine_name" class="form-control font-monospace" placeholder="e.g. CMS 430 or CMS 430 / CMS 530" value="<?= clean($_POST['machine_name'] ?? 'CMS 430') ?>">
                            <div class="form-text small" style="font-size: 11px;">Single or multiple knitting machines.</div>
                        </div>

                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Expected Completion Date</label>
                            <input type="date" name="expected_date" class="form-control" value="<?= clean($_POST['expected_date'] ?? '') ?>">
                        </div>

                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Production Instructions / Notes</label>
                            <input type="text" name="instructions" class="form-control" placeholder="Thread shade, special wash, packaging notes" value="<?= clean($_POST['instructions'] ?? '') ?>">
                        </div>

                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold"><i class="bi bi-image text-primary me-1"></i> Garment Diagram / Sketch Photo</label>
                            <input type="file" name="sketch_image" class="form-control" accept="image/*">
                            <div class="form-text small" style="font-size: 11px;">Optional: Upload garment photo/sketch for Design Sheet &amp; Job Card.</div>
                        </div>

                        <!-- Style Anatomy Breakdown Option (Sleeves vs Sleeveless) -->
                        <div class="col-12">
                            <div class="p-3 bg-light border rounded-3">
                                <div class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" role="switch" name="has_anatomy_variants" id="has_anatomy_variants" value="1" <?= !empty($_POST['has_anatomy_variants']) ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-bold text-dark" for="has_anatomy_variants">
                                        <i class="bi bi-diagram-3-fill text-primary me-1"></i> Style Anatomy Breakdown (Sleeved vs Sleeveless)
                                    </label>
                                    <span class="badge bg-secondary-subtle text-secondary ms-2">Optional</span>
                                </div>
                                <div id="anatomyBreakdownInputs" class="<?= !empty($_POST['has_anatomy_variants']) ? '' : 'd-none' ?> mt-3 pt-3 border-top">
                                    <div class="row g-3 align-items-center">
                                        <div class="col-12 col-sm-4">
                                            <label class="form-label fw-semibold small text-muted">With Sleeves Quantity</label>
                                            <div class="input-group">
                                                <input type="number" name="with_sleeves_qty" id="with_sleeves_qty" class="form-control fw-bold text-primary" min="0" value="<?= clean($_POST['with_sleeves_qty'] ?? '0') ?>">
                                                <span class="input-group-text small">pcs</span>
                                            </div>
                                        </div>
                                        <div class="col-12 col-sm-4">
                                            <label class="form-label fw-semibold small text-muted">Sleeveless Quantity</label>
                                            <div class="input-group">
                                                <input type="number" name="sleeveless_qty" id="sleeveless_qty" class="form-control fw-bold text-secondary" min="0" value="<?= clean($_POST['sleeveless_qty'] ?? '0') ?>">
                                                <span class="input-group-text small">pcs</span>
                                            </div>
                                        </div>
                                        <div class="col-12 col-sm-4">
                                            <label class="form-label fw-semibold small text-muted">Breakdown Validation</label>
                                            <div id="anatomyMatchStatus" class="p-2 rounded bg-white border small fw-semibold text-muted text-center">
                                                Sum: <span id="lblAnatomySum">0</span> pcs
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Real-time Automatic Cutting Elements & Optional Components Toggle -->
                                <div id="cuttingPartsLivePreview" class="mt-3 pt-3 border-top">
                                    <input type="hidden" name="elements_configured" value="1">
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                        <div class="fw-bold small text-dark d-flex align-items-center gap-1">
                                            <i class="bi bi-scissors text-primary"></i>
                                            <span>Cutting Components &amp; Optional Parts (Uncheck optional parts e.g. Pocket)</span>
                                        </div>
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle" id="lblTotalCutPcsBadge">
                                            Total Parts to Cut: 0 pcs
                                        </span>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-sm table-bordered align-middle mb-0 bg-white" style="font-size: 0.82rem;">
                                            <thead class="table-light">
                                                <tr>
                                                    <th class="text-center" style="width: 55px;">Use</th>
                                                    <th>Component</th>
                                                    <th class="text-center" style="width: 90px;">Qty / Pc</th>
                                                    <th class="text-center" style="width: 115px;">Target Pcs</th>
                                                    <th class="text-center" style="width: 135px;">Batch Cut Qty</th>
                                                    <th>Formula</th>
                                                </tr>
                                            </thead>
                                            <tbody id="tblCuttingPartsBody">
                                                <tr><td colspan="6" class="text-center text-muted py-2">Select a product and enter pieces to calculate cutting allocation automatically.</td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>

            <!-- ======================================================== -->
            <!-- 2. PLANNED COLORS & SIZES CARD (DROPDOWN-BASED SELECTION) -->
            <!-- ======================================================== -->
            <div class="card-modern mb-4 shadow-sm">
                <div class="card-modern-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-palette-fill text-primary me-1"></i> 2. Planned Colors & Sizes
                        </h6>
                        <span class="text-muted small">Select the specific colors and sizes to produce for this lot</span>
                    </div>

                    <div class="d-flex align-items-center gap-3">
                        <!-- Quick Size for All -->
                        <div class="d-flex align-items-center gap-1">
                            <label class="small text-muted mb-0 fw-semibold">Quick Set Size:</label>
                            <select id="quickSetAllSize" class="form-select form-select-sm" style="width: auto; min-width: 140px;">
                                <option value="">-- Apply to All Rows --</option>
                                <?php foreach ($sizes as $s): ?>
                                    <option value="<?= $s['id'] ?>"><?= clean($s['name']) ?> (<?= clean($s['code']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Auto-distribute button if anatomy is enabled -->
                        <button type="button" class="btn btn-outline-primary btn-sm py-1 px-2 d-none d-sm-inline-flex align-items-center gap-1 shadow-2xs" id="btnAutoDistributeAnatomy" title="Auto-distribute With Sleeves & Sleeveless Breakdown equally across color rows">
                            <i class="bi bi-magic"></i>
                            <span>Auto-Fill from Breakdown</span>
                        </button>

                        <!-- Grand Total Badge -->
                        <div class="badge bg-primary fs-6 px-3 py-2 shadow-sm">
                            Total: <span id="lotGrandTotal">0</span> Pieces
                        </div>
                    </div>
                </div>

                <div class="card-modern-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0" id="lotItemsTable">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width: 50px;">#</th>
                                    <th style="min-width: 280px;">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <span class="fw-bold text-dark">Color / Shade *</span>
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" id="btnQuickAddCustomColor" style="font-size: 11px;" title="Register New Color Code">
                                                <i class="bi bi-plus-lg"></i> New Color Code
                                            </button>
                                        </div>
                                    </th>
                                    <th style="min-width: 220px;">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <span class="fw-bold text-dark">Size *</span>
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" id="btnQuickAddSize" style="font-size: 11px;" title="Add New Size">
                                                <i class="bi bi-plus-lg"></i> New Size
                                            </button>
                                        </div>
                                    </th>
                                    <th class="text-center" style="width: 150px;" class="fw-bold text-dark">Available Yarn Stock</th>
                                    <th class="text-center" style="width: 190px;" class="fw-bold text-dark">
                                        Planned Pieces *
                                        <small class="d-block text-primary fw-normal" style="font-size: 10px;">Auto split: with sleeves + sleeveless</small>
                                    </th>
                                    <th class="text-center" style="width: 60px;">Action</th>
                                </tr>
                            </thead>
                            <tbody id="lotItemsTbody">
                                <?php
                                $defaultRow1Color = $colors[0]['id'] ?? 0;
                                $defaultRow2Color = $colors[1]['id'] ?? '';
                                $defaultSize = $sizes[0]['id'] ?? 0;
                                ?>
                                <!-- Default Row 1 -->
                                <tr class="lot-item-row" data-row-index="0">
                                    <td class="text-center fw-bold text-muted row-num">1</td>
                                    <td>
                                        <select name="items[0][color_id]" class="form-select fw-semibold item-color-select" required>
                                            <option value="">-- Choose Color --</option>
                                            <?php foreach ($colors as $c): 
                                                if (!empty($defaultRow2Color) && $c['id'] == $defaultRow2Color) continue;
                                            ?>
                                                <option value="<?= $c['id'] ?>" 
                                                        data-code="<?= clean($c['color_code'] ?: $c['name']) ?>" 
                                                        data-hex="<?= clean($c['hex_code']) ?>" 
                                                        data-yarn="<?= (float)$c['yarn_stock_kg'] ?>"
                                                        <?= ($c['id'] == $defaultRow1Color) ? 'selected' : '' ?>>
                                                    <?= clean($c['color_code'] ?: $c['name']) ?> - <?= clean($c['name']) ?> (<?= (float)$c['yarn_stock_kg'] ?> KG)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <input type="hidden" name="items[0][color_code]" class="item-color-code" value="<?= clean($colors[0]['color_code'] ?? '') ?>">
                                    </td>
                                    <td>
                                        <select name="items[0][size_id]" class="form-select fw-semibold item-size-select" required>
                                            <option value="">-- Choose Size --</option>
                                            <?php foreach ($sizes as $s): ?>
                                                <option value="<?= $s['id'] ?>" <?= ($s['id'] == $defaultSize) ? 'selected' : '' ?>>
                                                    <?= clean($s['name']) ?> (<?= clean($s['code']) ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td class="text-center">
                                        <div class="item-yarn-badge d-inline-flex align-items-center gap-2 px-2 py-1 bg-light border rounded">
                                            <span class="item-color-dot rounded-circle border" style="width: 14px; height: 14px; background-color: <?= clean($colors[0]['hex_code'] ?? '#ccc') ?>;"></span>
                                            <span class="item-yarn-text fw-semibold small text-dark"><?= (float)($colors[0]['yarn_stock_kg'] ?? 0) ?> KG</span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="input-group">
                                            <input type="number" name="items[0][quantity]" class="form-control text-center fw-bold item-qty-input fs-5" min="1" placeholder="0" required>
                                            <span class="input-group-text small text-muted">pcs</span>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-outline-danger btn-sm btn-remove-item-row" title="Remove Row">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </td>
                                </tr>

                                <!-- Default Row 2 -->
                                <tr class="lot-item-row" data-row-index="1">
                                    <td class="text-center fw-bold text-muted row-num">2</td>
                                    <td>
                                        <select name="items[1][color_id]" class="form-select fw-semibold item-color-select" required>
                                            <option value="">-- Choose Color --</option>
                                            <?php foreach ($colors as $c): 
                                                if (!empty($defaultRow1Color) && $c['id'] == $defaultRow1Color) continue;
                                            ?>
                                                <option value="<?= $c['id'] ?>" 
                                                        data-code="<?= clean($c['color_code'] ?: $c['name']) ?>" 
                                                        data-hex="<?= clean($c['hex_code']) ?>" 
                                                        data-yarn="<?= (float)$c['yarn_stock_kg'] ?>"
                                                        <?= ($c['id'] == $defaultRow2Color) ? 'selected' : '' ?>>
                                                    <?= clean($c['color_code'] ?: $c['name']) ?> - <?= clean($c['name']) ?> (<?= (float)$c['yarn_stock_kg'] ?> KG)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <input type="hidden" name="items[1][color_code]" class="item-color-code" value="<?= clean($colors[1]['color_code'] ?? '') ?>">
                                    </td>
                                    <td>
                                        <select name="items[1][size_id]" class="form-select fw-semibold item-size-select" required>
                                            <option value="">-- Choose Size --</option>
                                            <?php foreach ($sizes as $s): ?>
                                                <option value="<?= $s['id'] ?>" <?= ($s['id'] == $defaultSize) ? 'selected' : '' ?>>
                                                    <?= clean($s['name']) ?> (<?= clean($s['code']) ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td class="text-center">
                                        <div class="item-yarn-badge d-inline-flex align-items-center gap-2 px-2 py-1 bg-light border rounded">
                                            <span class="item-color-dot rounded-circle border" style="width: 14px; height: 14px; background-color: <?= clean($colors[1]['hex_code'] ?? '#ccc') ?>;"></span>
                                            <span class="item-yarn-text fw-semibold small text-dark"><?= !empty($defaultRow2Color) ? (float)($colors[1]['yarn_stock_kg'] ?? 0) . ' KG' : '—' ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="input-group">
                                            <input type="number" name="items[1][quantity]" class="form-control text-center fw-bold item-qty-input fs-5" min="1" placeholder="0" required>
                                            <span class="input-group-text small text-muted">pcs</span>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-outline-danger btn-sm btn-remove-item-row" title="Remove Row">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot class="table-light">
                                <tr>
                                    <td colspan="4" class="text-end fw-bold text-dark">
                                        Total Planned Batch Quantity:
                                    </td>
                                    <td class="text-center">
                                        <div class="fw-bold fs-5 text-primary">
                                            <span id="tblFooterTotalPieces">0</span> <span class="fs-6 text-muted font-normal">pcs</span>
                                        </div>
                                    </td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    <!-- Bottom Bar with Add Row Button -->
                    <div class="p-3 bg-light border-top d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <button type="button" class="btn btn-primary fw-semibold shadow-sm" id="btnAddItemRow">
                            <i class="bi bi-plus-circle me-1"></i> Add Row (+ Add New Row)
                        </button>
                        <div class="text-muted small">
                            <i class="bi bi-lightbulb text-warning me-1"></i> Select only the colors and sizes you are producing for this batch. Add as many rows as needed.
                        </div>
                    </div>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 2.5 GARMENT PATTERN MEASUREMENTS -->
            <!-- ========================================== -->
            <div class="card-modern mb-4">
                <div class="card-modern-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-warning p-2 rounded-2 text-dark"><i class="bi bi-rulers fs-6"></i></span>
                        <div>
                            <h6 class="fw-bold mb-0 text-dark">Garment Pattern Size & Cutting Measurements: Length, Width, Border</h6>
                            <span class="text-muted small">Auto-filled from selected Size master</span>
                        </div>
                    </div>
                    <span class="badge bg-light text-dark border"><i class="bi bi-magic me-1 text-primary"></i> Auto-fills from Size Selection</span>
                </div>
                <div class="card-modern-body p-3 bg-light">
                    <!-- Palla & Bazo Row -->
                    <div class="row g-3 mb-3">
                        <!-- Palla / Body Panel -->
                        <div class="col-12 col-md-6">
                            <div class="card border shadow-sm h-100">
                                <div class="card-header bg-primary text-white py-1 small fw-bold d-flex justify-content-between align-items-center">
                                    <span><i class="bi bi-square me-1"></i> Panel Specs</span>
                                    <span class="badge bg-white text-primary fw-bold">Body</span>
                                </div>
                                <div class="card-body p-2 bg-white">
                                    <div class="row g-2">
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Length</label>
                                            <input type="text" name="pla_length" id="inp_pla_length" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="41">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Width</label>
                                            <input type="text" name="pla_width" id="inp_pla_width" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="15">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Border</label>
                                            <input type="text" name="pla_border" id="inp_pla_border" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="46">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">mins</label>
                                            <input type="text" name="pla_mins" id="inp_pla_mins" class="form-control form-control-sm text-center font-monospace fw-bold text-success" placeholder="7">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Sleeves / Bazo -->
                        <div class="col-12 col-md-6">
                            <div class="card border shadow-sm h-100">
                                <div class="card-header bg-info text-dark py-1 small fw-bold d-flex justify-content-between align-items-center">
                                    <span><i class="bi bi-layers me-1"></i> Sleeves Specs</span>
                                    <span class="badge bg-dark text-white fw-bold">Sleeves</span>
                                </div>
                                <div class="card-body p-2 bg-white">
                                    <div class="row g-2">
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Length</label>
                                            <input type="text" name="bazo_length" id="inp_bazo_length" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="48">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Width</label>
                                            <input type="text" name="bazo_width" id="inp_bazo_width" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="14">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">Border</label>
                                            <input type="text" name="bazo_border" id="inp_bazo_border" class="form-control form-control-sm text-center font-monospace fw-bold" placeholder="42">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small fw-semibold mb-1">mins</label>
                                            <input type="text" name="bazo_mins" id="inp_bazo_mins" class="form-control form-control-sm text-center font-monospace fw-bold text-success" placeholder="7">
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
                            <span class="small text-muted fw-normal">Reflected in Lot Design Sheet</span>
                        </div>
                        <div class="card-body p-2 bg-white">
                            <div class="table-responsive">
                                <table class="table table-bordered table-sm align-middle text-center mb-0" style="font-size: 0.82rem;">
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
                                                <td><input type="text" name="scheme_<?= $i ?>_length" id="inp_scheme_<?= $i ?>_length" class="form-control form-control-sm text-center font-monospace" placeholder="—"></td>
                                            <?php endfor; ?>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-start ps-2">Width</td>
                                            <?php for ($i = 1; $i <= 4; $i++): ?>
                                                <td><input type="text" name="scheme_<?= $i ?>_width" id="inp_scheme_<?= $i ?>_width" class="form-control form-control-sm text-center font-monospace" placeholder="—"></td>
                                            <?php endfor; ?>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-start ps-2">Border</td>
                                            <?php for ($i = 1; $i <= 4; $i++): ?>
                                                <td><input type="text" name="scheme_<?= $i ?>_border" id="inp_scheme_<?= $i ?>_border" class="form-control form-control-sm text-center font-monospace" placeholder="—"></td>
                                            <?php endfor; ?>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-start ps-2">mins</td>
                                            <?php for ($i = 1; $i <= 4; $i++): ?>
                                                <td><input type="text" name="scheme_<?= $i ?>_mins" id="inp_scheme_<?= $i ?>_mins" class="form-control form-control-sm text-center font-monospace text-success" placeholder="—"></td>
                                            <?php endfor; ?>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 3. ACTIONS & SUBMISSION BAR -->
            <!-- ========================================== -->
            <div class="d-flex flex-column flex-sm-row justify-content-between align-items-center gap-3 p-3 bg-white border rounded-3 shadow-sm mb-4">
                <div class="d-flex align-items-center gap-4 text-muted small">
                    <div>Selected Colors: <strong id="summaryColors" class="text-dark">0</strong></div>
                    <div>Selected Sizes: <strong id="summarySizes" class="text-dark">0</strong></div>
                    <div>Total Planned Pieces: <strong id="summaryPieces" class="text-primary fs-5">0</strong></div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span id="draftSaveStatus" class="small text-muted d-inline-flex align-items-center me-2">
                        <i class="bi bi-shield-check text-success me-1"></i> Auto-Draft Active
                    </span>
                    <button type="button" class="btn btn-outline-primary fw-semibold" id="btnManualSaveDraft" title="Save entered values as draft so you can navigate away and continue later">
                        <i class="bi bi-save me-1"></i> Save Draft
                    </button>
                    <a href="<?= BASE_URL ?>modules/lots/index.php" class="btn btn-outline-secondary">Cancel</a>
                    <button type="submit" class="btn btn-primary px-4 fw-semibold shadow-sm" id="btnSubmitLot">
                        <i class="bi bi-check2-circle me-1"></i> Save & Launch Lot
                    </button>
                </div>
            </div>

        </form>
    </div> <!-- end app-content -->

<!-- Quick Add Size Modal (Real-time in Lot Form) -->
<div class="modal fade" id="quickAddSizeModal" tabindex="-1" aria-labelledby="quickAddSizeModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold" id="quickAddSizeModalLabel">
                    <i class="bi bi-rulers me-2"></i>Add New Size in Real-Time
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-light border small text-muted mb-3">
                    <i class="bi bi-info-circle me-1 text-primary"></i> Adding a size here will immediately add it to your size options without page refresh or losing any typed data.
                </div>
                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label fw-semibold">Size Name * (e.g. Free Size, 2X-Large, 38)</label>
                        <input type="text" id="quick_size_name" class="form-control" placeholder="e.g. Free Size (FS) or 40" required>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold">Short Code * (e.g. FS, 2XL, 40)</label>
                        <input type="text" id="quick_size_code" class="form-control text-uppercase" placeholder="e.g. FS" required>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold">Sort Order (Optional)</label>
                        <input type="number" id="quick_size_sort" class="form-control" min="1" placeholder="Next in line">
                    </div>
                </div>
                <div id="quickSizeFeedback" class="small mt-2 text-danger d-none"></div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary fw-semibold" id="btnSaveQuickSize">
                    <i class="bi bi-check-lg me-1"></i> Save & Insert Size
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Quick Add Color Modal (Real-time in Lot Form) -->
<div class="modal fade" id="quickAddColorModal" tabindex="-1" aria-labelledby="quickAddColorModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold" id="quickAddColorModalLabel">
                    <i class="bi bi-palette me-2"></i>Add New Color Code in Real-Time
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-light border small text-muted mb-3">
                    <i class="bi bi-info-circle me-1 text-primary"></i> Adding a color shade here will immediately make it selectable in the rows below without losing your work.
                </div>
                <div class="row g-3">
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold">Color / Yarn Code * (e.g. 910, 823, BLK)</label>
                        <input type="text" id="quick_color_code" class="form-control text-uppercase font-monospace" placeholder="e.g. 910" required>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold">Color Name *</label>
                        <input type="text" id="quick_color_name" class="form-control" placeholder="e.g. Bottle Green" required>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold">Shade Hex Color</label>
                        <div class="input-group">
                            <input type="color" id="quick_color_hex" class="form-control form-control-color" value="#4f46e5">
                            <input type="text" id="quick_color_hex_txt" class="form-control font-monospace" value="#4f46e5" readonly>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold">Initial Yarn Stock (KG)</label>
                        <input type="number" id="quick_color_yarn" class="form-control text-end fw-bold" step="0.01" min="0" value="50.00">
                    </div>
                </div>
                <div id="quickColorFeedback" class="small mt-2 text-danger d-none"></div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary fw-semibold" id="btnSaveQuickColor">
                    <i class="bi bi-check-lg me-1"></i> Save & Insert Color
                </button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const productElementsData = <?= json_encode($productElementsMap) ?>;
    const lotNumberInput = document.getElementById('lot_number');
    const lotUniquenessBadge = document.getElementById('lotUniquenessBadge');
    const btnGenLot = document.getElementById('btnGenLot');
    const shiftSingle = document.getElementById('shiftSingle');
    const shiftDouble = document.getElementById('shiftDouble');
    const nightOperatorContainer = document.getElementById('nightOperatorContainer');
    const hasAnatomySwitch = document.getElementById('has_anatomy_variants');
    const anatomyInputs = document.getElementById('anatomyBreakdownInputs');
    const withSleevesInput = document.getElementById('with_sleeves_qty');
    const sleevelessInput = document.getElementById('sleeveless_qty');
    const lblAnatomySum = document.getElementById('lblAnatomySum');
    const anatomyMatchStatus = document.getElementById('anatomyMatchStatus');
    const modeSingleSize = document.getElementById('modeSingleSize');
    const modeMultiSize = document.getElementById('modeMultiSize');
    const singleSizeContainer = document.getElementById('singleSizeContainer');
    const multiSizeContainer = document.getElementById('multiSizeContainer');
    const entryModeInput = document.getElementById('entry_mode');
    const quickColorCodeInput = document.getElementById('quickColorCodeInput');
    const singleColorsTbody = document.getElementById('singleColorsTbody');
    const productSelect = document.getElementById('product_id');

    function escapeHtml(text) {
        const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
        return text ? String(text).replace(/[&<>"']/g, m => map[m]) : '';
    }

    let lastPreviewProdId = 0;
    const excludedElementIdsSet = new Set();

    function updateCuttingPartsPreview() {
        const prodId = parseInt(productSelect.value, 10) || 0;
        if (prodId !== lastPreviewProdId) {
            excludedElementIdsSet.clear();
            lastPreviewProdId = prodId;
        }
        const total = parseInt(document.getElementById('lotGrandTotal').textContent, 10) || 0;
        const hasAnatomy = hasAnatomySwitch.checked;
        const s1 = parseInt(withSleevesInput.value, 10) || 0;
        const s2 = parseInt(sleevelessInput.value, 10) || 0;
        const tbody = document.getElementById('tblCuttingPartsBody');
        const badge = document.getElementById('lblTotalCutPcsBadge');
        if (!tbody) return;

        const elements = productElementsData[prodId] || [];
        if (elements.length === 0) {
            tbody.innerHTML = `<tr><td colspan="6" class="text-center text-muted py-2">No pattern components configured for this product.</td></tr>`;
            if (badge) badge.textContent = `Total Parts to Cut: 0 pcs`;
            return;
        }

        let totalCutPcs = 0;
        let html = '';

        elements.forEach(el => {
            const elId = parseInt(el.id || '0', 10);
            const isIncluded = !excludedElementIdsSet.has(elId);
            const isSleeve = /(sleeve|بازو|bazo|bazu|aasteen|آستین)/i.test(el.name);
            const isUpperEl = /(upper|اپر)/i.test(el.name);
            const isModay = !isUpperEl && /(moday|armhole|موڈھ|موڈے)/i.test(el.name);
            const isNeck = /(neck|gala|collar|گلا|گلہ|\bv\b)/i.test(el.name);
            const isCombinedNeckModay = isModay && isNeck;
            let target = total;
            let batchCut = el.quantity * target;
            let basis = `For all ${total} pieces (${el.quantity} × ${total})`;
            let highlightClass = 'text-dark';

            if (!isIncluded) {
                target = 0;
                batchCut = 0;
                basis = `<span class="badge bg-secondary-subtle text-secondary border">Excluded (Optional)</span>`;
                highlightClass = 'text-muted';
            } else if (hasAnatomy && isSleeve) {
                target = s1;
                batchCut = el.quantity * s1;
                highlightClass = 'text-primary';
                basis = `<span class="badge bg-primary-subtle text-primary border border-primary">${s1} sleeved pieces (${el.quantity} × ${s1})</span>`;
            } else if (hasAnatomy && isCombinedNeckModay) {
                target = total;
                batchCut = total + (2 * s2);
                highlightClass = 'text-info-emphasis';
                basis = `<span class="badge bg-info-subtle text-info-emphasis border border-info">Neck (${total} × 1) + Moday (${s2} sleeveless × 2) = ${batchCut}</span>`;
            } else if (hasAnatomy && isModay) {
                target = s2;
                batchCut = el.quantity * s2;
                highlightClass = 'text-warning-emphasis';
                basis = `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning">${s2} sleeveless pieces (${el.quantity} × ${s2}; ${s1} sleeved excluded)</span>`;
            }

            batchCut = Math.round(batchCut);
            totalCutPcs += batchCut;

            html += `
                <tr class="${isIncluded ? '' : 'table-light text-muted opacity-75'}">
                    <td class="text-center">
                        <input type="checkbox" class="form-check-input lot-el-include-chk" name="included_elements[]" value="${elId}" ${isIncluded ? 'checked' : ''} data-el-id="${elId}" title="Include or exclude this component for this lot">
                    </td>
                    <td class="fw-bold ${isIncluded ? 'text-dark' : 'text-muted text-decoration-line-through'}">
                        <i class="bi bi-scissors text-primary me-1"></i> ${escapeHtml(el.name)}
                    </td>
                    <td class="text-center fw-semibold text-muted">${el.quantity} pcs</td>
                    <td class="text-center fw-bold ${highlightClass}">${target} pcs</td>
                    <td class="text-center fw-bold ${isIncluded ? 'text-success fs-6' : 'text-muted'}">${batchCut.toLocaleString()} pcs</td>
                    <td class="small text-muted">${basis}</td>
                </tr>
            `;
        });

        tbody.innerHTML = html;
        tbody.querySelectorAll('.lot-el-include-chk').forEach(chk => {
            chk.addEventListener('change', function() {
                const id = parseInt(this.dataset.elId || '0', 10);
                if (this.checked) excludedElementIdsSet.delete(id);
                else excludedElementIdsSet.add(id);
                updateCuttingPartsPreview();
            });
        });
        if (badge) {
            badge.textContent = `Total Parts to Cut: ${totalCutPcs.toLocaleString()} pcs`;
        }
    }

    // 1. Shift Toggle (Single vs Double Shift)
    function updateShiftView() {
        if (shiftDouble.checked) {
            nightOperatorContainer.classList.remove('d-none');
        } else {
            nightOperatorContainer.classList.add('d-none');
        }
    }
    shiftSingle.addEventListener('change', updateShiftView);
    shiftDouble.addEventListener('change', updateShiftView);

    // 2. Real-time Unique Lot Number Verification (Debounced)
    let lotCheckTimer = null;
    function checkLotUniqueness() {
        const val = lotNumberInput.value.trim();
        if (!val) {
            lotUniquenessBadge.className = 'small fw-semibold text-danger';
            lotUniquenessBadge.textContent = 'Required';
            return;
        }
        lotUniquenessBadge.className = 'small fw-semibold text-muted';
        lotUniquenessBadge.textContent = 'Checking...';

        fetch(`<?= BASE_URL ?>modules/lots/ajax.php?action=check_lot_number&lot_number=${encodeURIComponent(val)}`)
            .then(res => res.json())
            .then(data => {
                if (data.is_unique) {
                    lotUniquenessBadge.className = 'small fw-semibold text-success';
                    lotUniquenessBadge.innerHTML = '<i class="bi bi-check-circle-fill"></i> Available & Unique';
                    lotNumberInput.classList.remove('is-invalid');
                    lotNumberInput.classList.add('is-valid');
                } else {
                    lotUniquenessBadge.className = 'small fw-semibold text-danger';
                    lotUniquenessBadge.innerHTML = '<i class="bi bi-x-circle-fill"></i> Already in use!';
                    lotNumberInput.classList.remove('is-valid');
                    lotNumberInput.classList.add('is-invalid');
                }
            })
            .catch(() => {
                lotUniquenessBadge.textContent = '';
            });
    }

    lotNumberInput.addEventListener('input', function() {
        clearTimeout(lotCheckTimer);
        lotCheckTimer = setTimeout(checkLotUniqueness, 300);
    });
    checkLotUniqueness();

    // Generate New Unique Lot Number
    btnGenLot.addEventListener('click', function() {
        const d = new Date();
        const rand = Math.floor(1000 + Math.random() * 9000);
        lotNumberInput.value = `LOT-${d.getFullYear()}-${rand}`;
        checkLotUniqueness();
    });

    // 3. Colors and Sizes Data for Dynamic Dropdowns
    const colorsList = <?= json_encode($colors) ?>;
    const sizesList = <?= json_encode($sizes) ?>;

    function buildColorOptionsHtml(selectedId = '', excludeIds = new Set()) {
        let html = '<option value="">-- Choose Color --</option>';
        let availableCount = 0;
        colorsList.forEach(c => {
            const isSelected = (String(c.id) === String(selectedId));
            const isExcluded = excludeIds.has(String(c.id)) && !isSelected;
            if (isExcluded) return; // Skip color already selected in another row

            availableCount++;
            const sel = isSelected ? 'selected' : '';
            const code = c.color_code || c.name;
            const yarn = parseFloat(c.yarn_stock_kg || 0).toFixed(2);
            html += `<option value="${c.id}" data-code="${escapeHtml(code)}" data-hex="${escapeHtml(c.hex_code)}" data-yarn="${yarn}" ${sel}>
                ${escapeHtml(code)} - ${escapeHtml(c.name)} (${yarn} KG)
            </option>`;
        });
        if (availableCount === 0 && !selectedId) {
            html += `<option value="" disabled>(All available colors already selected)</option>`;
        }
        return html;
    }

    function refreshColorDropdowns() {
        const rows = document.querySelectorAll('#lotItemsTbody tr.lot-item-row');
        
        // 1. Map of selected color_id per row index
        const selectedByRow = new Map();
        rows.forEach((tr, idx) => {
            const cSel = tr.querySelector('.item-color-select');
            if (cSel && cSel.value) {
                selectedByRow.set(idx, String(cSel.value));
            }
        });

        // 2. Rebuild each row's options so that colors selected in other rows are completely skipped
        rows.forEach((tr, idx) => {
            const cSel = tr.querySelector('.item-color-select');
            if (!cSel) return;
            const currentVal = cSel.value ? String(cSel.value) : '';

            // Colors taken by any OTHER row
            const excludeIds = new Set();
            selectedByRow.forEach((cId, rIdx) => {
                if (rIdx !== idx && cId) {
                    excludeIds.add(cId);
                }
            });

            cSel.innerHTML = buildColorOptionsHtml(currentVal, excludeIds);
            cSel.value = currentVal;
        });
    }

    function buildSizeOptionsHtml(selectedId = '') {
        let html = '<option value="">-- Choose Size --</option>';
        sizesList.forEach(s => {
            const sel = (s.id == selectedId) ? 'selected' : '';
            html += `<option value="${s.id}" ${sel}>
                ${escapeHtml(s.name)} (${escapeHtml(s.code)})
            </option>`;
        });
        return html;
    }

    // 4. Style Anatomy Breakdown (With Sleeves vs Sleeveless)
    function autoDistributeAnatomyToColorRows() {
        if (!hasAnatomySwitch || !hasAnatomySwitch.checked) return;
        const s1 = parseInt(withSleevesInput.value, 10) || 0;
        const s2 = parseInt(sleevelessInput.value, 10) || 0;
        const totalAnatomy = s1 + s2;
        if (totalAnatomy <= 0) return;

        const rows = document.querySelectorAll('#lotItemsTbody tr.lot-item-row');
        const numRows = rows.length;
        if (numRows <= 0) return;

        // User formula: (with_sleeves / numRows) + (sleeveless / numRows) = totalAnatomy / numRows
        // Balanced integer distribution ensuring exact sum match
        const baseQty = Math.floor(totalAnatomy / numRows);
        const remainder = totalAnatomy % numRows;

        rows.forEach((tr, idx) => {
            const qInp = tr.querySelector('.item-qty-input');
            if (qInp) {
                const rowQty = baseQty + (idx < remainder ? 1 : 0);
                qInp.value = rowQty;
            }
        });

        recalcAll();
    }

    hasAnatomySwitch.addEventListener('change', function() {
        if (this.checked) {
            anatomyInputs.classList.remove('d-none');
            const total = parseInt(document.getElementById('lotGrandTotal').textContent, 10) || 0;
            if (parseInt(withSleevesInput.value, 10) === 0 && parseInt(sleevelessInput.value, 10) === 0 && total > 0) {
                withSleevesInput.value = total;
            }
            if ((parseInt(withSleevesInput.value, 10) + parseInt(sleevelessInput.value, 10)) > 0) {
                autoDistributeAnatomyToColorRows();
            }
        } else {
            anatomyInputs.classList.add('d-none');
        }
        validateAnatomyBreakdown();
    });

    function validateAnatomyBreakdown() {
        const total = parseInt(document.getElementById('lotGrandTotal').textContent, 10) || 0;
        if (hasAnatomySwitch.checked) {
            const s1 = parseInt(withSleevesInput.value, 10) || 0;
            const s2 = parseInt(sleevelessInput.value, 10) || 0;
            const sum = s1 + s2;
            lblAnatomySum.textContent = sum;

            if (sum === total && total > 0) {
                anatomyMatchStatus.className = 'p-2 rounded bg-success-subtle text-success border border-success small fw-semibold text-center';
                anatomyMatchStatus.innerHTML = `✓ Sum: ${sum} pcs (Matches Lot Total!)`;
            } else {
                anatomyMatchStatus.className = 'p-2 rounded bg-warning-subtle text-warning-emphasis border border-warning small fw-semibold text-center';
                anatomyMatchStatus.innerHTML = `⚠️ Sum: ${sum} / ${total} pcs (Does not match lot total)`;
            }
        }
        updateCuttingPartsPreview();
    }

    withSleevesInput.addEventListener('input', function() {
        autoDistributeAnatomyToColorRows();
        validateAnatomyBreakdown();
    });
    sleevelessInput.addEventListener('input', function() {
        autoDistributeAnatomyToColorRows();
        validateAnatomyBreakdown();
    });

    const btnAutoDistributeAnatomy = document.getElementById('btnAutoDistributeAnatomy');
    if (btnAutoDistributeAnatomy) {
        btnAutoDistributeAnatomy.addEventListener('click', function() {
            autoDistributeAnatomyToColorRows();
        });
    }

    // 5. Dynamic Row Addition (+ Add Row)
    const btnAddItemRow = document.getElementById('btnAddItemRow');
    const lotItemsTbody = document.getElementById('lotItemsTbody');

    function createRow(colorId = '', sizeId = '', qty = '', colorCode = '') {
        const rows = lotItemsTbody.querySelectorAll('.lot-item-row');
        const newIdx = rows.length;

        // Default size to previous row's selected size if not specified
        let defaultSizeId = sizeId;
        if (!defaultSizeId && rows.length > 0) {
            const lastRow = rows[rows.length - 1];
            const sSel = lastRow.querySelector('.item-size-select');
            if (sSel && sSel.value) defaultSizeId = sSel.value;
        }
        if (!defaultSizeId && sizesList.length > 0) {
            defaultSizeId = sizesList[0].id;
        }

        // Collect colors already selected in other rows to exclude them
        const excludeIds = new Set();
        lotItemsTbody.querySelectorAll('.lot-item-row .item-color-select').forEach(sel => {
            if (sel.value) excludeIds.add(String(sel.value));
        });

        const tr = document.createElement('tr');
        tr.className = 'lot-item-row';
        tr.dataset.rowIndex = newIdx;
        tr.innerHTML = `
            <td class="text-center fw-bold text-muted row-num">${newIdx + 1}</td>
            <td>
                <select name="items[${newIdx}][color_id]" class="form-select fw-semibold item-color-select" required>
                    ${buildColorOptionsHtml(colorId, excludeIds)}
                </select>
                <input type="hidden" name="items[${newIdx}][color_code]" class="item-color-code" value="${escapeHtml(colorCode)}">
            </td>
            <td>
                <select name="items[${newIdx}][size_id]" class="form-select fw-semibold item-size-select" required>
                    ${buildSizeOptionsHtml(defaultSizeId)}
                </select>
            </td>
            <td class="text-center">
                <div class="item-yarn-badge d-inline-flex align-items-center gap-2 px-2 py-1 bg-light border rounded">
                    <span class="item-color-dot rounded-circle border" style="width: 14px; height: 14px; background-color: #ccc;"></span>
                    <span class="item-yarn-text fw-semibold small text-dark">—</span>
                </div>
            </td>
            <td>
                <div class="input-group">
                    <input type="number" name="items[${newIdx}][quantity]" class="form-control text-center fw-bold item-qty-input fs-5" min="1" placeholder="0" value="${escapeHtml(qty)}" required>
                    <span class="input-group-text small text-muted">pcs</span>
                </div>
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-outline-danger btn-sm btn-remove-item-row" title="Remove Row">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        `;
        lotItemsTbody.appendChild(tr);

        // Update color dot & yarn badge for this row if color selected
        const cSel = tr.querySelector('.item-color-select');
        if (cSel && cSel.value) {
            const opt = cSel.options[cSel.selectedIndex];
            if (opt) {
                const hex = opt.dataset.hex || '#ccc';
                const yarn = opt.dataset.yarn || '0';
                const cCodeVal = opt.dataset.code || '';
                const dot = tr.querySelector('.item-color-dot');
                if (dot) dot.style.backgroundColor = hex;
                const yt = tr.querySelector('.item-yarn-text');
                if (yt) yt.textContent = `${yarn} KG`;
                if (!colorCode && cCodeVal) {
                    const ci = tr.querySelector('.item-color-code');
                    if (ci) ci.value = cCodeVal;
                }
            }
        }

        renumberRows();
        refreshColorDropdowns();
        return tr;
    }

    if (btnAddItemRow && lotItemsTbody) {
        btnAddItemRow.addEventListener('click', function() {
            const tr = createRow();
            refreshColorDropdowns();
            tr.querySelector('.item-color-select').focus();
            if (hasAnatomySwitch.checked && (parseInt(withSleevesInput.value, 10) + parseInt(sleevelessInput.value, 10)) > 0) {
                autoDistributeAnatomyToColorRows();
            } else {
                recalcAll();
            }
            triggerAutoSave();
        });

        // Dynamic Row Removal
        lotItemsTbody.addEventListener('click', function(e) {
            const btn = e.target.closest('.btn-remove-item-row');
            if (!btn) return;
            const rows = lotItemsTbody.querySelectorAll('.lot-item-row');
            if (rows.length > 1) {
                btn.closest('tr').remove();
                renumberRows();
                refreshColorDropdowns();
                if (hasAnatomySwitch.checked && (parseInt(withSleevesInput.value, 10) + parseInt(sleevelessInput.value, 10)) > 0) {
                    autoDistributeAnatomyToColorRows();
                } else {
                    recalcAll();
                }
            } else {
                // Clear row instead of deleting last row
                const row = rows[0];
                row.querySelector('.item-color-select').value = '';
                row.querySelector('.item-qty-input').value = '';
                row.querySelector('.item-color-dot').style.backgroundColor = '#ccc';
                row.querySelector('.item-yarn-text').textContent = '—';
                refreshColorDropdowns();
                recalcAll();
            }
            triggerAutoSave();
        });

        // Color & Size change inside rows
        lotItemsTbody.addEventListener('change', function(e) {
            if (e.target.classList.contains('item-color-select')) {
                const sel = e.target;
                const row = sel.closest('tr');
                const opt = sel.options[sel.selectedIndex];
                const code = opt ? (opt.dataset.code || '') : '';
                const hex = opt ? (opt.dataset.hex || '#ccc') : '#ccc';
                const yarn = opt ? (opt.dataset.yarn || '0') : '0';

                const codeInp = row.querySelector('.item-color-code');
                if (codeInp) codeInp.value = code;

                const dot = row.querySelector('.item-color-dot');
                if (dot) dot.style.backgroundColor = hex;

                const yarnText = row.querySelector('.item-yarn-text');
                if (yarnText) yarnText.textContent = sel.value ? `${yarn} KG` : '—';

                refreshColorDropdowns();
                recalcAll();
                triggerAutoSave();
            } else if (e.target.classList.contains('item-size-select')) {
                if (e.target.value) {
                    populateMeasurementsFromSize(e.target.value);
                }
                recalcAll();
                triggerAutoSave();
            }
        });
    }

    function renumberRows() {
        document.querySelectorAll('#lotItemsTbody tr.lot-item-row').forEach((tr, i) => {
            tr.dataset.rowIndex = i;
            const numCol = tr.querySelector('.row-num');
            if (numCol) numCol.textContent = i + 1;

            const cSel = tr.querySelector('.item-color-select');
            const cCode = tr.querySelector('.item-color-code');
            const sSel = tr.querySelector('.item-size-select');
            const qInp = tr.querySelector('.item-qty-input');

            if (cSel) cSel.name = `items[${i}][color_id]`;
            if (cCode) cCode.name = `items[${i}][color_code]`;
            if (sSel) sSel.name = `items[${i}][size_id]`;
            if (qInp) qInp.name = `items[${i}][quantity]`;
        });
    }

    // 6. Quick Set Size for All Rows
    const quickSetAllSize = document.getElementById('quickSetAllSize');
    if (quickSetAllSize) {
        quickSetAllSize.addEventListener('change', function() {
            const val = this.value;
            if (!val) return;
            document.querySelectorAll('#lotItemsTbody .item-size-select').forEach(sel => {
                sel.value = val;
            });
            populateMeasurementsFromSize(val);
            this.value = '';
            recalcAll();
        });
    }

    // Pattern measurements auto-fill from Size master
    function populateMeasurementsFromSize(sizeId) {
        if (!sizeId) return;
        const sizeObj = sizesList.find(s => s.id == sizeId);
        if (!sizeObj) return;

        let meas = null;
        if (sizeObj.measurements_json) {
            try {
                meas = typeof sizeObj.measurements_json === 'string' ? JSON.parse(sizeObj.measurements_json) : sizeObj.measurements_json;
            } catch (e) {
                console.error('Error parsing size measurements_json', e);
            }
        }

        if (!meas) {
            meas = {
                pla: { length: '41', width: '15', border: '46', mins: '7' },
                bazo: { length: '48', width: '14', border: '42', mins: '7' },
                scheme: {
                    '1': { length: '41', width: '45', border: '46', mins: '43' },
                    '2': { length: '', width: '', border: '', mins: '' },
                    '3': { length: '', width: '', border: '', mins: '' },
                    '4': { length: '', width: '', border: '', mins: '' }
                }
            };
        }

        const pla = meas.pla || {};
        const bazo = meas.bazo || {};
        const scheme = meas.scheme || {};

        const elPlaLen = document.getElementById('inp_pla_length');
        const elPlaWid = document.getElementById('inp_pla_width');
        const elPlaBor = document.getElementById('inp_pla_border');
        const elPlaMin = document.getElementById('inp_pla_mins');

        if (elPlaLen) elPlaLen.value = pla.length || '';
        if (elPlaWid) elPlaWid.value = pla.width || '';
        if (elPlaBor) elPlaBor.value = pla.border || '';
        if (elPlaMin) elPlaMin.value = pla.mins || '';

        const elBazoLen = document.getElementById('inp_bazo_length');
        const elBazoWid = document.getElementById('inp_bazo_width');
        const elBazoBor = document.getElementById('inp_bazo_border');
        const elBazoMin = document.getElementById('inp_bazo_mins');

        if (elBazoLen) elBazoLen.value = bazo.length || '';
        if (elBazoWid) elBazoWid.value = bazo.width || '';
        if (elBazoBor) elBazoBor.value = bazo.border || '';
        if (elBazoMin) elBazoMin.value = bazo.mins || '';

        for (let i = 1; i <= 4; i++) {
            const col = scheme[i] || {};
            const elLen = document.getElementById(`inp_scheme_${i}_length`);
            const elWid = document.getElementById(`inp_scheme_${i}_width`);
            const elBor = document.getElementById(`inp_scheme_${i}_border`);
            const elMin = document.getElementById(`inp_scheme_${i}_mins`);

            if (elLen) elLen.value = col.length || '';
            if (elWid) elWid.value = col.width || '';
            if (elBor) elBor.value = col.border || '';
            if (elMin) elMin.value = col.mins || '';
        }
    }

    // Real-Time Quick Add Size (Modal & AJAX)
    const btnQuickAddSize = document.getElementById('btnQuickAddSize');
    const quickAddSizeModalEl = document.getElementById('quickAddSizeModal');
    const btnSaveQuickSize = document.getElementById('btnSaveQuickSize');
    let quickAddSizeModal = null;
    if (quickAddSizeModalEl) {
        quickAddSizeModal = new bootstrap.Modal(quickAddSizeModalEl);
    }

    if (btnQuickAddSize && quickAddSizeModal) {
        btnQuickAddSize.addEventListener('click', function(e) {
            e.preventDefault();
            document.getElementById('quick_size_name').value = '';
            document.getElementById('quick_size_code').value = '';
            document.getElementById('quick_size_sort').value = '';
            const fb = document.getElementById('quickSizeFeedback');
            if (fb) fb.classList.add('d-none');
            quickAddSizeModal.show();
        });
    }

    if (btnSaveQuickSize) {
        btnSaveQuickSize.addEventListener('click', function() {
            const name = document.getElementById('quick_size_name').value.trim();
            const code = document.getElementById('quick_size_code').value.trim();
            const sort = document.getElementById('quick_size_sort').value.trim();
            const fb = document.getElementById('quickSizeFeedback');

            if (!name) {
                if (fb) {
                    fb.textContent = 'Please enter a size name (e.g. 2X-Large or 40).';
                    fb.classList.remove('d-none');
                }
                return;
            }

            btnSaveQuickSize.disabled = true;
            btnSaveQuickSize.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';

            const formData = new FormData();
            formData.append('name', name);
            formData.append('code', code || name.substring(0, 5).toUpperCase());
            if (sort) formData.append('sort_order', sort);

            fetch(`<?= BASE_URL ?>modules/lots/ajax.php?action=quick_add_size`, {
                method: 'POST',
                body: formData
            })
            .then(r => r.json())
            .then(res => {
                btnSaveQuickSize.disabled = false;
                btnSaveQuickSize.innerHTML = '<i class="bi bi-check-lg me-1"></i> Save & Insert Size';

                if (res.status === 'success' && res.size) {
                    const s = res.size;
                    // Add to sizesList
                    if (!sizesList.some(item => item.id == s.id)) {
                        sizesList.push(s);
                    }

                    // Add option to ALL existing .item-size-select dropdowns
                    document.querySelectorAll('.item-size-select').forEach(sel => {
                        let exists = false;
                        for (let i = 0; i < sel.options.length; i++) {
                            if (sel.options[i].value == s.id) { exists = true; break; }
                        }
                        if (!exists) {
                            const opt = document.createElement('option');
                            opt.value = s.id;
                            opt.textContent = `${s.name} (${s.code})`;
                            sel.appendChild(opt);
                        }
                    });

                    // Select in the last row or active row
                    const rows = document.querySelectorAll('#lotItemsTbody .lot-item-row');
                    if (rows.length > 0) {
                        const lastRow = rows[rows.length - 1];
                        const sel = lastRow.querySelector('.item-size-select');
                        if (sel) {
                            sel.value = s.id;
                            sel.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    }

                    quickAddSizeModal.hide();
                    recalcAll();
                refreshColorDropdowns();
                    triggerAutoSave();
                } else {
                    if (fb) {
                        fb.textContent = res.message || 'Error saving size.';
                        fb.classList.remove('d-none');
                    } else {
                        alert(res.message || 'Error saving size.');
                    }
                }
            })
            .catch(err => {
                btnSaveQuickSize.disabled = false;
                btnSaveQuickSize.innerHTML = '<i class="bi bi-check-lg me-1"></i> Save & Insert Size';
                alert('Network error while creating size.');
            });
        });
    }

    // Real-Time Quick Add Color (Modal & AJAX)
    const btnQuickAddCustomColor = document.getElementById('btnQuickAddCustomColor');
    const quickAddColorModalEl = document.getElementById('quickAddColorModal');
    const btnSaveQuickColor = document.getElementById('btnSaveQuickColor');
    let quickAddColorModal = null;
    if (quickAddColorModalEl) {
        quickAddColorModal = new bootstrap.Modal(quickAddColorModalEl);
    }

    if (btnQuickAddCustomColor && quickAddColorModal) {
        btnQuickAddCustomColor.addEventListener('click', function(e) {
            e.preventDefault();
            document.getElementById('quick_color_code').value = '';
            document.getElementById('quick_color_name').value = '';
            document.getElementById('quick_color_hex').value = '#4f46e5';
            document.getElementById('quick_color_hex_txt').value = '#4f46e5';
            document.getElementById('quick_color_yarn').value = '50.00';
            const fb = document.getElementById('quickColorFeedback');
            if (fb) fb.classList.add('d-none');
            quickAddColorModal.show();
        });
    }

    const quickColorHex = document.getElementById('quick_color_hex');
    const quickColorHexTxt = document.getElementById('quick_color_hex_txt');
    if (quickColorHex && quickColorHexTxt) {
        quickColorHex.addEventListener('input', function() {
            quickColorHexTxt.value = this.value;
        });
    }

    if (btnSaveQuickColor) {
        btnSaveQuickColor.addEventListener('click', function() {
            const code = document.getElementById('quick_color_code').value.trim();
            const name = document.getElementById('quick_color_name').value.trim();
            const hex = document.getElementById('quick_color_hex').value;
            const yarn = document.getElementById('quick_color_yarn').value;
            const fb = document.getElementById('quickColorFeedback');

            if (!code) {
                if (fb) {
                    fb.textContent = 'Please enter a color / yarn code (e.g. 910 or BLK).';
                    fb.classList.remove('d-none');
                }
                return;
            }

            btnSaveQuickColor.disabled = true;
            btnSaveQuickColor.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';

            const formData = new FormData();
            formData.append('color_code', code);
            formData.append('name', name || ('Shade ' + code));
            formData.append('hex_code', hex);
            formData.append('yarn_stock_kg', yarn || '50.00');

            fetch(`<?= BASE_URL ?>modules/lots/ajax.php?action=quick_add_color`, {
                method: 'POST',
                body: formData
            })
            .then(r => r.json())
            .then(res => {
                btnSaveQuickColor.disabled = false;
                btnSaveQuickColor.innerHTML = '<i class="bi bi-check-lg me-1"></i> Save & Insert Color';

                if (res.status === 'success' && res.color) {
                    const c = res.color;
                    colorsList.unshift(c);

                    // Select in the last row or active row
                    const rows = document.querySelectorAll('#lotItemsTbody .lot-item-row');
                    if (rows.length > 0) {
                        const lastRow = rows[rows.length - 1];
                        const sel = lastRow.querySelector('.item-color-select');
                        if (sel) {
                            sel.value = c.id;
                        }
                    }

                    refreshColorDropdowns();

                    if (rows.length > 0) {
                        const lastRow = rows[rows.length - 1];
                        const sel = lastRow.querySelector('.item-color-select');
                        if (sel) {
                            sel.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    }

                    quickAddColorModal.hide();
                    recalcAll();
                refreshColorDropdowns();
                    triggerAutoSave();
                } else {
                    if (fb) {
                        fb.textContent = res.message || 'Error saving color.';
                        fb.classList.remove('d-none');
                    } else {
                        alert(res.message || 'Error saving color.');
                    }
                }
            })
            .catch(err => {
                btnSaveQuickColor.disabled = false;
                btnSaveQuickColor.innerHTML = '<i class="bi bi-check-lg me-1"></i> Save & Insert Color';
                alert('Network error while registering color.');
            });
        });
    }

    // 7. Global Calculations
    function recalcAll() {
        let grandTotal = 0;
        const usedColors = new Set();
        const usedSizes = new Set();

        document.querySelectorAll('#lotItemsTbody tr.lot-item-row').forEach(tr => {
            const cSel = tr.querySelector('.item-color-select');
            const sSel = tr.querySelector('.item-size-select');
            const qInp = tr.querySelector('.item-qty-input');

            const cId = cSel ? cSel.value : '';
            const sId = sSel ? sSel.value : '';
            const qty = qInp ? (parseInt(qInp.value, 10) || 0) : 0;

            if (qty > 0) {
                grandTotal += qty;
                if (cId) usedColors.add(cId);
                if (sId) usedSizes.add(sId);
            }
        });

        document.getElementById('lotGrandTotal').textContent = grandTotal;
        const tblFooterTotalPieces = document.getElementById('tblFooterTotalPieces');
        if (tblFooterTotalPieces) tblFooterTotalPieces.textContent = grandTotal.toLocaleString();
        document.getElementById('summaryPieces').textContent = grandTotal;
        document.getElementById('summaryColors').textContent = usedColors.size;
        document.getElementById('summarySizes').textContent = usedSizes.size;

        validateAnatomyBreakdown();
    }

    document.addEventListener('input', function(e) {
        if (e.target.classList.contains('item-qty-input')) {
            recalcAll();
        }
    });

    // 8. Product Selection Specs Preview
    productSelect.addEventListener('change', function() {
        const pId = this.value;
        updateCuttingPartsPreview();
        const preview = document.getElementById('productSpecsPreview');
        if (!pId) {
            preview.classList.add('d-none');
            return;
        }

        fetch(`<?= BASE_URL ?>modules/lots/ajax.php?action=get_product_details&product_id=${pId}`)
            .then(r => r.json())
            .then(data => {
                if (data.status === 'success' && data.product) {
                    preview.classList.remove('d-none');
                    const p = data.product;
                    const badgesContainer = document.getElementById('prodElementsBadges');
                    badgesContainer.innerHTML = '';
                    const elements = p.elements || [];
                    document.getElementById('lblProdElementsBadge').textContent = `${elements.length} parts configured`;
                    elements.forEach(el => {
                        const b = document.createElement('span');
                        b.className = 'badge bg-white text-dark border px-2 py-1 small';
                        const pcs = el.pieces_per_garment || el.quantity || 1;
                        b.innerHTML = `<i class="bi bi-tag text-primary me-1"></i>${el.element_name}: <strong>${pcs} pcs</strong>`;
                        badgesContainer.appendChild(b);
                    });

                    const recipeContainer = document.getElementById('prodRecipeDetails');
                    const recipe = p.recipe;
                    const items = p.recipe_items || [];
                    if (recipe && items.length > 0) {
                        const recipeTitle = recipe.description || recipe.name || 'Standard Production Recipe';
                        const wastage = recipe.wastage_percent ? ` (${parseFloat(recipe.wastage_percent)}% buffer)` : '';
                        document.getElementById('lblRecipeStatus').textContent = `Recipe: ${recipeTitle}${wastage}`;
                        let html = '<div class="d-flex flex-wrap gap-2">';
                        items.forEach(it => {
                            const qty = parseFloat(it.quantity_per_piece !== undefined ? it.quantity_per_piece : (it.quantity_required !== undefined ? it.quantity_required : 0));
                            const unit = it.unit_code || it.unit_of_measure || '';
                            html += `<span class="badge bg-white text-dark border px-2 py-1 small">
                                        <i class="bi bi-box-seam text-warning me-1"></i>${it.material_name}: <strong>${qty} ${unit}</strong>/pc
                                     </span>`;
                        });
                        html += '</div>';
                        recipeContainer.innerHTML = html;
                    } else {
                        document.getElementById('lblRecipeStatus').textContent = 'No standard recipe';
                        recipeContainer.innerHTML = '<span class="text-muted small fst-italic">Standard production estimates will apply.</span>';
                    }
                }
            });
    });

    if (productSelect.value) {
        productSelect.dispatchEvent(new Event('change'));
    }

    recalcAll();

    // =========================================================================
    // 9. AUTOMATIC LOT DRAFT SYSTEM (Client-Side Persistence via localStorage)
    // =========================================================================
    const DRAFT_KEY = 'garment_lot_create_draft_v1';
    let draftDebounceTimer = null;

    function getLotFormData() {
        const items = [];
        document.querySelectorAll('#lotItemsTbody tr.lot-item-row').forEach(tr => {
            const cSel = tr.querySelector('.item-color-select');
            const cCode = tr.querySelector('.item-color-code');
            const sSel = tr.querySelector('.item-size-select');
            const qInp = tr.querySelector('.item-qty-input');
            items.push({
                color_id: cSel ? cSel.value : '',
                color_code: cCode ? cCode.value : '',
                size_id: sSel ? sSel.value : '',
                quantity: qInp ? qInp.value : ''
            });
        });

        const supervisorInp = document.querySelector('input[name="supervisor_name"]');
        const machineInp = document.querySelector('input[name="machine_name"]');
        const dateInp = document.querySelector('input[name="lot_date"]');
        const expDateInp = document.querySelector('input[name="expected_date"]');
        const instInp = document.querySelector('textarea[name="instructions"]');
        const designNumInp = document.getElementById('design_number');
        const designIdInp = document.getElementById('design_id');
        const opSelect = document.querySelector('select[name="operator_id"]');
        const nightOpSelect = document.querySelector('select[name="night_operator_id"]');
        const notesInp = document.querySelector('input[name="anatomy_notes"]');

        return {
            lot_number: lotNumberInput ? lotNumberInput.value : '',
            lot_date: dateInp ? dateInp.value : '',
            product_id: productSelect ? productSelect.value : '',
            design_number: designNumInp ? designNumInp.value : '',
            design_id: designIdInp ? designIdInp.value : '',
            shift_type: shiftDouble && shiftDouble.checked ? 'Double Shift' : 'Single Shift',
            operator_id: opSelect ? opSelect.value : '',
            night_operator_id: nightOpSelect ? nightOpSelect.value : '',
            machine_name: machineInp ? machineInp.value : '',
            supervisor_name: supervisorInp ? supervisorInp.value : '',
            expected_date: expDateInp ? expDateInp.value : '',
            instructions: instInp ? instInp.value : '',
            has_anatomy_variants: hasAnatomySwitch && hasAnatomySwitch.checked ? 1 : 0,
            with_sleeves_qty: withSleevesInput ? withSleevesInput.value : 0,
            sleeveless_qty: sleevelessInput ? sleevelessInput.value : 0,
            anatomy_notes: notesInp ? notesInp.value : '',
            items: items,
            saved_at: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }),
            saved_date: new Date().toLocaleDateString()
        };
    }

    function saveDraft() {
        try {
            const data = getLotFormData();
            // Only save if user has entered at least a product or item quantities or custom lot number
            const hasContent = data.product_id || data.items.some(it => it.quantity > 0 || it.color_id);
            if (!hasContent) return;

            localStorage.setItem(DRAFT_KEY, JSON.stringify(data));
            const statusBadge = document.getElementById('draftSaveStatus');
            if (statusBadge) {
                statusBadge.innerHTML = `<i class="bi bi-cloud-check text-success me-1"></i> Draft saved at ${data.saved_at}`;
            }
        } catch (e) {
            console.warn('Error saving draft:', e);
        }
    }

    function triggerAutoSave() {
        clearTimeout(draftDebounceTimer);
        draftDebounceTimer = setTimeout(saveDraft, 400);
    }

    // Attach auto-save listeners to the entire form
    const lotForm = document.getElementById('lotForm');
    if (lotForm) {
        lotForm.addEventListener('input', triggerAutoSave);
        lotForm.addEventListener('change', triggerAutoSave);
        // Clear draft when form is successfully submitted
        lotForm.addEventListener('submit', function() {
            localStorage.removeItem(DRAFT_KEY);
        });
    }

    window.addEventListener('beforeunload', function() {
        saveDraft();
    });

    // Check for existing draft on load
    function checkExistingDraft() {
        try {
            const raw = localStorage.getItem(DRAFT_KEY);
            if (!raw) return;
            const draft = JSON.parse(raw);
            if (!draft || (!draft.product_id && (!draft.items || draft.items.length === 0))) return;

            const banner = document.getElementById('draftRestoreBanner');
            const infoText = document.getElementById('draftInfoText');
            if (banner && infoText) {
                const rowCount = draft.items ? draft.items.length : 0;
                infoText.innerHTML = `Auto-saved at <strong>${escapeHtml(draft.saved_at)} (${escapeHtml(draft.saved_date)})</strong> with <strong>${rowCount} batch row(s)</strong> and entered fields.`;
                banner.classList.remove('d-none');
                banner.classList.add('d-flex');
            }
        } catch (e) {
            console.warn('Error checking draft:', e);
        }
    }

    // Restore Draft Handler
    const btnRestoreDraft = document.getElementById('btnRestoreDraft');
    if (btnRestoreDraft) {
        btnRestoreDraft.addEventListener('click', function() {
            try {
                const raw = localStorage.getItem(DRAFT_KEY);
                if (!raw) return;
                const draft = JSON.parse(raw);
                if (!draft) return;

                // 1. Restore scalar fields
                if (draft.lot_number && lotNumberInput) {
                    lotNumberInput.value = draft.lot_number;
                    lotNumberInput.dispatchEvent(new Event('input'));
                }
                if (draft.lot_date) {
                    const d = document.querySelector('input[name="lot_date"]');
                    if (d) d.value = draft.lot_date;
                }
                if (draft.design_number) {
                    const dn = document.getElementById('design_number');
                    if (dn) dn.value = draft.design_number;
                }
                if (draft.design_id) {
                    const di = document.getElementById('design_id');
                    if (di) di.value = draft.design_id;
                }
                if (draft.machine_name) {
                    const m = document.querySelector('input[name="machine_name"]');
                    if (m) m.value = draft.machine_name;
                }
                if (draft.supervisor_name) {
                    const s = document.querySelector('input[name="supervisor_name"]');
                    if (s) s.value = draft.supervisor_name;
                }
                if (draft.expected_date) {
                    const ed = document.querySelector('input[name="expected_date"]');
                    if (ed) ed.value = draft.expected_date;
                }
                if (draft.instructions) {
                    const ins = document.querySelector('textarea[name="instructions"]');
                    if (ins) ins.value = draft.instructions;
                }

                // Shift & Operators
                if (draft.shift_type === 'Double Shift') {
                    if (shiftDouble) shiftDouble.checked = true;
                } else {
                    if (shiftSingle) shiftSingle.checked = true;
                }
                updateShiftView();

                if (draft.operator_id) {
                    const op = document.querySelector('select[name="operator_id"]');
                    if (op) op.value = draft.operator_id;
                }
                if (draft.night_operator_id) {
                    const nop = document.querySelector('select[name="night_operator_id"]');
                    if (nop) nop.value = draft.night_operator_id;
                }

                // Anatomy Breakdown
                if (hasAnatomySwitch) {
                    hasAnatomySwitch.checked = (draft.has_anatomy_variants == 1);
                    hasAnatomySwitch.dispatchEvent(new Event('change'));
                }
                if (draft.with_sleeves_qty && withSleevesInput) withSleevesInput.value = draft.with_sleeves_qty;
                if (draft.sleeveless_qty && sleevelessInput) sleevelessInput.value = draft.sleeveless_qty;
                if (draft.anatomy_notes) {
                    const an = document.querySelector('input[name="anatomy_notes"]');
                    if (an) an.value = draft.anatomy_notes;
                }

                // 2. Restore Product
                if (draft.product_id && productSelect) {
                    productSelect.value = draft.product_id;
                    productSelect.dispatchEvent(new Event('change'));
                }

                // 3. Restore Items Rows
                if (draft.items && draft.items.length > 0) {
                    lotItemsTbody.innerHTML = '';
                    draft.items.forEach(it => {
                        createRow(it.color_id, it.size_id, it.quantity, it.color_code);
                    });
                }

                recalcAll();
                refreshColorDropdowns();

                // Hide banner
                const banner = document.getElementById('draftRestoreBanner');
                if (banner) {
                    banner.classList.add('d-none');
                    banner.classList.remove('d-flex');
                }

                const statusBadge = document.getElementById('draftSaveStatus');
                if (statusBadge) {
                    statusBadge.innerHTML = `<i class="bi bi-check-circle text-primary me-1"></i> Draft restored (${draft.saved_at})`;
                }
            } catch (err) {
                console.error('Failed to restore draft:', err);
                alert('Could not fully restore draft.');
            }
        });
    }

    // Discard Draft Handler
    const btnDiscardDraft = document.getElementById('btnDiscardDraft');
    if (btnDiscardDraft) {
        btnDiscardDraft.addEventListener('click', function() {
            if (confirm('Are you sure you want to discard this saved draft and start fresh? (Are you sure you want to discard this saved draft?)')) {
                localStorage.removeItem(DRAFT_KEY);
                const banner = document.getElementById('draftRestoreBanner');
                if (banner) {
                    banner.classList.add('d-none');
                    banner.classList.remove('d-flex');
                }
                const statusBadge = document.getElementById('draftSaveStatus');
                if (statusBadge) {
                    statusBadge.innerHTML = `<i class="bi bi-shield-check text-success me-1"></i> Auto-Draft Active`;
                }
            }
        });
    }

    // Manual Save Draft Button Handler
    const btnManualSaveDraft = document.getElementById('btnManualSaveDraft');
    if (btnManualSaveDraft) {
        btnManualSaveDraft.addEventListener('click', function() {
            saveDraft();
            const statusBadge = document.getElementById('draftSaveStatus');
            const data = getLotFormData();
            if (statusBadge) {
                statusBadge.innerHTML = `<i class="bi bi-cloud-check-fill text-success me-1"></i> Draft saved at ${data.saved_at}`;
            }
            alert('✓ Draft saved successfully!\n\nYou can now navigate anywhere or close your page. All entered details and rows will be restored when you return.');
        });
    }

    // Run check on load
    checkExistingDraft();
    refreshColorDropdowns();

    // Auto-populate pattern measurements from first size
    const initialSizeSelect = document.querySelector('.item-size-select');
    if (initialSizeSelect && initialSizeSelect.value) {
        populateMeasurementsFromSize(initialSizeSelect.value);
    } else if (sizesList.length > 0) {
        populateMeasurementsFromSize(sizesList[0].id);
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>