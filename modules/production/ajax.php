<?php
/**
 * Garment Manufacturing ERP - Production AJAX Endpoints
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

// =============================================================================
// SHARED HELPERS FOR FAST DESK RECONCILIATION, UPDATE & DELETE
// =============================================================================
if (!function_exists('recompute_fast_worker_balance')) {
    function recompute_fast_worker_balance(PDO $db, int $workerId): void {
        if ($workerId <= 0) return;
        $stmt = $db->prepare("SELECT opening_balance FROM workers WHERE id = ?");
        $stmt->execute([$workerId]);
        $balance = (float)$stmt->fetchColumn();

        $entriesStmt = $db->prepare("SELECT id, debit, credit FROM worker_ledger WHERE worker_id = ? ORDER BY transaction_date ASC, id ASC");
        $entriesStmt->execute([$workerId]);
        $rows = $entriesStmt->fetchAll(PDO::FETCH_ASSOC);

        $upStmt = $db->prepare("UPDATE worker_ledger SET running_balance = ? WHERE id = ?");
        foreach ($rows as $r) {
            $balance += ((float)$r['credit'] - (float)$r['debit']);
            $upStmt->execute([round($balance, 2), $r['id']]);
        }
    }
}

if (!function_exists('record_fast_defect_and_rework')) {
    /**
     * Insert production_rejections / production_rework rows while resolving valid
     * color_id and size_id (respecting NOT NULL FKs even on single-size or variantless lots).
     */
    function record_fast_defect_and_rework(
        PDO $db,
        int $entryId,
        int $lotId,
        int $opId,
        ?int $singleSizeId,
        int $rejQty,
        int $rewQty,
        string $rejReason,
        string $rewNotes
    ): void {
        if ($rejQty <= 0 && $rewQty <= 0) return;

        $vStmt = $db->prepare("SELECT color_id, size_id FROM lot_variants WHERE lot_id = ? ORDER BY id ASC LIMIT 1");
        $vStmt->execute([$lotId]);
        $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);

        $colorId = !empty($vRow['color_id']) ? (int)$vRow['color_id'] : null;
        $sizeId  = !empty($vRow['size_id']) ? (int)$vRow['size_id'] : ($singleSizeId ?: null);

        if (!$colorId) {
            $nullableC = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'production_rejections' AND COLUMN_NAME = 'color_id'")->fetchColumn();
            if ($nullableC !== 'YES') {
                $colorId = (int)$db->query("SELECT id FROM colors ORDER BY id ASC LIMIT 1")->fetchColumn() ?: null;
            }
        }
        if (!$sizeId) {
            $nullableS = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'production_rejections' AND COLUMN_NAME = 'size_id'")->fetchColumn();
            if ($nullableS !== 'YES') {
                $sizeId = (int)$db->query("SELECT id FROM sizes ORDER BY id ASC LIMIT 1")->fetchColumn() ?: null;
            }
        }

        if ($rejQty > 0) {
            $db->prepare("INSERT INTO production_rejections (production_entry_id, lot_id, operation_id, color_id, size_id, quantity, reason)
                          VALUES (?, ?, ?, ?, ?, ?, ?)")
               ->execute([$entryId, $lotId, $opId, $colorId, $sizeId, $rejQty, $rejReason]);
        }
        if ($rewQty > 0) {
            $db->prepare("INSERT INTO production_rework (production_entry_id, lot_id, operation_id, color_id, size_id, quantity, notes, status)
                          VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending')")
               ->execute([$entryId, $lotId, $opId, $colorId, $sizeId, $rewQty, $rewNotes]);
        }
    }
}

