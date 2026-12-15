<?php
/**
 * Garment Manufacturing ERP - Printable Job Card
 * Exact digital and physical reproduction of the factory handwritten Excel Job Card:
 * 1. Order & Product Details + Anatomy Color Multiplier Table
 * 2. Operator Element Table (Hashim / Adnan / Molu with dynamic 1 or 2 operator columns & pending highlights)
 * 3. Cutting Master Box (Ali Raza, Date, Size breakdown, Total cut)
 * 4. Worker Operation Grid (Arif, Asad, Bilal, Latif: Gala, Pocket, Safety, Taanke, Button, Kaj, Press, Packing)
 * 5. Pre-printed clean blank ruled rows for manual factory pen entries or live digital values
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$lotId = (int)($_GET['id'] ?? 0);
$db = get_db();

// If lot ID is invalid or missing, fallback to latest active lot
$activeLots = $db->query("SELECT id, lot_number FROM lots WHERE status NOT IN ('Closed', 'Cancelled') ORDER BY id DESC")->fetchAll();
if ($lotId <= 0 && !empty($activeLots)) {
    $lotId = (int)$activeLots[0]['id'];
}

$stmt = $db->prepare("SELECT l.*, p.name AS product_name, p.code AS product_code, p.product_type,
                             COALESCE(l.design_number, d.design_number) AS design_number,
                             d.name AS design_name, d.machine_type, d.measurements_json,
                             COALESCE(NULLIF(l.sketch_image, ''), d.sketch_image) AS sketch_image_file,
                             op.name AS operator_name, op.code AS operator_code,
                             nop.name AS night_operator_name,
                             s.name AS single_size_name, s.code AS single_size_code
                      FROM lots l
                      JOIN products p ON l.product_id = p.id
                      LEFT JOIN designs d ON l.design_id = d.id
                      LEFT JOIN workers op ON l.operator_id = op.id
                      LEFT JOIN workers nop ON l.night_operator_id = nop.id
                      LEFT JOIN sizes s ON l.single_size_id = s.id
                      WHERE l.id = ?");
$stmt->execute([$lotId]);
$lot = $stmt->fetch();

if (!$lot) {
    if (!empty($activeLots)) {
        redirect('modules/lots/print_jobcard.php?id=' . (int)$activeLots[0]['id'], 'Lot #' . $lotId . ' not found. Loaded active lot.', 'info');
    } else {
        die("No active production lots found.");
    }
}

// Fetch Variants with Color Codes & Sizes
$vStmt = $db->prepare("SELECT lv.*, c.name AS color_name, COALESCE(lv.color_code, c.color_code) AS color_code, c.hex_code,
                              s.name AS size_name, s.code AS size_code
                       FROM lot_variants lv
                       JOIN colors c ON lv.color_id = c.id
                       JOIN sizes s ON lv.size_id = s.id
                       WHERE lv.lot_id = ?
                       ORDER BY lv.color_code ASC, s.sort_order ASC");
$vStmt->execute([$lotId]);
$variants = $vStmt->fetchAll();

// Group variants by color code
$colorSummary = [];
$sizesUsed = [];
foreach ($variants as $v) {
    $code = $v['color_code'] ?: $v['color_name'];
    if (!isset($colorSummary[$code])) {
        $colorSummary[$code] = [
            'color_id' => $v['color_id'],
            'color_code' => $code,
            'color_name' => $v['color_name'],
            'hex_code' => $v['hex_code'],
            'total_qty' => 0
        ];
    }
    $colorSummary[$code]['total_qty'] += (int)$v['quantity'];
    $sizesUsed[$v['size_id']] = $v['size_name'] . ' (' . $v['size_code'] . ')';
}

$sizeDisplay = !empty($lot['single_size_name']) ? ($lot['single_size_name'] . ' (' . $lot['single_size_code'] . ')') : implode(', ', $sizesUsed);
if (empty($sizeDisplay)) $sizeDisplay = 'Small / M / L / XL';

$totalColorsCount = count($colorSummary);
$pcsPerColor = $totalColorsCount > 0 ? round($lot['total_pieces'] / $totalColorsCount) : $lot['total_pieces'];

// Product anatomy elements (Front, Back, Sleeves, Pocket, Gala)
$peStmt = $db->prepare("SELECT * FROM product_elements WHERE product_id = ? ORDER BY sort_order ASC, id ASC");
$peStmt->execute([$lot['product_id']]);
$productElements = $peStmt->fetchAll();
if (empty($productElements)) {
    $productElements = [
        ['id' => 1, 'element_name' => 'Front', 'quantity' => 1, 'rate_per_piece' => 28.50],
        ['id' => 2, 'element_name' => 'Back', 'quantity' => 1, 'rate_per_piece' => 20.00],
        ['id' => 3, 'element_name' => 'Bazo', 'quantity' => 2, 'rate_per_piece' => 12.00],
        ['id' => 4, 'element_name' => 'Pocket', 'quantity' => 2, 'rate_per_piece' => 6.00],
        ['id' => 5, 'element_name' => 'Gol Gala', 'quantity' => 1, 'rate_per_piece' => 3.00],
    ];
}

// Fetch Stage 1 Operator Element Entries
$oeStmt = $db->prepare("SELECT oe.*, pe.element_name, pe.quantity AS multiplier, pe.pieces_per_palla, pe.pallas_per_garment, pe.rate_per_palla, pe.default_sam_minutes,
                               w1.name AS op1_name, w2.name AS op2_name
                        FROM lot_operator_element_entries oe
                        JOIN product_elements pe ON oe.element_id = pe.id
                        LEFT JOIN workers w1 ON oe.operator1_id = w1.id
                        LEFT JOIN workers w2 ON oe.operator2_id = w2.id
                        WHERE oe.lot_id = ?
                        ORDER BY pe.sort_order ASC, pe.id ASC");
$oeStmt->execute([$lotId]);
$operatorEntries = $oeStmt->fetchAll();

// If no entries saved yet, build standard template for preview
if (empty($operatorEntries)) {
    foreach ($productElements as $se) {
        $req = (int)round((int)$lot['total_pieces'] * (float)$se['quantity']);
        $operatorEntries[] = [
            'element_id' => $se['id'],
            'element_name' => $se['element_name'],
            'pieces_per_palla' => $se['pieces_per_palla'] ?? 1,
            'pallas_per_garment' => $se['pallas_per_garment'] ?? 1,
            'rate_per_palla' => $se['rate_per_palla'] ?? 0,
            'required_pieces' => $req,
            'operator1_pieces' => 0,
            'operator2_pieces' => 0,
            'total_pieces' => 0,
            'minutes_spent' => $se['estimated_minutes'] ?? 7,
            'rate_per_piece' => $se['rate_per_piece'] ?? 0,
            'op1_name' => $lot['operator_name'] ?: 'Hashim',
            'op2_name' => $lot['night_operator_name'] ?: 'Adnan / Ali'
        ];
    }
}

$isDoubleShift = ($lot['shift_type'] === 'Double Shift' || !empty($lot['night_operator_name']));
$hasAnyOp2Pieces = $isDoubleShift;
foreach ($operatorEntries as $chkOe) {
    if ((int)($chkOe['operator2_pieces'] ?? 0) > 0 || !empty($chkOe['op2_name'])) {
        $hasAnyOp2Pieces = true;
        break;
    }
}
$op1DisplayName = $lot['operator_name'] ?: 'Hashim (Op 1)';
$op2DisplayName = $lot['night_operator_name'] ?: 'Adnan / Ali (Op 2)';

$sketchImagePath = (!empty($lot['sketch_image_file']) && file_exists(__DIR__ . '/../../' . $lot['sketch_image_file'])) ? $lot['sketch_image_file'] : null;
$anatomyData = !empty($lot['anatomy_breakdown']) ? json_decode($lot['anatomy_breakdown'], true) : [];
$sleevedQty = isset($anatomyData['sleeved']) ? (int)$anatomyData['sleeved'] : null;

// Cutting details
$cutStmt = $db->prepare("SELECT pe.*, w.name AS cutter_name 
                         FROM production_entries pe 
                         JOIN operations o ON pe.operation_id = o.id 
                         JOIN workers w ON pe.worker_id = w.id
                         WHERE pe.lot_id = ? AND (o.code = 'OP-CUT' OR o.name LIKE '%Cut%')
                         ORDER BY pe.entry_date DESC, pe.id DESC LIMIT 1");
$cutStmt->execute([$lotId]);
$cuttingEntry = $cutStmt->fetch();

$cuttingMasterName = $cuttingEntry['cutter_name'] ?? 'Ali Raza (Cutting Master)';
$cuttingDate = !empty($cuttingEntry['entry_date']) ? format_date($cuttingEntry['entry_date']) : date('d/m/Y');
$cutDoneTotal = (int)$db->query("SELECT COALESCE(SUM(pe.good_qty), 0) FROM production_entries pe JOIN operations o ON pe.operation_id = o.id WHERE pe.lot_id = $lotId AND (o.code = 'OP-CUT' OR o.name LIKE '%Cut%')")->fetchColumn();

// Fetch Worker Matrix Submissions
$wMatrixStmt = $db->prepare("SELECT pe.worker_id, w.name AS worker_name, w.code AS worker_code,
                                    pe.operation_id, o.code AS op_code, o.name AS op_name,
                                    SUM(pe.good_qty) AS pieces,
                                    MAX(pe.entry_date) AS last_date
                             FROM production_entries pe
                             JOIN workers w ON pe.worker_id = w.id
                             JOIN operations o ON pe.operation_id = o.id
                             WHERE pe.lot_id = ?
                             GROUP BY pe.worker_id, pe.operation_id
                             ORDER BY w.name ASC, o.sequence ASC");
$wMatrixStmt->execute([$lotId]);
$wRows = $wMatrixStmt->fetchAll();

// Group into worker rows
$workerGrid = [];
foreach ($wRows as $wr) {
    $wId = $wr['worker_id'];
    if (!isset($workerGrid[$wId])) {
        $workerGrid[$wId] = [
            'name' => $wr['worker_name'],
            'code' => $wr['worker_code'],
            'date' => $wr['last_date'],
            'total' => 0,
            'gala' => 0,
            'pocket' => 0,
            'safety' => 0,
            'taanke' => 0,
            'button' => 0,
            'kaj' => 0,
            'press' => 0,
            'packing' => 0
        ];
    }
    $pcs = (int)$wr['pieces'];
    $opLower = strtolower($wr['op_name'] . ' ' . $wr['op_code']);
    
    if (strpos($opLower, 'gala') !== false || strpos($opLower, 'neck') !== false) {
        $workerGrid[$wId]['gala'] += $pcs;
    } elseif (strpos($opLower, 'pocket') !== false) {
        $workerGrid[$wId]['pocket'] += $pcs;
    } elseif (strpos($opLower, 'safe') !== false || strpos($opLower, 'overlock') !== false) {
        $workerGrid[$wId]['safety'] += $pcs;
    } elseif (strpos($opLower, 'stitch') !== false || strpos($opLower, 'taank') !== false) {
        $workerGrid[$wId]['taanke'] += $pcs;
    } elseif (strpos($opLower, 'btn') !== false || strpos($opLower, 'button') !== false) {
        $workerGrid[$wId]['button'] += $pcs;
    } elseif (strpos($opLower, 'kaj') !== false) {
        $workerGrid[$wId]['kaj'] += $pcs;
    } elseif (strpos($opLower, 'press') !== false || strpos($opLower, 'iron') !== false) {
        $workerGrid[$wId]['press'] += $pcs;
    } elseif (strpos($opLower, 'pack') !== false) {
        $workerGrid[$wId]['packing'] += $pcs;
    }
    $workerGrid[$wId]['total'] += $pcs;
}
?>
<!DOCTYPE html>
<html lang="ur" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>Job Card Sheet - Lot #<?= clean($lot['lot_number']) ?></title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/bootstrap-icons.css">
    <style>
        @font-face {
            font-family: 'Jameel Noori Nastaleeq';
            src: local('Jameel Noori Nastaleeq'),
                 local('JameelNooriNastaleeq'),
                 url('<?= BASE_URL ?>assets/fonts/jameel-noori-nastaleeq.ttf') format('truetype');
            font-weight: normal;
            font-style: normal;
        }

        @page {
            size: A4 portrait;
            margin: 4mm 5mm 4mm 5mm;
        }
        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            background: #f8fafc;
            color: #000;
            font-family: 'Jameel Noori Nastaleeq', 'Noto Nastaliq Urdu', 'Urdu Typesetting', Tahoma, sans-serif;
            font-size: 12px;
            line-height: 1.45;
            direction: rtl;
            text-align: right;
            padding: 0;
            margin: 0;
        }
        .font-latin,
        .badge-boxed,
        .badge-lot-dark,
        td[dir="ltr"],
        th[dir="ltr"],
        span[dir="ltr"],
        div[dir="ltr"] {
            font-family: Consolas, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif !important;
            line-height: 1.25;
        }

        .sheet-container {
            max-width: 860px;
            margin: 10px auto;
            background: #fff;
            padding: 6px 8px;
            box-shadow: 0 4px 14px rgba(0,0,0,0.08);
            border-radius: 4px;
        }

        .section-box {
            border: 1.5px solid #000;
            margin-bottom: 5px;
            background: #fff;
            page-break-inside: avoid;
        }

        .tbl-jc {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
            text-align: center;
            margin-bottom: 0;
        }
        .tbl-jc th, .tbl-jc td {
            border: 1px solid #000;
            padding: 2.5px 3px;
            vertical-align: middle;
            line-height: 1.35;
        }
        .tbl-jc th {
            background-color: #f1f3f5 !important;
            font-weight: 700;
            font-size: 11.5px;
            color: #000;
        }

        .cell-pending {
            background-color: #fef08a !important;
            color: #854d0e !important;
            font-weight: 800;
        }
        .cell-done {
            background-color: #dcfce7 !important;
            color: #166534 !important;
            font-weight: 700;
        }
        .cell-shaded {
            background: repeating-linear-gradient(
                -45deg,
                #f1f5f9,
                #f1f5f9 4px,
                #e2e8f0 4px,
                #e2e8f0 8px
            ) !important;
        }

        .badge-boxed {
            border: 1px solid #000;
            padding: 1px 5px;
            background: #f8fafc;
            border-radius: 2px;
            font-weight: 700;
            font-size: 11px;
            display: inline-block;
        }
        .badge-lot-dark {
            background: #000;
            color: #fff;
            padding: 2px 7px;
            border-radius: 2px;
            font-weight: 800;
            font-size: 11.5px;
            display: inline-block;
            letter-spacing: 0.5px;
        }

        /* Prototype Sweater / Garment Diagram Card (Matches 4-Copy Design Sheet) */
        .sweater-card {
            border: 1px solid #000;
            padding: 3px;
            text-align: center;
            background: #fafafa;
            border-radius: 2px;
            height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .sketch-svg {
            max-width: 100%;
            height: 62px;
            margin: 0 auto;
            display: block;
        }
        .sketch-meta {
            border-top: 1px dashed #777;
            padding-top: 2px;
            margin-top: 2px;
            font-size: 8.5px;
            line-height: 1.2;
            text-align: left;
            font-family: Consolas, 'Segoe UI', sans-serif;
        }
        .sketch-meta div {
            display: flex;
            justify-content: space-between;
        }
        .op-worker-switch td {
            border-top: 2px solid #000 !important;
        }
        .el-worker-tag {
            font-size: 8.5px;
            font-weight: 700;
            color: #1e3a8a;
            display: block;
            line-height: 1.1;
        }

        .no-print-bar {
            background: #0f172a;
            color: #fff;
            padding: 8px 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }

        @media print {
            @page {
                size: A4 portrait;
                margin: 4mm 5mm 4mm 5mm;
            }
            html, body {
                background: #fff !important;
                font-size: 11px !important;
                padding: 0 !important;
                margin: 0 !important;
                width: 100% !important;
                height: 100% !important;
                overflow: hidden !important;
            }
            .no-print-bar { display: none !important; }
            .sheet-container {
                width: 100% !important;
                max-width: 100% !important;
                height: 288mm !important;
                max-height: 288mm !important;
                margin: 0 !important;
                padding: 0 !important;
                box-shadow: none !important;
                border-radius: 0 !important;
                display: flex !important;
                flex-direction: column !important;
                justify-content: space-between !important;
                overflow: hidden !important;
                box-sizing: border-box !important;
            }
            .section-box {
                margin-bottom: 3.5mm !important;
                page-break-inside: avoid !important;
            }
            .tbl-jc th, .tbl-jc td {
                padding: 2px 2px !important;
                font-size: 10px !important;
                line-height: 1.25 !important;
            }
            .tbl-jc th {
                font-size: 10.5px !important;
            }
        }
    </style>
</head>
<body>

<!-- Top Navigation Bar (Hidden on Print) -->
<div class="no-print-bar">
    <div class="d-flex align-items-center gap-3">
        <h5 class="mb-0 fw-bold"><i class="bi bi-card-checklist me-2"></i>Job Card Sheet</h5>
        <span class="badge bg-primary fs-6 font-monospace" dir="ltr">#<?= clean($lot['lot_number']) ?></span>
    </div>
    <div class="d-flex align-items-center gap-2">
        <button onclick="window.print()" class="btn btn-success btn-sm fw-bold px-3">
            <i class="bi bi-printer-fill me-1"></i> Print Job Card (Print Job Card)
        </button>
        <a href="<?= BASE_URL ?>modules/lots/jobcard.php?id=<?= $lotId ?>" class="btn btn-outline-light btn-sm">
            <i class="bi bi-laptop me-1"></i> Digital Job Card View
        </a>
        <a href="<?= BASE_URL ?>modules/lots/print_design_sheet.php?id=<?= $lotId ?>" class="btn btn-outline-info btn-sm">
            <i class="bi bi-file-earmark-text me-1"></i> 4-Copy Design Sheet
        </a>
        <a href="<?= BASE_URL ?>modules/lots/view.php?id=<?= $lotId ?>" class="btn btn-outline-secondary btn-sm text-white">
            <i class="bi bi-arrow-right me-1"></i> Back to Lot
        </a>
    </div>
</div>

<div class="sheet-container">

    <!-- ======================================================================= -->
    <!-- 1. UPPER SECTION: OPERATOR TABLE (LEFT) + ORDER/COLOR BREAKDOWN (RIGHT)  -->
    <!-- ======================================================================= -->
    <div class="section-box p-1">
        <div class="row g-2 align-items-stretch">
            
            <!-- Left 60%: Operator Table with Stage 1 Piece Breakdown -->
            <div class="col-7">
                <div class="d-flex justify-content-between align-items-center px-1 mb-1">
                    <span class="fw-bold" style="font-size: 12px;">
                        <i class="bi bi-cpu me-1"></i> Operator Section
                    </span>
                    <span class="text-muted small">
                        Operator: <strong class="text-dark"><?= clean($op1DisplayName) ?></strong>
                        <?php if ($isDoubleShift): ?> / <strong class="text-dark"><?= clean($op2DisplayName) ?></strong><?php endif; ?>
                    </span>
                </div>

                <table class="tbl-jc">
                    <thead>
                        <tr>
                            <th style="width: 14%;">Lot #</th>
                            <th style="width: 26%;">Item</th>
                            <th style="width: 15%;">Operator 1</th>
                            <?php if ($hasAnyOp2Pieces): ?>
                                <th style="width: 15%;">Operator 2</th>
                            <?php endif; ?>
                            <th style="width: 15%;">Total</th>
                            <th style="width: 15%;">Rate / mins</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $hasPending = false;
                        $prevOp1Id = null;
                        $rowIdxJc = 0;
                        $lotPrimaryOp1Id = (int)($lot['operator_id'] ?? 0);
                        $lotPrimaryOp2Id = (int)($lot['night_operator_id'] ?? 0);
                        foreach ($operatorEntries as $oe): 
                            $rowIdxJc++;
                            $req = (int)$oe['required_pieces'];
                            $p1 = (int)$oe['operator1_pieces'];
                            $p2 = (int)$oe['operator2_pieces'];
                            $op1Id = (int)($oe['operator1_id'] ?? 0);
                            $op2Id = (int)($oe['operator2_id'] ?? 0);
                            $tot = $p1 + $p2;
                            $bal = max(0, $req - $tot);
                            if ($bal > 0) $hasPending = true;
                            $effGroupOpId = $op1Id > 0 ? $op1Id : $lotPrimaryOp1Id;
                            $workerSwitched = ($rowIdxJc > 1 && $prevOp1Id !== null && $effGroupOpId !== $prevOp1Id);
                            $prevOp1Id = $effGroupOpId;
                            $showOp1CustomName = ($op1Id > 0 && !empty($oe['op1_name']) && $op1Id !== $lotPrimaryOp1Id);
                            $showOp2CustomName = ($op2Id > 0 && !empty($oe['op2_name']) && $op2Id !== $lotPrimaryOp2Id);
                        ?>
                            <tr class="<?= $workerSwitched ? 'op-worker-switch' : '' ?>">
                                <td class="font-monospace fw-bold" dir="ltr"><?= clean($lot['lot_number']) ?></td>
                                <td class="fw-bold text-start ps-2">
                                    <?= clean($oe['element_name']) ?>
                                    <?php 
                                        $ppp = (float)($oe['pieces_per_palla'] ?? 1);
                                    ?>
                                    <?php if ($ppp != 1): ?>
                                        <span style="font-size: 8.5px; color: #555; font-weight: normal;">(1 Palla=<?= $ppp ?>)</span>
                                    <?php endif; ?>
                                </td>
                                <td class="font-monospace fw-bold" dir="ltr">
                                    <?php if ($showOp1CustomName): ?>
                                        <span class="el-worker-tag"><?= clean($oe['op1_name']) ?></span>
                                    <?php endif; ?>
                                    <?= $p1 > 0 ? $p1 : '—' ?>
                                </td>
                                <?php if ($hasAnyOp2Pieces): ?>
                                    <td class="font-monospace fw-bold" dir="ltr">
                                        <?php if ($showOp2CustomName): ?>
                                            <span class="el-worker-tag"><?= clean($oe['op2_name']) ?></span>
                                        <?php endif; ?>
                                        <?= $p2 > 0 ? $p2 : '—' ?>
                                    </td>
                                <?php endif; ?>
                                <td class="font-monospace fw-bold <?= $bal > 0 ? 'cell-pending' : 'cell-done' ?>" dir="ltr">
                                    <?= $tot > 0 ? $tot : '0' ?>
                                    <?php if ($bal > 0): ?><span style="font-size: 9px; display: block;">(<?= $bal ?> Remaining)</span><?php endif; ?>
                                </td>
                                <td class="font-monospace" dir="ltr">
                                    <?= !empty($oe['rate_per_piece']) ? ('Rs.' . number_format($oe['rate_per_piece'], 2)) : clean($oe['minutes_spent']) . 'm' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="px-1 mt-1 d-flex justify-content-between align-items-center" style="font-size: 9px; color: #555;">
                    <span>⚠️ <strong>if pending highlight:</strong> this work is pending —</span>
                    <span>12 Vest Sleeves | 12 Jacket</span>
                </div>
            </div>

            <!-- Left 40% (in RTL): Order Details + Garment Diagram Card (Side-by-Side) & Color Breakdown -->
            <div class="col-5">
                <div class="row g-1 align-items-stretch mb-1">
                    <div class="col-7">
                        <table class="tbl-jc" style="height: 100%; font-size: 10px;">
                            <tr>
                                <td style="width: 38%; background: #f8fafc;" class="fw-bold">Lot #:</td>
                                <td style="width: 62%; text-align: right;" class="pe-1">
                                    <span class="badge-lot-dark font-monospace" dir="ltr" style="font-size: 10px;"><?= clean($lot['lot_number']) ?></span>
                                </td>
                            </tr>
                            <tr>
                                <td class="fw-bold">Design No:</td>
                                <td class="pe-1 font-monospace fw-bold" dir="ltr"><?= clean($lot['design_number'] ?: '901') ?></td>
                            </tr>
                            <tr>
                                <td class="fw-bold">Detail:</td>
                                <td class="pe-1"><?= clean($lot['product_name']) ?> (<?= clean($lot['yarn_type'] ?? 'Wool') ?>)</td>
                            </tr>
                            <tr>
                                <td class="fw-bold">Size (Size):</td>
                                <td class="pe-1 font-monospace fw-bold" dir="ltr"><?= clean($sizeDisplay) ?></td>
                            </tr>
                            <tr>
                                <td class="fw-bold">Total Quantity:</td>
                                <td class="pe-1">
                                    <strong class="badge-boxed font-monospace" dir="ltr" style="font-size: 10px;"><?= (int)$lot['total_pieces'] ?> Pcs</strong>
                                    <span class="badge bg-light text-dark border ms-1 font-monospace" style="font-size: 9px;"><?= $totalColorsCount ?> Color</span>
                                </td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-5">
                        <div class="sweater-card">
                            <?php if ($sketchImagePath): ?>
                                <div class="d-flex align-items-center justify-content-center p-1" style="height: 62px; background: #fff; border-radius: 2px; overflow: hidden;">
                                    <img src="<?= BASE_URL . clean($sketchImagePath) ?>" alt="Garment Diagram" style="max-height: 60px; max-width: 100%; object-fit: contain; display: block; margin: 0 auto;">
                                </div>
                            <?php else: ?>
                                <svg class="sketch-svg" viewBox="0 0 160 140" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M45 32 L115 32 L120 115 L40 115 Z" stroke="#000" stroke-width="2" fill="#ffffff"/>
                                    <rect x="40" y="107" width="80" height="8" stroke="#000" stroke-width="1.5" fill="#f1f5f9"/>
                                    <line x1="50" y1="107" x2="50" y2="115" stroke="#000"/>
                                    <line x1="60" y1="107" x2="60" y2="115" stroke="#000"/>
                                    <line x1="70" y1="107" x2="70" y2="115" stroke="#000"/>
                                    <line x1="80" y1="107" x2="80" y2="115" stroke="#000"/>
                                    <line x1="90" y1="107" x2="90" y2="115" stroke="#000"/>
                                    <line x1="100" y1="107" x2="100" y2="115" stroke="#000"/>
                                    <line x1="110" y1="107" x2="110" y2="115" stroke="#000"/>
                                    <path d="M65 32 L80 56 L95 32 Z" stroke="#000" stroke-width="1.5" fill="#ffffff"/>
                                    <?php if (empty($lot['has_anatomy_variants']) || !empty($sleevedQty)): ?>
                                        <path d="M45 32 L15 75 L28 80 L50 50" stroke="#000" stroke-width="1.5" fill="#ffffff"/>
                                        <path d="M115 32 L145 75 L132 80 L110 50" stroke="#000" stroke-width="1.5" fill="#ffffff"/>
                                    <?php else: ?>
                                        <line x1="20" y1="36" x2="45" y2="65" stroke="#dc2626" stroke-width="2" stroke-dasharray="3,3"/>
                                        <line x1="140" y1="36" x2="115" y2="65" stroke="#dc2626" stroke-width="2" stroke-dasharray="3,3"/>
                                    <?php endif; ?>
                                </svg>
                            <?php endif; ?>
                            <div class="sketch-meta">
                                <div><span>DESIGN:</span> <strong dir="ltr"><?= clean($lot['design_number'] ?: '901') ?></strong></div>
                                <div><span>CODE:</span> <span dir="ltr"><?= clean($lot['product_code'] ?: '—') ?></span></div>
                                <div><span>YARN:</span> <span><?= clean($lot['yarn_type'] ?? 'Wool') ?></span></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Anatomy Multiplier Color Breakdown -->
                <table class="tbl-jc" style="font-size: 10px;">
                    <thead>
                        <tr>
                            <th style="width: 28%;">Part</th>
                            <th style="width: 52%;">Calculation</th>
                            <th style="width: 20%;">Cheque</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="fw-bold">Front</td>
                            <td dir="ltr" class="font-monospace fw-semibold"><?= $pcsPerColor ?> &times; <?= $totalColorsCount ?> Color = <?= (int)$lot['total_pieces'] ?></td>
                            <td><input type="checkbox" checked style="transform: scale(0.85);"></td>
                        </tr>
                        <tr>
                            <td class="fw-bold">Back</td>
                            <td dir="ltr" class="font-monospace fw-semibold"><?= $pcsPerColor ?> &times; <?= $totalColorsCount ?> Color = <?= (int)$lot['total_pieces'] ?></td>
                            <td><input type="checkbox" checked style="transform: scale(0.85);"></td>
                        </tr>
                        <tr>
                            <td class="fw-bold">Sleeves</td>
                            <td dir="ltr" class="font-monospace fw-semibold"><?= $pcsPerColor * 2 ?> &times; <?= $totalColorsCount ?> Color = <?= (int)$lot['total_pieces'] * 2 ?></td>
                            <td><input type="checkbox" checked style="transform: scale(0.85);"></td>
                        </tr>
                        <tr>
                            <td class="fw-bold">Pocket</td>
                            <td dir="ltr" class="font-monospace fw-semibold"><?= $pcsPerColor * 2 ?> &times; <?= $totalColorsCount ?> Color = <?= (int)$lot['total_pieces'] * 2 ?></td>
                            <td><input type="checkbox" checked style="transform: scale(0.85);"></td>
                        </tr>
                        <tr>
                            <td class="fw-bold">Round Gala</td>
                            <td dir="ltr" class="font-monospace fw-semibold"><?= $pcsPerColor ?> &times; <?= $totalColorsCount ?> Color = <?= (int)$lot['total_pieces'] ?></td>
                            <td><input type="checkbox" checked style="transform: scale(0.85);"></td>
                        </tr>
                    </tbody>
                </table>
            </div>

        </div>
    </div>

    <!-- ======================================================================= -->
    <!-- 2. MIDDLE SECTION: CUTTING MASTER BOX (Ali Raza - Cutting Master)          -->
    <!-- ======================================================================= -->
    <div class="section-box p-1">
        <table class="tbl-jc">
            <thead>
                <tr>
                    <th style="width: 22%;">Cutting Master</th>
                    <th style="width: 14%;">Date</th>
                    <th style="width: 14%;">Total Cutting</th>
                    <th style="width: 16%;">Time (Time per mint)</th>
                    <th style="width: 34%;">Size Breakdown</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="fw-bold fs-6"><?= clean($cuttingMasterName) ?></td>
                    <td class="font-monospace" dir="ltr"><?= clean($cuttingDate) ?></td>
                    <td class="font-monospace fw-bold fs-6 text-primary" dir="ltr">
                        <?= $cutDoneTotal > 0 ? $cutDoneTotal : (int)$lot['total_pieces'] ?> Pcs
                    </td>
                    <td class="font-monospace" dir="ltr">1 = 50 min</td>
                    <td>
                        <div class="d-flex justify-content-around font-monospace fw-bold small" dir="ltr">
                            <span>34/36: <?= round($lot['total_pieces'] * 0.7) ?></span>
                            <span>|</span>
                            <span>24/26/28: <?= round($lot['total_pieces'] * 0.3) ?></span>
                            <span>|</span>
                            <span class="badge bg-light text-dark border">Short / Long</span>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <!-- ======================================================================= -->
    <!-- 3. LOWER SECTION: WORKER OPERATION MATRIX (Worker Log)  -->
    <!-- ======================================================================= -->
    <div class="section-box p-1" style="flex: 1 1 auto; display: flex; flex-direction: column;">
        <div class="d-flex justify-content-between align-items-center px-1 mb-1">
            <span class="fw-bold" style="font-size: 12.5px;">
                <i class="bi bi-people-fill me-1"></i> Worker Operation Matrix & Log
            </span>
            <span class="text-muted small">
                All Tailor, Safety, Button and Packing entries will be recorded in this table.
            </span>
        </div>

        <table class="tbl-jc" style="height: 100%; flex: 1 1 auto;">
            <thead>
                <tr>
                    <th style="width: 4%;">✓</th>
                    <th style="width: 10%;">Date</th>
                    <th style="width: 16%; text-align: start; padding-right: 6px;">Name</th>
                    <th style="width: 8%;">Gala</th>
                    <th style="width: 8%;">Pocket</th>
                    <th style="width: 8%;">Safety</th>
                    <th style="width: 8%;">Taanke</th>
                    <th style="width: 8%;">Button</th>
                    <th style="width: 8%;">Button Hole</th>
                    <th style="width: 9%;">Pressing</th>
                    <th style="width: 9%;">Packing</th>
                    <th style="width: 10%;">Total</th>
                </tr>
            </thead>
            <tbody>
                <!-- 1. Real recorded worker entries from database (if any) -->
                <?php 
                $rowCount = 0;
                $sumGala = 0; $sumPocket = 0; $sumSafety = 0; $sumTaanke = 0;
                $sumButton = 0; $sumKaj = 0; $sumPress = 0; $sumPacking = 0; $sumGrandTotal = 0;

                foreach ($workerGrid as $wg): 
                    $rowCount++;
                    $sumGala += $wg['gala'];
                    $sumPocket += $wg['pocket'];
                    $sumSafety += $wg['safety'];
                    $sumTaanke += $wg['taanke'];
                    $sumButton += $wg['button'];
                    $sumKaj += $wg['kaj'];
                    $sumPress += $wg['press'];
                    $sumPacking += $wg['packing'];
                    $sumGrandTotal += $wg['total'];
                ?>
                    <tr>
                        <td><input type="checkbox" checked style="transform: scale(0.85);"></td>
                        <td class="font-monospace small" dir="ltr"><?= !empty($wg['date']) ? date('d/m', strtotime($wg['date'])) : '—' ?></td>
                        <td class="fw-bold text-start ps-2">
                            <?= clean($wg['name']) ?>
                            <span class="text-muted font-monospace" style="font-size: 9px;">(<?= clean($wg['code']) ?>)</span>
                        </td>
                        <td class="font-monospace <?= $wg['gala'] > 0 ? 'fw-bold bg-success-subtle' : 'cell-shaded' ?>" dir="ltr">
                            <?= $wg['gala'] > 0 ? $wg['gala'] : '' ?>
                        </td>
                        <td class="font-monospace <?= $wg['pocket'] > 0 ? 'fw-bold bg-success-subtle' : 'cell-shaded' ?>" dir="ltr">
                            <?= $wg['pocket'] > 0 ? $wg['pocket'] : '' ?>
                        </td>
                        <td class="font-monospace <?= $wg['safety'] > 0 ? 'fw-bold bg-success-subtle' : 'cell-shaded' ?>" dir="ltr">
                            <?= $wg['safety'] > 0 ? $wg['safety'] : '' ?>
                        </td>
                        <td class="font-monospace <?= $wg['taanke'] > 0 ? 'fw-bold bg-success-subtle' : 'cell-shaded' ?>" dir="ltr">
                            <?= $wg['taanke'] > 0 ? $wg['taanke'] : '' ?>
                        </td>
                        <td class="font-monospace <?= $wg['button'] > 0 ? 'fw-bold bg-success-subtle' : 'cell-shaded' ?>" dir="ltr">
                            <?= $wg['button'] > 0 ? $wg['button'] : '' ?>
                        </td>
                        <td class="font-monospace <?= $wg['kaj'] > 0 ? 'fw-bold bg-success-subtle' : 'cell-shaded' ?>" dir="ltr">
                            <?= $wg['kaj'] > 0 ? $wg['kaj'] : '' ?>
                        </td>
                        <td class="font-monospace <?= $wg['press'] > 0 ? 'fw-bold bg-success-subtle' : 'cell-shaded' ?>" dir="ltr">
                            <?= $wg['press'] > 0 ? $wg['press'] : '' ?>
                        </td>
                        <td class="font-monospace <?= $wg['packing'] > 0 ? 'fw-bold bg-success-subtle' : 'cell-shaded' ?>" dir="ltr">
                            <?= $wg['packing'] > 0 ? $wg['packing'] : '' ?>
                        </td>
                        <td class="font-monospace fw-bold fs-6 text-primary" dir="ltr"><?= $wg['total'] ?></td>
                    </tr>
                <?php endforeach; ?>

                <!-- 2. Standard Ruled Blank Rows for Factory Pen Writing (matching physical Excel card) -->
                <?php 
                $standardWorkerSlots = [
                    ['name' => 'Arif', 'shade_gala' => false, 'shade_pocket' => false],
                    ['name' => 'Asad', 'shade_gala' => false, 'shade_pocket' => false],
                    ['name' => 'Bilal', 'shade_safety' => false],
                    ['name' => 'Latif', 'shade_taanke' => false, 'shade_button' => false],
                    ['name' => 'Press Man', 'shade_press' => false],
                    ['name' => 'Packing Worker', 'shade_packing' => false],
                ];

                $blankRowsNeeded = max(4, 9 - $rowCount);
                for ($i = 0; $i < $blankRowsNeeded; $i++): 
                    $sample = $standardWorkerSlots[$i % count($standardWorkerSlots)];
                ?>
                    <tr>
                        <td><input type="checkbox" style="transform: scale(0.85);"></td>
                        <td></td>
                        <td class="text-start ps-2 text-muted fw-semibold" style="color: #64748b !important;">
                            <?= ($rowCount == 0) ? $sample['name'] : '' ?>
                        </td>
                        <td class="<?= ($rowCount == 0 && isset($sample['shade_gala'])) ? '' : 'cell-shaded' ?>"></td>
                        <td class="<?= ($rowCount == 0 && isset($sample['shade_pocket'])) ? '' : 'cell-shaded' ?>"></td>
                        <td class="<?= ($rowCount == 0 && isset($sample['shade_safety'])) ? '' : 'cell-shaded' ?>"></td>
                        <td class="<?= ($rowCount == 0 && isset($sample['shade_taanke'])) ? '' : 'cell-shaded' ?>"></td>
                        <td class="<?= ($rowCount == 0 && isset($sample['shade_button'])) ? '' : 'cell-shaded' ?>"></td>
                        <td></td>
                        <td class="<?= ($rowCount == 0 && isset($sample['shade_press'])) ? '' : 'cell-shaded' ?>"></td>
                        <td class="<?= ($rowCount == 0 && isset($sample['shade_packing'])) ? '' : 'cell-shaded' ?>"></td>
                        <td></td>
                    </tr>
                <?php endfor; ?>
            </tbody>
            <tfoot>
                <tr class="table-light fw-bold" style="background: #f1f3f5 !important;">
                    <td colspan="3" class="text-start pe-3">Total Progress:</td>
                    <td class="font-monospace" dir="ltr"><?= $sumGala > 0 ? $sumGala : '' ?></td>
                    <td class="font-monospace" dir="ltr"><?= $sumPocket > 0 ? $sumPocket : '' ?></td>
                    <td class="font-monospace" dir="ltr"><?= $sumSafety > 0 ? $sumSafety : '' ?></td>
                    <td class="font-monospace" dir="ltr"><?= $sumTaanke > 0 ? $sumTaanke : '' ?></td>
                    <td class="font-monospace" dir="ltr"><?= $sumButton > 0 ? $sumButton : '' ?></td>
                    <td class="font-monospace" dir="ltr"><?= $sumKaj > 0 ? $sumKaj : '' ?></td>
                    <td class="font-monospace" dir="ltr"><?= $sumPress > 0 ? $sumPress : '' ?></td>
                    <td class="font-monospace" dir="ltr"><?= $sumPacking > 0 ? $sumPacking : '' ?></td>
                    <td class="font-monospace fs-6 text-primary" dir="ltr"><?= $sumGrandTotal > 0 ? $sumGrandTotal : (int)$lot['total_pieces'] ?></td>
                </tr>
            </tfoot>
        </table>
    </div>

</div>

</body>
</html>
