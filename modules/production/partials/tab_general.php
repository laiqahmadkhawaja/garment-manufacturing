<!-- TAB 2: GENERAL WORK ENTRY (BY OPERATION ALL-LOTS FAST SHEET + MULTI-OP DARZIDETAIL) -->
<div class="tab-pane fade <?= $initialTab === 'general' ? 'show active' : '' ?>" id="paneGeneral" role="tabpanel">
    <div class="card-modern shadow-sm mb-4">
        <div class="card-modern-header py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <div class="btn-group btn-group-sm" role="group">
                    <button type="button" class="btn btn-success fw-bold" id="btnSubByLot">
                        <i class="bi bi-layers-fill me-1"></i> By Lot (All Operations)
                    </button>
                    <button type="button" class="btn btn-outline-secondary fw-semibold" id="btnSubByOperation">
                        <i class="bi bi-list-task me-1"></i> By Operation (All Lots)
                    </button>
                    <button type="button" class="btn btn-outline-secondary fw-semibold" id="btnSubMultiRow">
                        <i class="bi bi-table me-1"></i> Multi-Operation Sheet
                    </button>
                </div>
                <span class="text-muted small d-none d-md-inline" id="genSubModeHint">Select a lot to see and enter all its operations together</span>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <div class="d-flex flex-wrap align-items-center gap-2 bg-light border rounded-3 px-2 py-1" title="Choose where the Piece Rate comes from">
                    <span class="small fw-bold text-muted">Rate From:</span>
                    <div class="form-check form-check-inline mb-0 small">
                        <input class="form-check-input gen-rate-src-radio" type="radio" name="genRateSource" id="rateSrcOperation" value="operation" checked>
                        <label class="form-check-label fw-semibold text-primary" for="rateSrcOperation">Operation Rate</label>
                    </div>
                    <div class="form-check form-check-inline mb-0 small">
                        <input class="form-check-input gen-rate-src-radio" type="radio" name="genRateSource" id="rateSrcWorker" value="worker">
                        <label class="form-check-label fw-semibold text-success" for="rateSrcWorker">Operator / Worker Profile</label>
                    </div>
                </div>
                <a href="<?= BASE_URL ?>modules/settings/operations.php" target="_blank" class="btn btn-sm btn-outline-secondary fw-semibold" title="Edit Operation Default Rates">
                    <i class="bi bi-sliders me-1"></i>Edit Op Rates
                </a>
                <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" data-bs-toggle="modal" data-bs-target="#quickAddOpModal">
                    <i class="bi bi-plus-lg me-1"></i> New Work Code
                </button>
            </div>
        </div>

        <!-- SUB-MODE 0 (DEFAULT): BY LOT — ALL OPERATIONS -->
        <div id="genByLotWrapper">
            <div class="card-modern-body p-3 bg-light border-bottom">
                <div class="row g-2 align-items-end">
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Entry Date *</label>
                        <input type="date" id="lotOpDate" class="form-control form-control-sm fw-semibold" value="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-semibold mb-1">Select Lot *</label>
                        <select id="lotOpLotSelect" class="form-select form-select-sm fw-bold text-primary">
                            <option value="">-- Choose Active Lot --</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-6 d-flex flex-wrap justify-content-md-end align-items-center gap-3">
                        <div class="form-check form-check-inline mb-0 small">
                            <input class="form-check-input" type="checkbox" id="lotOpFilterWorkers" checked>
                            <label class="form-check-label fw-semibold" for="lotOpFilterWorkers">Only Dept Workers</label>
                        </div>
                        <div class="form-check form-check-inline mb-0 small">
                            <input class="form-check-input" type="checkbox" id="lotOpShowCompleted" checked>
                            <label class="form-check-label text-muted" for="lotOpShowCompleted">Show Done</label>
                        </div>
                        <div class="form-check form-check-inline mb-0 small">
                            <input class="form-check-input" type="checkbox" id="lotOpAllowExtra">
                            <label class="form-check-label fw-semibold text-danger" for="lotOpAllowExtra">Allow Extra</label>
                        </div>
                    </div>
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2 pt-2 border-top">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="text-muted small" id="lotOpSummary">Select a lot to load all its workflow operations.</span>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle py-1 px-2 d-none" id="lotOpWorkflowBadge">Workflow: —</span>
                        <button type="button" class="btn btn-xs btn-outline-primary fw-semibold py-0 px-2 d-none" id="btnChangeLotWorkflow" title="Change Workflow for this Lot or Product">
                            <i class="bi bi-diagram-3 me-1"></i>Change Workflow
                        </button>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-white text-dark border py-2 px-3" id="lotOpBatchBadge">Entered: 0 pcs | Rs. 0.00</span>
                        <button type="button" class="btn btn-success btn-sm fw-bold px-4 shadow-sm" id="btnSaveLotOpBatch" disabled>
                            <i class="bi bi-check2-all me-1"></i> Save All Operations
                        </button>
                    </div>
                </div>
            </div>
            <div class="card-modern-body p-0">
                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle mb-0" id="lotOpTable" style="font-size: 0.83rem;">
                        <thead class="table-light text-center">
                            <tr>
                                <th style="width: 40px;">#</th>
                                <th class="text-start" style="min-width: 175px;">Operation</th>
                                <th style="width: 80px;">Target</th>
                                <th style="width: 80px;">Done</th>
                                <th style="width: 85px;">Pending</th>
                                <th style="min-width: 190px;">Worker</th>
                                <th style="min-width: 100px; width: 100px;">Rate / pc</th>
                                <th style="min-width: 120px; width: 120px;">Today Qty</th>
                                <th class="text-end" style="width: 110px;">Amount</th>
                                <th style="min-width: 115px;">Status</th>
                            </tr>
                        </thead>
                        <tbody id="lotOpTbody">
                            <tr><td colspan="10" class="text-center py-5 text-muted">Select a lot above to load all its operations.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- SUB-MODE A: BY OPERATION — ALL ACTIVE LOTS -->
        <div id="genByOpWrapper" class="d-none">
            <div class="card-modern-body p-3 bg-light border-bottom">
                <div class="row g-2 align-items-end">
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Entry Date *</label>
                        <input type="date" id="opLotDate" class="form-control form-control-sm fw-semibold" value="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-semibold mb-1">Select Operation / Work Code *</label>
                        <select id="opLotOpSelect" class="form-select form-select-sm fw-bold text-primary">
                            <option value="">-- Choose Operation (e.g. Cutting, Safety, Button...) --</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-semibold mb-1">Quick Assign Worker (Optional)</label>
                        <div class="input-group input-group-sm">
                            <select id="opLotDefaultWorker" class="form-select form-select-sm fw-semibold">
                                <option value="">-- Select Worker --</option>
                            </select>
                            <button type="button" class="btn btn-outline-primary" id="btnApplyWorkerAllLots" title="Apply selected worker to all pending lot rows">Apply All</button>
                        </div>
                    </div>
                    <div class="col-12 col-md-3 d-flex flex-wrap justify-content-md-end align-items-center gap-2">
                        <div class="form-check form-check-inline mb-0 small">
                            <input class="form-check-input" type="checkbox" id="opLotOnlyActiveOps" checked>
                            <label class="form-check-label fw-semibold text-primary" for="opLotOnlyActiveOps" title="Show only operations & lots assigned in active lot workflows">Only Lot Workflow Ops</label>
                        </div>
                        <div class="form-check form-check-inline mb-0 small">
                            <input class="form-check-input" type="checkbox" id="opLotFilterWorkers" checked>
                            <label class="form-check-label fw-semibold" for="opLotFilterWorkers" title="Show only workers assigned to this operation or department">Only Dept Workers</label>
                        </div>
                        <div class="form-check form-check-inline mb-0 small">
                            <input class="form-check-input" type="checkbox" id="opLotShowCompleted">
                            <label class="form-check-label text-muted" for="opLotShowCompleted">Show Done</label>
                        </div>
                    </div>
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2 pt-2 border-top">
                    <div class="d-flex flex-wrap align-items-center gap-3 small">
                        <span class="text-muted" id="opLotRateSummary">Select an operation to load all active lots.</span>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="opLotAllowExtra">
                            <label class="form-check-label fw-semibold text-danger" for="opLotAllowExtra">Allow Extra / Over-Qty</label>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-white text-dark border py-2 px-3" id="opLotBatchBadge">Entered: 0 pcs | Rs. 0.00</span>
                        <button type="button" class="btn btn-success btn-sm fw-bold px-4 shadow-sm" id="btnSaveOpLotBatch" disabled>
                            <i class="bi bi-check2-all me-1"></i> Save All Entered Lots
                        </button>
                    </div>
                </div>
            </div>

            <div class="card-modern-body p-0">
                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle mb-0" id="opLotTable" style="font-size: 0.83rem;">
                        <thead class="table-light text-center">
                            <tr>
                                <th style="width: 40px;">#</th>
                                <th class="text-start" style="min-width: 175px;">Lot # &amp; Product</th>
                                <th style="width: 80px;">Total Lot</th>
                                <th style="width: 80px;">Done</th>
                                <th style="width: 85px;">Pending</th>
                                <th style="min-width: 190px;">Worker</th>
                                <th style="width: 90px;">Sub-Lot</th>
                                <th style="width: 90px;">Rate / pc</th>
                                <th style="width: 120px;">Today Qty</th>
                                <th class="text-end" style="width: 110px;">Amount</th>
                                <th style="min-width: 115px;">Status</th>
                            </tr>
                        </thead>
                        <tbody id="opLotTbody">
                            <tr><td colspan="11" class="text-center py-5 text-muted">Select an operation above (e.g. Cutting) to load all active lots row-by-row.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- SUB-MODE B: MULTI-OPERATION SHEET (DARZIDETAIL) -->
        <div id="genMultiRowWrapper" class="d-none">
            <div class="card-modern-body p-2 bg-light border-bottom">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 px-1">
                    <div class="d-flex flex-wrap align-items-center gap-3 small">
                        <div class="d-flex align-items-center gap-1">
                            <label class="fw-semibold text-muted mb-0">Default Date:</label>
                            <input type="date" id="genDefaultDate" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" style="width: 145px;">
                        </div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="genAllowExtra">
                            <label class="form-check-label fw-semibold text-danger" for="genAllowExtra" title="Enable if entering split sub-lots that intentionally exceed Lot total">
                                Allow Extra / Over-Qty
                            </label>
                        </div>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-secondary" id="btnGenAdd1Row">+1 Row</button>
                            <button type="button" class="btn btn-outline-secondary" id="btnGenAdd5Rows">+5 Rows</button>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-white text-dark border py-2 px-3" id="genBatchTotalBadge">Batch Total: 0 pcs | Rs. 0.00</span>
                        <button type="button" class="btn btn-success btn-sm fw-bold px-4 shadow-sm" id="btnSaveGeneralBatch">
                            <i class="bi bi-check2-all me-1"></i> Save All Rows
                        </button>
                    </div>
                </div>
            </div>

            <div class="card-modern-body p-0">
                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle mb-0" id="generalWorkTable" style="font-size: 0.83rem;">
                        <thead class="table-light text-center">
                            <tr>
                                <th style="width: 36px;">#</th>
                                <th style="width: 132px;">Date</th>
                                <th style="min-width: 195px;">Lot #</th>
                                <th style="width: 95px;">Sub-Lot / Des.</th>
                                <th style="min-width: 210px;">Work Code / Operation</th>
                                <th style="min-width: 175px;">Worker</th>
                                <th style="min-width: 110px; width: 110px;">Rate / pc</th>
                                <th style="min-width: 110px; width: 110px;">Qty (pcs)</th>
                                <th style="width: 110px;" class="text-end">Amount</th>
                                <th style="min-width: 135px;">Lot Status</th>
                                <th style="min-width: 110px;">Note</th>
                                <th style="width: 42px;"></th>
                            </tr>
                        </thead>
                        <tbody id="generalWorkTbody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent General Work Entries -->
    <div class="card-modern shadow-sm">
        <div class="card-modern-header py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-journal-text text-success me-1"></i> Recent General Work Entries</h6>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <select id="genFilterLot" class="form-select form-select-sm" style="width: 185px;">
                    <option value="">All Lots</option>
                    <?php foreach ($lots as $l): ?>
                        <option value="<?= (int)$l['id'] ?>">LOT #<?= clean($l['lot_number']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="genFilterWorker" class="form-select form-select-sm" style="width: 185px;">
                    <option value="">All Workers</option>
                    <?php foreach ($workers as $w): ?>
                        <option value="<?= (int)$w['id'] ?>"><?= clean($w['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnGenReloadHist" title="Refresh">
                    <i class="bi bi-arrow-clockwise"></i>
                </button>
            </div>
        </div>
        <div class="card-modern-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.83rem;">
                    <thead class="table-light">
                        <tr>
                            <th>Entry #</th>
                            <th>Date</th>
                            <th>Lot #</th>
                            <th>Sub-Lot</th>
                            <th>Worker</th>
                            <th>Operation</th>
                            <th class="text-center">Qty</th>
                            <th class="text-end">Rate</th>
                            <th class="text-end">Amount</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody id="generalHistoryTbody">
                        <tr><td colspan="10" class="text-center py-4 text-muted">Loading recent entries...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
