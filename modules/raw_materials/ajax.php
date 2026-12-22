<?php
/**
 * Garment Manufacturing ERP - Raw Materials AJAX Endpoints
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$db = get_db();

if ($action === 'get_lot_issued_materials') {
    $lotId = (int)($_GET['lot_id'] ?? 0);

    if ($lotId <= 0) {
        json_response(['status' => 'error', 'message' => 'Invalid lot ID'], 400);
    }

    // Query all materials issued to this lot, minus any previously returned
    $sql = "SELECT m.id, m.name, m.code, m.cost_price, u.code AS unit_code,
                   COALESCE((
                       SELECT SUM(mii.quantity)
                       FROM material_issues mi
                       JOIN material_issue_items mii ON mi.id = mii.issue_id
                       WHERE mi.lot_id = ? AND mii.material_id = m.id
                   ), 0) AS total_issued,
                   COALESCE((
                       SELECT SUM(mri.quantity)
                       FROM material_returns mr
                       JOIN material_return_items mri ON mr.id = mri.return_id
                       WHERE mr.lot_id = ? AND mri.material_id = m.id
                   ), 0) AS total_returned
            FROM materials m
            JOIN units u ON m.unit_id = u.id
            WHERE m.id IN (
                SELECT DISTINCT mii.material_id
                FROM material_issues mi
                JOIN material_issue_items mii ON mi.id = mii.issue_id
                WHERE mi.lot_id = ?
            )
            ORDER BY m.name ASC";

    $stmt = $db->prepare($sql);
    $stmt->execute([$lotId, $lotId, $lotId]);
    $rawMaterials = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $materials = [];
    foreach ($rawMaterials as $mat) {
        $issued = (float)$mat['total_issued'];
        $returned = (float)$mat['total_returned'];
        $available = max(0.00, round($issued - $returned, 2));

        $materials[] = [
            'id' => (int)$mat['id'],
            'name' => $mat['name'],
            'code' => $mat['code'],
            'unit_code' => $mat['unit_code'],
            'cost_price' => (float)$mat['cost_price'],
            'total_issued' => $issued,
            'total_returned' => $returned,
            'available_return' => $available
        ];
    }

    json_response([
        'status' => 'success',
        'lot_id' => $lotId,
        'materials' => $materials
    ]);
}

if ($action === 'save_supplier' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = $_POST;
    if (empty($input)) {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $input = json_decode($raw, true) ?: [];
        }
    }

    $supplierId = (int)($input['supplier_id'] ?? 0);
    $name = trim((string)($input['name'] ?? ''));
    $code = strtoupper(trim((string)($input['code'] ?? '')));
    $contactPerson = trim((string)($input['contact_person'] ?? ''));
    $phone = trim((string)($input['phone'] ?? ''));
    $email = trim((string)($input['email'] ?? ''));
    $address = trim((string)($input['address'] ?? ''));
    $openingBalance = round((float)($input['opening_balance'] ?? 0.00), 2);
    $notes = trim((string)($input['notes'] ?? ''));

    if ($name === '') {
        json_response(['status' => 'error', 'message' => 'Please enter Supplier / Mill Name.'], 400);
    }

    // Prevent duplicate supplier name
    $dupName = $db->prepare("SELECT id, name FROM suppliers WHERE LOWER(TRIM(name)) = LOWER(?) AND id != ? LIMIT 1");
    $dupName->execute([$name, $supplierId]);
    if ($dupName->fetch()) {
        json_response(['status' => 'error', 'message' => "A supplier named '{$name}' already exists."], 400);
    }

    if ($code === '') {
        $baseCode = generate_doc_number('SUP-', 'suppliers', 'code');
        $code = ensure_unique_doc_number($db, 'suppliers', 'code', $baseCode);
    } else {
        $dupCode = $db->prepare("SELECT id FROM suppliers WHERE UPPER(TRIM(code)) = UPPER(?) AND id != ? LIMIT 1");
        $dupCode->execute([$code, $supplierId]);
        if ($dupCode->fetch()) {
            json_response(['status' => 'error', 'message' => "Supplier code '{$code}' is already in use."], 400);
        }
    }

    try {
        if ($supplierId > 0) {
            $oldStmt = $db->prepare("SELECT * FROM suppliers WHERE id = ?");
            $oldStmt->execute([$supplierId]);
            $oldRow = $oldStmt->fetch(PDO::FETCH_ASSOC);
            if (!$oldRow) {
                json_response(['status' => 'error', 'message' => 'Supplier not found.'], 404);
            }

            $oldOpening = round((float)$oldRow['opening_balance'], 2);
            $openingLocked = has_party_ledger_started($db, 'supplier', $supplierId);
            if ($openingLocked && abs($openingBalance - $oldOpening) > 0.009) {
                json_response(['status' => 'error', 'message' => 'Opening Balance is locked because this supplier already has ledger transactions.'], 400);
            }
            $finalOpening = $openingLocked ? $oldOpening : $openingBalance;

            $db->prepare("UPDATE suppliers SET code = ?, name = ?, contact_person = ?, phone = ?, email = ?, address = ?, opening_balance = ?, notes = ? WHERE id = ?")
               ->execute([
                   $code,
                   $name,
                   $contactPerson ?: null,
                   $phone ?: null,
                   $email ?: null,
                   $address ?: null,
                   $finalOpening,
                   $notes ?: null,
                   $supplierId
               ]);
            if (!$openingLocked) {
                sync_party_opening_balance($db, 'supplier', $supplierId, $finalOpening);
            }
            $openingBalance = $finalOpening;
            log_audit('UPDATE_SUPPLIER', 'suppliers', $supplierId, $oldRow, ['code' => $code, 'name' => $name, 'opening_balance' => $finalOpening]);
            $msg = "Supplier '{$name}' ({$code}) updated successfully!";
        } else {
            $db->prepare("INSERT INTO suppliers (code, name, contact_person, phone, email, address, opening_balance, notes, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)")
               ->execute([
                   $code,
                   $name,
                   $contactPerson ?: null,
                   $phone ?: null,
                   $email ?: null,
                   $address ?: null,
                   $openingBalance,
                   $notes ?: null
               ]);
            $supplierId = (int)$db->lastInsertId();
            log_audit('CREATE_SUPPLIER', 'suppliers', $supplierId, null, ['code' => $code, 'name' => $name, 'opening_balance' => $openingBalance]);
            $msg = "Supplier '{$name}' ({$code}) added successfully!";
        }

        json_response([
            'status' => 'success',
            'message' => $msg,
            'supplier' => [
                'id' => $supplierId,
                'code' => $code,
                'name' => $name,
                'contact_person' => $contactPerson,
                'phone' => $phone,
                'email' => $email,
                'address' => $address,
                'opening_balance' => $openingBalance,
                'notes' => $notes,
            ]
        ]);
    } catch (Throwable $e) {
        json_response(['status' => 'error', 'message' => 'Failed to save supplier: ' . $e->getMessage()], 500);
    }
}

json_response(['status' => 'error', 'message' => 'Unknown action'], 400);
