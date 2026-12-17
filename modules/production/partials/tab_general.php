<!-- TAB 2: GENERAL WORK ENTRY (DARZIDETAIL STYLE - WHOLE LOT OPERATIONS) -->
<div class="tab-pane fade <?= $initialTab === 'general' ? 'show active' : '' ?>" id="paneGeneral" role="tabpanel">
    <div class="card-modern shadow-sm mb-4">
        <div class="card-modern-header py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-table text-success me-1"></i> Fast Work Entry Sheet (Katai, Darzi, Safty, Tankay, Kaj, Button, Packing)</h6>
                <span class="text-muted small">Enter Lot #, Worker, Work Code &amp; Pieces — no Color/Size matrix required. Tab across fields for rapid entry.</span>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" data-bs-toggle="modal" data-bs-target="#quickAddOpModal">
                    <i class="bi bi-plus-lg me-1"></i> New Work Code
                </button>
                <div class="btn-group btn-group-sm">
                    <button type="button" class="btn btn-outline-secondary" id="btnGenAdd1Row">+1 Row</button>
                    <button type="button" class="btn btn-outline-secondary" id="btnGenAdd5Rows">+5 Rows</button>
                </div>
            </div>
        </div>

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
                            <th style="min-width: 175px;">Worker</th>
                            <th style="min-width: 210px;">Work Code / Operation</th>
                            <th style="width: 95px;">Rate / pc</th>
                            <th style="width: 95px;">Qty (pcs)</th>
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
