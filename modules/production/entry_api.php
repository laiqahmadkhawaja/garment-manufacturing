<?php
/**
 * Garment Manufacturing ERP - Fast Excel-Aligned Production Entry API
 * Supports:
 *   1. Operator / Knitting (Element-wise, Single 0.90/min vs Double >10 => 0.95/min)
 *   2. General Work (DarziDetail multi-row entry: Katai, Darzi, Safty, Tankay, Kaj, Button, Packing)
 *   3. Panel Press (LALA weighted dozen calculator)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/excel_helpers.php';

require_login();

$db = get_db();
ensure_production_excel_schema($db);

$action = trim($_REQUEST['action'] ?? '');

// Parse JSON body if sent as application/json
$jsonInput = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST)) {
    $raw = file_get_contents('php://input');
    if (!empty($raw)) {
        $jsonInput = json_decode($raw, true) ?: [];
    }
}
$postData = !empty($_POST) ? $_POST : $jsonInput;
if (empty($action) && !empty($postData['action'])) {
    $action = trim((string)$postData['action']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfTok = $postData['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    if (!verify_csrf($csrfTok)) {
        json_response(['status' => 'error', 'message' => 'Session security token expired. Please refresh the page.'], 403);
    }
}

/**
 * Helper: resolve OP-OPERATOR operation ID
 */
function resolve_operator_operation_id(PDO $db): int {
    $id = (int)$db->query("SELECT id FROM operations WHERE code = 'OP-OPERATOR' OR name LIKE '%Operator%' OR name LIKE '%Knitt%' ORDER BY sequence ASC, id ASC LIMIT 1")->fetchColumn();
    if ($id <= 0) {
        $id = (int)$db->query("SELECT id FROM operations WHERE is_active = 1 ORDER BY sequence ASC, id ASC LIMIT 1")->fetchColumn();
    }
    return $id;
}

/**
 * Helper: resolve OP-PRESS operation ID
 */
function resolve_press_operation_id(PDO $db): int {
    $id = (int)$db->query("SELECT id FROM operations WHERE code IN ('OP-PPRESS', 'OP-PRESS') OR name LIKE '%Palay%' OR name LIKE '%Panel%' ORDER BY sequence ASC, id ASC LIMIT 1")->fetchColumn();
    if ($id <= 0) {
        $id = (int)$db->query("SELECT id FROM operations WHERE name LIKE '%Press%' AND code != 'OP-MPRESS' ORDER BY sequence ASC, id ASC LIMIT 1")->fetchColumn();
    }
    if ($id <= 0) {
        $id = (int)$db->query("SELECT id FROM operations WHERE is_active = 1 ORDER BY sequence ASC, id ASC LIMIT 1")->fetchColumn();
    }
    return $id;
}

// =============================================================================
// 1. RATE SETTINGS (GET / SAVE)
// =============================================================================
if ($action === 'get_settings') {
    json_response([
        'status'   => 'success',
        'settings' => get_knitting_rate_settings($db),
    ]);
}

if ($action === 'save_settings') {
    $saved = save_knitting_rate_settings($db, $postData);
    log_audit('UPDATE_PRODUCTION_RATES', 'system_settings', null, null, $saved);
    json_response([
        'status'   => 'success',
        'message'  => 'Production rate settings updated.',
        'settings' => $saved,
    ]);
}

