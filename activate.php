<?php
require_once __DIR__ . '/config/config.php';

$hw = LicenseEngine::getHardwareInfo(true);
$status = LicenseEngine::verifyStoredLicense();
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $keyInput = trim((string)($_POST['license_key'] ?? ''));
    if ($keyInput === '' && !empty($_FILES['license_file']['tmp_name'])) {
        $keyInput = trim((string)@file_get_contents($_FILES['license_file']['tmp_name']));
    }
    $actRes = LicenseEngine::activate($keyInput);
    if (!empty($actRes['valid'])) {
        $success = 'Software activated successfully! Redirecting...';
        $status = $actRes;
        header('Refresh: 1; url=' . BASE_URL . 'index.php');
    } else {
        $error = $actRes['error'] ?? 'License activation failed.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Software Activation — <?= htmlspecialchars(LICENSE_APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
</head>
<body class="bg-dark text-light min-vh-100 d-flex align-items-center justify-content-center p-3">
    <div class="card bg-body-tertiary text-dark shadow-lg border-0 rounded-4" style="max-width: 560px; width: 100%;">
        <div class="card-body p-4 p-md-5">
            <div class="text-center mb-4">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary mb-3" style="width: 64px; height: 64px;">
                    <i class="bi bi-shield-lock-fill fs-2"></i>
                </div>
                <h4 class="fw-bold mb-1"><?= htmlspecialchars(LICENSE_APP_NAME, ENT_QUOTES, 'UTF-8') ?></h4>
                <p class="text-muted small mb-0">Hardware-Locked License Verification</p>
            </div>

            <?php if (!empty($status['valid'])): ?>
                <div class="alert alert-success d-flex align-items-center gap-2">
                    <i class="bi bi-check-circle-fill fs-5"></i>
                    <div>
                        <strong>Active License:</strong> <?= htmlspecialchars($status['plan_label'] ?: 'Licensed', ENT_QUOTES, 'UTF-8') ?>
                        (Valid Until: <?= htmlspecialchars($status['expires_at'] ?: 'LIFETIME', ENT_QUOTES, 'UTF-8') ?>)
                    </div>
                </div>
                <div class="d-grid">
                    <a href="<?= BASE_URL ?>index.php" class="btn btn-primary fw-bold">Continue to Dashboard</a>
                </div>
            <?php else: ?>
                <div class="alert alert-danger small mb-3">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i>
                    <?= htmlspecialchars($error ?: ($status['error'] ?? 'Activation required for this machine.'), ENT_QUOTES, 'UTF-8') ?>
                </div>

                <?php if ($success): ?>
                    <div class="alert alert-success small mb-3"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>

                <div class="p-3 rounded-3 bg-light border mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="small fw-bold text-uppercase text-muted">This Machine System Key</span>
                        <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2" onclick="navigator.clipboard.writeText(document.getElementById('sysKeyBox').textContent.trim())">
                            <i class="bi bi-clipboard me-1"></i>Copy
                        </button>
                    </div>
                    <div id="sysKeyBox" class="font-monospace fw-bold fs-6 text-primary user-select-all"><?= htmlspecialchars($hw['system_key'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="text-muted mt-1" style="font-size: 11px;">
                        Product: <code><?= htmlspecialchars(LICENSE_PRODUCT_CODE, ENT_QUOTES, 'UTF-8') ?></code>
                        <?= $hw['primary_mac'] ? ' • MAC: <code>' . htmlspecialchars($hw['primary_mac'], ENT_QUOTES, 'UTF-8') . '</code>' : '' ?>
                    </div>
                </div>

                <form method="POST" enctype="multipart/form-data">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Paste License Key (<code>ULK1....</code>)</label>
                        <textarea name="license_key" rows="3" class="form-control font-monospace small" placeholder="ULK1.eyJ..."></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Or Upload <code>.lic</code> File</label>
                        <input type="file" name="license_file" accept=".lic,.txt" class="form-control form-control-sm">
                    </div>
                    <button type="submit" class="btn btn-primary w-100 fw-bold py-2">
                        <i class="bi bi-key-fill me-1"></i> Verify &amp; Activate License
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
