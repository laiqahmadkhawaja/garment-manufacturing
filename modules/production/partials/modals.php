<!-- RATE SETTINGS MODAL -->
<div class="modal fade" id="rateSettingsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-dark text-white py-3">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-sliders me-2"></i> Knitting &amp; Panel Press Rate Settings</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Single Shift Rate (Rs./min)</label>
                        <input type="number" step="0.01" min="0.01" id="setSingleMinRate" class="form-control fw-bold" value="<?= number_format($rateSettings['single_min_rate'], 2, '.', '') ?>">
                        <div class="form-text small">Excel default: 0.90</div>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Double Shift Rate (Rs./min)</label>
                        <input type="number" step="0.01" min="0.01" id="setDoubleMinRate" class="form-control fw-bold text-primary" value="<?= number_format($rateSettings['double_min_rate'], 2, '.', '') ?>">
                        <div class="form-text small">Excel default: 0.95</div>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Double Shift Sh2 Threshold (pcs)</label>
                        <input type="number" step="1" min="0" id="setDoubleThreshold" class="form-control fw-bold" value="<?= (int)$rateSettings['double_threshold'] ?>">
                        <div class="form-text small">If Sh2 &gt; this (10), both shifts get double rate</div>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Panel Press Rate (Rs./dozen)</label>
                        <input type="number" step="0.01" min="0" id="setPressDozenRate" class="form-control fw-bold text-success" value="<?= number_format($rateSettings['press_dozen_rate'], 2, '.', '') ?>">
                        <div class="form-text small">Excel LALA default: 72.00</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm fw-bold px-3" id="btnSaveRateSettings">Save Settings</button>
            </div>
        </div>
    </div>
</div>

<!-- ADD CUSTOM PART MODAL (TAB 1 KNITTING & TAB 2 PANEL PRESS) -->
<div class="modal fade" id="addCustomPartModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-primary text-white py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-puzzle me-1"></i> Add Part</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <div class="small text-muted mb-2" id="addPartContextLabel"></div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Part Name *</label>
                    <input type="text" id="newPartName" class="form-control form-control-sm" placeholder="e.g. Front 2, Collar, Pocket, Tape">
                </div>
                <div id="newPartKnitFields">
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Target Qty (pcs) *</label>
                        <input type="number" id="newPartTarget" class="form-control form-control-sm" min="0" value="0">
                    </div>
                    <div>
                        <label class="form-label small fw-semibold">Machine Time (min/pc)</label>
                        <input type="number" id="newPartTime" class="form-control form-control-sm" min="0" step="0.1" value="0">
                    </div>
                </div>
                <div id="newPartPressFields" class="d-none">
                    <label class="form-label small fw-semibold">Press Divisor (÷)</label>
                    <input type="number" id="newPartDivisor" class="form-control form-control-sm" min="0.1" step="0.1" value="2.5">
                    <div class="form-text small">2.5 = Body/Bazo, 4 = Pocket, 12 = Tape, 1 = Back 2</div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm fw-bold" id="btnConfirmAddPart">Next <i class="bi bi-arrow-right ms-1"></i></button>
            </div>
        </div>
    </div>
</div>

<!-- CONFIRM PERMANENT PRODUCT VS LOT-ONLY PART MODAL -->
<div class="modal fade" id="confirmPartScopeModal" data-bs-backdrop="static" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-warning bg-opacity-25 text-dark py-2 px-3">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-question-circle-fill text-warning me-2"></i> Save Part Permanently to Product?</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <p class="mb-2 small">
                    Do you want to save <strong class="text-primary" id="scopePartNameLbl">this part</strong> permanently with product <strong class="text-dark" id="scopeProductLbl">Product</strong>?
                </p>
                <div class="alert alert-light border small py-2 px-3 mb-2">
                    <div class="mb-1"><strong class="text-success">Yes (Permanent with Product):</strong> Agli baar jb b yeh product bany gi, yeh part Knitting aur Panel Press ma khud-ba-khud aa jaye ga.</div>
                    <div><strong class="text-secondary">No (Only This Lot):</strong> Sirf <strong id="scopeLotLbl">iss lot</strong> k liye add ho ga, product template ma save nhi ho ga.</div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2 d-flex justify-content-between">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnScopeBack"><i class="bi bi-arrow-left me-1"></i> Back</button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-primary btn-sm fw-semibold" id="btnScopeOnlyLot">No — Only This Lot</button>
                    <button type="button" class="btn btn-success btn-sm fw-bold" id="btnScopeSavePermanent"><i class="bi bi-check2-circle me-1"></i> Yes — Save to Product</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- CHANGE LOT / PRODUCT WORKFLOW MODAL -->