// =============================================================================
// 2. TAB 1: OPERATOR / KNITTING (SINGLE & MULTI-LOT SHEET + SAVED ENTRIES)
// =============================================================================
function build_lot_knitting_elements(PDO $db, array $lot, int $opId, array $rateSettings): array {
    $lotId = (int)$lot['id'];

    // Fetch product elements for this lot's product (excluding optional parts unchecked on lot)
    $peStmt = $db->prepare("SELECT * FROM product_elements WHERE product_id = ? ORDER BY sort_order ASC, id ASC");
    $peStmt->execute([$lot['product_id']]);
    $prodElements = filter_lot_included_elements($peStmt->fetchAll(PDO::FETCH_ASSOC), $lot);

    // Fallback: if product_elements is empty, load elements from lot's Design or product's primary Design
    $designElements = [];
    if (empty($prodElements)) {
        $targetDesignId = !empty($lot['design_id']) ? (int)$lot['design_id'] : 0;
        if ($targetDesignId <= 0) {
            $dStmt = $db->prepare("SELECT id FROM designs WHERE product_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1");
            $dStmt->execute([$lot['product_id']]);
            $targetDesignId = (int)$dStmt->fetchColumn();
        }
        if ($targetDesignId > 0) {
            $deStmt = $db->prepare("SELECT id, element_name, quantity, notes, sort_order FROM design_elements WHERE design_id = ? ORDER BY sort_order ASC, id ASC");
            $deStmt->execute([$targetDesignId]);
            $designElements = $deStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    $lotAnatomyData = !empty($lot['anatomy_breakdown']) ? (json_decode($lot['anatomy_breakdown'], true) ?: []) : [];
    $lotHasAnatomy = !empty($lot['has_anatomy_variants']) && !empty($lotAnatomyData);
    $calcSourceElements = !empty($prodElements) ? $prodElements : $designElements;
    $calcReq = calculate_lot_element_requirements($calcSourceElements, (int)$lot['total_pieces'], $lotHasAnatomy, $lotAnatomyData);
    $calcReqById = [];
    $calcReqByName = [];
    foreach ($calcReq['elements'] as $cr) {
        if (!empty($cr['id'])) {
            $calcReqById[(int)$cr['id']] = (int)$cr['batch_required'];
        }
        if (!empty($cr['element_name'])) {
            $calcReqByName[strtolower(trim((string)$cr['element_name']))] = (int)$cr['batch_required'];
        }
    }

    // Fetch existing lot_operator_element_entries rows
    $loeStmt = $db->prepare("SELECT * FROM lot_operator_element_entries WHERE lot_id = ? ORDER BY id ASC");
    $loeStmt->execute([$lotId]);
    $loeRows = $loeStmt->fetchAll(PDO::FETCH_ASSOC);

    $loeByElementId = [];
    $loeByCustomName = [];
    $customLoeRows = [];
    foreach ($loeRows as $lr) {
        if (!empty($lr['element_id'])) {
            $loeByElementId[(int)$lr['element_id']] = $lr;
        } else {
            $cKey = strtolower(trim((string)($lr['custom_element_name'] ?? '')));
            if ($cKey !== '') {
                $loeByCustomName[$cKey] = $lr;
            }
            $customLoeRows[] = $lr;
        }
    }

    // Check prior Day Shift entries per element saved below double_min_rate (for incremental Rate Difference detection)
    $singleDayStmt = $db->prepare("SELECT element_id, COALESCE(element_name, '') AS element_name,
                                          COALESCE(SUM(good_qty), 0) AS qty,
                                          COALESCE(SUM(total_minutes), 0) AS tot_mins,
                                          MAX(worker_minute_rate) AS max_min_rate
                                   FROM production_entries
                                   WHERE lot_id = ? AND operation_id = ? AND shift = 'Day Shift'
                                     AND good_qty > 0 AND worker_minute_rate > 0 AND worker_minute_rate < ?
                                   GROUP BY element_id, COALESCE(element_name, '')");
    $singleDayStmt->execute([$lotId, $opId, $rateSettings['double_min_rate']]);
    $priorSingleByEl = [];
    $priorSingleByName = [];
    foreach ($singleDayStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
        $info = ['qty' => (int)$sr['qty'], 'tot_mins' => (float)$sr['tot_mins'], 'min_rate' => (float)$sr['max_min_rate']];
        if (!empty($sr['element_id'])) {
            $priorSingleByEl[(int)$sr['element_id']] = $info;
        } elseif ($sr['element_name'] !== '') {
            $priorSingleByName[strtolower($sr['element_name'])] = $info;
        }
    }

    $elements = [];
    $seenNames = [];
    foreach ($prodElements as $pe) {
        $elId = (int)$pe['id'];
        $elKey = strtolower(trim((string)$pe['element_name']));
        if ($elKey !== '') {
            $seenNames[$elKey] = true;
        }
        $existing = $loeByElementId[$elId] ?? null;
        $mult = (float)($pe['quantity'] ?: $pe['multiplier'] ?: 1.0);
        $defaultReq = $calcReqById[$elId] ?? (int)round($mult * (int)$lot['total_pieces']);

        $targetQty = $existing ? (int)$existing['required_pieces'] : $defaultReq;
        $sh1Done   = $existing ? (int)$existing['operator1_pieces'] : 0;
        $sh2Done   = $existing ? (int)$existing['operator2_pieces'] : 0;
        $totalDone = $sh1Done + $sh2Done;
        $pending   = max(0, $targetQty - $totalDone);
        $timeMins  = ($existing && (float)$existing['time_minutes'] > 0)
            ? (float)$existing['time_minutes']
            : (float)($pe['default_sam_minutes'] ?? 0.00);

        $priorSingle = $priorSingleByEl[$elId] ?? ['qty' => 0, 'tot_mins' => 0.0, 'min_rate' => 0.0];

        $elements[] = [
            'loe_id'              => $existing ? (int)$existing['id'] : 0,
            'element_id'          => $elId,
            'element_name'        => $pe['element_name'],
            'is_custom'           => false,
            'multiplier'          => $mult,
            'target_qty'          => $targetQty,
            'sh1_done'            => $sh1Done,
            'sh2_done'            => $sh2Done,
            'total_done'          => $totalDone,
            'pending'             => $pending,
            'time_minutes'        => $timeMins,
            'sh1_worker_id'       => ($existing && !empty($existing['operator1_id'])) ? (int)$existing['operator1_id'] : (!empty($lot['operator_id']) ? (int)$lot['operator_id'] : 0),
            'sh2_worker_id'       => ($existing && !empty($existing['operator2_id'])) ? (int)$existing['operator2_id'] : (!empty($lot['night_operator_id']) ? (int)$lot['night_operator_id'] : 0),
            'prior_single_mins'   => $priorSingle['tot_mins'],
            'prior_single_rate'   => $priorSingle['min_rate'],
        ];
    }

    $matchedCustomLoeIds = [];
    foreach ($designElements as $de) {
        $dName = trim((string)$de['element_name']);
        $dKey = strtolower($dName);
        $existing = $loeByCustomName[$dKey] ?? null;
        if ($existing) {
            $matchedCustomLoeIds[(int)$existing['id']] = true;
        }
        $mult = (float)($de['quantity'] ?: 1.0);
        $defaultReq = $calcReqByName[$dKey] ?? (int)round($mult * (int)$lot['total_pieces']);

        $targetQty = $existing ? (int)$existing['required_pieces'] : $defaultReq;
        $sh1Done   = $existing ? (int)$existing['operator1_pieces'] : 0;
        $sh2Done   = $existing ? (int)$existing['operator2_pieces'] : 0;
        $totalDone = $sh1Done + $sh2Done;
        $pending   = max(0, $targetQty - $totalDone);
        $timeMins  = ($existing && (float)$existing['time_minutes'] > 0) ? (float)$existing['time_minutes'] : 0.00;
        $priorSingle = $priorSingleByName[$dKey] ?? ['qty' => 0, 'tot_mins' => 0.0, 'min_rate' => 0.0];

        $elements[] = [
            'loe_id'              => $existing ? (int)$existing['id'] : 0,
            'element_id'          => null,
            'element_name'        => $dName,
            'is_custom'           => false,
            'source_tag'          => 'Design',
            'multiplier'          => $mult,
            'target_qty'          => $targetQty,
            'sh1_done'            => $sh1Done,
            'sh2_done'            => $sh2Done,
            'total_done'          => $totalDone,
            'pending'             => $pending,
            'time_minutes'        => $timeMins,
            'sh1_worker_id'       => ($existing && !empty($existing['operator1_id'])) ? (int)$existing['operator1_id'] : (!empty($lot['operator_id']) ? (int)$lot['operator_id'] : 0),
            'sh2_worker_id'       => ($existing && !empty($existing['operator2_id'])) ? (int)$existing['operator2_id'] : (!empty($lot['night_operator_id']) ? (int)$lot['night_operator_id'] : 0),
            'prior_single_mins'   => $priorSingle['tot_mins'],
            'prior_single_rate'   => $priorSingle['min_rate'],
        ];
    }

    foreach ($customLoeRows as $clr) {
        if (!empty($matchedCustomLoeIds[(int)$clr['id']])) {
            continue;
        }
        $cName = trim((string)($clr['custom_element_name'] ?? 'Custom Part'));
        $cKey = strtolower($cName);
        if ($cKey !== '' && !empty($seenNames[$cKey])) {
            continue;
        }
        $targetQty = (int)$clr['required_pieces'];
        $sh1Done   = (int)$clr['operator1_pieces'];
        $sh2Done   = (int)$clr['operator2_pieces'];
        $totalDone = $sh1Done + $sh2Done;
        $pending   = max(0, $targetQty - $totalDone);
        $priorSingle = $priorSingleByName[strtolower($cName)] ?? ['qty' => 0, 'tot_mins' => 0.0, 'min_rate' => 0.0];

        $elements[] = [
            'loe_id'              => (int)$clr['id'],
            'element_id'          => null,
            'element_name'        => $cName,
            'is_custom'           => true,
            'multiplier'          => 1,
            'target_qty'          => $targetQty,
            'sh1_done'            => $sh1Done,
            'sh2_done'            => $sh2Done,
            'total_done'          => $totalDone,
            'pending'             => $pending,
            'time_minutes'        => (float)$clr['time_minutes'],
            'sh1_worker_id'       => !empty($clr['operator1_id']) ? (int)$clr['operator1_id'] : (!empty($lot['operator_id']) ? (int)$lot['operator_id'] : 0),
            'sh2_worker_id'       => !empty($clr['operator2_id']) ? (int)$clr['operator2_id'] : (!empty($lot['night_operator_id']) ? (int)$lot['night_operator_id'] : 0),
            'prior_single_mins'   => $priorSingle['tot_mins'],
            'prior_single_rate'   => $priorSingle['min_rate'],
        ];
    }

    return $elements;
}

if ($action === 'get_knitting_sheet') {
    $lotFilter = (int)($_GET['lot_id'] ?? 0);
    $includeCompleted = !empty($_GET['include_completed']);
    $opId = resolve_operator_operation_id($db);
    $rateSettings = get_knitting_rate_settings($db);

    $lotSql = "SELECT l.*, p.name AS product_name, d.design_number, sz.name AS single_size_name
               FROM lots l
               JOIN products p ON l.product_id = p.id
               LEFT JOIN designs d ON l.design_id = d.id
               LEFT JOIN sizes sz ON l.single_size_id = sz.id
               WHERE COALESCE(l.is_deleted, 0) = 0 AND l.status NOT IN ('Closed', 'Cancelled', 'Delivered')";
    $lotParams = [];
    if ($lotFilter > 0) {
        $lotSql .= " AND l.id = ?";
        $lotParams[] = $lotFilter;
    }
    $lotSql .= " ORDER BY l.id DESC";
    $lStmt = $db->prepare($lotSql);
    $lStmt->execute($lotParams);
    $activeLots = $lStmt->fetchAll(PDO::FETCH_ASSOC);

    $lotsData = [];
    foreach ($activeLots as $lot) {
        $elements = build_lot_knitting_elements($db, $lot, $opId, $rateSettings);
        $hasPending = empty($elements);
        foreach ($elements as $el) {
            if ((int)$el['pending'] > 0 || (int)$el['target_qty'] === 0) {
                $hasPending = true;
                break;
            }
        }
        if ($lotFilter <= 0 && !$includeCompleted && !$hasPending) {
            continue;
        }
        $lotsData[] = [
            'lot'         => $lot,
            'elements'    => $elements,
            'is_complete' => !$hasPending,
        ];
    }

    $histSql = "SELECT pe.id, pe.entry_number, pe.entry_date, pe.lot_id, l.lot_number, pe.element_id,
                       COALESCE(pe.element_name, pel.element_name, 'Whole Lot') AS element_label,
                       pe.worker_id, w.name AS worker_name, pe.shift,
                       pe.good_qty, pe.minutes_per_piece, pe.worker_minute_rate, pe.rate,
                       pe.total_minutes, pe.labour_amount, pe.notes
                FROM production_entries pe
                JOIN lots l ON pe.lot_id = l.id
                JOIN workers w ON pe.worker_id = w.id
                LEFT JOIN product_elements pel ON pe.element_id = pel.id
                WHERE pe.operation_id = ? AND COALESCE(l.is_deleted, 0) = 0";
    $histParams = [$opId];
    if ($lotFilter > 0) {
        $histSql .= " AND pe.lot_id = ?";
        $histParams[] = $lotFilter;
    }
    $histSql .= " ORDER BY pe.id DESC LIMIT 40";
    $histStmt = $db->prepare($histSql);
    $histStmt->execute($histParams);
    $savedEntries = $histStmt->fetchAll(PDO::FETCH_ASSOC);

    json_response([
        'status'        => 'success',
        'operation_id'  => $opId,
        'rate_settings' => $rateSettings,
        'lots_data'     => $lotsData,
        'saved_entries' => $savedEntries,
    ]);
}

if ($action === 'get_lot_knitting') {
    $lotId = (int)($_GET['lot_id'] ?? 0);
    if ($lotId <= 0) {
        json_response(['status' => 'error', 'message' => 'Please select a lot.'], 400);
    }

    $lotStmt = $db->prepare("SELECT l.*, p.name AS product_name, d.design_number, sz.name AS single_size_name,
                                    w1.name AS default_op1_name, w2.name AS default_op2_name
                             FROM lots l
                             JOIN products p ON l.product_id = p.id
                             LEFT JOIN designs d ON l.design_id = d.id
                             LEFT JOIN sizes sz ON l.single_size_id = sz.id
                             LEFT JOIN workers w1 ON l.operator_id = w1.id
                             LEFT JOIN workers w2 ON l.night_operator_id = w2.id
                             WHERE l.id = ? AND COALESCE(l.is_deleted, 0) = 0");
    $lotStmt->execute([$lotId]);
    $lot = $lotStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Lot not found.'], 404);
    }

    $opId = resolve_operator_operation_id($db);
    $rateSettings = get_knitting_rate_settings($db);
    $elements = build_lot_knitting_elements($db, $lot, $opId, $rateSettings);

    $histStmt = $db->prepare("SELECT pe.id, pe.entry_number, pe.entry_date, pe.element_id,
                                     COALESCE(pe.element_name, pel.element_name, 'Whole Lot') AS element_label,
                                     pe.worker_id, w.name AS worker_name, pe.shift,
                                     pe.good_qty, pe.minutes_per_piece, pe.worker_minute_rate, pe.rate,
                                     pe.total_minutes, pe.labour_amount, pe.notes
                              FROM production_entries pe
                              JOIN workers w ON pe.worker_id = w.id
                              LEFT JOIN product_elements pel ON pe.element_id = pel.id
                              WHERE pe.lot_id = ? AND pe.operation_id = ?
                              ORDER BY pe.id DESC");
    $histStmt->execute([$lotId, $opId]);
    $savedEntries = $histStmt->fetchAll(PDO::FETCH_ASSOC);

    json_response([
        'status'        => 'success',
        'lot'           => $lot,
        'operation_id'  => $opId,
        'rate_settings' => $rateSettings,
        'elements'      => $elements,
        'saved_entries' => $savedEntries,
    ]);
}

if ($action === 'add_lot_element') {
    $lotId         = (int)($postData['lot_id'] ?? 0);
    $partName      = trim((string)($postData['element_name'] ?? ''));
    $targetQty     = max(0, (int)($postData['target_qty'] ?? 0));
    $timeMins      = max(0.0, (float)($postData['time_minutes'] ?? 0));
    $savePermanent = !empty($postData['save_permanent']);
    $rawDivisor    = $postData['press_divisor'] ?? null;
    $pressDivisor  = ($rawDivisor !== null && $rawDivisor !== '' && (float)$rawDivisor > 0)
        ? round((float)$rawDivisor, 2)
        : infer_panel_press_divisor($partName);

    if ($lotId <= 0 || $partName === '') {
        json_response(['status' => 'error', 'message' => 'Lot and part name are required.'], 400);
    }

    $lotStmt = $db->prepare("SELECT l.*, p.name AS product_name FROM lots l JOIN products p ON l.product_id = p.id WHERE l.id = ? AND COALESCE(l.is_deleted, 0) = 0");
    $lotStmt->execute([$lotId]);
    $lot = $lotStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Lot not found.'], 404);
    }
    if ($targetQty <= 0) {
        $targetQty = (int)$lot['total_pieces'];
    }

    $productId = (int)$lot['product_id'];
    $lotTotalPcs = max(0, (int)$lot['total_pieces']);

    $db->beginTransaction();
    try {
        $loeId = 0;
        $elementId = null;

        if ($savePermanent) {
            // Check if product_elements is currently empty; if so, preserve existing design elements first
            $existingPeStmt = $db->prepare("SELECT id, element_name, sort_order FROM product_elements WHERE product_id = ? ORDER BY sort_order ASC, id ASC");
            $existingPeStmt->execute([$productId]);
            $existingPeRows = $existingPeStmt->fetchAll(PDO::FETCH_ASSOC);

            $maxSort = 0;
            foreach ($existingPeRows as $er) {
                $maxSort = max($maxSort, (int)$er['sort_order']);
            }

            if (empty($existingPeRows)) {
                $targetDesignId = !empty($lot['design_id']) ? (int)$lot['design_id'] : 0;
                if ($targetDesignId <= 0) {
                    $dStmt = $db->prepare("SELECT id FROM designs WHERE product_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1");
                    $dStmt->execute([$productId]);
                    $targetDesignId = (int)$dStmt->fetchColumn();
                }
                if ($targetDesignId > 0) {
                    $deStmt = $db->prepare("SELECT element_name, quantity, notes, sort_order FROM design_elements WHERE design_id = ? ORDER BY sort_order ASC, id ASC");
                    $deStmt->execute([$targetDesignId]);
                    $seedIns = $db->prepare("INSERT INTO product_elements (product_id, element_name, quantity, multiplier, default_sam_minutes, press_divisor, notes, sort_order) VALUES (?, ?, ?, ?, 0.00, ?, ?, ?)");
                    foreach ($deStmt->fetchAll(PDO::FETCH_ASSOC) as $deRow) {
                        $dName = trim((string)$deRow['element_name']);
                        if ($dName === '') continue;
                        $dQty = max(1.0, (float)$deRow['quantity']);
                        $dSort = (int)($deRow['sort_order'] ?? 0);
                        if ($dSort <= 0) {
                            $maxSort += 10;
                            $dSort = $maxSort;
                        } else {
                            $maxSort = max($maxSort, $dSort);
                        }
                        $seedIns->execute([$productId, $dName, $dQty, $dQty, infer_panel_press_divisor($dName), $deRow['notes'] ?? null, $dSort]);
                    }
                }
            }

            // Check if this part name already exists in product_elements
            $dupPe = $db->prepare("SELECT id FROM product_elements WHERE product_id = ? AND LOWER(TRIM(element_name)) = LOWER(?) LIMIT 1");
            $dupPe->execute([$productId, $partName]);
            $elementId = (int)$dupPe->fetchColumn();

            if ($elementId <= 0) {
                $maxSort += 10;
                $mult = ($lotTotalPcs > 0 && $targetQty > 0) ? max(1.00, round($targetQty / $lotTotalPcs, 2)) : 1.00;
                $insPe = $db->prepare("INSERT INTO product_elements (product_id, element_name, quantity, multiplier, default_sam_minutes, press_divisor, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $insPe->execute([$productId, $partName, $mult, $mult, $timeMins, $pressDivisor, $maxSort]);
                $elementId = (int)$db->lastInsertId();
            } else {
                $db->prepare("UPDATE product_elements SET press_divisor = COALESCE(?, press_divisor) WHERE id = ?")->execute([$pressDivisor, $elementId]);
            }

            // Ensure current lot reflects targetQty / timeMins / pressDivisor in lot_operator_element_entries
            $chkLoe = $db->prepare("SELECT id FROM lot_operator_element_entries WHERE lot_id = ? AND element_id = ? LIMIT 1");
            $chkLoe->execute([$lotId, $elementId]);
            $loeId = (int)$chkLoe->fetchColumn();
            if ($loeId <= 0) {
                $insLoe = $db->prepare("INSERT INTO lot_operator_element_entries
                    (lot_id, element_id, custom_element_name, entry_date, required_pieces, time_minutes, press_divisor, created_by)
                    VALUES (?, ?, NULL, CURRENT_DATE(), ?, ?, ?, ?)");
                $insLoe->execute([$lotId, $elementId, $targetQty, $timeMins, $pressDivisor, $_SESSION['user_id'] ?? null]);
                $loeId = (int)$db->lastInsertId();
            }
            $msg = "Part '$partName' permanently saved to Product '{$lot['product_name']}' and added to Lot #{$lot['lot_number']}.";
        } else {
            // Only for this Lot
            $dupCustom = $db->prepare("SELECT id FROM lot_operator_element_entries WHERE lot_id = ? AND element_id IS NULL AND LOWER(TRIM(custom_element_name)) = LOWER(?) LIMIT 1");
            $dupCustom->execute([$lotId, $partName]);
            $loeId = (int)$dupCustom->fetchColumn();
            if ($loeId <= 0) {
                $ins = $db->prepare("INSERT INTO lot_operator_element_entries
                    (lot_id, element_id, custom_element_name, entry_date, required_pieces, time_minutes, press_divisor, created_by)
                    VALUES (?, NULL, ?, CURRENT_DATE(), ?, ?, ?, ?)");
                $ins->execute([$lotId, $partName, $targetQty, $timeMins, $pressDivisor, $_SESSION['user_id'] ?? null]);
                $loeId = (int)$db->lastInsertId();
            }
            $msg = "Part '$partName' added ONLY to Lot #{$lot['lot_number']} (not saved to Product).";
        }

        $db->commit();
        json_response([
            'status'          => 'success',
            'loe_id'          => $loeId,
            'element_id'      => $elementId,
            'saved_permanent' => $savePermanent,
            'part'            => [
                'name'          => $partName,
                'qty'           => 0,
                'divisor'       => $pressDivisor,
                'per_piece_qty' => 1,
                'is_custom'     => !$savePermanent,
            ],
            'message'         => $msg,
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        json_response(['status' => 'error', 'message' => $e->getMessage()], 500);
    }
}

if ($action === 'save_knitting_entries') {
    $entryDate = trim((string)($postData['entry_date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
        $entryDate = date('Y-m-d');
    }
    $allowExtraKnit = !empty($postData['allow_extra']);

    // Normalize single-lot {lot_id, rows} and multi-lot {lots: [{lot_id, rows}, ...]} payloads
    $lotPayloads = [];
    if (!empty($postData['lots'])) {
        $lotsArr = is_string($postData['lots']) ? (json_decode($postData['lots'], true) ?: []) : $postData['lots'];
        if (is_array($lotsArr)) {
            foreach ($lotsArr as $lp) {
                $lid = (int)($lp['lot_id'] ?? 0);
                $rws = $lp['rows'] ?? [];
                if (is_string($rws)) $rws = json_decode($rws, true) ?: [];
                if ($lid > 0 && is_array($rws) && !empty($rws)) {
                    $lotPayloads[] = ['lot_id' => $lid, 'rows' => $rws];
                }
            }
        }
    } else {
        $lotId = (int)($postData['lot_id'] ?? 0);
        $rows = $postData['rows'] ?? [];
        if (is_string($rows)) {
            $rows = json_decode($rows, true) ?: [];
        }
        if ($lotId > 0 && is_array($rows) && !empty($rows)) {
            $lotPayloads[] = ['lot_id' => $lotId, 'rows' => $rows];
        }
    }

    if (empty($lotPayloads)) {
        json_response(['status' => 'error', 'message' => 'Please enter knitting pieces for at least one lot/part.'], 400);
    }

    $opId = resolve_operator_operation_id($db);
    $rateSettings = get_knitting_rate_settings($db);

    $db->beginTransaction();
    try {
        $savedEntryCount = 0;
        $totalLabourCredited = 0.00;
        $metaUpdatedCount = 0;
        $touchedLotNumbers = [];

        $lotFetchStmt = $db->prepare("SELECT * FROM lots WHERE id = ?");

        $insPe = $db->prepare("INSERT INTO production_entries
            (entry_number, entry_date, lot_id, operation_id, element_id, element_name, worker_id, shift, color_id, size_id,
             qty_received, good_qty, rejected_qty, rework_qty, rate, minutes_per_piece, worker_minute_rate,
             total_minutes, labour_amount, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?)");

        $insLedger = $db->prepare("INSERT INTO worker_ledger
            (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, debit, credit, running_balance, description, created_by)
            VALUES (?, ?, 'Labour', 'PRODUCTION_ENTRY', ?, ?, ?, 0.00, ?, ?, ?, ?)");

        foreach ($lotPayloads as $lp) {
            $lotId = (int)$lp['lot_id'];
            $rows  = $lp['rows'];

            $lotFetchStmt->execute([$lotId]);
            $lot = $lotFetchStmt->fetch(PDO::FETCH_ASSOC);
            if (!$lot) {
                throw new Exception("Lot ID #$lotId not found.");
            }
            if (in_array($lot['status'], ['Closed', 'Cancelled', 'Delivered'], true)) {
                throw new Exception("Lot #{$lot['lot_number']} is {$lot['status']} and locked.");
            }

            $lotSavedCount = 0;
            foreach ($rows as $row) {
                $loeId      = (int)($row['loe_id'] ?? 0);
                $elementId  = !empty($row['element_id']) ? (int)$row['element_id'] : null;
                $elName     = trim((string)($row['element_name'] ?? 'Part'));
                $targetQty  = max(0, (int)($row['target_qty'] ?? 0));
                $timeMins   = max(0.0, (float)($row['time_minutes'] ?? 0.0));
                $sh1WId     = (int)($row['sh1_worker_id'] ?? 0);
                $sh1Qty     = max(0, (int)($row['sh1_qty'] ?? 0));
                $sh2WId     = (int)($row['sh2_worker_id'] ?? 0);
                $sh2Qty     = max(0, (int)($row['sh2_qty'] ?? 0));

                if ($sh1Qty > 0 && $sh1WId <= 0) {
                    throw new Exception("Lot #{$lot['lot_number']} '$elName': Please select Shift 1 Operator ($sh1Qty pcs).");
                }
                if ($sh2Qty > 0 && $sh2WId <= 0) {
                    throw new Exception("Lot #{$lot['lot_number']} '$elName': Please select Shift 2 Operator ($sh2Qty pcs).");
                }
                if ($timeMins < 0) {
                    $timeMins = 0.0;
                }

                // Load or create lot_operator_element_entries row
                $existing = null;
                if ($loeId > 0) {
                    $s = $db->prepare("SELECT * FROM lot_operator_element_entries WHERE id = ? AND lot_id = ?");
                    $s->execute([$loeId, $lotId]);
                    $existing = $s->fetch(PDO::FETCH_ASSOC) ?: null;
                } elseif ($elementId !== null) {
                    $s = $db->prepare("SELECT * FROM lot_operator_element_entries WHERE lot_id = ? AND element_id = ? LIMIT 1");
                    $s->execute([$lotId, $elementId]);
                    $existing = $s->fetch(PDO::FETCH_ASSOC) ?: null;
                } elseif ($elName !== '') {
                    $s = $db->prepare("SELECT * FROM lot_operator_element_entries WHERE lot_id = ? AND element_id IS NULL AND LOWER(custom_element_name) = LOWER(?) LIMIT 1");
                    $s->execute([$lotId, $elName]);
                    $existing = $s->fetch(PDO::FETCH_ASSOC) ?: null;
                }

                $prevSh1 = $existing ? (int)$existing['operator1_pieces'] : 0;
                $prevSh2 = $existing ? (int)$existing['operator2_pieces'] : 0;
                $prevTotal = $prevSh1 + $prevSh2;

                if (!$allowExtraKnit && ($sh1Qty + $sh2Qty) > 0 && $targetQty > 0 && ($prevTotal + $sh1Qty + $sh2Qty) > $targetQty) {
                    $rem = max(0, $targetQty - $prevTotal);
                    throw new Exception("Lot #{$lot['lot_number']} '$elName': Entered (" . ($sh1Qty + $sh2Qty) . ") + Done ($prevTotal) = " . ($prevTotal + $sh1Qty + $sh2Qty) . " exceeds Target ($targetQty). Remaining: $rem pcs.");
                }

                $calc = calculate_knitting_shift_labour($sh1Qty, $sh2Qty, $timeMins, $rateSettings, $prevSh2);

                // Insert Shift 1 entry
                if ($sh1Qty > 0) {
                    $docNum = ensure_unique_doc_number($db, 'production_entries', 'entry_number', generate_doc_number('PE-', 'production_entries', 'entry_number'));
                    $totMins = round($sh1Qty * $timeMins, 2);
                    $shiftLabel = $calc['is_double_bonus'] ? 'Double Shift' : 'Single Shift';
                    $noteTxt = "[$elName] Sh1: {$sh1Qty} pcs @ {$timeMins}m x Rs." . number_format($calc['sh1_min_rate'], 2) . "/m ($shiftLabel)";

                    $insPe->execute([
                        $docNum, $entryDate, $lotId, $opId, $elementId, $elName, $sh1WId, 'Day Shift',
                        $lot['single_size_id'] ?: null,
                        $sh1Qty, $sh1Qty, $calc['sh1_piece_rate'], $timeMins, $calc['sh1_min_rate'],
                        $totMins, $calc['sh1_amount'], $noteTxt, $_SESSION['user_id'] ?? null
                    ]);
                    $peId = (int)$db->lastInsertId();

                    if ($calc['sh1_amount'] > 0) {
                        $lastBal = get_worker_ledger_last_balance($db, $sh1WId);
                        $newBal = round($lastBal + $calc['sh1_amount'], 2);
                        $ledgerDesc = "Lot #{$lot['lot_number']} Knitting [$elName] Sh1: {$sh1Qty} pcs @ {$timeMins}m x Rs." . number_format($calc['sh1_min_rate'], 2) . "/m";
                        $insLedger->execute([$sh1WId, $entryDate, $peId, $lotId, $opId, $calc['sh1_amount'], $newBal, $ledgerDesc, $_SESSION['user_id'] ?? null]);
                        $totalLabourCredited += $calc['sh1_amount'];
                    }
                    $savedEntryCount++;
                    $lotSavedCount++;
                }

                // Insert Shift 2 entry
                if ($sh2Qty > 0) {
                    $docNum = ensure_unique_doc_number($db, 'production_entries', 'entry_number', generate_doc_number('PE-', 'production_entries', 'entry_number'));
                    $totMins = round($sh2Qty * $timeMins, 2);
                    $noteTxt = "[$elName] Sh2: {$sh2Qty} pcs @ {$timeMins}m x Rs." . number_format($calc['sh2_min_rate'], 2) . "/m (Double Shift)";

                    $insPe->execute([
                        $docNum, $entryDate, $lotId, $opId, $elementId, $elName, $sh2WId, 'Night Shift',
                        $lot['single_size_id'] ?: null,
                        $sh2Qty, $sh2Qty, $calc['sh2_piece_rate'], $timeMins, $calc['sh2_min_rate'],
                        $totMins, $calc['sh2_amount'], $noteTxt, $_SESSION['user_id'] ?? null
                    ]);
                    $peId = (int)$db->lastInsertId();

                    if ($calc['sh2_amount'] > 0) {
                        $lastBal = get_worker_ledger_last_balance($db, $sh2WId);
                        $newBal = round($lastBal + $calc['sh2_amount'], 2);
                        $ledgerDesc = "Lot #{$lot['lot_number']} Knitting [$elName] Sh2: {$sh2Qty} pcs @ {$timeMins}m x Rs." . number_format($calc['sh2_min_rate'], 2) . "/m";
                        $insLedger->execute([$sh2WId, $entryDate, $peId, $lotId, $opId, $calc['sh2_amount'], $newBal, $ledgerDesc, $_SESSION['user_id'] ?? null]);
                        $totalLabourCredited += $calc['sh2_amount'];
                    }
                    $savedEntryCount++;
                    $lotSavedCount++;

                    // Check incremental Rate Difference on earlier Sh1 entries
                    if ($prevSh2 <= $rateSettings['double_threshold'] && ($prevSh2 + $sh2Qty) > $rateSettings['double_threshold']) {
                        if ($elementId !== null) {
                            $priorStmt = $db->prepare("SELECT id, worker_id, total_minutes, worker_minute_rate FROM production_entries
                                                       WHERE lot_id = ? AND operation_id = ? AND element_id = ? AND shift = 'Day Shift'
                                                         AND good_qty > 0 AND worker_minute_rate > 0 AND worker_minute_rate < ?");
                            $priorStmt->execute([$lotId, $opId, $elementId, $rateSettings['double_min_rate']]);
                        } else {
                            $priorStmt = $db->prepare("SELECT id, worker_id, total_minutes, worker_minute_rate FROM production_entries
                                                       WHERE lot_id = ? AND operation_id = ? AND element_id IS NULL AND element_name = ? AND shift = 'Day Shift'
                                                         AND good_qty > 0 AND worker_minute_rate > 0 AND worker_minute_rate < ?");
                            $priorStmt->execute([$lotId, $opId, $elName, $rateSettings['double_min_rate']]);
                        }
                        $priorRows = $priorStmt->fetchAll(PDO::FETCH_ASSOC);
                        $updPrior = $db->prepare("UPDATE production_entries SET worker_minute_rate = ? WHERE id = ?");
                        foreach ($priorRows as $pr) {
                            $rateDiffPerMin = max(0.0, (float)$rateSettings['double_min_rate'] - (float)$pr['worker_minute_rate']);
                            $diffAmt = round((float)$pr['total_minutes'] * $rateDiffPerMin, 2);
                            if ($diffAmt > 0) {
                                $diffDoc = ensure_unique_doc_number($db, 'production_entries', 'entry_number', generate_doc_number('PE-', 'production_entries', 'entry_number'));
                                $diffNote = "[$elName] Rate Difference (+Rs." . number_format($rateDiffPerMin, 2) . "/m on {$pr['total_minutes']}m for Double Shift Sh2 > {$rateSettings['double_threshold']})";
                                $insPe->execute([
                                    $diffDoc, $entryDate, $lotId, $opId, $elementId, $elName, (int)$pr['worker_id'], 'Day Shift',
                                    $lot['single_size_id'] ?: null,
                                    0, 0, 0.0000, 0.00, $rateSettings['double_min_rate'],
                                    0.00, $diffAmt, $diffNote, $_SESSION['user_id'] ?? null
                                ]);
                                $diffPeId = (int)$db->lastInsertId();
                                $lastBal = get_worker_ledger_last_balance($db, (int)$pr['worker_id']);
                                $newBal = round($lastBal + $diffAmt, 2);
                                $insLedger->execute([(int)$pr['worker_id'], $entryDate, $diffPeId, $lotId, $opId, $diffAmt, $newBal, "Lot #{$lot['lot_number']} $diffNote", $_SESSION['user_id'] ?? null]);
                                $totalLabourCredited += $diffAmt;
                                $savedEntryCount++;
                                $lotSavedCount++;
                            }
                            $updPrior->execute([$rateSettings['double_min_rate'], (int)$pr['id']]);
                        }
                    }
                }

                // Upsert lot_operator_element_entries
                $newSh1 = $prevSh1 + $sh1Qty;
                $newSh2 = $prevSh2 + $sh2Qty;
                $newTot = $newSh1 + $newSh2;
                $saveOp1 = ($sh1WId > 0) ? $sh1WId : ($existing['operator1_id'] ?? null);
                $saveOp2 = ($sh2WId > 0) ? $sh2WId : ($existing['operator2_id'] ?? null);
                $addMins = round(($sh1Qty + $sh2Qty) * $timeMins, 2);

                if ($existing) {
                    $newSpent = round((float)$existing['minutes_spent'] + $addMins, 2);
                    $db->prepare("UPDATE lot_operator_element_entries
                                  SET entry_date = ?, operator1_id = ?, operator1_pieces = ?, operator2_id = ?, operator2_pieces = ?,
                                      total_pieces = ?, required_pieces = ?, minutes_spent = ?, time_minutes = ?,
                                      shift1_rate = ?, shift2_rate = ?
                                  WHERE id = ?")
                       ->execute([
                           $entryDate, $saveOp1, $newSh1, $saveOp2, $newSh2,
                           $newTot, $targetQty, $newSpent, $timeMins,
                           $calc['sh1_min_rate'], $calc['sh2_min_rate'], $existing['id']
                       ]);
                } else {
                    $db->prepare("INSERT INTO lot_operator_element_entries
                        (lot_id, element_id, custom_element_name, entry_date, operator1_id, operator1_pieces, operator2_id, operator2_pieces,
                         total_pieces, required_pieces, minutes_spent, time_minutes, shift1_rate, shift2_rate, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                       ->execute([
                           $lotId, $elementId, ($elementId === null ? $elName : null), $entryDate,
                           $saveOp1, $newSh1, $saveOp2, $newSh2,
                           $newTot, $targetQty, $addMins, $timeMins,
                           $calc['sh1_min_rate'], $calc['sh2_min_rate'], $_SESSION['user_id'] ?? null
                       ]);
                }
                $metaUpdatedCount++;
            }

            if ($lotSavedCount > 0) {
                $touchedLotNumbers[] = '#' . $lot['lot_number'];
                if ($lot['status'] === 'Draft') {
                    $db->prepare("UPDATE lots SET status = 'In Production' WHERE id = ?")->execute([$lotId]);
                    $db->prepare("INSERT INTO lot_status_history (lot_id, old_status, new_status, remarks, changed_by) VALUES (?, 'Draft', 'In Production', 'Knitting entries recorded', ?)")
                       ->execute([$lotId, $_SESSION['user_id'] ?? null]);
                }
            }

            if ($lotSavedCount > 0 || $metaUpdatedCount > 0) {
                $hasEntriesStmt = $db->prepare("SELECT COUNT(*) FROM lot_operator_element_entries WHERE lot_id = ? AND total_pieces > 0");
                $hasEntriesStmt->execute([$lotId]);
                if ((int)$hasEntriesStmt->fetchColumn() > 0) {
                    $remStmt = $db->prepare("SELECT COUNT(*) FROM lot_operator_element_entries WHERE lot_id = ? AND required_pieces > 0 AND total_pieces < required_pieces");
                    $remStmt->execute([$lotId]);
                    $remCnt = (int)$remStmt->fetchColumn();
                    $stepStatus = ($remCnt === 0) ? 'Completed' : 'In Progress';
                    $db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = ?")
                       ->execute([$stepStatus, $lotId, $opId]);
                }
            }
        }

        $db->commit();

        $lotsTxt = !empty($touchedLotNumbers) ? implode(', ', array_unique($touchedLotNumbers)) : '';
        $msg = $savedEntryCount > 0
            ? "Saved $savedEntryCount knitting entry(s) on Lot(s) $lotsTxt (Total Labour: Rs. " . number_format($totalLabourCredited, 2) . ")."
            : "Updated element targets & machine times.";

        json_response([
            'status'        => 'success',
            'message'       => $msg,
            'entries_saved' => $savedEntryCount,
            'total_labour'  => round($totalLabourCredited, 2),
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        json_response(['status' => 'error', 'message' => $e->getMessage()], 400);
    }
}

// =============================================================================
// 3. TAB 2: GENERAL WORK (DARZIDETAIL) INIT, LIVE LOT STATUS, QUICK ADD OP, SAVE
// =============================================================================
if ($action === 'get_general_work_init') {
    $lots = $db->query("SELECT l.id, l.lot_number, l.total_pieces, l.total_colors, l.design_number, l.status,
                               l.has_anatomy_variants, l.anatomy_breakdown,
                               l.product_id, p.name AS product_name, p.product_type,
                               p.default_workflow_template_id, wt.name AS product_workflow_name,
                               sz.name AS size_name
                        FROM lots l
                        JOIN products p ON l.product_id = p.id
                        LEFT JOIN workflow_templates wt ON p.default_workflow_template_id = wt.id
                        LEFT JOIN sizes sz ON l.single_size_id = sz.id
                        WHERE COALESCE(l.is_deleted, 0) = 0 AND l.status NOT IN ('Closed', 'Cancelled', 'Delivered')
                        ORDER BY l.id DESC")->fetchAll(PDO::FETCH_ASSOC);

    $workers = $db->query("SELECT w.id, w.code, w.name, w.worker_type, w.default_rate, w.department_id, d.name AS department_name
                           FROM workers w
                           LEFT JOIN departments d ON w.department_id = d.id
                           WHERE w.is_active = 1
                           ORDER BY w.name ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Non-operator active operations (DarziDetail covers Katai, Darzi, Safty, Tankay, Kaj, Button, Muramtiya, Packing, etc.)
    $opsRaw = $db->query("SELECT o.id, o.parent_id, o.code, o.name, o.description, o.default_rate, o.rate_unit,
                                 COALESCE(o.department_id, p_op.department_id) AS department_id, d.name AS dept_name
                          FROM operations o
                          LEFT JOIN operations p_op ON o.parent_id = p_op.id
                          LEFT JOIN departments d ON COALESCE(o.department_id, p_op.department_id) = d.id
                          WHERE o.is_active = 1
                            AND o.code != 'OP-OPERATOR'
                          ORDER BY o.sequence ASC, o.name ASC")->fetchAll(PDO::FETCH_ASSOC);

    $operations = [];
    $workersByDept = [];
    foreach ($workers as $w) {
        if (!empty($w['department_id'])) {
            $workersByDept[(int)$w['department_id']][] = (int)$w['id'];
        }
    }
    $workerOpDirect = [];
    foreach ($db->query("SELECT worker_id, operation_id FROM worker_operations")->fetchAll(PDO::FETCH_ASSOC) as $wo) {
        $workerOpDirect[(int)$wo['operation_id']][] = (int)$wo['worker_id'];
    }

    $opWorkerMap = [];
    foreach ($opsRaw as $op) {
        $isDozen = (stripos((string)$op['rate_unit'], 'dozen') !== false || stripos((string)$op['rate_unit'], 'dz') !== false);
        $rawRate = (float)$op['default_rate'];
        $perPc = $isDozen ? round($rawRate / 12.0, 4) : round($rawRate, 4);
        $op['raw_rate'] = $rawRate;
        $op['is_dozen'] = $isDozen;
        $op['per_piece_rate'] = $perPc;
        $operations[] = $op;

        $opIdInt = (int)$op['id'];
        $pOpIdInt = (int)($op['parent_id'] ?? 0);
        $deptInt = (int)($op['department_id'] ?? 0);
        $matchedIds = array_merge(
            $workerOpDirect[$opIdInt] ?? [],
            $pOpIdInt > 0 ? ($workerOpDirect[$pOpIdInt] ?? []) : [],
            $deptInt > 0 ? ($workersByDept[$deptInt] ?? []) : []
        );
        $opWorkerMap[$opIdInt] = array_values(array_unique(array_map('intval', $matchedIds)));
    }

    // Worker-specific operation rate overrides
    $ovrMap = [];
    foreach ($db->query("SELECT operation_id, worker_id, rate FROM operation_rates WHERE worker_id IS NOT NULL ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) as $or) {
        $ovrMap[$or['operation_id'] . '_' . $or['worker_id']] = (float)$or['rate'];
    }

    // Already-done totals per lot + operation
    $doneMap = [];
    foreach ($db->query("SELECT lot_id, operation_id, COALESCE(SUM(good_qty), 0) AS done_qty
                         FROM production_entries
                         GROUP BY lot_id, operation_id")->fetchAll(PDO::FETCH_ASSOC) as $dm) {
        $doneMap[$dm['lot_id'] . '_' . $dm['operation_id']] = (int)$dm['done_qty'];
    }

    // Recent General Work entries (exclude OP-OPERATOR and panel-press JSON entries)
    $filterLotId = (int)($_GET['lot_id'] ?? 0);
    $filterWorkerId = (int)($_GET['worker_id'] ?? 0);
    $opOperatorId = resolve_operator_operation_id($db);

    $recSql = "SELECT pe.id, pe.entry_number, pe.entry_date, pe.lot_id, l.lot_number, p.name AS product_name,
                      pe.sub_lot_label, pe.worker_id, w.name AS worker_name, pe.operation_id,
                      o.code AS op_code, o.name AS op_name, pe.good_qty, pe.rate, pe.labour_amount, pe.notes
               FROM production_entries pe
               JOIN lots l ON pe.lot_id = l.id
               JOIN products p ON l.product_id = p.id
               JOIN workers w ON pe.worker_id = w.id
               JOIN operations o ON pe.operation_id = o.id
               WHERE pe.operation_id != ?
                 AND (pe.press_details_json IS NULL OR pe.press_details_json = '')";
    $recParams = [$opOperatorId];
    if ($filterLotId > 0) {
        $recSql .= " AND pe.lot_id = ?";
        $recParams[] = $filterLotId;
    }
    if ($filterWorkerId > 0) {
        $recSql .= " AND pe.worker_id = ?";
        $recParams[] = $filterWorkerId;
    }
    $recSql .= " ORDER BY pe.id DESC LIMIT 40";
    $recStmt = $db->prepare($recSql);
    $recStmt->execute($recParams);
    $recentEntries = $recStmt->fetchAll(PDO::FETCH_ASSOC);

    $opTargetMap = [];
    foreach ($lots as $lItem) {
        $baseQty = (int)$lItem['total_pieces'];
        foreach ($operations as $opItem) {
            $tInfo = get_lot_operation_target($lItem, $opItem);
            if ($tInfo['target'] !== $baseQty) {
                $opTargetMap[$lItem['id'] . '_' . $opItem['id']] = $tInfo['target'];
            }
        }
    }

    $lotWorkflowMap = [];
    $lwsRows = $db->query("SELECT lws.lot_id, lws.operation_id
                           FROM lot_workflow_steps lws
                           JOIN operations o ON lws.operation_id = o.id
                           WHERE o.code NOT IN ('OP-OPERATOR', 'OP-PPRESS')
                           ORDER BY lws.lot_id ASC, lws.sequence ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($lwsRows as $lw) {
        $lotWorkflowMap[(int)$lw['lot_id']][] = (int)$lw['operation_id'];
    }

    $wfTemplatesRaw = $db->query("SELECT id, name, product_type FROM workflow_templates WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $wfStepsPreviewMap = [];
    $wfStepRows = $db->query("SELECT wts.template_id, o.name AS op_name
                              FROM workflow_template_steps wts
                              JOIN operations o ON wts.operation_id = o.id
                              ORDER BY wts.template_id ASC, wts.sequence ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($wfStepRows as $wsr) {
        $wfStepsPreviewMap[(int)$wsr['template_id']][] = $wsr['op_name'];
    }
    $workflowTemplates = [];
    foreach ($wfTemplatesRaw as $wt) {
        $tid = (int)$wt['id'];
        $stepsList = $wfStepsPreviewMap[$tid] ?? [];
        $wt['step_count'] = count($stepsList);
        $wt['steps_preview'] = implode(' → ', $stepsList);
        $wt['op_names_list'] = $stepsList;
        $workflowTemplates[] = $wt;
    }

    json_response([
        'status'             => 'success',
        'lots'               => $lots,
        'workers'            => $workers,
        'operations'         => $operations,
        'op_worker_map'      => $opWorkerMap,
        'op_target_map'      => $opTargetMap,
        'lot_workflow_map'   => $lotWorkflowMap,
        'workflow_templates' => $workflowTemplates,
        'rate_overrides'     => $ovrMap,
        'done_map'           => $doneMap,
        'recent_entries'     => $recentEntries,
    ]);
}

if ($action === 'change_lot_workflow') {
    $lotId = (int)($postData['lot_id'] ?? 0);
    $templateId = (int)($postData['template_id'] ?? 0);
    $scope = ($postData['scope'] ?? 'lot') === 'product' ? 'product' : 'lot';

    if ($lotId <= 0 || $templateId <= 0) {
        json_response(['status' => 'error', 'message' => 'Please select a valid Lot and Workflow Template.'], 400);
    }

    $lotStmt = $db->prepare("SELECT l.id, l.lot_number, l.product_id, p.name AS product_name FROM lots l JOIN products p ON l.product_id = p.id WHERE l.id = ?");
    $lotStmt->execute([$lotId]);
    $lotRow = $lotStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lotRow) {
        json_response(['status' => 'error', 'message' => 'Lot not found.'], 404);
    }

    $wtStmt = $db->prepare("SELECT id, name FROM workflow_templates WHERE id = ? AND is_active = 1");
    $wtStmt->execute([$templateId]);
    $wtRow = $wtStmt->fetch(PDO::FETCH_ASSOC);
    if (!$wtRow) {
        json_response(['status' => 'error', 'message' => 'Workflow template not found or inactive.'], 404);
    }

    $stepStmt = $db->prepare("SELECT operation_id, sequence, is_mandatory FROM workflow_template_steps WHERE template_id = ? ORDER BY sequence ASC");
    $stepStmt->execute([$templateId]);
    $templateSteps = $stepStmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($templateSteps)) {
        json_response(['status' => 'error', 'message' => 'Selected workflow template has no steps configured.'], 400);
    }

    $db->beginTransaction();
    try {
        if ($scope === 'product') {
            $db->prepare("UPDATE products SET default_workflow_template_id = ? WHERE id = ?")
               ->execute([$templateId, (int)$lotRow['product_id']]);
        }

        // Preserve any operations that already have production entries on this lot
        $doneStmt = $db->prepare("SELECT operation_id, COALESCE(SUM(good_qty), 0) AS qty FROM production_entries WHERE lot_id = ? GROUP BY operation_id");
        $doneStmt->execute([$lotId]);
        $existingDoneOps = [];
        foreach ($doneStmt->fetchAll(PDO::FETCH_ASSOC) as $ed) {
            if ((int)$ed['qty'] > 0) {
                $existingDoneOps[(int)$ed['operation_id']] = (int)$ed['qty'];
            }
        }

        $db->prepare("DELETE FROM lot_workflow_steps WHERE lot_id = ?")->execute([$lotId]);
        $insStep = $db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, ?, ?, ?, ?)");
        $inserted = [];
        $maxSeq = 0;

        foreach ($templateSteps as $st) {
            $opId = (int)$st['operation_id'];
            if (isset($inserted[$opId])) continue;
            $inserted[$opId] = true;
            $seq = (int)$st['sequence'];
            if ($seq > $maxSeq) $maxSeq = $seq;
            $stStatus = isset($existingDoneOps[$opId]) ? 'In Progress' : 'Pending';
            $insStep->execute([$lotId, $opId, $seq, (int)$st['is_mandatory'], $stStatus]);
        }

        // Keep any already-entered historical operation steps that were not in the new template
        foreach ($existingDoneOps as $opId => $qty) {
            if (!isset($inserted[$opId])) {
                $maxSeq++;
                $insStep->execute([$lotId, $opId, $maxSeq, 0, 'In Progress']);
            }
        }

        log_audit('UPDATE_WORKFLOW', 'lots', $lotId, null, [
            'template_id' => $templateId,
            'template_name' => $wtRow['name'],
            'scope' => $scope
        ]);

        $db->commit();
        $scopeTxt = $scope === 'product'
            ? "Updated LOT #{$lotRow['lot_number']} and set '{$wtRow['name']}' as default for all future '{$lotRow['product_name']}' lots."
            : "Updated workflow for LOT #{$lotRow['lot_number']} only to '{$wtRow['name']}'.";
        json_response(['status' => 'success', 'message' => $scopeTxt]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        json_response(['status' => 'error', 'message' => $e->getMessage()], 500);
    }
}

if ($action === 'quick_add_operation') {
    $name     = trim((string)($postData['name'] ?? ''));
    $code     = strtoupper(trim((string)($postData['code'] ?? '')));
    $rate     = max(0.0, (float)($postData['default_rate'] ?? 0));
    $rateUnit = trim((string)($postData['rate_unit'] ?? 'Per piece'));
    $deptId   = !empty($postData['department_id']) ? (int)$postData['department_id'] : null;
    $desc     = trim((string)($postData['description'] ?? ''));

    if ($name === '') {
        json_response(['status' => 'error', 'message' => 'Operation / Work Code name is required.'], 400);
    }
    if ($code === '') {
        $slug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name));
        $code = 'OP-' . substr($slug ?: 'WORK', 0, 12);
    }

    // Ensure unique code
    $chk = $db->prepare("SELECT id FROM operations WHERE code = ?");
    $chk->execute([$code]);
    if ($chk->fetchColumn()) {
        $code = substr($code, 0, 15) . '-' . substr((string)time(), -4);
    }

    $ins = $db->prepare("INSERT INTO operations (code, name, description, department_id, sequence, estimated_minutes, is_mandatory, default_rate, rate_unit, is_active)
                         VALUES (?, ?, ?, ?, 20, 0.00, 0, ?, ?, 1)");
    $ins->execute([$code, $name, $desc, $deptId, $rate, $rateUnit]);
    $newId = (int)$db->lastInsertId();

    $isDozen = (stripos($rateUnit, 'dozen') !== false || stripos($rateUnit, 'dz') !== false);
    $perPc = $isDozen ? round($rate / 12.0, 4) : round($rate, 4);

    $matchedWorkers = [];
    if ($deptId) {
        $mwStmt = $db->prepare("SELECT id FROM workers WHERE is_active = 1 AND department_id = ?");
        $mwStmt->execute([$deptId]);
        $matchedWorkers = array_map('intval', $mwStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    json_response([
        'status'    => 'success',
        'message'   => "Work code '$name' ($code) added.",
        'operation' => [
            'id'             => $newId,
            'code'           => $code,
            'name'           => $name,
            'description'    => $desc,
            'department_id'  => $deptId,
            'default_rate'   => $rate,
            'raw_rate'       => $rate,
            'rate_unit'      => $rateUnit,
            'is_dozen'       => $isDozen,
            'per_piece_rate' => $perPc,
            'matched_worker_ids' => $matchedWorkers,
        ],
    ]);
}

if ($action === 'save_general_work_batch') {
    $rows = $postData['rows'] ?? [];
    if (is_string($rows)) {
        $rows = json_decode($rows, true) ?: [];
    }
    $allowExtra = !empty($postData['allow_extra']);

    if (!is_array($rows) || empty($rows)) {
        json_response(['status' => 'error', 'message' => 'Please enter at least one valid row.'], 400);
    }

    $db->beginTransaction();
    try {
        $insPe = $db->prepare("INSERT INTO production_entries
            (entry_number, entry_date, lot_id, operation_id, worker_id, shift, color_id, size_id, sub_lot_label,
             qty_received, good_qty, rejected_qty, rework_qty, rate, minutes_per_piece, worker_minute_rate,
             total_minutes, labour_amount, notes, created_by)
            VALUES (?, ?, ?, ?, ?, 'General', NULL, NULL, ?, ?, ?, 0, 0, ?, 0.00, 0.00, 0.00, ?, ?, ?)");

        $insLedger = $db->prepare("INSERT INTO worker_ledger
            (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, debit, credit, running_balance, description, created_by)
            VALUES (?, ?, 'Labour', 'PRODUCTION_ENTRY', ?, ?, ?, 0.00, ?, ?, ?, ?)");

        $lotCache = [];
        $opCache  = [];
        $wCache   = [];
        $batchDoneTracker = [];
        $packingLotsToSync = [];

        $savedCount = 0;
        $totalLabour = 0.00;

        foreach ($rows as $idx => $r) {
            $rowNum    = $idx + 1;
            $entryDate = trim((string)($r['entry_date'] ?? date('Y-m-d')));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
                $entryDate = date('Y-m-d');
            }
            $lotId      = (int)($r['lot_id'] ?? 0);
            $subLot     = trim((string)($r['sub_lot_label'] ?? ''));
            $workerId   = (int)($r['worker_id'] ?? 0);
            $opId       = (int)($r['operation_id'] ?? 0);
            $qty        = max(0, (int)($r['qty'] ?? 0));
            $rate       = max(0.0, round((float)($r['rate'] ?? 0), 4));
            $notes      = trim((string)($r['notes'] ?? ''));

            if ($lotId <= 0 || $workerId <= 0 || $opId <= 0 || $qty <= 0) {
                throw new Exception("Row #$rowNum is incomplete (Lot, Worker, Operation, and Qty > 0 are required).");
            }

            if (!isset($lotCache[$lotId])) {
                $st = $db->prepare("SELECT l.*, p.name AS product_name, p.product_type FROM lots l JOIN products p ON l.product_id = p.id WHERE l.id = ?");
                $st->execute([$lotId]);
                $lotCache[$lotId] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $lot = $lotCache[$lotId];
            if (!$lot) {
                throw new Exception("Row #$rowNum: Selected lot not found.");
            }
            if (in_array($lot['status'], ['Closed', 'Cancelled', 'Delivered'], true)) {
                throw new Exception("Row #$rowNum: Lot #{$lot['lot_number']} is {$lot['status']} and locked.");
            }

            if (!isset($opCache[$opId])) {
                $st = $db->prepare("SELECT o.*, dep.name AS dept_name FROM operations o LEFT JOIN departments dep ON o.department_id = dep.id WHERE o.id = ?");
                $st->execute([$opId]);
                $opCache[$opId] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $op = $opCache[$opId];
            if (!$op) {
                throw new Exception("Row #$rowNum: Operation not found.");
            }

            if (!isset($wCache[$workerId])) {
                $st = $db->prepare("SELECT * FROM workers WHERE id = ?");
                $st->execute([$workerId]);
                $wCache[$workerId] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $worker = $wCache[$workerId];
            if (!$worker) {
                throw new Exception("Row #$rowNum: Worker not found.");
            }

            // Track cumulative qty for lot+op to warn/prevent accidental over-entry
            $trackKey = $lotId . '_' . $opId;
            if (!isset($batchDoneTracker[$trackKey])) {
                $dSt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = ? AND operation_id = ?");
                $dSt->execute([$lotId, $opId]);
                $batchDoneTracker[$trackKey] = (int)$dSt->fetchColumn();
            }
            $newCum = $batchDoneTracker[$trackKey] + $qty;
            $opTargetInfo = get_lot_operation_target($lot, $op);
            $opTarget = (int)$opTargetInfo['target'];
            if (!$allowExtra && $opTarget > 0 && $newCum > $opTarget) {
                $rem = max(0, $opTarget - $batchDoneTracker[$trackKey]);
                throw new Exception("Row #$rowNum: Lot #{$lot['lot_number']} ({$op['name']}) exceeds target ($opTarget pcs). Remaining: $rem pcs. Tick 'Allow Extra Qty' if intentional.");
            }
            $batchDoneTracker[$trackKey] = $newCum;

            $wType = (string)($worker['worker_type'] ?? 'Piece Rate');
            $isMonthly = (stripos($wType, 'month') !== false || stripos($wType, 'salary') !== false);
            $effRateInfo = resolve_operation_effective_rate($db, $opId, $workerId);
            $labourAmt = $isMonthly ? 0.00 : calculate_general_work_amount($qty, $rate, $effRateInfo);

            $docNum = ensure_unique_doc_number($db, 'production_entries', 'entry_number', generate_doc_number('PE-', 'production_entries', 'entry_number'));
            $fullNotes = $notes !== '' ? $notes : ($op['name'] . ($subLot !== '' ? " (Sub: $subLot)" : ''));

            $insPe->execute([
                $docNum, $entryDate, $lotId, $opId, $workerId, ($subLot !== '' ? $subLot : null),
                $qty, $qty, $rate, $labourAmt, $fullNotes, $_SESSION['user_id'] ?? null
            ]);
            $peId = (int)$db->lastInsertId();

            if ($labourAmt > 0) {
                $lastBal = get_worker_ledger_last_balance($db, $workerId);
                $newBal = round($lastBal + $labourAmt, 2);
                $subTxt = $subLot !== '' ? " [Sub: $subLot]" : '';
                $ledgerDesc = "Lot #{$lot['lot_number']}{$subTxt} - {$op['name']} ({$qty} pcs @ Rs. " . number_format($rate, 2) . ")";
                $insLedger->execute([$workerId, $entryDate, $peId, $lotId, $opId, $labourAmt, $newBal, $ledgerDesc, $_SESSION['user_id'] ?? null]);
                $totalLabour += $labourAmt;
            }

            // Update lot status & workflow step if present
            if ($lot['status'] === 'Draft') {
                $db->prepare("UPDATE lots SET status = 'In Production' WHERE id = ?")->execute([$lotId]);
                $db->prepare("INSERT INTO lot_status_history (lot_id, old_status, new_status, remarks, changed_by) VALUES (?, 'Draft', 'In Production', 'General work entry submitted', ?)")
                   ->execute([$lotId, $_SESSION['user_id'] ?? null]);
                $lotCache[$lotId]['status'] = 'In Production';
            }

            $stepStatus = ($newCum >= $opTarget) ? 'Completed' : 'In Progress';
            $db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = ?")
               ->execute([$stepStatus, $lotId, $opId]);

            if (is_packing_operation($op)) {
                $packingLotsToSync[$lotId] = $entryDate;
            }
            $savedCount++;
        }

        foreach ($packingLotsToSync as $pLotId => $pDate) {
            sync_lot_packing_inventory($db, (int)$pLotId, null, true, false, $pDate);
        }

        $db->commit();
        json_response([
            'status'       => 'success',
            'message'      => "Saved $savedCount work entry(s) successfully! Total Labour: Rs. " . number_format($totalLabour, 2),
            'saved_count'  => $savedCount,
            'total_labour' => round($totalLabour, 2),
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        json_response(['status' => 'error', 'message' => $e->getMessage()], 400);
    }
}

// =============================================================================
// 4. TAB 3: PANEL PRESS (LALA STYLE) INIT & SAVE
// =============================================================================
if ($action === 'get_panel_press_init') {
    $pressOpId = resolve_press_operation_id($db);
    $rateSettings = get_knitting_rate_settings($db);

    $lots = $db->query("SELECT l.id, l.lot_number, l.product_id, l.design_id, l.total_pieces, l.total_colors, l.design_number, l.status,
                               p.name AS product_name
                        FROM lots l
                        JOIN products p ON l.product_id = p.id
                        WHERE COALESCE(l.is_deleted, 0) = 0 AND l.status NOT IN ('Closed', 'Cancelled', 'Delivered')
                        ORDER BY l.id DESC")->fetchAll(PDO::FETCH_ASSOC);

    $workers = $db->query("SELECT w.id, w.code, w.name, d.name AS department_name
                           FROM workers w
                           LEFT JOIN departments d ON w.department_id = d.id
                           WHERE w.is_active = 1
                           ORDER BY (CASE WHEN d.name LIKE '%Press%' OR w.name LIKE '%LALA%' OR w.name LIKE '%Press%' THEN 0 ELSE 1 END), w.name ASC")->fetchAll(PDO::FETCH_ASSOC);

    $histStmt = $db->prepare("SELECT pe.id, pe.entry_number, pe.entry_date, pe.lot_id, l.lot_number, p.name AS product_name,
                                     pe.worker_id, w.name AS worker_name, pe.good_qty, pe.rate, pe.labour_amount,
                                     pe.notes, pe.press_details_json
                              FROM production_entries pe
                              JOIN lots l ON pe.lot_id = l.id
                              JOIN products p ON l.product_id = p.id
                              JOIN workers w ON pe.worker_id = w.id
                              WHERE COALESCE(l.is_deleted, 0) = 0 AND pe.press_details_json IS NOT NULL AND pe.press_details_json != ''
                              ORDER BY pe.id DESC LIMIT 30");
    $histStmt->execute();
    $entries = $histStmt->fetchAll(PDO::FETCH_ASSOC);

    json_response([
        'status'            => 'success',
        'press_op_id'       => $pressOpId,
        'press_dozen_rate'  => $rateSettings['press_dozen_rate'],
        'lots'              => $lots,
        'workers'           => $workers,
        'recent_entries'    => $entries,
    ]);
}

if ($action === 'get_lot_press_parts') {
    $lotId = (int)($_GET['lot_id'] ?? $postData['lot_id'] ?? 0);
    if ($lotId <= 0) {
        json_response(['status' => 'error', 'message' => 'Invalid lot ID.'], 400);
    }

    $lotStmt = $db->prepare("SELECT l.*, p.name AS product_name FROM lots l JOIN products p ON l.product_id = p.id WHERE l.id = ? AND COALESCE(l.is_deleted, 0) = 0");
    $lotStmt->execute([$lotId]);
    $lot = $lotStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Lot not found.'], 404);
    }

    ensure_garment_element_catalog($db);
    $colors = max(1, (int)($lot['total_colors'] ?? 1));
    $source = 'product';
    $peStmt = $db->prepare("SELECT pe.id, pe.element_name, pe.quantity, pe.press_divisor, gec.default_press_divisor AS catalog_press_divisor
                            FROM product_elements pe
                            LEFT JOIN garment_element_catalog gec ON LOWER(TRIM(gec.name)) = LOWER(TRIM(pe.element_name))
                            WHERE pe.product_id = ?
                            ORDER BY pe.sort_order ASC, pe.id ASC");
    $peStmt->execute([$lot['product_id']]);
    $rows = filter_lot_included_elements($peStmt->fetchAll(PDO::FETCH_ASSOC), $lot);

    if (empty($rows)) {
        $targetDesignId = !empty($lot['design_id']) ? (int)$lot['design_id'] : 0;
        if ($targetDesignId <= 0) {
            $dStmt = $db->prepare("SELECT id FROM designs WHERE product_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1");
            $dStmt->execute([$lot['product_id']]);
            $targetDesignId = (int)$dStmt->fetchColumn();
        }
        if ($targetDesignId > 0) {
            $deStmt = $db->prepare("SELECT 0 AS id, de.element_name, de.quantity, NULL AS press_divisor, gec.default_press_divisor AS catalog_press_divisor
                                    FROM design_elements de
                                    LEFT JOIN garment_element_catalog gec ON LOWER(TRIM(gec.name)) = LOWER(TRIM(de.element_name))
                                    WHERE de.design_id = ?
                                    ORDER BY de.sort_order ASC, de.id ASC");
            $deStmt->execute([$targetDesignId]);
            $rows = $deStmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $source = 'design';
            }
        }
    }

    // Fetch Knitting Stage 1 actual/required pieces per element for this lot
    $loeStmt = $db->prepare("SELECT element_id, custom_element_name, required_pieces, total_pieces
                             FROM lot_operator_element_entries
                             WHERE lot_id = ?");
    $loeStmt->execute([$lotId]);
    $hasAnyKnitted = false;
    $loeByElemId = [];
    $loeByCustomName = [];
    foreach ($loeStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
        if ((int)$lr['total_pieces'] > 0) {
            $hasAnyKnitted = true;
        }
        if (!empty($lr['element_id'])) {
            $loeByElemId[(int)$lr['element_id']] = $lr;
        } elseif (!empty($lr['custom_element_name'])) {
            $loeByCustomName[strtolower(trim((string)$lr['custom_element_name']))] = $lr;
        }
    }

    // Fallback planned quantities respecting With Sleeves vs Sleeveless breakdown
    $anatomyData = !empty($lot['anatomy_breakdown']) ? (json_decode($lot['anatomy_breakdown'], true) ?: []) : [];
    $hasAnatomy = !empty($lot['has_anatomy_variants']) && !empty($anatomyData);
    $calcFallback = calculate_lot_element_requirements($rows, (int)$lot['total_pieces'], $hasAnatomy, $anatomyData);
    $calcByKey = [];
    foreach ($calcFallback['elements'] as $ce) {
        $calcByKey[strtolower(trim((string)$ce['element_name']))] = (int)$ce['batch_required'];
    }

    // Fetch already-pressed totals from prior Panel Press entries on this lot
    $pressedByKey = [];
    $prevPressStmt = $db->prepare("SELECT press_details_json FROM production_entries WHERE lot_id = ? AND press_details_json IS NOT NULL AND press_details_json != ''");
    $prevPressStmt->execute([$lotId]);
    foreach ($prevPressStmt->fetchAll(PDO::FETCH_COLUMN) as $pJson) {
        $pd = json_decode((string)$pJson, true);
        if (!is_array($pd)) continue;
        $pCol = max(1, (int)($pd['colors'] ?? $colors));
        foreach (($pd['panels'] ?? []) as $pp) {
            $pNameKey = strtolower(trim((string)($pp['name'] ?? '')));
            if ($pNameKey === '') continue;
            $pQty = max(0.0, (float)($pp['qty'] ?? 0));
            $pressedByKey[$pNameKey] = ($pressedByKey[$pNameKey] ?? 0.0) + ($pQty * $pCol);
        }
    }

    $resolveDiv = static function(array $row, string $partName): float {
        if (isset($row['press_divisor']) && $row['press_divisor'] !== null && $row['press_divisor'] !== '') {
            return max(0.0, (float)$row['press_divisor']);
        }
        if (isset($row['catalog_press_divisor']) && $row['catalog_press_divisor'] !== null && $row['catalog_press_divisor'] !== '') {
            return max(0.0, (float)$row['catalog_press_divisor']);
        }
        return infer_panel_press_divisor($partName);
    };

    $parts = [];
    $seenNames = [];
    if (!empty($rows)) {
        foreach ($rows as $r) {
            $name = trim((string)($r['element_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $nKey = strtolower($name);
            if (!empty($seenNames[$nKey])) {
                continue;
            }
            $seenNames[$nKey] = true;
            $elId = (int)($r['id'] ?? 0);
            if ($elId > 0 && isset($loeByElemId[$elId])) {
                $lotTotalPartQty = $hasAnyKnitted
                    ? (int)$loeByElemId[$elId]['total_pieces']
                    : (int)$loeByElemId[$elId]['required_pieces'];
            } else {
                $lotTotalPartQty = $calcByKey[$nKey] ?? (int)round((int)$lot['total_pieces'] * (float)($r['quantity'] ?? 1));
            }
            $alreadyPressed = (float)($pressedByKey[$nKey] ?? 0.0);
            $pendingQty = max(0.0, $lotTotalPartQty - $alreadyPressed);

            $parts[] = [
                'name'                => $name,
                'qty'                 => round($pendingQty / $colors, 4),
                'full_qty'            => round($lotTotalPartQty / $colors, 4),
                'lot_total_qty'       => (float)$lotTotalPartQty,
                'already_pressed_qty' => round($alreadyPressed, 2),
                'pending_qty'         => round($pendingQty, 2),
                'divisor'             => $resolveDiv($r, $name),
                'per_piece_qty'       => (int)($r['quantity'] ?? 1),
                'is_custom'           => false,
            ];
        }
    }

    // Also include lot-specific custom parts (added in Knitting or Press for this lot)
    $customStmt = $db->prepare("SELECT loe.custom_element_name, loe.press_divisor, gec.default_press_divisor AS catalog_press_divisor
                                FROM lot_operator_element_entries loe
                                LEFT JOIN garment_element_catalog gec ON LOWER(TRIM(gec.name)) = LOWER(TRIM(loe.custom_element_name))
                                WHERE loe.lot_id = ? AND loe.element_id IS NULL AND loe.custom_element_name IS NOT NULL AND loe.custom_element_name != ''
                                ORDER BY loe.id ASC");
    $customStmt->execute([$lotId]);
    foreach ($customStmt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
        $cName = trim((string)$cr['custom_element_name']);
        if ($cName === '') {
            continue;
        }
        $cKey = strtolower($cName);
        if (!empty($seenNames[$cKey])) {
            continue;
        }
        $seenNames[$cKey] = true;
        $lr = $loeByCustomName[$cKey] ?? null;
        $lotTotalPartQty = $lr
            ? ($hasAnyKnitted ? (int)$lr['total_pieces'] : (int)$lr['required_pieces'])
            : (int)$lot['total_pieces'];
        $alreadyPressed = (float)($pressedByKey[$cKey] ?? 0.0);
        $pendingQty = max(0.0, $lotTotalPartQty - $alreadyPressed);

        $parts[] = [
            'name'                => $cName,
            'qty'                 => round($pendingQty / $colors, 4),
            'full_qty'            => round($lotTotalPartQty / $colors, 4),
            'lot_total_qty'       => (float)$lotTotalPartQty,
            'already_pressed_qty' => round($alreadyPressed, 2),
            'pending_qty'         => round($pendingQty, 2),
            'divisor'             => $resolveDiv($cr, $cName),
            'per_piece_qty'       => 1,
            'is_custom'           => true,
        ];
    }

    if (empty($parts)) {
        $source = 'standard';
        $parts = [
            ['name' => 'Front',  'qty' => 0, 'divisor' => 2.5,  'per_piece_qty' => 1, 'is_custom' => false],
            ['name' => 'Back',   'qty' => 0, 'divisor' => 2.5,  'per_piece_qty' => 1, 'is_custom' => false],
            ['name' => 'Bazo',   'qty' => 0, 'divisor' => 2.5,  'per_piece_qty' => 2, 'is_custom' => false],
            ['name' => 'Pocket', 'qty' => 0, 'divisor' => 4.0,  'per_piece_qty' => 1, 'is_custom' => false],
            ['name' => 'Tape',   'qty' => 0, 'divisor' => 12.0, 'per_piece_qty' => 1, 'is_custom' => false],
            ['name' => 'Back 2', 'qty' => 0, 'divisor' => 1.0,  'per_piece_qty' => 1, 'is_custom' => false],
        ];
    }

    json_response([
        'status'       => 'success',
        'lot_id'       => (int)$lot['id'],
        'lot_number'   => $lot['lot_number'],
        'product_name' => $lot['product_name'],
        'colors'       => max(1, (int)($lot['total_colors'] ?? 1)),
        'total_pieces' => (int)$lot['total_pieces'],
        'source'       => $source,
        'parts'        => $parts,
    ]);
}

if ($action === 'save_panel_press') {
    $entryDate = trim((string)($postData['entry_date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
        $entryDate = date('Y-m-d');
    }
    $lotId     = (int)($postData['lot_id'] ?? 0);
    $workerId  = (int)($postData['worker_id'] ?? 0);
    $colors    = max(1, (int)($postData['colors'] ?? 1));
    $ratePerDz = max(0.0, (float)($postData['rate_per_dozen'] ?? 72.0));
    $notes     = trim((string)($postData['notes'] ?? ''));

    if ($lotId <= 0 || $workerId <= 0) {
        json_response(['status' => 'error', 'message' => 'Please select a Lot and Worker.'], 400);
    }

    // Accept dynamic panels array OR legacy fixed panel fields
    $rawPanels = is_array($postData['panels'] ?? null) ? $postData['panels'] : [];
    $panelsInput = [];
    if (!empty($rawPanels)) {
        foreach ($rawPanels as $p) {
            if (!is_array($p)) {
                continue;
            }
            $name = trim((string)($p['name'] ?? 'Part'));
            $qty = max(0.0, (float)($p['qty'] ?? 0));
            $div = (isset($p['divisor']) && $p['divisor'] !== '')
                ? max(0.0, (float)$p['divisor'])
                : infer_panel_press_divisor($name);
            $panelsInput[] = ['name' => ($name !== '' ? $name : 'Part'), 'qty' => $qty, 'divisor' => $div];
        }
    } else {
        $legacyMap = [
            'Front'  => (float)($postData['front'] ?? 0),
            'Back'   => (float)($postData['back'] ?? 0),
            'Bazo'   => (float)($postData['bazo'] ?? 0),
            'Pocket' => (float)($postData['pocket'] ?? 0),
            'Tape'   => (float)($postData['tape'] ?? 0),
            'Back 2' => (float)($postData['back2'] ?? 0),
        ];
        foreach ($legacyMap as $lName => $lQty) {
            $panelsInput[] = [
                'name'    => $lName,
                'qty'     => max(0.0, $lQty),
                'divisor' => infer_panel_press_divisor($lName),
            ];
        }
    }

    $totalPanelQty = 0.0;
    foreach ($panelsInput as $pi) {
        $totalPanelQty += $pi['qty'];
    }
    if ($totalPanelQty <= 0) {
        json_response(['status' => 'error', 'message' => 'Please enter at least one panel quantity.'], 400);
    }

    $lotStmt = $db->prepare("SELECT * FROM lots WHERE id = ?");
    $lotStmt->execute([$lotId]);
    $lot = $lotStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Lot not found.'], 404);
    }
    if (in_array($lot['status'], ['Closed', 'Cancelled', 'Delivered'], true)) {
        json_response(['status' => 'error', 'message' => "Lot #{$lot['lot_number']} is {$lot['status']} and locked."], 400);
    }

    $pressOpId = resolve_press_operation_id($db);
    $calc = calculate_dynamic_panel_press_totals($colors, $panelsInput, $ratePerDz);

    $activePanelsForStore = array_values(array_filter($calc['panels'], function ($p) {
        return $p['qty'] > 0;
    }));
    $partSummaryPieces = [];
    foreach ($activePanelsForStore as $ap) {
        $divLabel = rtrim(rtrim(number_format($ap['divisor'], 2, '.', ''), '0'), '.');
        $partSummaryPieces[] = $ap['name'] . ':' . $ap['qty'] . '(/' . $divLabel . ')';
    }

    $detailsPayload = [
        'colors'       => $colors,
        'panels'       => $activePanelsForStore,
        'weighted_pcs' => $calc['weighted_pcs'],
        'dozens'       => $calc['dozens'],
        'rate_per_dz'  => $calc['rate_per_dz'],
    ];
    $summaryNote = sprintf(
        'Panel Press: %.2f dz @ Rs.%.2f/dz (C:%d | %s)',
        $calc['dozens'], $calc['rate_per_dz'], $colors, implode(', ', $partSummaryPieces)
    );
    if ($notes !== '') {
        $summaryNote .= ' - ' . $notes;
    }

    $goodQty = (int)round($calc['weighted_pcs']);

    $db->beginTransaction();
    try {
        $docNum = ensure_unique_doc_number($db, 'production_entries', 'entry_number', generate_doc_number('PE-', 'production_entries', 'entry_number'));
        $insPe = $db->prepare("INSERT INTO production_entries
            (entry_number, entry_date, lot_id, operation_id, worker_id, shift, color_id, size_id,
             qty_received, good_qty, rejected_qty, rework_qty, rate, minutes_per_piece, worker_minute_rate,
             total_minutes, labour_amount, notes, press_details_json, created_by)
            VALUES (?, ?, ?, ?, ?, 'General', NULL, NULL, ?, ?, 0, 0, ?, 0.00, 0.00, 0.00, ?, ?, ?, ?)");
        $insPe->execute([
            $docNum, $entryDate, $lotId, $pressOpId, $workerId,
            $goodQty, $goodQty, $calc['rate_per_pc'], $calc['amount'],
            $summaryNote, json_encode($detailsPayload), $_SESSION['user_id'] ?? null
        ]);
        $peId = (int)$db->lastInsertId();

        if ($calc['amount'] > 0) {
            $lastBal = get_worker_ledger_last_balance($db, $workerId);
            $newBal = round($lastBal + $calc['amount'], 2);
            $db->prepare("INSERT INTO worker_ledger
                (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, debit, credit, running_balance, description, created_by)
                VALUES (?, ?, 'Labour', 'PRODUCTION_ENTRY', ?, ?, ?, 0.00, ?, ?, ?, ?)")
               ->execute([
                   $workerId, $entryDate, $peId, $lotId, $pressOpId,
                   $calc['amount'], $newBal, "Lot #{$lot['lot_number']} $summaryNote", $_SESSION['user_id'] ?? null
               ]);
        }

        if ($lot['status'] === 'Draft') {
            $db->prepare("UPDATE lots SET status = 'In Production' WHERE id = ?")->execute([$lotId]);
        }

        $cumPress = (int)$db->query("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = $lotId AND operation_id = $pressOpId")->fetchColumn();
        $stepStatus = ($cumPress >= (int)$lot['total_pieces']) ? 'Completed' : 'In Progress';
        $db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = ?")
           ->execute([$stepStatus, $lotId, $pressOpId]);

        $db->commit();
        json_response([
            'status'  => 'success',
            'message' => "Panel Press saved for Lot #{$lot['lot_number']}: " . number_format($calc['dozens'], 2) . " dz = Rs. " . number_format($calc['amount'], 2),
            'calc'    => $calc,
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        json_response(['status' => 'error', 'message' => $e->getMessage()], 500);
    }
}

// =============================================================================
// 5. DELETE / REVERSE ANY PRODUCTION ENTRY SAFELY
// =============================================================================
if ($action === 'delete_entry') {
    $entryId = (int)($postData['entry_id'] ?? 0);
    if ($entryId <= 0) {
        json_response(['status' => 'error', 'message' => 'Invalid entry ID.'], 400);
    }

    $eStmt = $db->prepare("SELECT pe.*, l.lot_number, l.status AS lot_status, l.total_pieces AS lot_total_pieces,
                                  o.code AS op_code, o.name AS op_name, dep.name AS dept_name
                           FROM production_entries pe
                           JOIN lots l ON pe.lot_id = l.id
                           JOIN operations o ON pe.operation_id = o.id
                           LEFT JOIN departments dep ON o.department_id = dep.id
                           WHERE pe.id = ?");
    $eStmt->execute([$entryId]);
    $entry = $eStmt->fetch(PDO::FETCH_ASSOC);
    if (!$entry) {
        json_response(['status' => 'error', 'message' => 'Entry not found.'], 404);
    }
    if (in_array($entry['lot_status'], ['Closed', 'Cancelled', 'Delivered'], true)) {
        json_response(['status' => 'error', 'message' => "Lot #{$entry['lot_number']} is {$entry['lot_status']} and cannot be deleted."], 400);
    }

    $lotId    = (int)$entry['lot_id'];
    $opId     = (int)$entry['operation_id'];
    $workerId = (int)$entry['worker_id'];
    $goodQty  = (int)$entry['good_qty'];
    $shift    = (string)$entry['shift'];

    $db->beginTransaction();
    try {
        // 1. Rollback element counters if this is an Operator Knitting entry
        $opOperatorId = resolve_operator_operation_id($db);
        if ($opId === $opOperatorId && $goodQty > 0) {
            if (!empty($entry['element_id'])) {
                $loeQ = $db->prepare("SELECT * FROM lot_operator_element_entries WHERE lot_id = ? AND element_id = ? LIMIT 1");
                $loeQ->execute([$lotId, (int)$entry['element_id']]);
            } elseif (!empty($entry['element_name'])) {
                $loeQ = $db->prepare("SELECT * FROM lot_operator_element_entries WHERE lot_id = ? AND element_id IS NULL AND custom_element_name = ? LIMIT 1");
                $loeQ->execute([$lotId, $entry['element_name']]);
            } else {
                $loeQ = null;
            }
            if ($loeQ && ($loe = $loeQ->fetch(PDO::FETCH_ASSOC))) {
                $p1 = (int)$loe['operator1_pieces'];
                $p2 = (int)$loe['operator2_pieces'];
                if ($shift === 'Night Shift') {
                    $p2 = max(0, $p2 - $goodQty);
                } else {
                    $p1 = max(0, $p1 - $goodQty);
                }
                $newTot = $p1 + $p2;
                $newMins = max(0.0, round((float)$loe['minutes_spent'] - (float)$entry['total_minutes'], 2));
                $db->prepare("UPDATE lot_operator_element_entries SET operator1_pieces = ?, operator2_pieces = ?, total_pieces = ?, minutes_spent = ? WHERE id = ?")
                   ->execute([$p1, $p2, $newTot, $newMins, $loe['id']]);
            }
        }

        // 2. Delete defect/rework, ledger, and production entry
        $db->prepare("DELETE FROM production_rejections WHERE production_entry_id = ?")->execute([$entryId]);
        $db->prepare("DELETE FROM production_rework WHERE production_entry_id = ?")->execute([$entryId]);
        $db->prepare("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND reference_id = ?")->execute([$entryId]);
        $db->prepare("DELETE FROM production_entries WHERE id = ?")->execute([$entryId]);

        recompute_worker_ledger_balances($db, $workerId);

        // 3. Update workflow step status
        if ($opId === $opOperatorId) {
            $remStmt = $db->prepare("SELECT COUNT(*) FROM lot_operator_element_entries WHERE lot_id = ? AND required_pieces > 0 AND total_pieces < required_pieces");
            $remStmt->execute([$lotId]);
            $hasAny = (int)$db->query("SELECT COALESCE(SUM(total_pieces),0) FROM lot_operator_element_entries WHERE lot_id = $lotId")->fetchColumn();
            $st = ($hasAny <= 0) ? 'Pending' : (((int)$remStmt->fetchColumn() === 0) ? 'Completed' : 'In Progress');
            $db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = ?")->execute([$st, $lotId, $opId]);
        } else {
            $cumGood = (int)$db->query("SELECT COALESCE(SUM(good_qty),0) FROM production_entries WHERE lot_id = $lotId AND operation_id = $opId")->fetchColumn();
            $st = ($cumGood <= 0) ? 'Pending' : (($cumGood >= (int)$entry['lot_total_pieces']) ? 'Completed' : 'In Progress');
            $db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = ?")->execute([$st, $lotId, $opId]);
        }

        if (is_packing_operation($entry)) {
            sync_lot_packing_inventory($db, $lotId, null, true, true);
        }

        log_audit('DELETE_PRODUCTION_ENTRY', 'production_entries', $entryId, $entry, null);
        $db->commit();

        json_response([
            'status'  => 'success',
            'message' => "Deleted entry #{$entry['entry_number']} and updated worker ledger.",
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        json_response(['status' => 'error', 'message' => $e->getMessage()], 500);
    }
}

json_response(['status' => 'error', 'message' => 'Invalid action specified.'], 400);
