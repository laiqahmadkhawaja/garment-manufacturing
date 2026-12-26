<?php
/**
 * Garment Manufacturing ERP - Fast Production Entry (Excel-Aligned 3-Tab Desk)
 * Tab 1: Operator / Knitting (Element-Wise, Single 0.90/min vs Double >10 => 0.95/min)
 * Tab 2: General Work (DarziDetail: Katai, Darzi, Safty, Tankay, Kaj, Button, Packing)
 * Tab 3: Panel Press (LALA Weighted Dozen Calculator)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/excel_helpers.php';

require_login();

$pageTitle = 'Production Work Entry';
$activeNav = 'production_entry';
$db = get_db();
ensure_production_excel_schema($db);

$preselectedLotId = (int)($_GET['lot_id'] ?? 0);
$preselectedOpId  = (int)($_GET['operation_id'] ?? 0);
$preselectedMode  = strtolower(trim((string)($_GET['mode'] ?? '')));

// Resolve initial active tab from URL params
$initialTab = 'operator';
if ($preselectedMode === 'press' || $preselectedMode === 'lala') {
    $initialTab = 'press';
} elseif (in_array($preselectedMode, ['cutting', 'matrix', 'single', 'general', 'darzi'], true)) {
    $initialTab = 'general';
} elseif ($preselectedOpId > 0) {
    $opQ = $db->prepare("SELECT code, name FROM operations WHERE id = ?");
    $opQ->execute([$preselectedOpId]);
    $opRow = $opQ->fetch(PDO::FETCH_ASSOC);
    if ($opRow) {
        $opCode = strtoupper((string)$opRow['code']);
        $opName = strtolower((string)$opRow['name']);
        if ($opCode === 'OP-PPRESS' || $opCode === 'OP-PRESS' || strpos($opName, 'palay') !== false || strpos($opName, 'panel press') !== false) {
            $initialTab = 'press';
        } elseif ($opCode !== 'OP-OPERATOR' && strpos($opName, 'operator') === false && strpos($opName, 'knitt') === false) {
            $initialTab = 'general';
        }
    }
}

$rateSettings = get_knitting_rate_settings($db);

$lots = $db->query("SELECT l.id, l.lot_number, l.total_pieces, l.total_colors, l.design_number, l.status,
                           p.name AS product_name
                    FROM lots l
                    JOIN products p ON l.product_id = p.id
                    WHERE COALESCE(l.is_deleted, 0) = 0 AND l.status NOT IN ('Closed', 'Cancelled', 'Delivered')
                    ORDER BY l.id DESC")->fetchAll(PDO::FETCH_ASSOC);

$opOperatorId = (int)$db->query("SELECT id FROM operations WHERE code = 'OP-OPERATOR' OR name LIKE '%Operator%' OR name LIKE '%Knitt%' ORDER BY sequence ASC, id ASC LIMIT 1")->fetchColumn();

$workers = $db->query("SELECT w.id, w.code, w.name, w.worker_type, d.code AS dept_code, d.name AS department_name,
                              CASE WHEN (
                                  d.code = 'DEP-KNIT'
                                  OR d.name LIKE '%Operator%'
                                  OR d.name LIKE '%Knitt%'
                                  OR w.worker_type LIKE '%Minute%'
                                  OR w.worker_type LIKE '%Operator%'
                                  OR EXISTS (SELECT 1 FROM worker_operations wo WHERE wo.worker_id = w.id AND wo.operation_id = " . (int)$opOperatorId . ")
                              ) THEN 1 ELSE 0 END AS is_operator
                       FROM workers w
                       LEFT JOIN departments d ON w.department_id = d.id
                       WHERE w.is_active = 1
                       ORDER BY w.name ASC")->fetchAll(PDO::FETCH_ASSOC);

$departments = $db->query("SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>

    <div class="app-content">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-3">
            <div>
                <h4 class="fw-bold mb-1 text-dark">Production Work Entry</h4>
                <p class="text-muted small mb-0">Fast factory flow: 1. Machine Knitting &rarr; 2. Panel Press (LALA) &rarr; 3. General Work (Katai / Darzi / Packing)</p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-outline-dark btn-sm d-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#rateSettingsModal">
                    <i class="bi bi-sliders"></i>
                    <span>Rate Settings</span>
                </button>
                <a href="<?= BASE_URL ?>modules/production/pending.php" class="btn btn-outline-warning btn-sm d-flex align-items-center gap-1">
                    <i class="bi bi-exclamation-octagon"></i>
                    <span>Pending Ops</span>
                </a>
                <a href="<?= BASE_URL ?>modules/production/history.php" class="btn btn-outline-secondary btn-sm d-flex align-items-center gap-1">
                    <i class="bi bi-clock-history"></i>
                    <span>Full Log</span>
                </a>
            </div>
        </div>

        <div id="prodAlertBox"></div>

        <!-- 3-TAB NAVIGATION (IN FACTORY WORKFLOW ORDER) -->
        <ul class="nav nav-pills mb-3 gap-2 bg-white p-2 rounded-3 shadow-sm border" id="prodEntryTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link fw-bold <?= $initialTab === 'operator' ? 'active' : '' ?>" id="tabBtnOperator" data-bs-toggle="pill" data-bs-target="#paneOperator" type="button" role="tab">
                    <i class="bi bi-cpu-fill me-1"></i> 1. Operator / Knitting (Parts)
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link fw-bold <?= $initialTab === 'press' ? 'active' : '' ?>" id="tabBtnPress" data-bs-toggle="pill" data-bs-target="#panePress" type="button" role="tab">
                    <i class="bi bi-iron me-1"></i> 2. Panel Press (LALA)
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link fw-bold <?= $initialTab === 'general' ? 'active' : '' ?>" id="tabBtnGeneral" data-bs-toggle="pill" data-bs-target="#paneGeneral" type="button" role="tab">
                    <i class="bi bi-table me-1"></i> 3. General Work (Katai / Darzi / Packing)
                </button>
            </li>
        </ul>

        <!-- TAB PANES -->
        <div class="tab-content" id="prodEntryTabContent">
            <?php
            require __DIR__ . '/partials/tab_operator.php';
            require __DIR__ . '/partials/tab_press.php';
            require __DIR__ . '/partials/tab_general.php';
            ?>
        </div>

        <?php require __DIR__ . '/partials/modals.php'; ?>
    </div>

<?php require __DIR__ . '/partials/scripts.php'; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