if (!function_exists('reconcile_downstream_stages')) {
    /**
     * When an upstream stage saves or updates defects/finalizes fewer good pieces than
     * a downstream stage had already submitted out-of-order, automatically trim the excess
     * pieces and wage from downstream entries & ledgers, and log the adjustment reason.
     */
    function reconcile_downstream_stages(PDO $db, int $lotId, int $sourceOpId, int $sourceEntryId, string $sourceEntryNum): array {
        $lotTotal = (int)$db->query("SELECT total_pieces FROM lots WHERE id = " . (int)$lotId)->fetchColumn();
        if ($lotTotal <= 0) return [];

        $stepsStmt = $db->prepare("SELECT lws.operation_id, lws.sequence, o.name AS op_name, o.code AS op_code, o.description AS op_desc, dep.name AS dept_name
                                   FROM lot_workflow_steps lws
                                   JOIN operations o ON lws.operation_id = o.id
                                   LEFT JOIN departments dep ON o.department_id = dep.id
                                   WHERE lws.lot_id = ?
                                   ORDER BY lws.sequence ASC, lws.id ASC");
        $stepsStmt->execute([$lotId]);
        $steps = $stepsStmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($steps)) return [];

        $statsStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) AS g, COALESCE(SUM(rejected_qty), 0) AS r FROM production_entries WHERE lot_id = ? AND operation_id = ?");

        $runningCap = $lotTotal;
        $sourceFound = false;
        $sourceOpName = '';
        $sourceGood = 0;
        $sourceRej = 0;
        $downstreamSteps = [];

        foreach ($steps as $st) {
            $stOpId = (int)$st['operation_id'];
            $statsStmt->execute([$lotId, $stOpId]);
            $sr = $statsStmt->fetch(PDO::FETCH_ASSOC);
            $sGood = (int)($sr['g'] ?? 0);
            $sRej = (int)($sr['r'] ?? 0);

            if (!$sourceFound) {
                if ($sGood + $sRej >= $runningCap && ($sGood > 0 || $sRej > 0)) {
                    $runningCap = min($runningCap, $sGood);
                } elseif ($sRej > 0) {
                    $runningCap = min($runningCap, max(0, $runningCap - $sRej));
                }
                if ($stOpId === $sourceOpId) {
                    $sourceFound = true;
                    $sourceOpName = $st['op_name'];
                    $sourceGood = $sGood;
                    $sourceRej = $sRej;
                }
            } else {
                $downstreamSteps[] = $st;
            }
        }

        if (!$sourceFound || empty($downstreamSteps)) return [];

        $adjustments = [];
        $updPe = $db->prepare("UPDATE production_entries SET good_qty = ?, qty_received = ?, total_minutes = ?, labour_amount = ?, notes = ? WHERE id = ?");
        $updWl = $db->prepare("UPDATE worker_ledger SET credit = ?, description = ? WHERE reference_type = 'PRODUCTION_ENTRY' AND reference_id = ?");
        $insAdj = $db->prepare("INSERT INTO production_adjustments
            (lot_id, source_entry_id, source_operation_id, target_entry_id, target_operation_id, worker_id,
             original_qty, adjusted_qty, qty_diff, original_labour, adjusted_labour, labour_diff, reason, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        foreach ($downstreamSteps as $ds) {
            $dsOpId = (int)$ds['operation_id'];
            $statsStmt->execute([$lotId, $dsOpId]);
            $dsStats = $statsStmt->fetch(PDO::FETCH_ASSOC);
            $dsGood = (int)($dsStats['g'] ?? 0);
            $dsRej = (int)($dsStats['r'] ?? 0);

            if ($dsGood > $runningCap) {
                $excess = $dsGood - $runningCap;
                $entStmt = $db->prepare("SELECT pe.*, w.worker_type FROM production_entries pe JOIN workers w ON pe.worker_id = w.id WHERE pe.lot_id = ? AND pe.operation_id = ? AND pe.good_qty > 0 ORDER BY pe.id DESC");
                $entStmt->execute([$lotId, $dsOpId]);
                $dsEntries = $entStmt->fetchAll(PDO::FETCH_ASSOC);

                $isDsCutting = (stripos($ds['op_code'] ?? '', 'KATAI') !== false || stripos($ds['op_name'], 'Cut') !== false || stripos($ds['op_name'], 'Katai') !== false || stripos($ds['dept_name'] ?? '', 'Cut') !== false || stripos($ds['op_desc'] ?? '', 'Cut') !== false);
                $isDsOperator = (!$isDsCutting && (stripos($ds['op_code'] ?? '', 'OPERATOR') !== false || stripos($ds['op_name'], 'Operator') !== false || stripos($ds['op_name'], 'Knitt') !== false));
                $isDsPalayPress = (!$isDsCutting && !$isDsOperator && (stripos($ds['op_code'] ?? '', 'PPRESS') !== false || stripos($ds['op_name'], 'Palay') !== false || stripos($ds['dept_name'] ?? '', 'Palay') !== false));

                $affectedWorkers = [];
                $totalCutInStage = 0;

                foreach ($dsEntries as $tEnt) {
                    if ($excess <= 0) break;
                    $oldQty = (int)$tEnt['good_qty'];
                    $cut = min($excess, $oldQty);
                    if ($cut <= 0) continue;

                    $newQty = $oldQty - $cut;
                    $oldLabour = (float)$tEnt['labour_amount'];
                    $wType = (string)($tEnt['worker_type'] ?? 'Piece Rate');
                    $isDaily = (stripos($wType, 'daily') !== false || stripos($wType, 'یومیہ') !== false);
                    $isMonthly = (stripos($wType, 'month') !== false || stripos($wType, 'ماہانہ') !== false || stripos($wType, 'salary') !== false);

                    if ($isDaily || $isMonthly) {
                        $newLabour = $newQty > 0 ? $oldLabour : 0.00;
                    } else {
                        $newLabour = $oldQty > 0 ? round(($oldLabour / $oldQty) * $newQty, 2) : 0.00;
                    }
                    $labourDiff = round($newLabour - $oldLabour, 2);

                    $reasonText = "Preceding stage ({$sourceOpName}) recorded {$sourceGood} good" . ($sourceRej > 0 ? " / {$sourceRej} defective" : "") . " pcs ({$sourceEntryNum}); {$ds['op_name']} auto-adjusted from {$oldQty} to {$newQty} pcs (-{$cut} pc).";
                    $newNote = trim(($tEnt['notes'] ?? '') . " [Adjusted -{$cut} pc: {$sourceOpName}]");
                    $newQtyRec = $newQty + (int)$tEnt['rejected_qty'] + (int)$tEnt['rework_qty'];
                    $newMins = round($newQty * (float)$tEnt['minutes_per_piece'], 2);

                    $updPe->execute([$newQty, $newQtyRec, $newMins, $newLabour, $newNote, (int)$tEnt['id']]);

                    // Sync worker ledger
                    $wlCheck = $db->prepare("SELECT id, description FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND reference_id = ?");
                    $wlCheck->execute([(int)$tEnt['id']]);
                    if ($wlRow = $wlCheck->fetch(PDO::FETCH_ASSOC)) {
                        $newWlDesc = trim($wlRow['description'] . " [Auto-adjusted -{$cut} pc due to {$sourceOpName}]");
                        $updWl->execute([$newLabour, $newWlDesc, (int)$tEnt['id']]);
                        $affectedWorkers[(int)$tEnt['worker_id']] = true;
                    }

                    // Sync element table if Cutting / Palay Press / Operator
                    if ($isDsCutting || $isDsOperator || $isDsPalayPress) {
                        $loeRows = $db->prepare("SELECT loe.*, pe.quantity, pe.multiplier FROM lot_operator_element_entries loe JOIN product_elements pe ON loe.element_id = pe.id WHERE loe.lot_id = ?");
                        $loeRows->execute([$lotId]);
                        foreach ($loeRows->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                            $mult = (float)($lr['quantity'] ?: $lr['multiplier'] ?: 1.0);
                            $elSub = (int)round($cut * $mult);
                            if ($isDsCutting) {
                                $newCut = max(0, (int)$lr['cut_pieces'] - $elSub);
                                $db->prepare("UPDATE lot_operator_element_entries SET cut_pieces = ? WHERE id = ?")->execute([$newCut, $lr['id']]);
                            } elseif ($isDsPalayPress) {
                                $newPP = max(0, (int)$lr['palay_press_pieces'] - $elSub);
                                $db->prepare("UPDATE lot_operator_element_entries SET palay_press_pieces = ? WHERE id = ?")->execute([$newPP, $lr['id']]);
                            } else {
                                $p1 = (int)$lr['operator1_pieces'];
                                $p2 = (int)$lr['operator2_pieces'];
                                if ($tEnt['shift'] === 'Night Shift') {
                                    $p2 = max(0, $p2 - $elSub);
                                } else {
                                    $p1 = max(0, $p1 - $elSub);
                                }
                                $newTot = min((int)$lr['required_pieces'], $p1 + $p2);
                                $db->prepare("UPDATE lot_operator_element_entries SET operator1_pieces = ?, operator2_pieces = ?, total_pieces = ? WHERE id = ?")->execute([$p1, $p2, $newTot, $lr['id']]);
                            }
                        }
                    }

                    $insAdj->execute([
                        $lotId, $sourceEntryId ?: null, $sourceOpId, (int)$tEnt['id'], $dsOpId, (int)$tEnt['worker_id'],
                        $oldQty, $newQty, -$cut, $oldLabour, $newLabour, $labourDiff, $reasonText, $_SESSION['user_id'] ?? null
                    ]);

                    $adjustments[] = [
                        'target_op_name' => $ds['op_name'],
                        'original_qty' => $oldQty,
                        'adjusted_qty' => $newQty,
                        'qty_diff' => -$cut,
                        'labour_diff' => $labourDiff,
                        'reason' => $reasonText,
                    ];

                    $excess -= $cut;
                    $totalCutInStage += $cut;
                }

                foreach (array_keys($affectedWorkers) as $awId) {
                    recompute_fast_worker_balance($db, (int)$awId);
                }

                $dsGood = max(0, $dsGood - $totalCutInStage);
                $newDsStatus = ($dsGood >= $lotTotal) ? 'Completed' : ($dsGood > 0 ? 'In Progress' : 'Pending');
                $db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = ?")
                   ->execute([$newDsStatus, $lotId, $dsOpId]);

                if (is_packing_operation($ds)) {
                    sync_lot_packing_inventory($db, $lotId, null, true, true);
                }
            }

            if ($dsGood + $dsRej >= $runningCap && ($dsGood > 0 || $dsRej > 0)) {
                $runningCap = min($runningCap, $dsGood);
            } elseif ($dsRej > 0) {
                $runningCap = min($runningCap, max(0, $runningCap - $dsRej));
            }
        }

        return $adjustments;
    }
}

if (!function_exists('get_downstream_stage_conflict')) {
    function get_downstream_stage_conflict(PDO $db, int $lotId, int $opId, int $proposedTotal): ?array {
        $seqStmt = $db->prepare("SELECT sequence FROM lot_workflow_steps WHERE lot_id = ? AND operation_id = ?");
        $seqStmt->execute([$lotId, $opId]);
        $currSeq = $seqStmt->fetchColumn();
        if ($currSeq === false) return null;

        $nextStmt = $db->prepare("SELECT lws.operation_id, o.name AS op_name, lws.sequence,
                                         (SELECT COALESCE(SUM(pe.good_qty), 0) FROM production_entries pe WHERE pe.lot_id = ? AND pe.operation_id = lws.operation_id) AS good_done
                                  FROM lot_workflow_steps lws
                                  JOIN operations o ON lws.operation_id = o.id
                                  WHERE lws.lot_id = ? AND lws.sequence > ?
                                  ORDER BY lws.sequence ASC");
        $nextStmt->execute([$lotId, $lotId, (float)$currSeq]);
        foreach ($nextStmt->fetchAll(PDO::FETCH_ASSOC) as $nx) {
            if ((int)$nx['good_done'] > $proposedTotal) {
                return ['op_name' => $nx['op_name'], 'good_done' => (int)$nx['good_done']];
            }
        }
        return null;
    }
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$db = get_db();

if ($action === 'get_lot_operations_and_variants') {
    $lotId = (int)($_GET['lot_id'] ?? 0);

    // Lot info with assigned operators
    $stmt = $db->prepare("SELECT l.*, p.name AS product_name, d.design_number, d.name AS design_name,
                                 w_day.name AS day_operator_name, w_day.code AS day_operator_code, w_day.rate_per_minute AS day_operator_min_rate,
                                 w_night.name AS night_operator_name, w_night.code AS night_operator_code, w_night.rate_per_minute AS night_operator_min_rate,
                                 sz.name AS single_size_name, sz.code AS single_size_code
                          FROM lots l 
                          JOIN products p ON l.product_id = p.id 
                          LEFT JOIN designs d ON l.design_id = d.id 
                          LEFT JOIN workers w_day ON l.operator_id = w_day.id
                          LEFT JOIN workers w_night ON l.night_operator_id = w_night.id
                          LEFT JOIN sizes sz ON l.single_size_id = sz.id
                          WHERE l.id = ? AND COALESCE(l.is_deleted, 0) = 0");
    $stmt->execute([$lotId]);
    $lot = $stmt->fetch();

    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Lot not found'], 404);
    }

    // Applicable operations and their sub-operations for this lot
    $opStmt = $db->prepare("SELECT o.id AS operation_id, 
                            COALESCE(lws.sequence, o.sequence) AS sequence,
                            COALESCE(lws.sequence, (COALESCE(p_op.sequence, 10) + (o.sequence / 100))) AS effective_seq,
                            o.name AS op_name, o.code AS op_code, o.description, o.default_rate, o.rate_unit, o.estimated_minutes,
                            o.parent_id, p_op.name AS parent_op_name, dep.name AS dept_name,
                            (SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = ? AND operation_id = o.id) AS good_done
                            FROM operations o
                            LEFT JOIN lot_workflow_steps lws ON lws.operation_id = o.id AND lws.lot_id = ?
                            LEFT JOIN operations p_op ON o.parent_id = p_op.id
                            LEFT JOIN departments dep ON COALESCE(o.department_id, p_op.department_id) = dep.id
                            WHERE (lws.lot_id = ? OR o.parent_id IN (SELECT operation_id FROM lot_workflow_steps WHERE lot_id = ?))
                              AND o.is_active = 1
                            ORDER BY effective_seq ASC, o.id ASC");
    $opStmt->execute([$lotId, $lotId, $lotId, $lotId]);
    $operations = $opStmt->fetchAll();

    // Lot variants
    $vStmt = $db->prepare("SELECT lv.*, c.name AS color_name, c.hex_code, s.name AS size_name, s.code AS size_code 
                           FROM lot_variants lv 
                           JOIN colors c ON lv.color_id = c.id 
                           JOIN sizes s ON lv.size_id = s.id 
                           WHERE lv.lot_id = ? 
                           ORDER BY c.name ASC, s.sort_order ASC");
    $vStmt->execute([$lotId]);
    $variants = $vStmt->fetchAll();

    // Distinct sizes for this lot
    $sStmt = $db->prepare("SELECT DISTINCT s.id, s.name, s.code, s.sort_order,
                                  (SELECT SUM(quantity) FROM lot_variants WHERE lot_id = ? AND size_id = s.id) AS planned_qty
                           FROM lot_variants lv
                           JOIN sizes s ON lv.size_id = s.id
                           WHERE lv.lot_id = ?
                           ORDER BY s.sort_order ASC, s.id ASC");
    $sStmt->execute([$lotId, $lotId]);
    $lotSizes = $sStmt->fetchAll();

    // Garment elements with operator & cutting progress for this lot
    $assignedWorkerId = (int)($_GET['worker_id'] ?? $lot['operator_id'] ?? 0);
    $elemStmt = $db->prepare("SELECT pe.id, pe.element_name, pe.quantity, pe.multiplier, pe.pieces_per_palla, pe.pallas_per_garment, pe.rate_per_palla, COALESCE(pe.default_sam_minutes, 0.00) AS default_sam_minutes,
                                     COALESCE(MAX(loe.required_pieces), (pe.quantity * l.total_pieces)) AS required_pieces,
                                     COALESCE(SUM(loe.operator1_pieces), 0) AS operator1_pieces,
                                     COALESCE(SUM(loe.operator2_pieces), 0) AS operator2_pieces,
                                     COALESCE(SUM(loe.total_pieces), 0) AS operator_total,
                                     COALESCE(SUM(loe.cut_pieces), 0) AS cut_pieces,
                                     wer.custom_sam_minutes AS worker_custom_sam,
                                     wer.custom_piece_rate AS worker_custom_rate
                              FROM product_elements pe
                              JOIN lots l ON pe.product_id = l.product_id
                              LEFT JOIN lot_operator_element_entries loe ON loe.element_id = pe.id AND loe.lot_id = l.id
                              LEFT JOIN worker_element_rates wer ON wer.element_id = pe.id AND wer.worker_id = ?
                              WHERE l.id = ?
                              GROUP BY pe.id, pe.element_name, pe.quantity, pe.multiplier, pe.pieces_per_palla, pe.pallas_per_garment, pe.rate_per_palla, pe.default_sam_minutes, pe.sort_order, l.total_pieces, wer.custom_sam_minutes, wer.custom_piece_rate
                              ORDER BY pe.sort_order ASC, pe.id ASC");
    $elemStmt->execute([$assignedWorkerId, $lotId]);
    $lotElements = $elemStmt->fetchAll();

    // Calculate maximum complete whole units ready from operator for cutting
    $maxWholeReadyToCut = null;
    foreach ($lotElements as $el) {
        $m = (float)($el['quantity'] ?: $el['multiplier'] ?: 1);
        if ($m <= 0) $m = 1.0;
        $avail = max(0, (int)$el['operator_total'] - (int)$el['cut_pieces']);
        $w = (int)floor($avail / $m);
        if ($maxWholeReadyToCut === null || $w < $maxWholeReadyToCut) {
            $maxWholeReadyToCut = $w;
        }
    }
    if ($maxWholeReadyToCut === null) {
        $opGoodStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries pe JOIN operations o ON pe.operation_id = o.id WHERE pe.lot_id = ? AND (o.name LIKE '%Operator%' OR o.name LIKE '%Knitt%')");
        $opGoodStmt->execute([$lotId]);
        $maxWholeReadyToCut = (int)$opGoodStmt->fetchColumn();
    }

    json_response([
        'status' => 'success',
        'lot' => $lot,
        'operations' => $operations,
        'variants' => $variants,
        'sizes' => $lotSizes,
        'elements' => $lotElements,
        'max_whole_ready_to_cut' => $maxWholeReadyToCut
    ]);
}

if ($action === 'get_worker_element_rates') {
    $workerId = (int)($_GET['worker_id'] ?? 0);
    $wStmt = $db->prepare("SELECT id, name, code, rate_per_minute FROM workers WHERE id = ?");
    $wStmt->execute([$workerId]);
    $worker = $wStmt->fetch();

    if (!$worker) {
        json_response(['status' => 'error', 'message' => 'Worker not found'], 404);
    }

    $rStmt = $db->prepare("SELECT element_id, custom_sam_minutes, custom_piece_rate FROM worker_element_rates WHERE worker_id = ?");
    $rStmt->execute([$workerId]);
    $rates = $rStmt->fetchAll();

    json_response([
        'status' => 'success',
        'worker' => $worker,
        'rates' => $rates
    ]);
}

if ($action === 'get_variant_stage_balance') {
    $lotId = (int)($_GET['lot_id'] ?? 0);
    $opId = (int)($_GET['operation_id'] ?? 0);
    $colorId = (int)($_GET['color_id'] ?? 0);
    $sizeId = (int)($_GET['size_id'] ?? 0);

    $allowanceData = get_lot_variant_stage_allowance($lotId, $opId);
    $vKey = $colorId . '_' . $sizeId;
    $vInfo = $allowanceData['variants'][$vKey] ?? null;

    $planned = $vInfo ? $vInfo['planned'] : 0;
    $allowable = $vInfo ? $vInfo['allowable'] : $planned;
    $goodDone = $vInfo ? $vInfo['current_done'] : 0;
    $rejectedDone = $vInfo ? $vInfo['current_rejected'] : 0;
    $reworkDone = $vInfo ? ($vInfo['current_rework'] ?? 0) : 0;
    $pending = max(0, $allowable - $goodDone);

    // Get default rate for operation
    $rStmt = $db->prepare("SELECT default_rate FROM operations WHERE id = ?");
    $rStmt->execute([$opId]);
    $defaultRate = (float)$rStmt->fetchColumn();

    json_response([
        'status' => 'success',
        'planned' => $planned,
        'allowable' => $allowable,
        'has_prev_color_stage' => $allowanceData['has_prev_color_stage'],
        'prev_operation_name' => $allowanceData['prev_operation_name'],
        'prev_rejected' => $vInfo['prev_stage_rejected'] ?? 0,
        'prev_rework' => $vInfo['prev_stage_rework'] ?? 0,
        'prev_unproduced' => $vInfo['prev_stage_unproduced'] ?? 0,
        'good_done' => $goodDone,
        'rejected_done' => $rejectedDone,
        'rework_done' => $reworkDone,
        'pending' => $pending,
        'default_rate' => $defaultRate
    ]);
}

if ($action === 'get_lot_stage_matrix') {
    $lotId = (int)($_GET['lot_id'] ?? 0);
    $opId = (int)($_GET['operation_id'] ?? 0);

    // Fetch lot
    $lotStmt = $db->prepare("SELECT id, lot_number, total_pieces FROM lots WHERE id = ?");
    $lotStmt->execute([$lotId]);
    $lot = $lotStmt->fetch();
    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Lot not found'], 404);
    }

    // Get strict stage-to-stage workflow allowances
    $allowanceData = get_lot_variant_stage_allowance($lotId, $opId);
    $variantAllowances = $allowanceData['variants'];

    // Fetch all variants with completed good, rejected & rework qty for this operation
    $sql = "SELECT lv.color_id, lv.size_id, lv.quantity AS planned,
                   c.name AS color_name, COALESCE(c.color_code, c.name) AS color_code, c.hex_code,
                   s.name AS size_name, s.code AS size_code, s.sort_order,
                   COALESCE((
                       SELECT SUM(good_qty) FROM production_entries 
                       WHERE lot_id = lv.lot_id AND operation_id = ? AND color_id = lv.color_id AND size_id = lv.size_id
                   ), 0) AS good_done,
                   COALESCE((
                       SELECT SUM(rejected_qty) FROM production_entries 
                       WHERE lot_id = lv.lot_id AND operation_id = ? AND color_id = lv.color_id AND size_id = lv.size_id
                   ), 0) AS rejected_done,
                   COALESCE((
                       SELECT SUM(rework_qty) FROM production_entries 
                       WHERE lot_id = lv.lot_id AND operation_id = ? AND color_id = lv.color_id AND size_id = lv.size_id
                   ), 0) AS rework_done
            FROM lot_variants lv
            JOIN colors c ON lv.color_id = c.id
            JOIN sizes s ON lv.size_id = s.id
            WHERE lv.lot_id = ?
            ORDER BY c.name ASC, s.sort_order ASC";
    $stmt = $db->prepare($sql);
    $stmt->execute([$opId, $opId, $opId, $lotId]);
    $rawVariants = $stmt->fetchAll();

    $colors = [];
    $sizes = [];
    $grid = [];
    $totalPlanned = 0;
    $totalAllowable = 0;
    $totalDone = 0;
    $totalPending = 0;
    $totalPrevRejected = 0;
    $totalPrevRework = 0;
    $totalPrevUnproduced = 0;
    $totalCurRejected = 0;
    $totalCurRework = 0;

    foreach ($rawVariants as $v) {
        $cId = (int)$v['color_id'];
        $sId = (int)$v['size_id'];
        $k = $cId . '_' . $sId;
        $vInfo = $variantAllowances[$k] ?? null;

        $planned = (int)$v['planned'];
        $allowable = $vInfo ? $vInfo['allowable'] : $planned;
        $goodDone = (int)$v['good_done'];
        $rejDone = (int)$v['rejected_done'];
        $rewDone = (int)$v['rework_done'];
        $pending = max(0, $allowable - $goodDone);
        $prevRejected = $vInfo ? (int)$vInfo['prev_stage_rejected'] : 0;
        $prevRework = $vInfo ? (int)($vInfo['prev_stage_rework'] ?? 0) : 0;
        $prevUnproduced = $vInfo ? (int)($vInfo['prev_stage_unproduced'] ?? 0) : 0;

        $totalPrevRejected += $prevRejected;
        $totalPrevRework += $prevRework;
        $totalPrevUnproduced += $prevUnproduced;
        $totalCurRejected += $rejDone;
        $totalCurRework += $rewDone;

        $colors[$cId] = [
            'id' => $cId,
            'name' => $v['color_name'],
            'color_code' => $v['color_code'],
            'hex_code' => $v['hex_code']
        ];

        $sizes[$sId] = [
            'id' => $sId,
            'name' => $v['size_name'],
            'code' => $v['size_code'],
            'sort_order' => (int)$v['sort_order']
        ];

        $grid[$cId][$sId] = [
            'planned' => $planned,
            'allowable' => $allowable,
            'has_prev_stage' => $allowanceData['has_prev_color_stage'],
            'prev_stage_name' => $allowanceData['prev_operation_name'],
            'prev_rejected' => $prevRejected,
            'prev_rework' => $prevRework,
            'prev_unproduced' => $prevUnproduced,
            'good_done' => $goodDone,
            'rejected_done' => $rejDone,
            'rework_done' => $rewDone,
            'pending' => $pending
        ];

        $totalPlanned += $planned;
        $totalAllowable += $allowable;
        $totalDone += $goodDone;
        $totalPending += $pending;
    }

    // Maximum whole sweaters ready from operator
    $maxWholeStmt = $db->prepare("SELECT pe.quantity, pe.multiplier,
                                         COALESCE(SUM(loe.total_pieces), 0) AS operator_total,
                                         COALESCE(SUM(loe.cut_pieces), 0) AS cut_pieces
                                  FROM product_elements pe
                                  JOIN lots l ON pe.product_id = l.product_id
                                  LEFT JOIN lot_operator_element_entries loe ON loe.element_id = pe.id AND loe.lot_id = l.id
                                  WHERE l.id = ?
                                  GROUP BY pe.id, pe.quantity, pe.multiplier");
    $maxWholeStmt->execute([$lotId]);
    $mElements = $maxWholeStmt->fetchAll();
    $maxWholeReadyToCut = null;
    foreach ($mElements as $mel) {
        $m = (float)($mel['quantity'] ?: $mel['multiplier'] ?: 1);
        if ($m <= 0) $m = 1.0;
        $avail = max(0, (int)$mel['operator_total'] - (int)$mel['cut_pieces']);
        $w = (int)floor($avail / $m);
        if ($maxWholeReadyToCut === null || $w < $maxWholeReadyToCut) {
            $maxWholeReadyToCut = $w;
        }
    }
    if ($maxWholeReadyToCut === null) {
        $maxWholeReadyToCut = $allowanceData['prev_stage_total_good'] ?? 0;
    }

    json_response([
        'status' => 'success',
        'lot' => $lot,
        'has_prev_color_stage' => $allowanceData['has_prev_color_stage'],
        'prev_operation_name' => $allowanceData['prev_operation_name'],
        'prev_stage_total_good' => $allowanceData['prev_stage_total_good'] ?? null,
        'max_whole_ready_to_cut' => $maxWholeReadyToCut,
        'total_prev_rejected' => $totalPrevRejected,
        'total_prev_rework' => $totalPrevRework,
        'total_prev_unproduced' => $totalPrevUnproduced,
        'colors' => array_values($colors),
        'sizes' => array_values($sizes),
        'grid' => $grid,
        'totals' => [
            'planned' => $totalPlanned,
            'allowable' => $totalAllowable,
            'good_done' => $totalDone,
            'rejected_done' => $totalCurRejected,
            'rework_done' => $totalCurRework,
            'pending' => $totalPending,
            'prev_rejected' => $totalPrevRejected,
            'prev_rework' => $totalPrevRework,
            'prev_unproduced' => $totalPrevUnproduced
        ]
    ]);
}

if ($action === 'get_operation_workers') {
    $opId = (int)($_GET['operation_id'] ?? 0);

    // Fetch operation details
    $opStmt = $db->prepare("SELECT id, name, code, description, parent_id, department_id, default_rate, rate_unit, estimated_minutes FROM operations WHERE id = ?");
    $opStmt->execute([$opId]);
    $operation = $opStmt->fetch();

    if (!$operation) {
        json_response(['status' => 'error', 'message' => 'Operation not found'], 404);
    }

    $parentDeptId = null;
    if ($operation['parent_id']) {
        $pStmt = $db->prepare("SELECT department_id FROM operations WHERE id = ?");
        $pStmt->execute([$operation['parent_id']]);
        $parentDeptId = $pStmt->fetchColumn();
    }
    $effectiveDeptId = $operation['department_id'] ?: $parentDeptId;
    $estMins = (float)($operation['estimated_minutes'] ?? 0.00);

    // Workers mapped via worker_operations OR via department
    $stmt = $db->prepare("SELECT w.id, w.name, w.code, w.worker_type, w.rate_basis, w.default_rate, w.default_rate AS piece_rate, w.rate_per_minute, dep.name AS department_name,
                          COALESCE(
                              (SELECT op_r.rate FROM operation_rates op_r WHERE op_r.operation_id = ? AND op_r.worker_id = w.id ORDER BY op_r.id DESC LIMIT 1),
                              NULLIF(w.default_rate, 0.00),
                              NULLIF(?, 0.00),
                              CASE 
                                  WHEN ? > 0 AND w.rate_per_minute > 0 THEN ROUND(? * w.rate_per_minute, 2)
                                  ELSE 0.00
                              END
                          ) AS effective_rate
                          FROM workers w
                          LEFT JOIN worker_operations wo ON wo.worker_id = w.id AND (wo.operation_id = ? OR wo.operation_id = ?)
                          LEFT JOIN departments dep ON w.department_id = dep.id
                          WHERE w.is_active = 1 
                            AND (wo.worker_id IS NOT NULL OR w.department_id = ? OR w.department_id = ?)
                          ORDER BY (wo.worker_id IS NOT NULL) DESC, w.name ASC");
    $stmt->execute([
        $opId,
        $operation['default_rate'],
        $estMins, $estMins,
        $opId, $operation['parent_id'] ?? 0,
        $operation['department_id'], $effectiveDeptId
    ]);
    $relatedWorkers = $stmt->fetchAll();

    // Fallback: If no workers match the operation or department, return all active workers
    if (empty($relatedWorkers)) {
        $allStmt = $db->prepare("SELECT w.id, w.name, w.code, w.worker_type, w.rate_basis, w.default_rate, w.default_rate AS piece_rate, w.rate_per_minute, dep.name AS department_name,
                                 COALESCE(
                                     (SELECT op_r.rate FROM operation_rates op_r WHERE op_r.operation_id = ? AND op_r.worker_id = w.id ORDER BY op_r.id DESC LIMIT 1),
                                     NULLIF(w.default_rate, 0.00),
                                     NULLIF(?, 0.00),
                                     CASE 
                                         WHEN ? > 0 AND w.rate_per_minute > 0 THEN ROUND(? * w.rate_per_minute, 2)
                                         ELSE 0.00
                                     END
                                 ) AS effective_rate
                                 FROM workers w
                                 LEFT JOIN departments dep ON w.department_id = dep.id
                                 WHERE w.is_active = 1
                                 ORDER BY w.name ASC");
        $allStmt->execute([
            $opId,
            $operation['default_rate'],
            $estMins, $estMins
        ]);
        $relatedWorkers = $allStmt->fetchAll();
    }

    json_response([
        'status' => 'success',
        'operation' => $operation,
        'workers' => $relatedWorkers
    ]);
}

if ($action === 'get_lot_recent_entries') {
    $lotId = (int)($_GET['lot_id'] ?? 0);
    if ($lotId <= 0) {
        json_response(['status' => 'error', 'message' => 'Invalid lot ID'], 400);
    }

    $lStmt = $db->prepare("SELECT id, lot_number FROM lots WHERE id = ?");
    $lStmt->execute([$lotId]);
    $lot = $lStmt->fetch();
    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Lot not found'], 404);
    }

    $entriesStmt = $db->prepare("SELECT pe.*, l.lot_number, o.name AS op_name, w.name AS worker_name, c.name AS color_name, s.name AS size_name 
                                 FROM production_entries pe 
                                 JOIN lots l ON pe.lot_id = l.id 
                                 JOIN operations o ON pe.operation_id = o.id 
                                 JOIN workers w ON pe.worker_id = w.id 
                                 LEFT JOIN colors c ON pe.color_id = c.id 
                                 LEFT JOIN sizes s ON pe.size_id = s.id 
                                 WHERE pe.lot_id = ?
                                 ORDER BY pe.id DESC LIMIT 15");
    $entriesStmt->execute([$lotId]);
    $entries = $entriesStmt->fetchAll();

    // Format fields for frontend display
    $formatted = [];
    foreach ($entries as $e) {
        $formatted[] = [
            'id' => (int)$e['id'],
            'entry_number' => $e['entry_number'] ?: ('PE-' . $e['id']),
            'lot_number' => $e['lot_number'],
            'op_name' => $e['op_name'],
            'color_name' => $e['color_name'],
            'size_name' => $e['size_name'],
            'worker_name' => $e['worker_name'],
            'entry_date' => format_date($e['entry_date']),
            'good_qty' => (int)$e['good_qty'],
            'rejected_qty' => (int)$e['rejected_qty'],
            'rework_qty' => (int)$e['rework_qty'],
            'labour_amount' => format_currency((float)$e['labour_amount'])
        ];
    }

    json_response([
        'status' => 'success',
        'lot' => $lot,
        'entries' => $formatted
    ]);
}

// =============================================================================
// FAST PRODUCTION DESK - GET WORKER ACTIVE LOTS & OPERATIONS
// =============================================================================
if (!function_exists('ensure_palay_press_column')) {
    function ensure_palay_press_column(PDO $db): void {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        $chk = $db->query("SHOW COLUMNS FROM lot_operator_element_entries LIKE 'palay_press_pieces'")->fetch();
        if (!$chk) {
            $db->exec("ALTER TABLE lot_operator_element_entries ADD COLUMN palay_press_pieces INT NOT NULL DEFAULT 0 AFTER cut_pieces");
        }
    }
}

if ($action === 'get_fast_sheet_data') {
    ensure_palay_press_column($db);
    $workerId = (int)($_GET['worker_id'] ?? 0);
    $operationFilter = (int)($_GET['operation_id'] ?? 0);
    $lotFilter = (int)($_GET['lot_id'] ?? 0);
    // Keep completed operations visible by default unless explicitly hidden via include_completed=0
    $includeCompleted = (!isset($_GET['include_completed']) || $_GET['include_completed'] !== '0');

    // 1. Worker Profile & Assigned Operations
    $worker = null;
    $assignedOpIds = [];
    if ($workerId > 0) {
        $wStmt = $db->prepare("SELECT w.*, dep.name AS department_name 
                               FROM workers w 
                               LEFT JOIN departments dep ON w.department_id = dep.id 
                               WHERE w.id = ?");
        $wStmt->execute([$workerId]);
        $worker = $wStmt->fetch();

        if ($worker) {
            // Direct assigned operations
            $woStmt = $db->prepare("SELECT operation_id FROM worker_operations WHERE worker_id = ?");
            $woStmt->execute([$workerId]);
            $assignedOpIds = $woStmt->fetchAll(PDO::FETCH_COLUMN);

            // Department operations fallback/supplement
            if (!empty($worker['department_id'])) {
                $deptOpsStmt = $db->prepare("SELECT id FROM operations WHERE department_id = ? AND is_active = 1");
                $deptOpsStmt->execute([$worker['department_id']]);
                $deptOpIds = $deptOpsStmt->fetchAll(PDO::FETCH_COLUMN);
                $assignedOpIds = array_values(array_unique(array_merge($assignedOpIds, $deptOpIds)));
            }
        }
    }

    // 2. Fetch all active workers for row worker changer + lookup by department / operation
    $allWorkers = $db->query("SELECT w.id, w.name, w.code, w.worker_type, w.rate_basis, w.department_id, dep.name AS department_name, w.default_rate, w.rate_per_minute 
                             FROM workers w 
                             LEFT JOIN departments dep ON w.department_id = dep.id 
                             WHERE w.is_active = 1 
                             ORDER BY w.name ASC")->fetchAll();

    $workersByDept = [];
    foreach ($allWorkers as $w) {
        if (!empty($w['department_id'])) {
            $workersByDept[(int)$w['department_id']][] = (int)$w['id'];
        }
    }

    $workerOpMap = [];
    foreach ($db->query("SELECT worker_id, operation_id FROM worker_operations")->fetchAll(PDO::FETCH_ASSOC) as $woRow) {
        $workerOpMap[(int)$woRow['operation_id']][] = (int)$woRow['worker_id'];
    }

    // 3. Fetch active operations for filter dropdown
    $allOps = $db->query("SELECT o.id, o.name, o.code, o.default_rate, o.estimated_minutes, o.department_id, o.parent_id,
                                 p_op.department_id AS parent_department_id, dep.name AS dept_name 
                         FROM operations o 
                         LEFT JOIN operations p_op ON o.parent_id = p_op.id
                         LEFT JOIN departments dep ON COALESCE(o.department_id, p_op.department_id) = dep.id 
                         WHERE o.is_active = 1 
                         ORDER BY o.sequence ASC, o.id ASC")->fetchAll();

    // 4. Query active lots with workflow steps
    $lotSql = "SELECT l.id AS lot_id, l.lot_number, l.lot_date, l.total_pieces, l.status AS lot_status,
                      l.shift_type, l.operator_id, l.night_operator_id,
                      l.has_anatomy_variants, l.anatomy_breakdown,
                      COALESCE(NULLIF(l.measurements_json, ''), d.measurements_json) AS lot_measurements_json,
                      l.product_id, p.name AS product_name, d.design_number, sz.name AS single_size_name
               FROM lots l
               JOIN products p ON l.product_id = p.id
               LEFT JOIN designs d ON l.design_id = d.id
               LEFT JOIN sizes sz ON l.single_size_id = sz.id
               WHERE COALESCE(l.is_deleted, 0) = 0 AND l.status NOT IN ('Closed', 'Cancelled', 'Delivered')";

    if ($lotFilter > 0) {
        $lotSql .= " AND l.id = " . (int)$lotFilter;
    }
    $lotSql .= " ORDER BY l.id DESC";

    $activeLots = $db->query($lotSql)->fetchAll();

    $sheetData = [];
    foreach ($activeLots as $l) {
        $lotId = (int)$l['lot_id'];
        $totPcs = (int)$l['total_pieces'];
        $lotMeas = !empty($l['lot_measurements_json']) ? (json_decode($l['lot_measurements_json'], true) ?: []) : [];
        $lotPlaMins = (float)($lotMeas['pla']['mins'] ?? 0.00);
        $elSamStmt = $db->prepare("SELECT COALESCE(SUM(default_sam_minutes * COALESCE(NULLIF(quantity, 0), NULLIF(multiplier, 0), 1)), 0) FROM product_elements WHERE product_id = ?");
        $elSamStmt->execute([$l['product_id']]);
        $lotElemSamMins = (float)$elSamStmt->fetchColumn();
        $lotDefaultSamMins = $lotElemSamMins > 0 ? round($lotElemSamMins, 2) : ($lotPlaMins > 0 ? round($lotPlaMins, 2) : 0.00);

        // Get operations for this lot
        $stepSql = "SELECT lws.sequence, o.id AS operation_id, o.name AS op_name, o.code AS op_code,
                           o.default_rate, o.estimated_minutes, o.department_id, o.parent_id,
                           p_op.department_id AS parent_department_id, dep.name AS dept_name, lws.status AS step_status
                    FROM lot_workflow_steps lws
                    JOIN operations o ON lws.operation_id = o.id
                    LEFT JOIN operations p_op ON o.parent_id = p_op.id
                    LEFT JOIN departments dep ON COALESCE(o.department_id, p_op.department_id) = dep.id
                    WHERE lws.lot_id = ?
                    ORDER BY lws.sequence ASC, o.id ASC";
        $stepStmt = $db->prepare($stepSql);
        $stepStmt->execute([$lotId]);
        $steps = $stepStmt->fetchAll();

        // If no workflow steps snapshot, fetch all operations
        if (empty($steps)) {
            $steps = $allOps;
        }

        // Pre-fetch all saved entries for this lot grouped by operation_id (for inline Edit support)
        $entriesByOp = [];
        $entStmt = $db->prepare("SELECT pe.id, pe.entry_number, pe.entry_date, pe.operation_id, pe.worker_id,
                                        w.name AS worker_name, w.code AS worker_code, pe.shift,
                                        pe.good_qty, pe.rejected_qty, pe.rework_qty, pe.rate, pe.labour_amount, pe.notes
                                 FROM production_entries pe
                                 JOIN workers w ON pe.worker_id = w.id
                                 WHERE pe.lot_id = ?
                                 ORDER BY pe.id ASC");
        $entStmt->execute([$lotId]);
        foreach ($entStmt->fetchAll(PDO::FETCH_ASSOC) as $erow) {
            $entriesByOp[(int)$erow['operation_id']][] = [
                'id' => (int)$erow['id'],
                'entry_number' => $erow['entry_number'],
                'entry_date' => $erow['entry_date'],
                'worker_id' => (int)$erow['worker_id'],
                'worker_name' => $erow['worker_name'],
                'worker_code' => $erow['worker_code'],
                'shift' => $erow['shift'],
                'good_qty' => (int)$erow['good_qty'],
                'rejected_qty' => (int)$erow['rejected_qty'],
                'rework_qty' => (int)$erow['rework_qty'],
                'rate' => (float)$erow['rate'],
                'labour_amount' => (float)$erow['labour_amount'],
                'notes' => $erow['notes'] ?? '',
            ];
        }

        $lotOpRows = [];
        foreach ($steps as $st) {
            $opId = (int)($st['operation_id'] ?? $st['id'] ?? 0);
            $opName = $st['op_name'] ?? $st['name'];
            $deptName = $st['dept_name'] ?? '';

            // Filter by operation if selected
            if ($operationFilter > 0 && $opId !== $operationFilter) {
                continue;
            }

            // Filter by worker's assigned operations if worker is selected and has assigned ops
            if ($workerId > 0 && !empty($assignedOpIds) && !in_array($opId, $assignedOpIds) && $operationFilter <= 0) {
                continue;
            }

            // Get progress
            $progStmt = $db->prepare("SELECT 
                COALESCE(SUM(good_qty), 0) AS good_done,
                COALESCE(SUM(CASE WHEN shift = 'Day Shift' THEN good_qty ELSE 0 END), 0) AS day_good_done,
                COALESCE(SUM(CASE WHEN shift = 'Night Shift' THEN good_qty ELSE 0 END), 0) AS night_good_done,
                COALESCE(SUM(rejected_qty), 0) AS rej_done,
                COALESCE(SUM(rework_qty), 0) AS rew_done
                FROM production_entries 
                WHERE lot_id = ? AND operation_id = ?");
            $progStmt->execute([$lotId, $opId]);
            $prog = $progStmt->fetch();

            $goodDone = (int)$prog['good_done'];
            $dayGoodDone = (int)$prog['day_good_done'];
            $nightGoodDone = (int)$prog['night_good_done'];
            $rejDone = (int)$prog['rej_done'];
            $rewDone = (int)$prog['rew_done'];
            $pendingBal = max(0, $totPcs - ($goodDone + $rejDone));

            // Skip completed rows if includeCompleted is false
            if (!$includeCompleted && $pendingBal <= 0) {
                continue;
            }

            // Calculate effective rate for this worker and operation
            $effRate = 0.00;
            if ($workerId > 0) {
                $opRStmt = $db->prepare("SELECT rate FROM operation_rates WHERE operation_id = ? AND worker_id = ? ORDER BY id DESC LIMIT 1");
                $opRStmt->execute([$opId, $workerId]);
                $custRate = $opRStmt->fetchColumn();
                $wIsMinType = (stripos((string)($worker['worker_type'] ?? ''), 'minute') !== false);
                if ($custRate !== false && $custRate !== null) {
                    $effRate = (float)$custRate;
                } elseif ($wIsMinType && !empty($worker['rate_per_minute']) && (float)$worker['rate_per_minute'] > 0) {
                    $effRate = (float)$worker['rate_per_minute'];
                } elseif (!empty($worker['default_rate']) && (float)$worker['default_rate'] > 0) {
                    $effRate = (float)$worker['default_rate'];
                } elseif (!empty($st['default_rate']) && (float)$st['default_rate'] > 0) {
                    $effRate = (float)$st['default_rate'];
                } elseif (!empty($worker['rate_per_minute']) && (float)$worker['rate_per_minute'] > 0) {
                    $effRate = (float)$worker['rate_per_minute'];
                }
            } else {
                $effRate = (float)($st['default_rate'] ?? 0.00);
            }

            // Compute Fast Desk capacity: allow out-of-order entries unless predecessor defects/finalization cap output
            $seqAllowance = get_fast_desk_stage_cap($lotId, $opId);
            $maxAvailable = $seqAllowance['max_available'];
            $isBlocked = $seqAllowance['is_blocked'];
            $suggestedQty = $seqAllowance['suggested_qty'];
            $pred = $seqAllowance['predecessor'];

            $opCode = $st['op_code'] ?? '';
            $isCuttingOp = (stripos($opCode, 'KATAI') !== false || stripos($opName, 'Cut') !== false || stripos($opName, 'Katai') !== false || stripos($deptName, 'Cut') !== false || stripos($deptName, 'Katai') !== false);
            $isOperatorOp = (!$isCuttingOp && (stripos($opCode, 'OPERATOR') !== false || stripos($opName, 'Operator') !== false || stripos($deptName, 'Operator') !== false || stripos($opName, 'Knitt') !== false));
            $isPalayPressOp = (!$isCuttingOp && !$isOperatorOp && (stripos($opCode, 'PPRESS') !== false || stripos($opName, 'Palay') !== false || stripos($deptName, 'Palay') !== false));
            // Show Element Breakdown ONLY for Operator Knitting and Palay Press (not Cutting or downstream stages)
            $showElementBreakdown = ($isOperatorOp || $isPalayPressOp);
            $elements = [];
            $hasPendingElements = false;
            if ($showElementBreakdown) {
                $elemStmt = $db->prepare("SELECT pe.id, pe.element_name, pe.quantity, pe.multiplier, pe.pieces_per_palla, pe.pallas_per_garment, pe.rate_per_palla, pe.default_sam_minutes,
                                                 MAX(loe.operator1_id) AS op1_id,
                                                 MAX(w1.name) AS op1_name,
                                                 MAX(loe.operator2_id) AS op2_id,
                                                 MAX(w2.name) AS op2_name,
                                                 COALESCE(SUM(loe.operator1_pieces), 0) AS op1_pieces,
                                                 COALESCE(SUM(loe.operator2_pieces), 0) AS op2_pieces,
                                                 COALESCE(SUM(loe.total_pieces), 0) AS op_pieces,
                                                 COALESCE(SUM(loe.cut_pieces), 0) AS cut_pieces,
                                                 COALESCE(SUM(loe.palay_press_pieces), 0) AS palay_press_pieces
                                          FROM product_elements pe
                                          LEFT JOIN lot_operator_element_entries loe ON loe.element_id = pe.id AND loe.lot_id = ?
                                          LEFT JOIN workers w1 ON loe.operator1_id = w1.id
                                          LEFT JOIN workers w2 ON loe.operator2_id = w2.id
                                          WHERE pe.product_id = ?
                                          GROUP BY pe.id, pe.element_name, pe.quantity, pe.multiplier, pe.pieces_per_palla, pe.pallas_per_garment, pe.rate_per_palla, pe.default_sam_minutes, pe.sort_order
                                          ORDER BY pe.sort_order ASC, pe.id ASC");
                $elemStmt->execute([$lotId, $l['product_id']]);
                $elemRows = $elemStmt->fetchAll();
                $lotAnatomyData = !empty($l['anatomy_breakdown']) ? (json_decode($l['anatomy_breakdown'], true) ?: []) : [];
                $lotHasAnatomy = !empty($l['has_anatomy_variants']) && !empty($lotAnatomyData);
                $calcReq = calculate_lot_element_requirements($elemRows, $totPcs, $lotHasAnatomy, $lotAnatomyData);
                $calcReqById = [];
                foreach ($calcReq['elements'] as $crEl) {
                    if (!empty($crEl['id'])) $calcReqById[(int)$crEl['id']] = (int)$crEl['batch_required'];
                }

                foreach ($elemRows as $er) {
                    $m = (float)($er['quantity'] ?: $er['multiplier'] ?: 1.0);
                    $erId = (int)$er['id'];
                    $reqPcs = $calcReqById[$erId] ?? (int)ceil($m * $totPcs);
                    $effMult = ($totPcs > 0 && $lotHasAnatomy) ? round($reqPcs / $totPcs, 4) : $m;
                    $donePcs = $isPalayPressOp ? (int)$er['palay_press_pieces'] : (int)$er['op_pieces'];
                    $elPending = max(0, $reqPcs - $donePcs);
                    if ($elPending > 0) $hasPendingElements = true;
                    $ppp = (float)$er['pieces_per_palla'] > 0 ? (float)$er['pieces_per_palla'] : 1.0;
                    $rpp = (float)$er['rate_per_palla'];
                    $elRate = ($rpp > 0 && $ppp > 0) ? round($rpp / $ppp, 2) : $effRate;

                    $elements[] = [
                        'id' => $erId,
                        'element_name' => $er['element_name'],
                        'multiplier' => $effMult,
                        'pieces_per_palla' => $ppp,
                        'pallas_per_garment' => (float)$er['pallas_per_garment'],
                        'rate_per_palla' => $rpp,
                        'default_sam_minutes' => (float)($er['default_sam_minutes'] ?? 0),
                        'element_rate' => $elRate,
                        'required_pieces' => $reqPcs,
                        'done_pieces' => $donePcs,
                        'op1_id' => !empty($er['op1_id']) ? (int)$er['op1_id'] : null,
                        'op1_name' => $er['op1_name'] ?? null,
                        'op2_id' => !empty($er['op2_id']) ? (int)$er['op2_id'] : null,
                        'op2_name' => $er['op2_name'] ?? null,
                        'op1_pieces' => $isOperatorOp ? (int)$er['op1_pieces'] : 0,
                        'op2_pieces' => $isOperatorOp ? (int)$er['op2_pieces'] : 0,
                        'pending_pieces' => $elPending,
                        'suggested_today' => min($elPending, (int)ceil($maxAvailable * $effMult))
                    ];
                }
            }

            $parentOpId = (int)($st['parent_id'] ?? 0);
            $effDeptId = (int)(($st['department_id'] ?? 0) ?: ($st['parent_department_id'] ?? 0));
            $allowedWorkerIds = array_merge(
                $workerOpMap[$opId] ?? [],
                $parentOpId > 0 ? ($workerOpMap[$parentOpId] ?? []) : [],
                $effDeptId > 0 ? ($workersByDept[$effDeptId] ?? []) : []
            );
            if ($isOperatorOp) {
                if (!empty($l['operator_id'])) $allowedWorkerIds[] = (int)$l['operator_id'];
                if (!empty($l['night_operator_id'])) $allowedWorkerIds[] = (int)$l['night_operator_id'];
            }
            $allowedWorkerIds = array_values(array_unique(array_map('intval', $allowedWorkerIds)));

            $lotOpRows[] = [
                'operation_id' => $opId,
                'op_name' => $opName,
                'op_code' => $st['op_code'] ?? '',
                'sequence' => (int)($st['sequence'] ?? 1),
                'dept_name' => $deptName,
                'required_qty' => $totPcs,
                'good_done' => $goodDone,
                'day_good_done' => $dayGoodDone,
                'night_good_done' => $nightGoodDone,
                'rejected_done' => $rejDone,
                'rework_done' => $rewDone,
                'pending_balance' => $pendingBal,
                'max_available' => $maxAvailable,
                'is_blocked' => $isBlocked,
                'suggested_qty' => $suggestedQty,
                'predecessor_op_id' => $pred ? (int)$pred['operation_id'] : null,
                'predecessor_op_name' => $pred ? $pred['op_name'] : null,
                'predecessor_sequence' => $pred ? (float)$pred['sequence'] : null,
                'predecessor_good_done' => $pred ? (int)$pred['good_done'] : $totPcs,
                'default_rate' => $effRate,
                'default_time_mins' => ($isOperatorOp && $lotDefaultSamMins > 0) ? $lotDefaultSamMins : (float)($st['estimated_minutes'] ?? 0.00),
                'estimated_minutes' => (float)($st['estimated_minutes'] ?? 0.00),
                'is_operator_op' => $isOperatorOp,
                'is_palay_press_op' => $isPalayPressOp,
                'is_cutting_op' => $isCuttingOp,
                'show_element_breakdown' => $showElementBreakdown,
                'has_pending_elements' => $hasPendingElements,
                'is_packing_op' => is_packing_operation($st),
                'is_operator_or_cutting' => $showElementBreakdown,
                'allowed_worker_ids' => $allowedWorkerIds,
                'elements' => $elements,
                'entries' => $entriesByOp[$opId] ?? []
            ];
        }

        if (!empty($lotOpRows)) {
            $sheetData[] = [
                'lot_id' => $lotId,
                'lot_number' => $l['lot_number'],
                'lot_date' => $l['lot_date'],
                'total_pieces' => $totPcs,
                'lot_status' => $l['lot_status'],
                'shift_type' => $l['shift_type'] ?: 'Single Shift',
                'operator_id' => $l['operator_id'] ? (int)$l['operator_id'] : null,
                'night_operator_id' => $l['night_operator_id'] ? (int)$l['night_operator_id'] : null,
                'product_id' => (int)$l['product_id'],
                'product_name' => $l['product_name'],
                'design_number' => $l['design_number'],
                'single_size_name' => $l['single_size_name'],
                'operations' => $lotOpRows
            ];
        }
    }

    json_response([
        'status' => 'success',
        'worker' => $worker,
        'assigned_operation_ids' => $assignedOpIds,
        'all_workers' => $allWorkers,
        'all_operations' => $allOps,
        'sheet' => $sheetData,
        'total_rows' => array_sum(array_map(fn($lt) => count($lt['operations']), $sheetData))
    ]);
}

// =============================================================================
// FAST PRODUCTION DESK - ROW-WISE REAL-TIME ENTRY SAVE (SINGLE & DOUBLE SHIFT)
// =============================================================================
if ($action === 'save_fast_row_entry') {
    // Read POST or JSON body
    $input = $_POST;
    if (empty($input)) {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $input = json_decode($raw, true) ?: [];
        }
    }

    $lotId = (int)($input['lot_id'] ?? 0);
    $operationId = (int)($input['operation_id'] ?? 0);
    $entryDate = trim($input['entry_date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
        $entryDate = date('Y-m-d');
    }

    $rawShift = trim($input['shift'] ?? 'Day Shift');
    if (in_array($rawShift, ['Double Shift', 'Both', 'Day + Night', 'Day & Night'], true)) {
        $isCombinedDouble = true;
    } else {
        $isCombinedDouble = false;
        if ($rawShift === 'Single Shift') {
            $rawShift = 'General';
        } elseif (!in_array($rawShift, ['Day Shift', 'Night Shift', 'General'], true)) {
            $rawShift = 'Day Shift';
        }
    }

    $dayWorkerId = (int)($input['worker_id'] ?? 0);
    $nightWorkerId = (int)($input['night_worker_id'] ?? 0);
    $dayGoodQty = max(0, (int)($input['good_qty'] ?? 0));
    $nightGoodQty = $isCombinedDouble ? max(0, (int)($input['night_good_qty'] ?? 0)) : 0;
    $rejectedQty = max(0, (int)($input['rejected_qty'] ?? 0));
    $reworkQty = max(0, (int)($input['rework_qty'] ?? 0));
    $dayRate = (float)($input['rate'] ?? 0.00);
    $nightRate = isset($input['night_rate']) ? (float)$input['night_rate'] : $dayRate;
    $isMinuteMode = !empty($input['is_minute_mode']);
    $hasPostedTimeMins = isset($input['minutes_per_piece']) && $input['minutes_per_piece'] !== '';
    $postedTimeMins = $hasPostedTimeMins ? max(0.0, (float)$input['minutes_per_piece']) : null;
    $hasPostedNightTimeMins = isset($input['night_minutes_per_piece']) && $input['night_minutes_per_piece'] !== '';
    $postedNightTimeMins = $hasPostedNightTimeMins ? max(0.0, (float)$input['night_minutes_per_piece']) : $postedTimeMins;
    $postedDayMinRate = isset($input['worker_minute_rate']) ? max(0.0, (float)$input['worker_minute_rate']) : 0.0;
    $postedNightMinRate = isset($input['night_worker_minute_rate']) ? max(0.0, (float)$input['night_worker_minute_rate']) : $postedDayMinRate;
    $notes = trim($input['notes'] ?? 'Fast Desk Production Entry');

    $dayElements = $input['elements'] ?? [];
    if (is_string($dayElements)) {
        $dayElements = json_decode($dayElements, true) ?: [];
    }
    $nightElements = $input['night_elements'] ?? [];
    if (is_string($nightElements)) {
        $nightElements = json_decode($nightElements, true) ?: [];
    }
    $dayElementWorkers = $input['element_workers'] ?? [];
    if (is_string($dayElementWorkers)) {
        $dayElementWorkers = json_decode($dayElementWorkers, true) ?: [];
    }
    $nightElementWorkers = $input['night_element_workers'] ?? [];
    if (is_string($nightElementWorkers)) {
        $nightElementWorkers = json_decode($nightElementWorkers, true) ?: [];
    }
    $dayElementMinutes = $input['element_minutes'] ?? [];
    if (is_string($dayElementMinutes)) {
        $dayElementMinutes = json_decode($dayElementMinutes, true) ?: [];
    }
    $nightElementMinutes = $input['night_element_minutes'] ?? [];
    if (is_string($nightElementMinutes)) {
        $nightElementMinutes = json_decode($nightElementMinutes, true) ?: [];
    }

    $hasAnyElemQty = false;
    foreach ($dayElements as $elQtyCheck) {
        if ((int)$elQtyCheck > 0) { $hasAnyElemQty = true; break; }
    }
    if (!$hasAnyElemQty) {
        foreach ($nightElements as $elQtyCheck) {
            if ((int)$elQtyCheck > 0) { $hasAnyElemQty = true; break; }
        }
    }

    if ($dayWorkerId <= 0 && $hasAnyElemQty && is_array($dayElementWorkers)) {
        foreach ($dayElements as $elIdChk => $elQChk) {
            if ((int)$elQChk > 0 && !empty($dayElementWorkers[$elIdChk])) {
                $dayWorkerId = (int)$dayElementWorkers[$elIdChk];
                break;
            }
        }
    }
    if ($isCombinedDouble && $nightWorkerId <= 0 && $hasAnyElemQty && is_array($nightElementWorkers)) {
        foreach ($nightElements as $elIdChk => $elQChk) {
            if ((int)$elQChk > 0 && !empty($nightElementWorkers[$elIdChk])) {
                $nightWorkerId = (int)$nightElementWorkers[$elIdChk];
                break;
            }
        }
    }

    $totalGoodQty = $dayGoodQty + $nightGoodQty;

    // Basic Validations
    if ($lotId <= 0 || $operationId <= 0) {
        json_response(['status' => 'error', 'message' => 'Please select lot and operation (Missing required fields)'], 400);
    }

    if ($totalGoodQty <= 0 && $rejectedQty <= 0 && $reworkQty <= 0 && !$hasAnyElemQty) {
        json_response(['status' => 'error', 'message' => 'Please enter at least 1 piece'], 400);
    }

    if (!$isCombinedDouble && $dayWorkerId <= 0) {
        json_response(['status' => 'error', 'message' => 'Please select a worker (Missing required field)'], 400);
    }

    if ($isCombinedDouble) {
        if ($dayGoodQty > 0 && $dayWorkerId <= 0) {
            json_response(['status' => 'error', 'message' => 'Please select a Day Shift worker'], 400);
        }
        if ($nightGoodQty > 0 && $nightWorkerId <= 0) {
            json_response(['status' => 'error', 'message' => 'Please select a Night Shift worker'], 400);
        }
        if ($dayWorkerId <= 0 && $nightWorkerId <= 0) {
            json_response(['status' => 'error', 'message' => 'Please select at least one worker (Day or Night)'], 400);
        }
    }

    // Verify Lot
    $lotStmt = $db->prepare("SELECT l.*, p.name AS product_name, d.design_number 
                             FROM lots l 
                             JOIN products p ON l.product_id = p.id 
                             LEFT JOIN designs d ON l.design_id = d.id 
                             WHERE l.id = ? AND COALESCE(l.is_deleted, 0) = 0");
    $lotStmt->execute([$lotId]);
    $lot = $lotStmt->fetch();
    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Selected lot was not found'], 404);
    }

    // Verify Operation
    $opStmt = $db->prepare("SELECT o.*, dep.name AS dept_name FROM operations o LEFT JOIN departments dep ON o.department_id = dep.id WHERE o.id = ?");
    $opStmt->execute([$operationId]);
    $op = $opStmt->fetch();
    if (!$op) {
        json_response(['status' => 'error', 'message' => 'Selected operation was not found'], 404);
    }

    // Verify Workers
    $fetchWorker = function (int $wId) use ($db) {
        if ($wId <= 0) return null;
        $s = $db->prepare("SELECT * FROM workers WHERE id = ?");
        $s->execute([$wId]);
        return $s->fetch() ?: null;
    };

    $dayWorker = $fetchWorker($dayWorkerId);
    if ($dayWorkerId > 0 && !$dayWorker) {
        json_response(['status' => 'error', 'message' => 'Selected Day worker was not found'], 404);
    }
    $nightWorker = $isCombinedDouble ? $fetchWorker($nightWorkerId) : null;
    if ($isCombinedDouble && $nightWorkerId > 0 && !$nightWorker) {
        json_response(['status' => 'error', 'message' => 'Selected Night worker was not found'], 404);
    }

    // Validate Fast Desk Stage Capacity (allows out-of-order entry, enforces finalized/defect caps)
    $seqAllowance = get_fast_desk_stage_cap($lotId, $operationId);
    $currentGood = (int)$seqAllowance['current_good'];
    $currentRej = (int)($seqAllowance['current_rejected'] ?? 0);
    $pendingBalance = (int)$seqAllowance['pending_balance'];
    $maxAvailable = (int)$seqAllowance['max_available'];

    $totalSubmittedProcessed = $totalGoodQty + $rejectedQty;
    if ($totalSubmittedProcessed > $maxAvailable) {
        $pred = $seqAllowance['predecessor'];
        $effCap = (int)($seqAllowance['effective_cap'] ?? $lot['total_pieces']);
        if ($pred && $effCap < (int)$lot['total_pieces']) {
            $prevOpName = $pred['op_name'];
            json_response([
                'status' => 'error',
                'message' => "Preceding stage ($prevOpName / defects) capped usable pieces at $effCap (" . ($currentGood + $currentRej) . " already processed in {$op['name']}). Max allowed now: $maxAvailable pcs."
            ], 400);
        } else {
            json_response([
                'status' => 'error',
                'message' => "Good ($totalGoodQty) + Rejected ($rejectedQty) = $totalSubmittedProcessed cannot exceed remaining pending balance ($pendingBalance)!"
            ], 400);
        }
    }

    // Build shift work runs cleanly so single & double shift share one atomic code path
    $shiftRuns = [];
    $hasDayElemOnly = false;
    foreach ($dayElements as $qChk) { if ((int)$qChk > 0) { $hasDayElemOnly = true; break; } }
    $hasNightElemOnly = false;
    foreach ($nightElements as $qChk) { if ((int)$qChk > 0) { $hasNightElemOnly = true; break; } }

    if ($isCombinedDouble) {
        $assignDefectsToDay = ($dayWorkerId > 0 && ($dayGoodQty > 0 || $nightGoodQty === 0));
        if ($dayGoodQty > 0 || $hasDayElemOnly || ($assignDefectsToDay && ($rejectedQty > 0 || $reworkQty > 0))) {
            $shiftRuns[] = [
                'shift' => 'Day Shift',
                'worker_id' => $dayWorkerId,
                'worker' => $dayWorker,
                'good_qty' => $dayGoodQty,
                'rejected_qty' => $assignDefectsToDay ? $rejectedQty : 0,
                'rework_qty' => $assignDefectsToDay ? $reworkQty : 0,
                'rate' => $dayRate,
                'min_rate' => $postedDayMinRate,
                'time_mins' => $postedTimeMins,
                'elements' => $dayElements,
                'element_workers' => is_array($dayElementWorkers) ? $dayElementWorkers : [],
                'element_minutes' => is_array($dayElementMinutes) ? $dayElementMinutes : [],
            ];
        }
        if ($nightGoodQty > 0 || $hasNightElemOnly || (!$assignDefectsToDay && ($rejectedQty > 0 || $reworkQty > 0))) {
            $shiftRuns[] = [
                'shift' => 'Night Shift',
                'worker_id' => $nightWorkerId,
                'worker' => $nightWorker,
                'good_qty' => $nightGoodQty,
                'rejected_qty' => !$assignDefectsToDay ? $rejectedQty : 0,
                'rework_qty' => !$assignDefectsToDay ? $reworkQty : 0,
                'rate' => $nightRate,
                'min_rate' => $postedNightMinRate,
                'time_mins' => $postedNightTimeMins,
                'elements' => $nightElements,
                'element_workers' => is_array($nightElementWorkers) ? $nightElementWorkers : [],
                'element_minutes' => is_array($nightElementMinutes) ? $nightElementMinutes : [],
            ];
        }
    } else {
        $shiftRuns[] = [
            'shift' => $rawShift,
            'worker_id' => $dayWorkerId,
            'worker' => $dayWorker,
            'good_qty' => $dayGoodQty,
            'rejected_qty' => $rejectedQty,
            'rework_qty' => $reworkQty,
            'rate' => $dayRate,
            'min_rate' => $postedDayMinRate,
            'time_mins' => $postedTimeMins,
            'elements' => $dayElements,
            'element_workers' => is_array($dayElementWorkers) ? $dayElementWorkers : [],
            'element_minutes' => ($rawShift === 'Night Shift' && is_array($nightElementMinutes) && !empty($nightElementMinutes))
                ? $nightElementMinutes
                : (is_array($dayElementMinutes) ? $dayElementMinutes : []),
        ];
    }

    try {
        ensure_palay_press_column($db);
        ensure_production_adjustments_schema($db);
        $db->beginTransaction();

        // Cache product elements once for Palla rate computation & element sync
        $pElemsStmt = $db->prepare("SELECT * FROM product_elements WHERE product_id = ?");
        $pElemsStmt->execute([$lot['product_id']]);
        $prodElements = $pElemsStmt->fetchAll(PDO::FETCH_ASSOC);

        $estMins = (float)($op['estimated_minutes'] ?? 0.00);
        if ($postedTimeMins !== null) {
            $estMins = $postedTimeMins;
        } elseif ($estMins <= 0 && !empty($prodElements)) {
            $elSamTotal = 0.0;
            foreach ($prodElements as $pelSam) {
                $elSamTotal += (float)($pelSam['default_sam_minutes'] ?? 0) * (float)($pelSam['quantity'] ?: $pelSam['multiplier'] ?: 1.0);
            }
            if ($elSamTotal > 0) $estMins = round($elSamTotal, 2);
        }
        $isCutting = (stripos($op['code'] ?? '', 'KATAI') !== false || stripos($op['name'], 'Cut') !== false || stripos($op['name'], 'Katai') !== false || stripos($op['dept_name'] ?? '', 'Cut') !== false || stripos($op['description'] ?? '', 'Cut') !== false);
        $isOperator = (!$isCutting && (stripos($op['code'] ?? '', 'OPERATOR') !== false || stripos($op['name'], 'Operator') !== false || stripos($op['name'], 'Knitt') !== false));
        $isPalayPress = (!$isCutting && !$isOperator && (stripos($op['code'] ?? '', 'PPRESS') !== false || stripos($op['name'], 'Palay') !== false || stripos($op['dept_name'] ?? '', 'Palay') !== false));

        $entryNumbers = [];
        $lastInsertedEntryId = 0;
        $totalLabourAmount = 0.00;
        $shiftLabourMap = ['Day Shift' => 0.00, 'Night Shift' => 0.00];

        $insPe = $db->prepare("INSERT INTO production_entries 
            (entry_number, entry_date, lot_id, operation_id, worker_id, shift, color_id, size_id, 
             qty_received, good_qty, rejected_qty, rework_qty, rate, minutes_per_piece, worker_minute_rate, 
             total_minutes, labour_amount, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        $workerCacheById = [];
        $getCachedWorker = function (int $wId) use ($db, &$workerCacheById): ?array {
            if ($wId <= 0) return null;
            if (!array_key_exists($wId, $workerCacheById)) {
                $s = $db->prepare("SELECT * FROM workers WHERE id = ?");
                $s->execute([$wId]);
                $workerCacheById[$wId] = $s->fetch() ?: null;
            }
            return $workerCacheById[$wId];
        };

        $ledgerBalStmt = $db->prepare("SELECT COALESCE(
            (SELECT running_balance FROM worker_ledger WHERE worker_id = ? ORDER BY id DESC LIMIT 1), 
            (SELECT opening_balance FROM workers WHERE id = ?)
        )");
        $insLedgerStmt = $db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, debit, credit, running_balance, description, created_by)
                                       VALUES (?, ?, 'Labour', 'PRODUCTION_ENTRY', ?, ?, ?, 0.00, ?, ?, ?, ?)");

        foreach ($shiftRuns as $run) {
            $rWorker = $run['worker'];
            $rWorkerId = (int)$run['worker_id'];
            $rShift = $run['shift'];
            $rGood = (int)$run['good_qty'];
            $rRej = (int)$run['rejected_qty'];
            $rRew = (int)$run['rework_qty'];
            $rRate = (float)$run['rate'];
            $rMinRate = (float)($run['min_rate'] ?? 0);
            $rTimeMins = (isset($run['time_mins']) && $run['time_mins'] !== null) ? (float)$run['time_mins'] : $estMins;
            $rElems = $run['elements'];
            $rElWorkers = $run['element_workers'] ?? [];
            $rElMins = $run['element_minutes'] ?? [];

            $hasAnyRunElMins = false;
            if (is_array($rElMins)) {
                foreach ($rElMins as $mChk) {
                    if ((float)$mChk > 0) { $hasAnyRunElMins = true; break; }
                }
            }

            if ($rWorkerId > 0 && $rWorker) {
                $workerCacheById[$rWorkerId] = $rWorker;
            }

            // Detect whether different elements in this run are assigned to different workers (or element-only / per-element-minute save)
            $hasSplitElemWorkers = false;
            $hasRunElemQty = false;
            if (!$isCutting && !empty($rElems) && is_array($rElems) && !empty($prodElements)) {
                foreach ($prodElements as $pelCheck) {
                    $elIdChk = (int)$pelCheck['id'];
                    $elQtyChk = isset($rElems[$elIdChk])
                        ? max(0, (int)$rElems[$elIdChk])
                        : ($rGood > 0 ? (int)ceil($rGood * (float)($pelCheck['quantity'] ?: $pelCheck['multiplier'] ?: 1.0)) : 0);
                    if ($elQtyChk > 0) {
                        $hasRunElemQty = true;
                        $assignedElWId = !empty($rElWorkers[$elIdChk]) ? (int)$rElWorkers[$elIdChk] : $rWorkerId;
                        if ($assignedElWId > 0 && $rWorkerId > 0 && $assignedElWId !== $rWorkerId) {
                            $hasSplitElemWorkers = true;
                        }
                    }
                }
            }

            // Build worker wage buckets (single bucket when same worker handles all without per-element minutes; multi-bucket when elements split or per-element minutes given)
            $workerBuckets = [];
            if ($hasSplitElemWorkers || ($hasAnyRunElMins && $hasRunElemQty) || ($rGood === 0 && $hasRunElemQty)) {
                $elemCount = max(1, count($prodElements));
                $anyPallaConfigured = false;
                foreach ($prodElements as $pelTmp) {
                    if ((float)$pelTmp['rate_per_palla'] > 0 && (float)$pelTmp['pieces_per_palla'] > 0) {
                        $anyPallaConfigured = true;
                        break;
                    }
                }

                foreach ($prodElements as $pel) {
                    $elId = (int)$pel['id'];
                    $mult = (float)($pel['quantity'] ?: $pel['multiplier'] ?: 1.0);
                    $elQty = isset($rElems[$elId])
                        ? max(0, (int)$rElems[$elId])
                        : ($rGood > 0 ? (int)ceil($rGood * $mult) : 0);
                    if ($elQty <= 0) continue;

                    $bWId = (!empty($rElWorkers[$elId]) && (int)$rElWorkers[$elId] > 0) ? (int)$rElWorkers[$elId] : $rWorkerId;
                    $bWorker = $getCachedWorker($bWId);
                    if (!$bWorker) {
                        $bWId = $rWorkerId;
                        $bWorker = $rWorker;
                    }
                    if ($bWId <= 0 || !$bWorker) continue;

                    $wTypeB = (string)($bWorker['worker_type'] ?? 'Piece Rate');
                    $isDailyB = (stripos($wTypeB, 'daily') !== false || stripos($wTypeB, 'یومیہ') !== false);
                    $isMonthlyB = (stripos($wTypeB, 'month') !== false || stripos($wTypeB, 'ماہانہ') !== false || stripos($wTypeB, 'salary') !== false);
                    $isMinuteB = (stripos($wTypeB, 'minute') !== false) || ($isOperator && !$isDailyB && !$isMonthlyB && (stripos($wTypeB, 'piece') === false || (float)($bWorker['default_rate'] ?? 0) <= 0 || (string)($bWorker['rate_basis'] ?? '') === 'element_wise'));
                    $workerSavedMinR = (float)($bWorker['rate_per_minute'] ?? 0);
                    $bMinRateB = ($bWId === $rWorkerId && $rMinRate > 0)
                        ? $rMinRate
                        : ($workerSavedMinR > 0 ? $workerSavedMinR : ($rMinRate > 0 ? $rMinRate : 2.50));

                    $rpp = (float)$pel['rate_per_palla'];
                    $ppp = (float)$pel['pieces_per_palla'];
                    $elSamB = (float)($pel['default_sam_minutes'] ?? 0);
                    $postedElMint = (isset($rElMins[$elId]) && (float)$rElMins[$elId] > 0) ? (float)$rElMins[$elId] : 0.0;
                    $effElMint = $postedElMint > 0 ? $postedElMint : ($elSamB > 0 ? $elSamB : ($rTimeMins > 0 ? ($rTimeMins / $elemCount) : 0.0));
                    $elLab = 0.00;
                    $elTotalMins = 0.0;
                    if (!$isDailyB && !$isMonthlyB) {
                        if ($rpp > 0 && $ppp > 0) {
                            $elLab = round(($elQty / $ppp) * $rpp, 2);
                        } elseif ($isMinuteB || $postedElMint > 0) {
                            if ($effElMint > 0) {
                                $elTotalMins = round($elQty * $effElMint, 2);
                                $elLab = round($elQty * $effElMint * $bMinRateB, 2);
                            }
                        } else {
                            $bStageRate = ($bWId === $rWorkerId && $rRate > 0)
                                ? $rRate
                                : (((float)($bWorker['default_rate'] ?? 0) > 0) ? (float)$bWorker['default_rate'] : $rRate);
                            $elLab = round(($elQty / max(1.0, $mult)) * ($bStageRate / $elemCount), 2);
                        }
                    }

                    if (!isset($workerBuckets[$bWId])) {
                        $bucketRate = $isMinuteB
                            ? round(($postedElMint > 0 ? $postedElMint : $rTimeMins) * $bMinRateB, 2)
                            : (($bWId === $rWorkerId) ? $rRate : (((float)($bWorker['default_rate'] ?? 0) > 0) ? (float)$bWorker['default_rate'] : $rRate));
                        $workerBuckets[$bWId] = [
                            'worker' => $bWorker,
                            'labour' => 0.00,
                            'labels' => [],
                            'is_daily' => $isDailyB,
                            'is_monthly' => $isMonthlyB,
                            'is_minute' => $isMinuteB,
                            'min_rate' => $bMinRateB,
                            'time_mins' => $rTimeMins,
                            'total_minutes' => 0.0,
                            'good_qty' => ($bWId === $rWorkerId) ? $rGood : 0,
                            'rejected_qty' => ($bWId === $rWorkerId) ? $rRej : 0,
                            'rework_qty' => ($bWId === $rWorkerId) ? $rRew : 0,
                            'rate' => $bucketRate,
                        ];
                    }
                    $workerBuckets[$bWId]['labour'] += $elLab;
                    $workerBuckets[$bWId]['total_minutes'] += $elTotalMins;
                    $mintNote = ($postedElMint > 0) ? " @ {$postedElMint}m" : '';
                    $workerBuckets[$bWId]['labels'][] = "{$pel['element_name']} ({$elQty}{$mintNote})";
                }

                // Ensure primary worker bucket exists if main qty or defects were recorded
                if ($rWorkerId > 0 && ($rGood > 0 || $rRej > 0 || $rRew > 0) && !isset($workerBuckets[$rWorkerId])) {
                    $wTypeP = (string)($rWorker['worker_type'] ?? 'Piece Rate');
                    $workerBuckets[$rWorkerId] = [
                        'worker' => $rWorker,
                        'labour' => $anyPallaConfigured ? 0.00 : round($rGood * $rRate, 2),
                        'labels' => [],
                        'is_daily' => (stripos($wTypeP, 'daily') !== false || stripos($wTypeP, 'یومیہ') !== false),
                        'is_monthly' => (stripos($wTypeP, 'month') !== false || stripos($wTypeP, 'ماہانہ') !== false || stripos($wTypeP, 'salary') !== false),
                        'good_qty' => $rGood,
                        'rejected_qty' => $rRej,
                        'rework_qty' => $rRew,
                        'rate' => $rRate,
                    ];
                }

                // Apply daily wage rule for daily buckets
                foreach ($workerBuckets as $bWId => &$bRef) {
                    if ($bRef['is_daily']) {
                        $dwCheck = $db->prepare("SELECT id FROM worker_ledger WHERE worker_id = ? AND transaction_date = ? AND description LIKE '%Daily Wage%'");
                        $dwCheck->execute([$bWId, $entryDate]);
                        $bRef['labour'] = !$dwCheck->fetchColumn()
                            ? (($bRef['rate'] > 0) ? $bRef['rate'] : (float)($bRef['worker']['default_rate'] ?? 0.00))
                            : 0.00;
                    } elseif ($bRef['is_monthly']) {
                        $bRef['labour'] = 0.00;
                    } else {
                        $bRef['labour'] = round($bRef['labour'], 2);
                    }
                }
                unset($bRef);
            } else {
                // Standard single-worker run path (supports Minute Rate Time × Rate × Qty cleanly)
                $workerType = (string)($rWorker['worker_type'] ?? 'Piece Rate');
                $isDaily = (stripos($workerType, 'daily') !== false || stripos($workerType, 'یومیہ') !== false);
                $isMonthly = (stripos($workerType, 'month') !== false || stripos($workerType, 'ماہانہ') !== false || stripos($workerType, 'salary') !== false);
                $isMinuteRun = (stripos($workerType, 'minute') !== false)
                    || ($isOperator && !$isDaily && !$isMonthly && (stripos($workerType, 'piece') === false || (float)($rWorker['default_rate'] ?? 0) <= 0 || (string)($rWorker['rate_basis'] ?? '') === 'element_wise' || $isMinuteMode))
                    || ($isMinuteMode && !$isDaily && !$isMonthly && stripos($workerType, 'piece') === false);
                $runMinRate = $isMinuteRun
                    ? ($rMinRate > 0 ? $rMinRate : ((float)($rWorker['rate_per_minute'] ?? 0) > 0 ? (float)$rWorker['rate_per_minute'] : ($rRate > 0 ? $rRate : 2.50)))
                    : (float)($rWorker['rate_per_minute'] ?? 2.50);
                $effectiveSaveRate = $rRate;
                $labourAmount = 0.00;

                if ($isDaily) {
                    $dwCheck = $db->prepare("SELECT id FROM worker_ledger WHERE worker_id = ? AND transaction_date = ? AND description LIKE '%Daily Wage%'");
                    $dwCheck->execute([$rWorkerId, $entryDate]);
                    if (!$dwCheck->fetchColumn()) {
                        $labourAmount = ($rRate > 0) ? $rRate : (float)($rWorker['default_rate'] ?? 0.00);
                    }
                } elseif ($isMonthly) {
                    $labourAmount = 0.00;
                } elseif ($rGood > 0) {
                    if ($isMinuteRun) {
                        $effectiveSaveRate = ($rTimeMins > 0) ? round($rTimeMins * $runMinRate, 2) : $runMinRate;
                        $labourAmount = round($rGood * $rTimeMins * $runMinRate, 2);
                    } else {
                        $labourAmount = round($rGood * $rRate, 2);
                    }
                    if (!$isCutting && !empty($rElems) && is_array($rElems) && !empty($prodElements)) {
                        $hasPallaRates = false;
                        $elemLabourSum = 0.00;
                        foreach ($prodElements as $pel) {
                            $elId = (int)$pel['id'];
                            $rpp = (float)$pel['rate_per_palla'];
                            $ppp = (float)$pel['pieces_per_palla'];
                            if ($rpp > 0 && $ppp > 0) {
                                $hasPallaRates = true;
                                $elQty = isset($rElems[$elId]) ? (int)$rElems[$elId] : (int)ceil($rGood * (float)($pel['multiplier'] ?: 1.0));
                                $elemLabourSum += round(($elQty / $ppp) * $rpp, 2);
                            }
                        }
                        if ($hasPallaRates && $elemLabourSum > 0) {
                            $labourAmount = round($elemLabourSum, 2);
                        }
                    }
                }

                $workerBuckets[$rWorkerId] = [
                    'worker' => $rWorker,
                    'labour' => $labourAmount,
                    'labels' => [],
                    'is_daily' => $isDaily,
                    'is_monthly' => $isMonthly,
                    'is_minute' => $isMinuteRun,
                    'min_rate' => $runMinRate,
                    'time_mins' => $rTimeMins,
                    'good_qty' => $rGood,
                    'rejected_qty' => $rRej,
                    'rework_qty' => $rRew,
                    'rate' => $effectiveSaveRate,
                ];
            }

            foreach ($workerBuckets as $bWorkerId => $bData) {
                $bWorker = $bData['worker'];
                $bGood = (int)$bData['good_qty'];
                $bRej = (int)$bData['rejected_qty'];
                $bRew = (int)$bData['rework_qty'];
                $bRate = (float)$bData['rate'];
                $bLabour = (float)$bData['labour'];
                $bIsDaily = (bool)$bData['is_daily'];
                $bIsMinute = !empty($bData['is_minute']);
                $entryMins = isset($bData['time_mins']) ? (float)$bData['time_mins'] : $estMins;
                $bNotes = !empty($bData['labels'])
                    ? trim($notes . ' | Elements: ' . implode(', ', $bData['labels']))
                    : $notes;

                // 2. Insert Production Entry
                $baseDocNum = generate_doc_number('PE-', 'production_entries', 'entry_number');
                $entryNum = ensure_unique_doc_number($db, 'production_entries', 'entry_number', $baseDocNum);
                $minRate = isset($bData['min_rate']) ? (float)$bData['min_rate'] : (float)($bWorker['rate_per_minute'] ?? 2.50);
                $totalMins = (isset($bData['total_minutes']) && (float)$bData['total_minutes'] > 0)
                    ? round((float)$bData['total_minutes'], 2)
                    : round($bGood * $entryMins, 2);
                if ($totalMins > 0 && $bGood > 0 && isset($bData['total_minutes']) && (float)$bData['total_minutes'] > 0) {
                    $entryMins = round($totalMins / $bGood, 2);
                }
                $qtyReceived = $bGood + $bRej + $bRew;

                $insPe->execute([
                    $entryNum, $entryDate, $lotId, $operationId, $bWorkerId, $rShift,
                    $lot['single_size_id'] ?: null,
                    $qtyReceived, $bGood, $bRej, $bRew,
                    $bRate, $entryMins, $minRate, $totalMins, $bLabour,
                    $bNotes, $_SESSION['user_id'] ?? null
                ]);
                $entryId = (int)$db->lastInsertId();
                $lastInsertedEntryId = $entryId;
                $entryNumbers[] = $entryNum;

                // 3. Insert Rejections & Rework
                record_fast_defect_and_rework(
                    $db, $entryId, $lotId, $operationId,
                    !empty($lot['single_size_id']) ? (int)$lot['single_size_id'] : null,
                    $bRej, $bRew,
                    'Defective during fast production run',
                    'Requires rework during fast production run'
                );

                // 4. Worker Ledger Credit
                if ($bLabour > 0) {
                    $ledgerBalStmt->execute([$bWorkerId, $bWorkerId]);
                    $lastBal = (float)$ledgerBalStmt->fetchColumn();
                    $newBal = $lastBal + $bLabour;

                    if (!empty($bData['labels'])) {
                        $elDescText = implode(', ', $bData['labels']);
                        $ledgerDesc = "Work on Lot #{$lot['lot_number']} - {$op['name']} ($rShift Elements: $elDescText)";
                    } elseif ($bIsDaily) {
                        $ledgerDesc = "Daily shift on Lot #{$lot['lot_number']} - {$op['name']} ($bGood pcs @ Rs. " . number_format($bRate, 2) . "/day Daily Wage)";
                    } else {
                        $ledgerDesc = "Work on Lot #{$lot['lot_number']} - {$op['name']} ($rShift: $bGood pcs @ Rs. " . number_format($bRate, 2) . ")";
                    }

                    $insLedgerStmt->execute([
                        $bWorkerId, $entryDate, $entryId, $lotId, $operationId,
                        $bLabour, $newBal, $ledgerDesc, $_SESSION['user_id'] ?? null
                    ]);
                }

                $totalLabourAmount += $bLabour;
                if (isset($shiftLabourMap[$rShift])) {
                    $shiftLabourMap[$rShift] += $bLabour;
                }
            }
        }

        // 5. Update Workflow Step Status
        $newGoodTotal = $currentGood + $totalGoodQty;
        $newRejTotal = $currentRej + $rejectedQty;
        $stepStatus = (($newGoodTotal + $newRejTotal) >= (int)$lot['total_pieces']) ? 'Completed' : 'In Progress';
        $db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = ?")
           ->execute([$stepStatus, $lotId, $operationId]);

        // 6. Update Lot Status if in Draft
        if ($lot['status'] === 'Draft') {
            $db->prepare("UPDATE lots SET status = 'In Production' WHERE id = ?")->execute([$lotId]);
            $db->prepare("INSERT INTO lot_status_history (lot_id, old_status, new_status, remarks, changed_by) VALUES (?, 'Draft', 'In Production', 'Fast production entry submitted', ?)")
               ->execute([$lotId, $_SESSION['user_id'] ?? null]);
        }

        // 7. Elements Sync (Operator, Palay Press, or Cutting background tally — preserving per-element worker attribution & minutes)
        if ($isCutting || $isOperator || $isPalayPress) {
            ensure_palay_press_column($db);
            $saveLotAnatomyData = !empty($lot['anatomy_breakdown']) ? (json_decode($lot['anatomy_breakdown'], true) ?: []) : [];
            $saveLotHasAnatomy = !empty($lot['has_anatomy_variants']) && !empty($saveLotAnatomyData);
            $saveCalcReq = calculate_lot_element_requirements($prodElements, (int)$lot['total_pieces'], $saveLotHasAnatomy, $saveLotAnatomyData);
            $saveReqById = [];
            foreach ($saveCalcReq['elements'] as $crEl) {
                if (!empty($crEl['id'])) $saveReqById[(int)$crEl['id']] = (int)$crEl['batch_required'];
            }

            foreach ($prodElements as $pEl) {
                $elId = (int)$pEl['id'];
                $mult = (float)($pEl['quantity'] ?: $pEl['multiplier'] ?: 1.0);
                $reqPcs = $saveReqById[$elId] ?? (int)ceil($mult * (int)$lot['total_pieces']);

                if ($isCombinedDouble) {
                    $dayElPcs = ($dayGoodQty > 0 || isset($dayElements[$elId]))
                        ? (isset($dayElements[$elId]) ? max(0, (int)$dayElements[$elId]) : (int)ceil($dayGoodQty * $mult))
                        : 0;
                    $nightElPcs = ($nightGoodQty > 0 || isset($nightElements[$elId]))
                        ? (isset($nightElements[$elId]) ? max(0, (int)$nightElements[$elId]) : (int)ceil($nightGoodQty * $mult))
                        : 0;
                    $combinedElPcs = $dayElPcs + $nightElPcs;
                } else {
                    $singleElPcs = isset($dayElements[$elId]) ? max(0, (int)$dayElements[$elId]) : (int)ceil($dayGoodQty * $mult);
                    $dayElPcs = ($rawShift === 'Night Shift') ? 0 : $singleElPcs;
                    $nightElPcs = ($rawShift === 'Night Shift') ? $singleElPcs : 0;
                    $combinedElPcs = $singleElPcs;
                }

                if ($combinedElPcs <= 0) continue;

                $dayElMintVal = isset($dayElementMinutes[$elId]) ? max(0.0, (float)$dayElementMinutes[$elId]) : 0.0;
                $nightElMintVal = isset($nightElementMinutes[$elId]) ? max(0.0, (float)$nightElementMinutes[$elId]) : $dayElMintVal;
                $elMinsSpentInc = round(($dayElPcs * $dayElMintVal) + ($nightElPcs * $nightElMintVal), 2);

                $elDayWorkerId = (!empty($dayElementWorkers[$elId]) && (int)$dayElementWorkers[$elId] > 0)
                    ? (int)$dayElementWorkers[$elId]
                    : $dayWorkerId;
                $elNightFallback = $isCombinedDouble ? $nightWorkerId : $dayWorkerId;
                $elNightWorkerId = (!empty($nightElementWorkers[$elId]) && (int)$nightElementWorkers[$elId] > 0)
                    ? (int)$nightElementWorkers[$elId]
                    : ($rawShift === 'Night Shift' ? $elDayWorkerId : $elNightFallback);

                $chkEl = $db->prepare("SELECT * FROM lot_operator_element_entries WHERE lot_id = ? AND element_id = ?");
                $chkEl->execute([$lotId, $elId]);
                $existing = $chkEl->fetch();

                if ($existing) {
                    if ($isCutting) {
                        $newCut = min($reqPcs, (int)$existing['cut_pieces'] + $combinedElPcs);
                        $db->prepare("UPDATE lot_operator_element_entries SET cut_pieces = ?, entry_date = ? WHERE id = ?")
                           ->execute([$newCut, $entryDate, $existing['id']]);
                    } elseif ($isPalayPress) {
                        $newPalayPress = min($reqPcs, (int)$existing['palay_press_pieces'] + $combinedElPcs);
                        $op1Id = ($dayElPcs > 0 && $elDayWorkerId > 0) ? $elDayWorkerId : $existing['operator1_id'];
                        $db->prepare("UPDATE lot_operator_element_entries SET palay_press_pieces = ?, operator1_id = COALESCE(operator1_id, ?), entry_date = ? WHERE id = ?")
                           ->execute([$newPalayPress, $op1Id, $entryDate, $existing['id']]);
                    } else {
                        $p1 = (int)$existing['operator1_pieces'] + $dayElPcs;
                        $p2 = (int)$existing['operator2_pieces'] + $nightElPcs;
                        $op1Id = ($dayElPcs > 0 && $elDayWorkerId > 0) ? $elDayWorkerId : $existing['operator1_id'];
                        $op2Id = ($nightElPcs > 0 && $elNightWorkerId > 0) ? $elNightWorkerId : $existing['operator2_id'];
                        $newTot = min($reqPcs, $p1 + $p2);
                        $newMinsSpent = round((float)($existing['minutes_spent'] ?? 0) + $elMinsSpentInc, 2);
                        $db->prepare("UPDATE lot_operator_element_entries SET operator1_id = ?, operator1_pieces = ?, operator2_id = ?, operator2_pieces = ?, total_pieces = ?, minutes_spent = ?, entry_date = ? WHERE id = ?")
                           ->execute([$op1Id, $p1, $op2Id, $p2, $newTot, $newMinsSpent, $entryDate, $existing['id']]);
                    }
                } else {
                    if ($isCutting) {
                        $newCut = min($reqPcs, $combinedElPcs);
                        $db->prepare("INSERT INTO lot_operator_element_entries (lot_id, element_id, entry_date, required_pieces, cut_pieces, total_pieces, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                           ->execute([$lotId, $elId, $entryDate, $reqPcs, $newCut, $newCut, $_SESSION['user_id'] ?? null]);
                    } elseif ($isPalayPress) {
                        $newPalayPress = min($reqPcs, $combinedElPcs);
                        $op1 = ($dayElPcs > 0 && $elDayWorkerId > 0) ? $elDayWorkerId : null;
                        $db->prepare("INSERT INTO lot_operator_element_entries (lot_id, element_id, entry_date, operator1_id, required_pieces, palay_press_pieces, total_pieces, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                           ->execute([$lotId, $elId, $entryDate, $op1, $reqPcs, $newPalayPress, 0, $_SESSION['user_id'] ?? null]);
                    } else {
                        $op1 = ($dayElPcs > 0 && $elDayWorkerId > 0) ? $elDayWorkerId : null;
                        $op2 = ($nightElPcs > 0 && $elNightWorkerId > 0) ? $elNightWorkerId : null;
                        $newTot = min($reqPcs, $dayElPcs + $nightElPcs);
                        $db->prepare("INSERT INTO lot_operator_element_entries (lot_id, element_id, entry_date, operator1_id, operator1_pieces, operator2_id, operator2_pieces, total_pieces, required_pieces, minutes_spent, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                           ->execute([$lotId, $elId, $entryDate, $op1, $dayElPcs, $op2, $nightElPcs, $newTot, $reqPcs, $elMinsSpentInc, $_SESSION['user_id'] ?? null]);
                    }
                }
            }
        }

        // 8. Auto-reconcile any downstream stages that already recorded more pcs than this stage's finalized/defect cap
        $entryNumSummary = implode(' & ', $entryNumbers);
        $adjustmentsMade = reconcile_downstream_stages($db, $lotId, $operationId, $lastInsertedEntryId, $entryNumSummary);

        // 9. Sync Unified Workflow Packing -> finished_goods_stock & Ready Stock transition
        $isPackingOp = is_packing_operation($op);
        $packSync = null;
        $activeWarehouses = [];
        if ($isPackingOp) {
            $reqWhId = !empty($input['warehouse_id']) ? (int)$input['warehouse_id'] : null;
            $packSync = sync_lot_packing_inventory($db, $lotId, $reqWhId, true, false, $entryDate);
            $activeWarehouses = $db->query("SELECT id, code, name, location FROM warehouses WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        }

        $db->commit();

        $newPending = max(0, (int)$lot['total_pieces'] - ($newGoodTotal + $newRejTotal));
        $summaryMsg = $isCombinedDouble
            ? "Lot #{$lot['lot_number']} for {$op['name']} (Day: {$dayGoodQty} + Night: {$nightGoodQty} = {$totalGoodQty} pcs) saved!"
            : "Lot #{$lot['lot_number']} for {$op['name']} saved successfully! ($totalGoodQty pcs)";

        if ($isPackingOp && $packSync) {
            $summaryMsg .= " Stock moved to {$packSync['warehouse_name']} (Status: {$packSync['new_status']}).";
        }

        json_response([
            'status' => 'success',
            'message' => $summaryMsg,
            'lot_id' => $lotId,
            'lot_number' => $lot['lot_number'],
            'operation_id' => $operationId,
            'entry_number' => $entryNumSummary,
            'good_entered' => $totalGoodQty,
            'day_good' => $dayGoodQty,
            'night_good' => $nightGoodQty,
            'new_good_done' => $newGoodTotal,
            'new_pending' => $newPending,
            'total_pieces' => (int)$lot['total_pieces'],
            'labour_amount' => round($totalLabourAmount, 2),
            'day_labour' => round($shiftLabourMap['Day Shift'], 2),
            'night_labour' => round($shiftLabourMap['Night Shift'], 2),
            'labour_formatted' => format_currency($totalLabourAmount),
            'step_status' => $stepStatus,
            'adjustments_count' => count($adjustmentsMade),
            'is_packing_op' => $isPackingOp,
            'is_packing_complete' => ($isPackingOp && $packSync && $packSync['total_packed'] >= (int)$lot['total_pieces']),
            'total_packed' => $packSync ? $packSync['total_packed'] : 0,
            'lot_status' => $packSync ? $packSync['new_status'] : $lot['status'],
            'warehouse_id' => $packSync ? $packSync['warehouse_id'] : 0,
            'warehouse_name' => $packSync ? $packSync['warehouse_name'] : '',
            'warehouses' => $activeWarehouses,
        ]);

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        json_response(['status' => 'error', 'message' => 'Error saving entry: ' . $e->getMessage()], 500);
    }
}

// Helper functions recompute_fast_worker_balance, reconcile_downstream_stages,
// and get_downstream_stage_conflict are defined at the top of this file.

// =============================================================================
// FAST PRODUCTION DESK - UPDATE SAVED ENTRY
// =============================================================================
if ($action === 'update_fast_entry') {
    $input = $_POST;
    if (empty($input)) {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $input = json_decode($raw, true) ?: [];
        }
    }

    $entryId = (int)($input['entry_id'] ?? 0);
    if ($entryId <= 0) {
        json_response(['status' => 'error', 'message' => 'Invalid production entry ID'], 400);
    }

    $eStmt = $db->prepare("SELECT pe.*, l.lot_number, l.status AS lot_status, l.total_pieces AS lot_total_pieces, l.product_id,
                                  o.code AS op_code, o.name AS op_name, o.estimated_minutes, dep.name AS dept_name, o.description AS op_desc
                           FROM production_entries pe
                           JOIN lots l ON pe.lot_id = l.id
                           JOIN operations o ON pe.operation_id = o.id
                           LEFT JOIN departments dep ON o.department_id = dep.id
                           WHERE pe.id = ?");
    $eStmt->execute([$entryId]);
    $entry = $eStmt->fetch(PDO::FETCH_ASSOC);
    if (!$entry) {
        json_response(['status' => 'error', 'message' => 'Saved production entry not found'], 404);
    }

    if (in_array($entry['lot_status'], ['Closed', 'Cancelled', 'Delivered'], true)) {
        json_response(['status' => 'error', 'message' => "Lot #{$entry['lot_number']} is {$entry['lot_status']} and cannot be edited."], 400);
    }

    $lotId = (int)$entry['lot_id'];
    $opId = (int)$entry['operation_id'];
    $oldWorkerId = (int)$entry['worker_id'];
    $oldGoodQty = (int)$entry['good_qty'];
    $oldShift = (string)$entry['shift'];
    $lotTotalPcs = (int)$entry['lot_total_pieces'];

    $newWorkerId = (int)($input['worker_id'] ?? $oldWorkerId);
    $newDate = trim($input['entry_date'] ?? $entry['entry_date']);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate)) {
        $newDate = $entry['entry_date'];
    }
    $newShift = trim($input['shift'] ?? $oldShift);
    if ($newShift === 'Single Shift') $newShift = 'General';
    if (!in_array($newShift, ['Day Shift', 'Night Shift', 'General'], true)) {
        $newShift = $oldShift;
    }

    $newGoodQty = max(0, (int)($input['good_qty'] ?? $oldGoodQty));
    $newRejQty = max(0, (int)($input['rejected_qty'] ?? 0));
    $newRewQty = max(0, (int)($input['rework_qty'] ?? 0));
    $newRate = max(0.00, (float)($input['rate'] ?? $entry['rate']));

    $isElemOnlyEntry = ($oldGoodQty === 0 && (float)$entry['labour_amount'] > 0);
    if ($newWorkerId <= 0) {
        json_response(['status' => 'error', 'message' => 'Please select a valid worker'], 400);
    }
    if (!$isElemOnlyEntry && $newGoodQty <= 0 && $newRejQty <= 0 && $newRewQty <= 0) {
        json_response(['status' => 'error', 'message' => 'Please enter at least 1 piece'], 400);
    }

    $wStmt = $db->prepare("SELECT * FROM workers WHERE id = ?");
    $wStmt->execute([$newWorkerId]);
    $worker = $wStmt->fetch(PDO::FETCH_ASSOC);
    if (!$worker) {
        json_response(['status' => 'error', 'message' => 'Selected worker not found'], 404);
    }

    // Fast Desk capacity check (allows out-of-order entry unless upstream finalized/defects cap output)
    $otherStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) AS og, COALESCE(SUM(rejected_qty), 0) AS orj FROM production_entries WHERE lot_id = ? AND operation_id = ? AND id != ?");
    $otherStmt->execute([$lotId, $opId, $entryId]);
    $otherRow = $otherStmt->fetch(PDO::FETCH_ASSOC);
    $otherGood = (int)($otherRow['og'] ?? 0);
    $otherRej = (int)($otherRow['orj'] ?? 0);
    $proposedStageTotal = $otherGood + $newGoodQty;
    $proposedStageAccounted = $proposedStageTotal + $otherRej + $newRejQty;

    $seqAllowance = get_fast_desk_stage_cap($lotId, $opId);
    $pred = $seqAllowance['predecessor'];
    $maxStageAllowed = (int)($seqAllowance['effective_cap'] ?? $lotTotalPcs);

    if ($proposedStageAccounted > $maxStageAllowed) {
        $maxEntryAllowed = max(0, $maxStageAllowed - ($otherGood + $otherRej));
        $msg = ($pred && $maxStageAllowed < $lotTotalPcs)
            ? "Total processed for {$entry['op_name']} ({$proposedStageAccounted} pcs) cannot exceed preceding stage cap ({$pred['op_name']}: {$maxStageAllowed} pcs). Max allowed for this entry: {$maxEntryAllowed} pcs."
            : "Total processed for {$entry['op_name']} ({$proposedStageAccounted} pcs) cannot exceed Lot total ({$lotTotalPcs} pcs). Max allowed for this entry: {$maxEntryAllowed} pcs.";
        json_response(['status' => 'error', 'message' => $msg], 400);
    }

    if ($newRejQty === 0) {
        $conflict = get_downstream_stage_conflict($db, $lotId, $opId, $proposedStageTotal);
        if ($conflict) {
            json_response([
                'status' => 'error',
                'message' => "Downstream stage ({$conflict['op_name']}) already has {$conflict['good_done']} pcs completed. Cannot reduce {$entry['op_name']} below {$conflict['good_done']} pcs."
            ], 400);
        }
    }

    // Calculate new labour
    $workerType = (string)($worker['worker_type'] ?? 'Piece Rate');
    $isDaily = (stripos($workerType, 'daily') !== false || stripos($workerType, 'یومیہ') !== false);
    $isMonthly = (stripos($workerType, 'month') !== false || stripos($workerType, 'ماہانہ') !== false || stripos($workerType, 'salary') !== false);

    if ($isDaily) {
        $newLabour = ($newRate > 0) ? $newRate : (float)($worker['default_rate'] ?? 0.00);
    } elseif ($isMonthly) {
        $newLabour = 0.00;
    } elseif ($isElemOnlyEntry && $newGoodQty === 0) {
        $oldRateF = (float)$entry['rate'];
        $newLabour = ($oldRateF > 0 && abs($newRate - $oldRateF) > 0.001)
            ? round((float)$entry['labour_amount'] * ($newRate / $oldRateF), 2)
            : (float)$entry['labour_amount'];
    } else {
        // Preserve Palla-rate ratio if rate wasn't explicitly changed and previous labour was Palla-based
        $wasPallaBased = ($oldGoodQty > 0 && abs($newRate - (float)$entry['rate']) < 0.001 && abs((float)$entry['labour_amount'] - ($oldGoodQty * (float)$entry['rate'])) > 0.05);
        $newLabour = $wasPallaBased
            ? round(((float)$entry['labour_amount'] / $oldGoodQty) * $newGoodQty, 2)
            : round($newGoodQty * $newRate, 2);
    }

    $estMins = (float)($entry['estimated_minutes'] ?? 0.00);
    $newTotalMins = round($newGoodQty * $estMins, 2);

    try {
        ensure_palay_press_column($db);
        ensure_production_adjustments_schema($db);
        $db->beginTransaction();

        // 1. Update production_entries
        $db->prepare("UPDATE production_entries SET
            entry_date = ?, worker_id = ?, shift = ?, good_qty = ?, qty_received = ?,
            rejected_qty = ?, rework_qty = ?, rate = ?, total_minutes = ?, labour_amount = ?
            WHERE id = ?")
           ->execute([
               $newDate, $newWorkerId, $newShift, $newGoodQty, ($newGoodQty + $newRejQty + $newRewQty),
               $newRejQty, $newRewQty, $newRate, $newTotalMins, $newLabour, $entryId
           ]);

        // 2. Sync production_rejections & production_rework
        $db->prepare("DELETE FROM production_rejections WHERE production_entry_id = ?")->execute([$entryId]);
        $db->prepare("DELETE FROM production_rework WHERE production_entry_id = ?")->execute([$entryId]);
        $lotSingleSize = $db->query("SELECT single_size_id FROM lots WHERE id = " . (int)$lotId)->fetchColumn();
        record_fast_defect_and_rework(
            $db, $entryId, $lotId, $opId,
            $lotSingleSize ? (int)$lotSingleSize : null,
            $newRejQty, $newRewQty,
            'Updated defective qty via Fast Desk',
            'Updated rework qty via Fast Desk'
        );

        // 3. Sync worker_ledger & recompute balances
        $ledgerDesc = $isDaily
            ? "Daily shift on Lot #{$entry['lot_number']} - {$entry['op_name']} ($newGoodQty pcs @ Rs. " . number_format($newRate, 2) . "/day Daily Wage)"
            : "Work on Lot #{$entry['lot_number']} - {$entry['op_name']} ($newShift: $newGoodQty pcs @ Rs. " . number_format($newRate, 2) . ")";

        $wlStmt = $db->prepare("SELECT id FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND reference_id = ?");
        $wlStmt->execute([$entryId]);
        $wlId = $wlStmt->fetchColumn();

        if ($wlId) {
            if ($newLabour > 0) {
                $db->prepare("UPDATE worker_ledger SET worker_id = ?, transaction_date = ?, credit = ?, description = ? WHERE id = ?")
                   ->execute([$newWorkerId, $newDate, $newLabour, $ledgerDesc, $wlId]);
            } else {
                $db->prepare("DELETE FROM worker_ledger WHERE id = ?")->execute([$wlId]);
            }
        } elseif ($newLabour > 0) {
            $db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, debit, credit, running_balance, description, created_by)
                          VALUES (?, ?, 'Labour', 'PRODUCTION_ENTRY', ?, ?, ?, 0.00, ?, 0.00, ?, ?)")
               ->execute([$newWorkerId, $newDate, $entryId, $lotId, $opId, $newLabour, $ledgerDesc, $_SESSION['user_id'] ?? null]);
        }

        recompute_fast_worker_balance($db, $newWorkerId);
        if ($newWorkerId !== $oldWorkerId) {
            recompute_fast_worker_balance($db, $oldWorkerId);
        }

        // 4. Update lot_workflow_steps status
        $stepStatus = ($proposedStageAccounted >= $lotTotalPcs) ? 'Completed' : ($proposedStageAccounted > 0 ? 'In Progress' : 'Pending');
        $db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = ?")
           ->execute([$stepStatus, $lotId, $opId]);

        // 5. Sync lot_operator_element_entries if Cutting, Palay Press, or Operator
        $isCutting = (stripos($entry['op_name'], 'Cut') !== false || stripos($entry['op_name'], 'Katai') !== false || stripos($entry['dept_name'] ?? '', 'Cut') !== false || stripos($entry['op_desc'] ?? '', 'Cut') !== false);
        $isOperator = (!$isCutting && (stripos($entry['op_name'], 'Operator') !== false || stripos($entry['op_name'], 'Knitt') !== false));
        $isPalayPress = (!$isCutting && !$isOperator && (stripos($entry['op_name'], 'Palay') !== false || stripos($entry['dept_name'] ?? '', 'Palay') !== false));
        $deltaQty = $newGoodQty - $oldGoodQty;

        if (($isCutting || $isOperator || $isPalayPress) && ($deltaQty !== 0 || $oldShift !== $newShift || $newWorkerId !== $oldWorkerId)) {
            ensure_palay_press_column($db);
            $loeRows = $db->prepare("SELECT loe.*, pe.quantity, pe.multiplier FROM lot_operator_element_entries loe JOIN product_elements pe ON loe.element_id = pe.id WHERE loe.lot_id = ?");
            $loeRows->execute([$lotId]);
            foreach ($loeRows->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                $mult = (float)($lr['quantity'] ?: $lr['multiplier'] ?: 1.0);
                $reqPcs = (int)$lr['required_pieces'];

                if ($isCutting && $deltaQty !== 0) {
                    $elDelta = (int)round($deltaQty * $mult);
                    $newCut = max(0, min($reqPcs, (int)$lr['cut_pieces'] + $elDelta));
                    $db->prepare("UPDATE lot_operator_element_entries SET cut_pieces = ?, entry_date = ? WHERE id = ?")
                       ->execute([$newCut, $newDate, $lr['id']]);
                } elseif ($isPalayPress && $deltaQty !== 0) {
                    $elDelta = (int)round($deltaQty * $mult);
                    $newPP = max(0, min($reqPcs, (int)$lr['palay_press_pieces'] + $elDelta));
                    $db->prepare("UPDATE lot_operator_element_entries SET palay_press_pieces = ?, entry_date = ? WHERE id = ?")
                       ->execute([$newPP, $newDate, $lr['id']]);
                } elseif ($isOperator) {
                    $p1 = (int)$lr['operator1_pieces'];
                    $p2 = (int)$lr['operator2_pieces'];
                    $op1Id = $lr['operator1_id'] ? (int)$lr['operator1_id'] : null;
                    $op2Id = $lr['operator2_id'] ? (int)$lr['operator2_id'] : null;

                    if ($oldGoodQty === 0 && $newGoodQty === 0) {
                        if ($op1Id === $oldWorkerId && $oldShift !== 'Night Shift') {
                            $op1Id = $newWorkerId;
                        }
                        if ($op2Id === $oldWorkerId && ($oldShift === 'Night Shift' || $newShift === 'Night Shift')) {
                            $op2Id = $newWorkerId;
                        }
                    } else {
                        $oldEl = (int)round($oldGoodQty * $mult);
                        $newEl = (int)round($newGoodQty * $mult);

                        if ($oldShift === 'Night Shift') {
                            if ($op2Id === null || $op2Id === $oldWorkerId) {
                                $p2 = max(0, $p2 - $oldEl);
                            }
                        } else {
                            if ($op1Id === null || $op1Id === $oldWorkerId) {
                                $p1 = max(0, $p1 - $oldEl);
                            }
                        }

                        if ($newShift === 'Night Shift') {
                            if ($op2Id === null || $op2Id === $oldWorkerId || $op2Id === $newWorkerId) {
                                $p2 = min($reqPcs, $p2 + $newEl);
                                if ($newEl > 0) $op2Id = $newWorkerId;
                            }
                        } else {
                            if ($op1Id === null || $op1Id === $oldWorkerId || $op1Id === $newWorkerId) {
                                $p1 = min($reqPcs, $p1 + $newEl);
                                if ($newEl > 0) $op1Id = $newWorkerId;
                            }
                        }
                    }

                    $newTot = min($reqPcs, $p1 + $p2);
                    $db->prepare("UPDATE lot_operator_element_entries SET operator1_id = ?, operator1_pieces = ?, operator2_id = ?, operator2_pieces = ?, total_pieces = ?, entry_date = ? WHERE id = ?")
                       ->execute([$op1Id, $p1, $op2Id, $p2, $newTot, $newDate, $lr['id']]);
                }
            }
        }

        if ($newRejQty > 0) {
            reconcile_downstream_stages($db, $lotId, $opId, $entryId, $entry['entry_number']);
        }

        if (is_packing_operation($entry)) {
            sync_lot_packing_inventory($db, $lotId, null, true, true, $newDate);
        }

        log_audit('EDIT_PRODUCTION_ENTRY', 'production_entries', $entryId, $entry, [
            'good_qty' => $newGoodQty,
            'worker_id' => $newWorkerId,
            'shift' => $newShift,
            'labour_amount' => $newLabour,
        ]);

        $db->commit();

        json_response([
            'status' => 'success',
            'message' => "Entry #{$entry['entry_number']} updated! ({$newGoodQty} pcs)",
            'entry_id' => $entryId,
            'new_good_done' => $proposedStageTotal,
            'new_pending' => max(0, $lotTotalPcs - $proposedStageAccounted),
            'labour_amount' => $newLabour,
            'labour_formatted' => format_currency($newLabour),
            'step_status' => $stepStatus,
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        json_response(['status' => 'error', 'message' => 'Failed to update entry: ' . $e->getMessage()], 500);
    }
}

// =============================================================================
// FAST PRODUCTION DESK - DELETE / REVERSE SAVED ENTRY
// =============================================================================
if ($action === 'delete_fast_entry') {
    $input = $_POST;
    if (empty($input)) {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $input = json_decode($raw, true) ?: [];
        }
    }

    $entryId = (int)($input['entry_id'] ?? 0);
    if ($entryId <= 0) {
        json_response(['status' => 'error', 'message' => 'Invalid production entry ID'], 400);
    }

    $eStmt = $db->prepare("SELECT pe.*, l.lot_number, l.status AS lot_status, l.total_pieces AS lot_total_pieces,
                                  o.code AS op_code, o.name AS op_name, dep.name AS dept_name, o.description AS op_desc
                           FROM production_entries pe
                           JOIN lots l ON pe.lot_id = l.id
                           JOIN operations o ON pe.operation_id = o.id
                           LEFT JOIN departments dep ON o.department_id = dep.id
                           WHERE pe.id = ?");
    $eStmt->execute([$entryId]);
    $entry = $eStmt->fetch(PDO::FETCH_ASSOC);
    if (!$entry) {
        json_response(['status' => 'error', 'message' => 'Production entry not found'], 404);
    }

    if (in_array($entry['lot_status'], ['Closed', 'Cancelled', 'Delivered'], true)) {
        json_response(['status' => 'error', 'message' => "Lot #{$entry['lot_number']} is {$entry['lot_status']} and cannot be modified."], 400);
    }

    $lotId = (int)$entry['lot_id'];
    $opId = (int)$entry['operation_id'];
    $workerId = (int)$entry['worker_id'];
    $oldGoodQty = (int)$entry['good_qty'];
    $lotTotalPcs = (int)$entry['lot_total_pieces'];

    $otherGoodStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) AS rg, COALESCE(SUM(rejected_qty), 0) AS rr FROM production_entries WHERE lot_id = ? AND operation_id = ? AND id != ?");
    $otherGoodStmt->execute([$lotId, $opId, $entryId]);
    $remRow = $otherGoodStmt->fetch(PDO::FETCH_ASSOC);
    $remainingStageGood = (int)($remRow['rg'] ?? 0);
    $remainingStageRej = (int)($remRow['rr'] ?? 0);
    $remainingAccounted = $remainingStageGood + $remainingStageRej;

    $conflict = get_downstream_stage_conflict($db, $lotId, $opId, $remainingStageGood);
    if ($conflict) {
        json_response([
            'status' => 'error',
            'message' => "Cannot delete entry: downstream stage ({$conflict['op_name']}) already has {$conflict['good_done']} pcs recorded."
        ], 400);
    }

    try {
        ensure_palay_press_column($db);
        ensure_production_adjustments_schema($db);
        $db->beginTransaction();

        // 1. Subtract element contributions if Cutting, Palay Press, or Operator
        $isCutting = (stripos($entry['op_name'], 'Cut') !== false || stripos($entry['op_name'], 'Katai') !== false || stripos($entry['dept_name'] ?? '', 'Cut') !== false || stripos($entry['op_desc'] ?? '', 'Cut') !== false);
        $isOperator = (!$isCutting && (stripos($entry['op_name'], 'Operator') !== false || stripos($entry['op_name'], 'Knitt') !== false));
        $isPalayPress = (!$isCutting && !$isOperator && (stripos($entry['op_name'], 'Palay') !== false || stripos($entry['dept_name'] ?? '', 'Palay') !== false));

        if (($isCutting || $isOperator || $isPalayPress) && $oldGoodQty > 0) {
            ensure_palay_press_column($db);
            $loeRows = $db->prepare("SELECT loe.*, pe.quantity, pe.multiplier FROM lot_operator_element_entries loe JOIN product_elements pe ON loe.element_id = pe.id WHERE loe.lot_id = ?");
            $loeRows->execute([$lotId]);
            foreach ($loeRows->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                $mult = (float)($lr['quantity'] ?: $lr['multiplier'] ?: 1.0);
                $elSub = (int)round($oldGoodQty * $mult);
                if ($isCutting) {
                    $newCut = max(0, (int)$lr['cut_pieces'] - $elSub);
                    $db->prepare("UPDATE lot_operator_element_entries SET cut_pieces = ? WHERE id = ?")->execute([$newCut, $lr['id']]);
                } elseif ($isPalayPress) {
                    $newPP = max(0, (int)$lr['palay_press_pieces'] - $elSub);
                    $db->prepare("UPDATE lot_operator_element_entries SET palay_press_pieces = ? WHERE id = ?")->execute([$newPP, $lr['id']]);
                } else {
                    $p1 = (int)$lr['operator1_pieces'];
                    $p2 = (int)$lr['operator2_pieces'];
                    if ($entry['shift'] === 'Night Shift') {
                        $p2 = max(0, $p2 - $elSub);
                    } else {
                        $p1 = max(0, $p1 - $elSub);
                    }
                    $newTot = min((int)$lr['required_pieces'], $p1 + $p2);
                    $db->prepare("UPDATE lot_operator_element_entries SET operator1_pieces = ?, operator2_pieces = ?, total_pieces = ? WHERE id = ?")
                       ->execute([$p1, $p2, $newTot, $lr['id']]);
                }
            }
        }

        // 2. Delete rejections, rework, worker_ledger, and production_entries row
        $db->prepare("DELETE FROM production_rejections WHERE production_entry_id = ?")->execute([$entryId]);
        $db->prepare("DELETE FROM production_rework WHERE production_entry_id = ?")->execute([$entryId]);
        $db->prepare("DELETE FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND reference_id = ?")->execute([$entryId]);
        $db->prepare("DELETE FROM production_entries WHERE id = ?")->execute([$entryId]);

        recompute_fast_worker_balance($db, $workerId);

        // 3. Update workflow step status
        $stepStatus = ($remainingAccounted >= $lotTotalPcs) ? 'Completed' : ($remainingAccounted > 0 ? 'In Progress' : 'Pending');
        $db->prepare("UPDATE lot_workflow_steps SET status = ? WHERE lot_id = ? AND operation_id = ?")
           ->execute([$stepStatus, $lotId, $opId]);

        if (is_packing_operation($entry)) {
            sync_lot_packing_inventory($db, $lotId, null, true, true);
        }

        log_audit('DELETE_PRODUCTION_ENTRY', 'production_entries', $entryId, $entry, null);

        $db->commit();

        json_response([
            'status' => 'success',
            'message' => "Entry #{$entry['entry_number']} removed and {$oldGoodQty} pcs restored to Pending.",
            'new_good_done' => $remainingStageGood,
            'new_pending' => max(0, $lotTotalPcs - $remainingAccounted),
            'step_status' => $stepStatus,
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        json_response(['status' => 'error', 'message' => 'Failed to delete entry: ' . $e->getMessage()], 500);
    }
}

// =============================================================================
// FAST PRODUCTION DESK - REAL-TIME ELEMENT WORKER REASSIGNMENT & WAGE TRANSFER
// =============================================================================
if ($action === 'reassign_element_worker') {
    $input = $_POST;
    if (empty($input)) {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $input = json_decode($raw, true) ?: [];
        }
    }

    $lotId = (int)($input['lot_id'] ?? 0);
    $operationId = (int)($input['operation_id'] ?? 0);
    $elementId = (int)($input['element_id'] ?? 0);
    $slot = trim($input['slot'] ?? 'op1');
    if (!in_array($slot, ['op1', 'op2'], true)) {
        $slot = 'op1';
    }
    $newWorkerId = (int)($input['new_worker_id'] ?? 0);

    if ($lotId <= 0 || $operationId <= 0 || $elementId <= 0 || $newWorkerId <= 0) {
        json_response(['status' => 'error', 'message' => 'Missing required fields for element worker change'], 400);
    }

    $lotStmt = $db->prepare("SELECT id, lot_number, product_id, shift_type, status, single_size_id FROM lots WHERE id = ?");
    $lotStmt->execute([$lotId]);
    $lot = $lotStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Lot not found'], 404);
    }
    if (in_array($lot['status'], ['Closed', 'Cancelled', 'Delivered'], true)) {
        json_response(['status' => 'error', 'message' => "Lot #{$lot['lot_number']} is {$lot['status']} and cannot be changed."], 400);
    }

    $opStmt = $db->prepare("SELECT id, name, code, default_rate, estimated_minutes FROM operations WHERE id = ?");
    $opStmt->execute([$operationId]);
    $op = $opStmt->fetch(PDO::FETCH_ASSOC);
    if (!$op) {
        json_response(['status' => 'error', 'message' => 'Operation not found'], 404);
    }

    $wStmt = $db->prepare("SELECT * FROM workers WHERE id = ?");
    $wStmt->execute([$newWorkerId]);
    $newWorker = $wStmt->fetch(PDO::FETCH_ASSOC);
    if (!$newWorker) {
        json_response(['status' => 'error', 'message' => 'Selected worker not found'], 404);
    }

    $elStmt = $db->prepare("SELECT * FROM product_elements WHERE id = ? AND product_id = ?");
    $elStmt->execute([$elementId, (int)$lot['product_id']]);
    $pel = $elStmt->fetch(PDO::FETCH_ASSOC);
    if (!$pel) {
        json_response(['status' => 'error', 'message' => 'Product element not found'], 404);
    }

    $loeStmt = $db->prepare("SELECT * FROM lot_operator_element_entries WHERE lot_id = ? AND element_id = ?");
    $loeStmt->execute([$lotId, $elementId]);
    $loe = $loeStmt->fetch(PDO::FETCH_ASSOC);
    if (!$loe) {
        json_response(['status' => 'error', 'message' => 'No saved pieces recorded for this element yet'], 404);
    }

    $oldWorkerId = (int)(($slot === 'op2') ? ($loe['operator2_id'] ?? 0) : ($loe['operator1_id'] ?? 0));
    $pieces = (int)(($slot === 'op2') ? ($loe['operator2_pieces'] ?? 0) : ($loe['operator1_pieces'] ?? 0));
    if ($pieces <= 0 && (int)($loe['palay_press_pieces'] ?? 0) > 0) {
        $pieces = (int)$loe['palay_press_pieces'];
    }

    if ($oldWorkerId === $newWorkerId) {
        json_response([
            'status' => 'success',
            'message' => 'Worker unchanged',
            'transferred_amount' => 0.00,
            'transferred_formatted' => format_currency(0.00)
        ]);
    }

    // Determine monetary value for these element pieces
    $mult = (float)($pel['quantity'] ?: $pel['multiplier'] ?: 1.0);
    $ppp = (float)($pel['pieces_per_palla'] > 0 ? $pel['pieces_per_palla'] : 1.0);
    $rpp = (float)$pel['rate_per_palla'];
    $totalElemsCnt = max(1, (int)$db->query("SELECT COUNT(*) FROM product_elements WHERE product_id = " . (int)$lot['product_id'])->fetchColumn());

    $elWage = 0.00;
    if ($pieces > 0) {
        if ($rpp > 0 && $ppp > 0) {
            $elWage = round(($pieces / $ppp) * $rpp, 2);
        } else {
            $oldRate = 0.00;
            if ($oldWorkerId > 0) {
                $rQ = $db->prepare("SELECT rate FROM production_entries WHERE lot_id = ? AND operation_id = ? AND worker_id = ? AND rate > 0 ORDER BY id DESC LIMIT 1");
                $rQ->execute([$lotId, $operationId, $oldWorkerId]);
                $oldRate = (float)($rQ->fetchColumn() ?: 0);
            }
            $effRate = $oldRate > 0 ? $oldRate : ((float)($newWorker['default_rate'] ?? 0) > 0 ? (float)$newWorker['default_rate'] : (float)($op['default_rate'] ?? 0));
            $elWage = round(($pieces / max(1.0, $mult)) * ($effRate / $totalElemsCnt), 2);
        }
    }

    $shiftLabel = ($slot === 'op2') ? 'Night Shift' : ($lot['shift_type'] === 'Double Shift' ? 'Day Shift' : 'General');
    $elName = $pel['element_name'];
    $entryDate = $loe['entry_date'] ?: date('Y-m-d');

    try {
        ensure_palay_press_column($db);
        $db->beginTransaction();

        // 1. Update operator ID on lot_operator_element_entries
        if ($slot === 'op2') {
            $db->prepare("UPDATE lot_operator_element_entries SET operator2_id = ? WHERE id = ?")
               ->execute([$newWorkerId, (int)$loe['id']]);
        } else {
            $db->prepare("UPDATE lot_operator_element_entries SET operator1_id = ? WHERE id = ?")
               ->execute([$newWorkerId, (int)$loe['id']]);
        }

        $transferred = 0.00;
        if ($pieces > 0 && $elWage > 0) {
            // 2. Deduct wage from previous worker's production_entries & worker_ledger on this lot/op
            if ($oldWorkerId > 0) {
                $oldEntStmt = $db->prepare("SELECT * FROM production_entries WHERE lot_id = ? AND operation_id = ? AND worker_id = ? AND labour_amount > 0 ORDER BY (notes LIKE ?) DESC, (shift = ?) DESC, id DESC");
                $oldEntStmt->execute([$lotId, $operationId, $oldWorkerId, "%{$elName}%", $shiftLabel]);
                $remainingToDeduct = $elWage;

                foreach ($oldEntStmt->fetchAll(PDO::FETCH_ASSOC) as $oeRow) {
                    if ($remainingToDeduct <= 0.001) break;
                    $curLab = (float)$oeRow['labour_amount'];
                    $ded = min($remainingToDeduct, $curLab);
                    if ($ded <= 0) continue;

                    $newOldLab = round($curLab - $ded, 2);
                    $newOldNote = trim(($oeRow['notes'] ?? '') . " [Reassigned {$elName} -> {$newWorker['name']}]");
                    $db->prepare("UPDATE production_entries SET labour_amount = ?, notes = ? WHERE id = ?")
                       ->execute([$newOldLab, $newOldNote, (int)$oeRow['id']]);

                    $wlQ = $db->prepare("SELECT id, description FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND reference_id = ?");
                    $wlQ->execute([(int)$oeRow['id']]);
                    if ($wlR = $wlQ->fetch(PDO::FETCH_ASSOC)) {
                        if ($newOldLab > 0) {
                            $newDesc = trim($wlR['description'] . " [Reassigned {$elName} -> {$newWorker['name']}]");
                            $db->prepare("UPDATE worker_ledger SET credit = ?, description = ? WHERE id = ?")
                               ->execute([$newOldLab, $newDesc, (int)$wlR['id']]);
                        } else {
                            $db->prepare("DELETE FROM worker_ledger WHERE id = ?")->execute([(int)$wlR['id']]);
                        }
                    }

                    $transferred += $ded;
                    $remainingToDeduct = round($remainingToDeduct - $ded, 2);
                }
            }

            if ($transferred <= 0 && $oldWorkerId <= 0) {
                $transferred = $elWage;
            }
            $transferred = round($transferred, 2);

            // 3. Credit wage to new worker's khata (reuse supplementary element entry or create one)
            if ($transferred > 0) {
                $newEntStmt = $db->prepare("SELECT * FROM production_entries WHERE lot_id = ? AND operation_id = ? AND worker_id = ? AND shift = ? AND good_qty = 0 ORDER BY id DESC LIMIT 1");
                $newEntStmt->execute([$lotId, $operationId, $newWorkerId, $shiftLabel]);
                $existNewEnt = $newEntStmt->fetch(PDO::FETCH_ASSOC);

                if ($existNewEnt) {
                    $newEntId = (int)$existNewEnt['id'];
                    $updatedLab = round((float)$existNewEnt['labour_amount'] + $transferred, 2);
                    $updatedNote = trim(($existNewEnt['notes'] ?? '') . ", {$elName} ({$pieces} pcs)");
                    $db->prepare("UPDATE production_entries SET labour_amount = ?, notes = ? WHERE id = ?")
                       ->execute([$updatedLab, $updatedNote, $newEntId]);

                    $wlNStmt = $db->prepare("SELECT id, description FROM worker_ledger WHERE reference_type = 'PRODUCTION_ENTRY' AND reference_id = ?");
                    $wlNStmt->execute([$newEntId]);
                    if ($wlN = $wlNStmt->fetch(PDO::FETCH_ASSOC)) {
                        $db->prepare("UPDATE worker_ledger SET credit = ?, description = ? WHERE id = ?")
                           ->execute([$updatedLab, trim($wlN['description'] . ", {$elName} ({$pieces})"), (int)$wlN['id']]);
                    } else {
                        $lDesc = "Work on Lot #{$lot['lot_number']} - {$op['name']} ({$shiftLabel} Element: {$elName} {$pieces} pcs)";
                        $db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, debit, credit, running_balance, description, created_by)
                                      VALUES (?, ?, 'Labour', 'PRODUCTION_ENTRY', ?, ?, ?, 0.00, ?, 0.00, ?, ?)")
                           ->execute([$newWorkerId, $entryDate, $newEntId, $lotId, $operationId, $updatedLab, $lDesc, $_SESSION['user_id'] ?? null]);
                    }
                } else {
                    $baseDoc = generate_doc_number('PE-', 'production_entries', 'entry_number');
                    $entryNum = ensure_unique_doc_number($db, 'production_entries', 'entry_number', $baseDoc);
                    $estMins = (float)($op['estimated_minutes'] ?? 0.00);
        if ($postedTimeMins !== null) {
            $estMins = $postedTimeMins;
        } elseif ($estMins <= 0 && !empty($prodElements)) {
            $elSamTotal = 0.0;
            foreach ($prodElements as $pelSam) {
                $elSamTotal += (float)($pelSam['default_sam_minutes'] ?? 0) * (float)($pelSam['quantity'] ?: $pelSam['multiplier'] ?: 1.0);
            }
            if ($elSamTotal > 0) $estMins = round($elSamTotal, 2);
        }
                    $minRate = (float)($newWorker['rate_per_minute'] ?? 2.50);
                    $effRate = ($rpp > 0 && $ppp > 0) ? round($rpp / $ppp, 2) : ((float)($newWorker['default_rate'] ?? 0) ?: (float)($op['default_rate'] ?? 0));
                    $noteStr = "Element Reassignment: {$elName} ({$pieces} pcs)";

                    $db->prepare("INSERT INTO production_entries
                        (entry_number, entry_date, lot_id, operation_id, worker_id, shift, color_id, size_id,
                         qty_received, good_qty, rejected_qty, rework_qty, rate, minutes_per_piece, worker_minute_rate,
                         total_minutes, labour_amount, notes, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, NULL, ?, 0, 0, 0, 0, ?, ?, ?, 0.00, ?, ?, ?)")
                       ->execute([
                           $entryNum, $entryDate, $lotId, $operationId, $newWorkerId, $shiftLabel,
                           $lot['single_size_id'] ?: null,
                           $effRate, $estMins, $minRate, $transferred, $noteStr, $_SESSION['user_id'] ?? null
                       ]);
                    $newEntId = (int)$db->lastInsertId();

                    $lDesc = "Work on Lot #{$lot['lot_number']} - {$op['name']} ({$shiftLabel} Element: {$elName} {$pieces} pcs)";
                    $db->prepare("INSERT INTO worker_ledger (worker_id, transaction_date, transaction_type, reference_type, reference_id, lot_id, operation_id, debit, credit, running_balance, description, created_by)
                                  VALUES (?, ?, 'Labour', 'PRODUCTION_ENTRY', ?, ?, ?, 0.00, ?, 0.00, ?, ?)")
                       ->execute([$newWorkerId, $entryDate, $newEntId, $lotId, $operationId, $transferred, $lDesc, $_SESSION['user_id'] ?? null]);
                }
            }

            if ($oldWorkerId > 0) {
                recompute_fast_worker_balance($db, $oldWorkerId);
            }
            recompute_fast_worker_balance($db, $newWorkerId);
        }

        log_audit('REASSIGN_ELEMENT_WORKER', 'lot_operator_element_entries', (int)$loe['id'], [
            'slot' => $slot,
            'worker_id' => $oldWorkerId,
            'element' => $elName
        ], [
            'slot' => $slot,
            'worker_id' => $newWorkerId,
            'transferred' => $transferred
        ]);

        $db->commit();

        json_response([
            'status' => 'success',
            'message' => "{$elName} reassigned to {$newWorker['name']}" . ($transferred > 0 ? " (" . format_currency($transferred) . " credited to khata)" : ""),
            'lot_id' => $lotId,
            'element_id' => $elementId,
            'slot' => $slot,
            'old_worker_id' => $oldWorkerId,
            'new_worker_id' => $newWorkerId,
            'new_worker_name' => $newWorker['name'],
            'transferred_amount' => $transferred,
            'transferred_formatted' => format_currency($transferred),
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        json_response(['status' => 'error', 'message' => 'Failed to reassign element worker: ' . $e->getMessage()], 500);
    }
}

// =============================================================================
// FAST PRODUCTION DESK - CONFIRM READY STOCK & SHIFT TO SELECTED WAREHOUSE
// =============================================================================
if ($action === 'confirm_packing_ready_warehouse') {
    $input = $_POST;
    if (empty($input)) {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $input = json_decode($raw, true) ?: [];
        }
    }

    $lotId = (int)($input['lot_id'] ?? 0);
    $targetWhId = (int)($input['target_warehouse_id'] ?? 0);
    $reqStatus = trim((string)($input['set_status'] ?? 'Ready Stock'));
    $validStatuses = ['Ready Stock', 'Partially Packed', 'Production Completed', 'In Production'];
    if (!in_array($reqStatus, $validStatuses, true)) {
        $reqStatus = 'Ready Stock';
    }

    if ($lotId <= 0 || $targetWhId <= 0) {
        json_response(['status' => 'error', 'message' => 'Please select a valid lot and destination warehouse'], 400);
    }

    $lotStmt = $db->prepare("SELECT * FROM lots WHERE id = ?");
    $lotStmt->execute([$lotId]);
    $lot = $lotStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lot) {
        json_response(['status' => 'error', 'message' => 'Lot not found'], 404);
    }

    $whStmt = $db->prepare("SELECT id, name FROM warehouses WHERE id = ?");
    $whStmt->execute([$targetWhId]);
    $targetWh = $whStmt->fetch(PDO::FETCH_ASSOC);
    if (!$targetWh) {
        json_response(['status' => 'error', 'message' => 'Selected warehouse not found'], 404);
    }

    try {
        $db->beginTransaction();

        // Ensure packing inventory is synced before moving warehouse
        sync_lot_packing_inventory($db, $lotId, $targetWhId, false, false);

        // Shift any finished_goods_stock rows for this lot that are currently in a different warehouse
        $stkRowsStmt = $db->prepare("SELECT * FROM finished_goods_stock WHERE lot_id = ? AND current_stock > 0 AND warehouse_id != ?");
        $stkRowsStmt->execute([$lotId, $targetWhId]);
        $toMoveRows = $stkRowsStmt->fetchAll(PDO::FETCH_ASSOC);
        $movedTotal = 0;

        $checkTargetStk = $db->prepare("SELECT id FROM finished_goods_stock
                                        WHERE product_id = ? AND (design_id = ? OR (design_id IS NULL AND ? IS NULL))
                                          AND color_id = ? AND size_id = ? AND lot_id = ? AND warehouse_id = ? LIMIT 1");
        $insTargetStk = $db->prepare("INSERT INTO finished_goods_stock (product_id, design_id, color_id, size_id, lot_id, warehouse_id, current_stock, dispatched_stock, updated_at)
                                      VALUES (?, ?, ?, ?, ?, ?, ?, 0, NOW())");
        $updAddStk = $db->prepare("UPDATE finished_goods_stock SET current_stock = current_stock + ?, updated_at = NOW() WHERE id = ?");
        $updZeroStk = $db->prepare("UPDATE finished_goods_stock SET current_stock = current_stock - ?, updated_at = NOW() WHERE id = ?");
        $insTrf = $db->prepare("INSERT INTO warehouse_transfers (transfer_number, transfer_date, from_warehouse_id, to_warehouse_id, lot_id, product_id, design_id, color_id, size_id, quantity, remarks, created_by)
                                VALUES (?, CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $insTx = $db->prepare("INSERT INTO inventory_transactions (transaction_date, item_type, product_id, design_id, color_id, size_id, lot_id, warehouse_id, transaction_type, quantity_in, quantity_out, unit_cost, reference_type, reference_id, remarks, created_by)
                               VALUES (CURDATE(), 'Finished Goods', ?, ?, ?, ?, ?, ?, 'Transfer', ?, ?, 0.00, 'WAREHOUSE_TRANSFER', ?, ?, ?)");

        foreach ($toMoveRows as $sr) {
            $qty = (int)$sr['current_stock'];
            $fromWhId = (int)$sr['warehouse_id'];
            if ($qty <= 0) continue;

            $updZeroStk->execute([$qty, (int)$sr['id']]);

            $checkTargetStk->execute([
                $sr['product_id'], $sr['design_id'], $sr['design_id'],
                $sr['color_id'], $sr['size_id'], $lotId, $targetWhId
            ]);
            $targetId = $checkTargetStk->fetchColumn();
            if ($targetId) {
                $updAddStk->execute([$qty, $targetId]);
            } else {
                $insTargetStk->execute([
                    $sr['product_id'], $sr['design_id'], $sr['color_id'],
                    $sr['size_id'], $lotId, $targetWhId, $qty
                ]);
            }

            $trfNum = ensure_unique_doc_number($db, 'warehouse_transfers', 'transfer_number', generate_doc_number('TRF-', 'warehouse_transfers', 'transfer_number'));
            $insTrf->execute([
                $trfNum, $fromWhId, $targetWhId, $lotId,
                $sr['product_id'], $sr['design_id'], $sr['color_id'], $sr['size_id'],
                $qty, "Shifted packed stock on Packing completion", $_SESSION['user_id'] ?? null
            ]);
            $trfId = (int)$db->lastInsertId();

            $insTx->execute([$sr['product_id'], $sr['design_id'], $sr['color_id'], $sr['size_id'], $lotId, $fromWhId, 0, $qty, $trfId, "Moved out to {$targetWh['name']}", $_SESSION['user_id'] ?? null]);
            $insTx->execute([$sr['product_id'], $sr['design_id'], $sr['color_id'], $sr['size_id'], $lotId, $targetWhId, $qty, 0, $trfId, "Received in {$targetWh['name']} from Packing", $_SESSION['user_id'] ?? null]);

            $movedTotal += $qty;
        }

        // Align workflow packing_entries warehouse_id
        $db->prepare("UPDATE packing_entries SET warehouse_id = ? WHERE lot_id = ? AND remarks LIKE 'Workflow Packing%'")
           ->execute([$targetWhId, $lotId]);

        $curStatus = (string)$lot['status'];
        if ($reqStatus !== $curStatus && !in_array($curStatus, ['Dispatched', 'Closed', 'Cancelled'], true)) {
            $db->prepare("UPDATE lots SET status = ? WHERE id = ?")->execute([$reqStatus, $lotId]);
            $db->prepare("INSERT INTO lot_status_history (lot_id, old_status, new_status, remarks, changed_by) VALUES (?, ?, ?, ?, ?)")
               ->execute([
                   $lotId, $curStatus, $reqStatus,
                   "Confirmed Ready Stock & shifted to warehouse: {$targetWh['name']}",
                   $_SESSION['user_id'] ?? null
               ]);
            $curStatus = $reqStatus;
        }

        $db->commit();

        json_response([
            'status' => 'success',
            'message' => "Lot #{$lot['lot_number']} confirmed as {$curStatus} in {$targetWh['name']}" . ($movedTotal > 0 ? " ({$movedTotal} pcs transferred)" : ""),
            'lot_id' => $lotId,
            'lot_status' => $curStatus,
            'warehouse_id' => $targetWhId,
            'warehouse_name' => $targetWh['name'],
            'moved_qty' => $movedTotal,
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        json_response(['status' => 'error', 'message' => 'Failed to shift warehouse stock: ' . $e->getMessage()], 500);
    }
}

json_response(['status' => 'error', 'message' => 'Unknown action'], 400);
