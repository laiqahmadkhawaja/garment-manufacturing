<?php
/**
 * Garment Manufacturing ERP - Element Catalog AJAX Endpoints
 * Create, edit/rename (merge typos), and delete reusable garment element suggestions.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$db = get_db();
ensure_garment_element_catalog($db);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';

if ($action === 'list') {
    json_response([
        'status' => 'success',
        'catalog' => get_garment_element_catalog($db),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['status' => 'error', 'message' => 'Invalid request method.'], 405);
}

$token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
if (!verify_csrf($token)) {
    json_response(['status' => 'error', 'message' => 'Security validation expired. Please refresh the page.'], 403);
}

if ($action === 'create') {
    $name = trim((string)($_POST['name'] ?? ''));
    $qty = max(0, (float)($_POST['default_qty'] ?? 1));
    $ppp = max(0.01, (float)($_POST['default_pieces_per_palla'] ?? 1));
    $rpp = max(0, (float)($_POST['default_rate_per_palla'] ?? 0));
    $sam = max(0, (float)($_POST['default_sam_minutes'] ?? 0));
    $rawDiv = trim((string)($_POST['default_press_divisor'] ?? ''));
    $pressDiv = ($rawDiv !== '') ? max(0, (float)$rawDiv) : null;
    $notes = trim((string)($_POST['default_notes'] ?? ''));

    if ($name === '') {
        json_response(['status' => 'error', 'message' => 'Element name is required.'], 422);
    }

    $chk = $db->prepare("SELECT id, name FROM garment_element_catalog WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1");
    $chk->execute([$name]);
    if ($existing = $chk->fetch(PDO::FETCH_ASSOC)) {
        json_response(['status' => 'error', 'message' => "'{$existing['name']}' already exists in the elements list."], 409);
    }

    $ins = $db->prepare("INSERT INTO garment_element_catalog
        (name, default_qty, default_pieces_per_palla, default_rate_per_palla, default_sam_minutes, default_press_divisor, default_notes, sort_order)
        VALUES (?, ?, ?, ?, ?, ?, ?, 200)");
    $ins->execute([$name, $qty, $ppp, $rpp, $sam, $pressDiv, $notes]);
    $newId = (int)$db->lastInsertId();

    log_audit('CREATE', 'garment_element_catalog', $newId, null, ['name' => $name]);

    json_response([
        'status' => 'success',
        'message' => "Added '$name' to the elements list.",
        'catalog' => get_garment_element_catalog($db),
    ]);
}

if ($action === 'update') {
    $id = (int)($_POST['id'] ?? 0);
    $newName = trim((string)($_POST['name'] ?? ''));
    $qty = max(0, (float)($_POST['default_qty'] ?? 1));
    $ppp = max(0.01, (float)($_POST['default_pieces_per_palla'] ?? 1));
    $rpp = max(0, (float)($_POST['default_rate_per_palla'] ?? 0));
    $sam = max(0, (float)($_POST['default_sam_minutes'] ?? 0));
    $rawDiv = trim((string)($_POST['default_press_divisor'] ?? ''));
    $pressDiv = ($rawDiv !== '') ? max(0, (float)$rawDiv) : null;
    $notes = trim((string)($_POST['default_notes'] ?? ''));
    $syncProducts = !empty($_POST['sync_products']);
    $mergeDuplicate = !empty($_POST['merge_duplicate']);

    if ($id <= 0 || $newName === '') {
        json_response(['status' => 'error', 'message' => 'Valid element ID and name are required.'], 422);
    }

    $curStmt = $db->prepare("SELECT * FROM garment_element_catalog WHERE id = ?");
    $curStmt->execute([$id]);
    $current = $curStmt->fetch(PDO::FETCH_ASSOC);
    if (!$current) {
        json_response(['status' => 'error', 'message' => 'Element not found in catalog.'], 404);
    }

    $oldName = trim((string)$current['name']);

    $dupStmt = $db->prepare("SELECT * FROM garment_element_catalog WHERE LOWER(TRIM(name)) = LOWER(?) AND id != ? LIMIT 1");
    $dupStmt->execute([$newName, $id]);
    $duplicate = $dupStmt->fetch(PDO::FETCH_ASSOC);

    if ($duplicate && !$mergeDuplicate) {
        json_response([
            'status' => 'error',
            'can_merge' => true,
            'target_name' => $duplicate['name'],
            'message' => "'{$duplicate['name']}' already exists. Do you want to merge '$oldName' into '{$duplicate['name']}'?",
        ], 409);
    }

    $db->beginTransaction();
    try {
        if ($duplicate && $mergeDuplicate) {
            $canonicalName = $duplicate['name'];
            if ($syncProducts) {
                $db->prepare("UPDATE product_elements SET element_name = ? WHERE LOWER(TRIM(element_name)) = LOWER(?)")
                   ->execute([$canonicalName, $oldName]);
                $db->prepare("UPDATE design_elements SET element_name = ? WHERE LOWER(TRIM(element_name)) = LOWER(?)")
                   ->execute([$canonicalName, $oldName]);
            }
            $db->prepare("DELETE FROM garment_element_catalog WHERE id = ?")->execute([$id]);
            log_audit('MERGE', 'garment_element_catalog', $id, ['old_name' => $oldName], ['merged_into' => $canonicalName, 'sync_products' => $syncProducts]);
            $db->commit();

            json_response([
                'status' => 'success',
                'merged' => true,
                'old_name' => $oldName,
                'new_name' => $canonicalName,
                'message' => "Merged '$oldName' into '$canonicalName' successfully.",
                'catalog' => get_garment_element_catalog($db),
            ]);
        }

        $upd = $db->prepare("UPDATE garment_element_catalog
            SET name = ?, default_qty = ?, default_pieces_per_palla = ?, default_rate_per_palla = ?, default_sam_minutes = ?, default_press_divisor = ?, default_notes = ?
            WHERE id = ?");
        $upd->execute([$newName, $qty, $ppp, $rpp, $sam, $pressDiv, $notes, $id]);

        if ($syncProducts) {
            if ($oldName !== $newName) {
                $db->prepare("UPDATE product_elements SET element_name = ? WHERE LOWER(TRIM(element_name)) = LOWER(?)")
                   ->execute([$newName, $oldName]);
                $db->prepare("UPDATE design_elements SET element_name = ? WHERE LOWER(TRIM(element_name)) = LOWER(?)")
                   ->execute([$newName, $oldName]);
            }
            $db->prepare("UPDATE product_elements SET press_divisor = ? WHERE LOWER(TRIM(element_name)) = LOWER(?)")
               ->execute([$pressDiv, $newName]);
        }

        log_audit('UPDATE', 'garment_element_catalog', $id, ['name' => $oldName], ['name' => $newName, 'sync_products' => $syncProducts]);
        $db->commit();

        json_response([
            'status' => 'success',
            'merged' => false,
            'old_name' => $oldName,
            'new_name' => $newName,
            'message' => "Updated '$oldName' to '$newName'.",
            'catalog' => get_garment_element_catalog($db),
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        json_response(['status' => 'error', 'message' => 'Failed to update element: ' . $e->getMessage()], 500);
    }
}

if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        json_response(['status' => 'error', 'message' => 'Invalid element ID.'], 422);
    }

    $curStmt = $db->prepare("SELECT * FROM garment_element_catalog WHERE id = ?");
    $curStmt->execute([$id]);
    $current = $curStmt->fetch(PDO::FETCH_ASSOC);
    if (!$current) {
        json_response(['status' => 'error', 'message' => 'Element not found in catalog.'], 404);
    }

    $db->prepare("DELETE FROM garment_element_catalog WHERE id = ?")->execute([$id]);
    log_audit('DELETE', 'garment_element_catalog', $id, ['name' => $current['name']], null);

    json_response([
        'status' => 'success',
        'deleted_name' => $current['name'],
        'message' => "Deleted '{$current['name']}' from the elements list.",
        'catalog' => get_garment_element_catalog($db),
    ]);
}

json_response(['status' => 'error', 'message' => 'Unknown action.'], 400);