<div class="modal fade" id="changeLotWorkflowModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-primary text-white py-2 px-3">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-diagram-3-fill me-2"></i> Change Workflow</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <div class="small text-muted mb-2" id="cwLotProductContext"></div>
                <div class="mb-3">
                    <label class="form-label small fw-bold mb-1">Select Workflow Template *</label>
                    <select id="cwTemplateSelect" class="form-select form-select-sm fw-semibold"></select>
                    <div class="small text-muted mt-1 p-2 bg-light border rounded" id="cwTemplatePreview" style="font-size: 0.78rem;"></div>
                </div>
                <div class="border rounded-3 p-2 bg-light">
                    <div class="small fw-bold text-dark mb-2">Apply this workflow to:</div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="cwScope" id="cwScopeLot" value="lot" checked>
                        <label class="form-check-label small" for="cwScopeLot">
                            <strong class="text-primary">Only this Lot</strong> (<span id="cwLotNumLbl">LOT</span>) — sirf is lot par apply hoga
                        </label>
                    </div>
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="radio" name="cwScope" id="cwScopeProduct" value="product">
                        <label class="form-check-label small" for="cwScopeProduct">
                            <strong class="text-success">This Lot + All Future Lots of <span id="cwProdNameLbl">Product</span></strong> — next time is product ki har nayi lot par bhi yehi workflow lagega
                        </label>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm fw-bold px-3" id="btnApplyLotWorkflow">
                    <i class="bi bi-check2-circle me-1"></i> Apply Workflow
                </button>
            </div>
        </div>
    </div>
</div>

<!-- QUICK ADD WORK CODE MODAL (TAB 2) -->
<div class="modal fade" id="quickAddOpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-success text-white py-3">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-plus-circle me-2"></i> Quick Add Work Code / Operation</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-12 col-md-7">
                        <label class="form-label small fw-semibold">Work Name *</label>
                        <input type="text" id="qaOpName" class="form-control form-control-sm" placeholder="e.g. Coati Open Pocket, Tankay, Muramtiya">
                    </div>
                    <div class="col-12 col-md-5">
                        <label class="form-label small fw-semibold">Short Code</label>
                        <input type="text" id="qaOpCode" class="form-control form-control-sm text-uppercase" placeholder="e.g. COATIOP, TANKAY">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Rate (Rs.) *</label>
                        <input type="number" id="qaOpRate" class="form-control form-control-sm fw-bold" min="0" step="0.01" value="0">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Rate Unit</label>
                        <select id="qaOpUnit" class="form-select form-select-sm">
                            <option value="Per piece">Per piece</option>
                            <option value="Per dozen">Per dozen (auto ÷ 12)</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Department</label>
                        <select id="qaOpDept" class="form-select form-select-sm">
                            <option value="">-- General / Production --</option>
                            <?php foreach ($departments as $dep): ?>
                                <option value="<?= (int)$dep['id'] ?>"><?= clean($dep['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Detail / Description</label>
                        <input type="text" id="qaOpDesc" class="form-control form-control-sm" placeholder="Optional detail">
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success btn-sm fw-bold px-3" id="btnConfirmQuickOp">Save Work Code</button>
            </div>
        </div>
    </div>
</div>
