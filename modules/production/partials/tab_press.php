<!-- TAB 2: PANEL PRESS ENTRY (DYNAMIC PRODUCT ELEMENTS + LALA WEIGHTED DOZEN FORMULA) -->
<div class="tab-pane fade <?= $initialTab === 'press' ? 'show active' : '' ?>" id="panePress" role="tabpanel">
    <div class="row g-3 mb-4">
        <div class="col-12 col-lg-7">
            <div class="card-modern shadow-sm h-100">
                <div class="card-modern-header py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-iron text-info me-1"></i> Panel Press Entry (LALA Weighted Formula)</h6>
                        <span class="text-muted small">Select a Lot to load its product elements automatically, or add custom parts</span>
                    </div>
                    <button type="button" class="btn btn-xs btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#rateSettingsModal">
                        <i class="bi bi-gear-fill me-1"></i> Rate: Rs. <span id="lblPressRateSetting"><?= number_format($rateSettings['press_dozen_rate'], 2) ?></span>/dz
                    </button>
                </div>
                <div class="card-modern-body p-3">
                    <div class="row g-2 mb-3">
                        <div class="col-6 col-md-4">
                            <label class="form-label small fw-semibold mb-1">Date *</label>
                            <input type="date" id="pressDate" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label small fw-semibold mb-1">Lot # *</label>
                            <select id="pressLotSelect" class="form-select form-select-sm fw-bold text-primary">
                                <option value="">-- Select Lot --</option>
                                <?php foreach ($lots as $l): ?>
                                    <option value="<?= (int)$l['id'] ?>" data-colors="<?= max(1, (int)$l['total_colors']) ?>" data-lot-number="<?= clean($l['lot_number']) ?>" data-product-name="<?= clean($l['product_name']) ?>" <?= $preselectedLotId === (int)$l['id'] ? 'selected' : '' ?>>
                                        LOT #<?= clean($l['lot_number']) ?> — <?= clean($l['product_name']) ?> (<?= (int)$l['total_colors'] ?: 1 ?> col)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label small fw-semibold mb-1">Press Worker *</label>
                            <select id="pressWorkerSelect" class="form-select form-select-sm fw-semibold">
                                <option value="">-- Select Worker --</option>
                            </select>
                        </div>
                        <div class="col-4 col-md-3">
                            <label class="form-label small fw-semibold mb-1">Colors *</label>
                            <input type="number" id="pressColors" class="form-control form-control-sm fw-bold text-center press-inp" min="1" step="1" value="6">
                        </div>
                        <div class="col-4 col-md-3">
                            <label class="form-label small fw-semibold mb-1">Rate / Dozen (Rs.)</label>
                            <input type="number" id="pressRateDz" class="form-control form-control-sm text-end fw-bold text-success press-inp" min="0" step="0.01" value="<?= number_format($rateSettings['press_dozen_rate'], 2, '.', '') ?>">
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label small fw-semibold mb-1">Notes (Optional)</label>
                            <input type="text" id="pressNotes" class="form-control form-control-sm" placeholder="Optional note...">
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <span class="small fw-bold text-dark">Product Parts / Panels</span>
                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle" id="pressPartsSourceBadge">Standard LALA</span>
                        </div>
                        <div class="d-flex gap-1 flex-wrap">
                            <button type="button" class="btn btn-xs btn-outline-info" id="btnFillFullLotPress" title="Fill full Lot knitted/planned quantities for all parts">
                                <i class="bi bi-arrow-down-circle me-1"></i> Full Lot Qty
                            </button>
                            <button type="button" class="btn btn-xs btn-outline-secondary" id="btnLoadStdPressParts" title="Load standard 6 LALA panels">
                                <i class="bi bi-list-ul me-1"></i> Standard 6 Panels
                            </button>
                            <button type="button" class="btn btn-xs btn-outline-primary" id="btnAddPressPart">
                                <i class="bi bi-plus-circle me-1"></i> Add Part
                            </button>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle mb-1" style="font-size: 0.83rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Part / Element</th>
                                    <th class="text-center" style="width: 105px;">Qty (per col)</th>
                                    <th class="text-center" style="width: 105px;" title="Total pieces = Qty (per col) × Colors">Total Pcs</th>
                                    <th class="text-center" style="width: 100px;" title="LALA Weight Divisor: 2.5, 2, 1, 4, 12, or 0 = Skip">Divisor (÷)</th>
                                    <th class="text-end" style="width: 105px;">Weighted Pcs</th>
                                    <th class="text-center" style="width: 40px;"></th>
                                </tr>
                            </thead>
                            <tbody id="pressPanelsTbody">
                                <tr><td colspan="6" class="text-center py-3 text-muted">Select a Lot or click Add Part...</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="text-muted" style="font-size: 0.74rem;">
                        Formula per part: <code>(Qty × Colors) ÷ Divisor</code> &nbsp;|&nbsp; Set per-element defaults in <strong>Settings &rarr; Products / Edit Product</strong> (<code>LALA Div</code>: <b>2.5</b>, <b>2</b>, <b>1</b>, <b>4</b>, <b>12</b>, or <b>0</b> = Skip).
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-5">
            <div class="card-modern shadow-sm h-100 border-info-subtle">
                <div class="card-modern-header py-2 px-3 bg-info bg-opacity-10">
                    <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-calculator me-1 text-info"></i> Live Calculation Preview</h6>
                </div>
                <div class="card-modern-body p-3 d-flex flex-column justify-content-between">
                    <div>
                        <table class="table table-sm table-borderless mb-2 small">
                            <tbody id="pressPrevBreakdownTbody">
                                <tr><td colspan="2" class="text-muted fst-italic">Enter part quantities to see weighted breakdown...</td></tr>
                            </tbody>
                        </table>
                        <table class="table table-sm table-borderless mb-3 small">
                            <tbody>
                                <tr class="border-top">
                                    <td class="fw-semibold text-dark pt-2">Total Weighted Pieces</td>
                                    <td class="text-end fw-bold text-primary pt-2" id="pressPrevWeighted">0.00 pcs</td>
                                </tr>
                                <tr>
                                    <td class="fw-semibold text-dark">Total Dozens (Weighted ÷ 12)</td>
                                    <td class="text-end fw-bold text-info-emphasis fs-6" id="pressPrevDozens">0.00 dz</td>
                                </tr>
                                <tr class="border-top">
                                    <td class="fw-bold text-dark fs-6 pt-2">Total Labour Amount</td>
                                    <td class="text-end fw-bold text-success fs-4 pt-2" id="pressPrevAmount">Rs. 0.00</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <button type="button" class="btn btn-info text-white fw-bold w-100 py-2 shadow-sm" id="btnSavePressEntry">
                        <i class="bi bi-check2-circle me-1"></i> Save Panel Press Entry
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent Panel Press History -->
    <div class="card-modern shadow-sm">
        <div class="card-modern-header py-2 px-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-clock-history text-info me-1"></i> Recent Panel Press Entries</h6>
            <span class="badge bg-light text-dark border" id="pressHistCount">0 entries</span>
        </div>
        <div class="card-modern-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.83rem;">
                    <thead class="table-light">
                        <tr>
                            <th>Entry #</th>
                            <th>Date</th>
                            <th>Lot #</th>
                            <th>Worker</th>
                            <th>Panel Breakdown</th>
                            <th class="text-center">Dozens</th>
                            <th class="text-end">Amount</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody id="pressHistoryTbody">
                        <tr><td colspan="8" class="text-center py-3 text-muted">Loading panel press history...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
