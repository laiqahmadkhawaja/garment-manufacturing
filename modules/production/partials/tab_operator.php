<!-- TAB 1: OPERATOR / KNITTING (ELEMENT-WISE - ORDER BOOK STYLE) -->
<div class="tab-pane fade <?= $initialTab === 'operator' ? 'show active' : '' ?>" id="paneOperator" role="tabpanel">
    <div class="card-modern shadow-sm mb-3">
        <div class="card-modern-body p-3">
            <div class="row g-2 align-items-end">
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">Entry Date *</label>
                    <input type="date" id="knitDate" class="form-control form-control-sm fw-semibold" value="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-12 col-md-5">
                    <label class="form-label small fw-semibold mb-1">Select Production Lot *</label>
                    <select id="knitLotSelect" class="form-select form-select-sm fw-bold text-primary">
                        <option value="">-- Choose Lot --</option>
                        <?php foreach ($lots as $l): ?>
                            <option value="<?= (int)$l['id'] ?>" <?= $preselectedLotId === (int)$l['id'] ? 'selected' : '' ?>>
                                LOT #<?= clean($l['lot_number']) ?> — <?= clean($l['product_name']) ?><?= $l['design_number'] ? ' (#' . clean($l['design_number']) . ')' : '' ?> [<?= (int)$l['total_pieces'] ?> pcs | <?= (int)$l['total_colors'] ?> col]
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <div class="p-2 rounded-2 bg-light border d-flex align-items-center justify-content-between">
                        <div class="small">
                            <span class="text-muted">Single:</span> <strong class="text-dark" id="lblBadgeSingleRate">Rs. <?= number_format($rateSettings['single_min_rate'], 2) ?>/m</strong>
                            <span class="mx-1 text-muted">|</span>
                            <span class="text-muted">Double (&gt;<span id="lblBadgeDoubleThresh"><?= (int)$rateSettings['double_threshold'] ?></span>):</span>
                            <strong class="text-primary" id="lblBadgeDoubleRate">Rs. <?= number_format($rateSettings['double_min_rate'], 2) ?>/m</strong>
                        </div>
                        <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2" data-bs-toggle="modal" data-bs-target="#rateSettingsModal" title="Configure Knitting & Press Rates">
                            <i class="bi bi-gear-fill"></i>
                        </button>
                    </div>
                </div>
                <div class="col-12 col-md-2 text-md-end">
                    <button type="button" class="btn btn-sm btn-outline-primary w-100 fw-semibold" id="btnAddCustomPart" disabled>
                        <i class="bi bi-plus-circle me-1"></i> Add Part
                    </button>
                </div>
            </div>

            <!-- Lot Summary Banner -->
            <div id="knitLotBanner" class="alert alert-light border mt-3 mb-0 py-2 px-3 d-none">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 small">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="fw-bold fs-6 text-dark" id="knitBannerLotNum">LOT #--</span>
                        <span class="badge bg-primary-subtle text-primary border" id="knitBannerProduct">--</span>
                        <span class="badge bg-secondary-subtle text-secondary border" id="knitBannerSize">--</span>
                        <span class="badge bg-dark" id="knitBannerQty">0 pcs</span>
                        <span class="badge bg-info-subtle text-info-emphasis border" id="knitBannerColors">0 colors</span>
                    </div>
                    <div class="text-muted">
                        <i class="bi bi-info-circle me-1"></i> Shift &amp; Operator can differ per part (e.g. Front Double Shift, Pocket Single Shift).
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Elements Table -->
    <div class="card-modern shadow-sm mb-4">
        <div class="card-modern-header py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-cpu-fill text-primary me-1"></i> Element-Wise Knitting Entry</h6>
                <span class="text-muted small">Enter Time (min/pc), Shift 1 &amp; optional Shift 2 pieces. If Sh2 &gt; <span class="lblThreshInline"><?= (int)$rateSettings['double_threshold'] ?></span> pcs, both shifts auto-upgrade to double-shift rate.</span>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-3">
                <div class="form-check mb-0 small">
                    <input class="form-check-input" type="checkbox" id="knitAllowExtra">
                    <label class="form-check-label fw-semibold text-danger" for="knitAllowExtra" title="Enable only if intentionally exceeding Target Qty">
                        Allow Extra
                    </label>
                </div>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnKnitFillAllPending" title="Fill remaining pending into Sh1 for empty rows">
                    <i class="bi bi-magic me-1"></i> Fill Pending → Sh1
                </button>
                <button type="button" class="btn btn-sm btn-success fw-bold px-3" id="btnSaveKnitting" disabled>
                    <i class="bi bi-check2-circle me-1"></i> Save Knitting Entries
                </button>
            </div>
        </div>
        <div class="card-modern-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered table-hover align-middle mb-0" id="knitElementsTable" style="font-size: 0.84rem;">
                    <thead class="table-light text-center">
                        <tr>
                            <th class="text-start" style="min-width: 145px;">Part / Element</th>
                            <th style="width: 90px;">Target Qty</th>
                            <th style="width: 115px;">Done / Pending</th>
                            <th style="width: 95px;">Time (min)</th>
                            <th style="min-width: 165px;" class="bg-warning bg-opacity-10">☀️ Sh1 Operator</th>
                            <th style="width: 105px;" class="bg-warning bg-opacity-10">☀️ Sh1 Qty</th>
                            <th style="min-width: 165px;" class="bg-primary bg-opacity-10">🌙 Sh2 Operator</th>
                            <th style="width: 95px;" class="bg-primary bg-opacity-10">🌙 Sh2 Qty</th>
                            <th class="text-end" style="min-width: 155px;">Rate &amp; Labour</th>
                        </tr>
                    </thead>
                    <tbody id="knitElementsTbody">
                        <tr>
                            <td colspan="9" class="text-center py-5 text-muted">
                                <i class="bi bi-layers fs-2 d-block mb-2 opacity-50"></i>
                                Select a Lot above to load its parts (Front, Back, Bazo, Pocket, etc.)
                            </td>
                        </tr>
                    </tbody>
                    <tfoot class="table-light fw-bold" id="knitElementsTfoot" style="display: none;">
                        <tr>
                            <td colspan="5" class="text-end text-muted">Today's Entry Summary:</td>
                            <td class="text-center text-primary" id="knitFootSh1Pcs">0 pcs</td>
                            <td class="text-end text-muted">Sh2:</td>
                            <td class="text-center text-primary" id="knitFootSh2Pcs">0 pcs</td>
                            <td class="text-end text-success fs-6" id="knitFootTotalLabour">Rs. 0.00</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    <!-- Saved Knitting Entries for Selected Lot -->
    <div class="card-modern shadow-sm">
        <div class="card-modern-header py-2 px-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-clock-history text-primary me-1"></i> Saved Knitting Entries for Selected Lot</h6>
            <span class="badge bg-light text-dark border" id="knitHistCount">0 entries</span>
        </div>
        <div class="card-modern-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.83rem;">
                    <thead class="table-light">
                        <tr>
                            <th>Entry #</th>
                            <th>Date</th>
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
                        <tr><td colspan="10" class="text-center py-3 text-muted">Select a lot to view saved knitting entries.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
