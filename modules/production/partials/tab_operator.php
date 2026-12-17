<!-- TAB 1: OPERATOR / KNITTING (MULTI-LOT ELEMENT-WISE - ORDER BOOK STYLE) -->
<div class="tab-pane fade <?= $initialTab === 'operator' ? 'show active' : '' ?>" id="paneOperator" role="tabpanel">
    <!-- TOP TOOLBAR -->
    <div class="card-modern shadow-sm mb-3">
        <div class="card-modern-body p-3">
            <div class="row g-2 align-items-end">
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">Entry Date *</label>
                    <input type="date" id="knitDate" class="form-control form-control-sm fw-semibold" value="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-semibold mb-1">Lot Filter</label>
                    <select id="knitLotSelect" class="form-select form-select-sm fw-bold text-primary">
                        <option value="0">-- All Active Lots (Multi-Lot Entry) --</option>
                        <?php foreach ($lots as $l): ?>
                            <option value="<?= (int)$l['id'] ?>" <?= $preselectedLotId === (int)$l['id'] ? 'selected' : '' ?>>
                                LOT #<?= clean($l['lot_number']) ?> — <?= clean($l['product_name']) ?><?= $l['design_number'] ? ' (#' . clean($l['design_number']) . ')' : '' ?> [<?= (int)$l['total_pieces'] ?> pcs | <?= (int)$l['total_colors'] ?> col]
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-3">
                    <div class="p-2 rounded-2 bg-light border d-flex align-items-center justify-content-between">
                        <div class="small">
                            <span class="text-muted">Single:</span> <strong class="text-dark" id="lblBadgeSingleRate">Rs. <?= number_format($rateSettings['single_min_rate'], 2) ?>/m</strong>
                            <span class="mx-1 text-muted">|</span>
                            <span class="text-muted">Dbl (&gt;<span id="lblBadgeDoubleThresh"><?= (int)$rateSettings['double_threshold'] ?></span>):</span>
                            <strong class="text-primary" id="lblBadgeDoubleRate">Rs. <?= number_format($rateSettings['double_min_rate'], 2) ?>/m</strong>
                        </div>
                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2" data-bs-toggle="modal" data-bs-target="#rateSettingsModal" title="Configure Knitting & Press Rates">
                            <i class="bi bi-gear-fill"></i>
                        </button>
                    </div>
                </div>
                <div class="col-12 col-md-3 d-flex flex-wrap justify-content-md-end align-items-center gap-2">
                    <div class="form-check form-check-inline mb-0 small">
                        <input class="form-check-input" type="checkbox" id="knitOnlyOperators" checked>
                        <label class="form-check-label fw-semibold" for="knitOnlyOperators" title="Show only Machine Knitting Operators in Shift dropdowns">Only Operators</label>
                    </div>
                    <div class="form-check form-check-inline mb-0 small">
                        <input class="form-check-input" type="checkbox" id="knitShowCompleted">
                        <label class="form-check-label text-muted" for="knitShowCompleted">Show Done Lots</label>
                    </div>
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2 pt-2 border-top">
                <div class="d-flex flex-wrap align-items-center gap-3 small">
                    <span class="text-muted">
                        <i class="bi bi-info-circle me-1"></i> Enter pieces across <strong>one or multiple lots</strong> and click Save once. Sh2 &gt; <span class="lblThreshInline"><?= (int)$rateSettings['double_threshold'] ?></span> auto-upgrades both shifts.
                    </span>
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" id="knitAllowExtra">
                        <label class="form-check-label fw-semibold text-danger" for="knitAllowExtra" title="Enable only if intentionally exceeding Target Qty">
                            Allow Extra
                        </label>
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="badge bg-white text-dark border py-2 px-3" id="knitGlobalSummaryBadge">
                        Sh1: 0 pcs | Sh2: 0 pcs | Rs. 0.00
                    </span>
                    <button type="button" class="btn btn-sm btn-success fw-bold px-4 shadow-sm" id="btnSaveKnitting" disabled>
                        <i class="bi bi-check2-all me-1"></i> Save All Knitting Entries
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- MULTI-LOT KNITTING CARDS CONTAINER -->
    <div id="knitMultiLotContainer" class="mb-4">
        <div class="card-modern shadow-sm text-center py-5 text-muted">
            <div class="spinner-border spinner-border-sm text-primary me-2"></div> Loading active lots...
        </div>
    </div>

    <!-- Saved Knitting Entries -->
    <div class="card-modern shadow-sm">
        <div class="card-modern-header py-2 px-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-clock-history text-primary me-1"></i> Recent Saved Knitting Entries</h6>
            <span class="badge bg-light text-dark border" id="knitHistCount">0 entries</span>
        </div>
        <div class="card-modern-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.83rem;">
                    <thead class="table-light">
                        <tr>
                            <th>Entry #</th>
                            <th>Date</th>
                            <th>Lot #</th>
                            <th>Part / Element</th>
                            <th>Operator</th>
                            <th>Shift</th>
                            <th class="text-center">Qty</th>
                            <th class="text-center">Time</th>
                            <th class="text-center">Rate/min</th>
                            <th class="text-end">Amount</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody id="knitHistoryTbody">
                        <tr><td colspan="11" class="text-center py-3 text-muted">Loading knitting entries...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
