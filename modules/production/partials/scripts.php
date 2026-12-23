<script>
document.addEventListener('DOMContentLoaded', function() {
    const API_URL = `${window.BASE_URL}modules/production/entry_api.php`;
    const CSRF_TOKEN = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const ALL_WORKERS = <?= json_encode($workers, JSON_UNESCAPED_UNICODE) ?>;
    const INITIAL_LOT_ID = <?= (int)$preselectedLotId ?>;
    const INITIAL_OP_ID = <?= (int)$preselectedOpId ?>;
    const INITIAL_TAB = <?= json_encode($initialTab) ?>;

    let rateSettings = <?= json_encode($rateSettings) ?>;
    let currentKnitData = null;
    let genState = {
        lots: [],
        workers: [],
        operations: [],
        op_worker_map: {},
        rate_overrides: {},
        done_map: {},
        recent_entries: [],
        loaded: false
    };
    let pressState = { loaded: false };
    let lastTouchedKnitLotId = INITIAL_LOT_ID || 0;

    function esc(str) {
        return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    }

    function showAlert(type, msg) {
        const container = document.getElementById('prodAlertBox');
        if (!container) return;
        const id = 'al-' + Date.now();
        container.innerHTML = `
            <div id="${id}" class="alert alert-${type} alert-dismissible fade show shadow-sm py-2 px-3 small d-flex align-items-center gap-2 mb-3">
                <i class="bi ${type === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill'} fs-6"></i>
                <div class="fw-semibold">${esc(msg)}</div>
                <button type="button" class="btn-close btn-sm ms-auto" data-bs-dismiss="alert"></button>
            </div>
        `;
        setTimeout(() => {
            const el = document.getElementById(id);
            if (el) el.remove();
        }, 7000);
    }

    async function apiGet(params) {
        const qs = new URLSearchParams(params).toString();
        const res = await fetch(`${API_URL}?${qs}`);
        const data = await res.json();
        if (!res.ok || data.status !== 'success') {
            throw new Error(data.message || 'Server error');
        }
        return data;
    }

    async function apiPost(action, payload) {
        const body = Object.assign({}, payload, { action, csrf_token: CSRF_TOKEN });
        const res = await fetch(API_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF_TOKEN },
            body: JSON.stringify(body)
        });
        const data = await res.json();
        if (!res.ok || data.status !== 'success') {
            throw new Error(data.message || 'Request failed');
        }
        return data;
    }

    // =========================================================================
    // SHARED RATE SETTINGS MODAL
    // =========================================================================
    function syncRateBadges() {
        document.getElementById('lblBadgeSingleRate').textContent = `Rs. ${parseFloat(rateSettings.single_min_rate).toFixed(2)}/m`;
        document.getElementById('lblBadgeDoubleRate').textContent = `Rs. ${parseFloat(rateSettings.double_min_rate).toFixed(2)}/m`;
        document.getElementById('lblBadgeDoubleThresh').textContent = rateSettings.double_threshold;
        document.querySelectorAll('.lblThreshInline').forEach(el => el.textContent = rateSettings.double_threshold);
        const pressLbl = document.getElementById('lblPressRateSetting');
        if (pressLbl) pressLbl.textContent = parseFloat(rateSettings.press_dozen_rate).toFixed(2);
    }

    document.getElementById('btnSaveRateSettings')?.addEventListener('click', async function() {
        try {
            const res = await apiPost('save_settings', {
                single_min_rate: document.getElementById('setSingleMinRate').value,
                double_min_rate: document.getElementById('setDoubleMinRate').value,
                double_threshold: document.getElementById('setDoubleThreshold').value,
                press_dozen_rate: document.getElementById('setPressDozenRate').value
            });
            rateSettings = res.settings;
            syncRateBadges();
            document.getElementById('pressRateDz').value = parseFloat(rateSettings.press_dozen_rate).toFixed(2);
            recalcPressPreview();
            recalcAllKnittingRows();
            bootstrap.Modal.getInstance(document.getElementById('rateSettingsModal'))?.hide();
            showAlert('success', res.message);
        } catch (err) {
            showAlert('danger', err.message);
        }
    });

    // =========================================================================
    // TAB 1: OPERATOR / KNITTING (MULTI-LOT ELEMENT-WISE)
    // =========================================================================
    const knitLotSelect = document.getElementById('knitLotSelect');
    const knitMultiLotContainer = document.getElementById('knitMultiLotContainer');
    const btnSaveKnitting = document.getElementById('btnSaveKnitting');
    const knitAllowExtraChk = document.getElementById('knitAllowExtra');
    const knitOnlyOpsChk = document.getElementById('knitOnlyOperators');
    const knitShowCompletedChk = document.getElementById('knitShowCompleted');
    let addPartTargetLotId = 0;

    function buildOperatorOptions(selectedId, emptyLabel) {
        const onlyOps = !!knitOnlyOpsChk?.checked;
        const opPool = ALL_WORKERS.filter(w => parseInt(w.is_operator, 10) === 1);
        const sel = parseInt(selectedId, 10) || 0;
        let pool = (onlyOps && opPool.length > 0) ? opPool.slice() : ALL_WORKERS.slice();
        if (sel > 0 && !pool.some(w => parseInt(w.id, 10) === sel)) {
            const extraW = ALL_WORKERS.find(w => parseInt(w.id, 10) === sel);
            if (extraW) pool.unshift(extraW);
        }
        let html = `<option value="">${esc(emptyLabel)}</option>`;
        pool.forEach(w => {
            const wId = parseInt(w.id, 10);
            html += `<option value="${wId}" ${wId === sel ? 'selected' : ''}>${esc(w.name)}</option>`;
        });
        return html;
    }

    function applyKnitRowLockState(tr) {
        const allowExtra = !!knitAllowExtraChk?.checked;
        const target = Math.max(0, parseInt(tr.querySelector('.k-target').value, 10) || 0);
        const done = parseInt(tr.dataset.done || '0', 10);
        const pend = Math.max(0, target - done);
        const sh1Inp = tr.querySelector('.k-sh1-qty');
        const sh2Inp = tr.querySelector('.k-sh2-qty');
        const fillBtn = tr.querySelector('.k-fill-pend');
        const fillBtn2 = tr.querySelector('.k-fill-sh2-pend');
        sh1Inp.dataset.pending = pend;

        const locked = (!allowExtra && target > 0 && pend <= 0);
        sh1Inp.disabled = locked;
        sh2Inp.disabled = locked;
        if (fillBtn) fillBtn.disabled = locked;
        if (fillBtn2) fillBtn2.disabled = locked;
        if (locked) {
            sh1Inp.value = 0;
            sh2Inp.value = 0;
        }
    }

    function calcRowPreview(tr) {
        const allowExtra = !!knitAllowExtraChk?.checked;
        const target = Math.max(0, parseInt(tr.querySelector('.k-target').value, 10) || 0);
        const done = parseInt(tr.dataset.done || '0', 10);
        const pend = Math.max(0, target - done);

        const sh1Qty = Math.max(0, parseInt(tr.querySelector('.k-sh1-qty').value, 10) || 0);
        const sh2Qty = Math.max(0, parseInt(tr.querySelector('.k-sh2-qty').value, 10) || 0);
        const timeMins = Math.max(0, parseFloat(tr.querySelector('.k-time').value) || 0);
        const prevSh2 = parseInt(tr.dataset.prevSh2 || '0', 10);
        const priorSingleMins = parseFloat(tr.dataset.priorSingleMins || '0');
        const priorSingleRate = parseFloat(tr.dataset.priorSingleRate || '0');

        const overLimit = (!allowExtra && target > 0 && (sh1Qty + sh2Qty) > pend);
        tr.dataset.overLimit = overLimit ? '1' : '0';
        tr.classList.toggle('table-danger', overLimit);

        const sRate = parseFloat(rateSettings.single_min_rate) || 0.90;
        const dRate = parseFloat(rateSettings.double_min_rate) || 0.95;
        const thresh = parseInt(rateSettings.double_threshold, 10) || 10;

        const cumSh2 = prevSh2 + sh2Qty;
        const isDoubleBonus = cumSh2 > thresh;
        const sh1Rate = isDoubleBonus ? dRate : sRate;
        const sh2Rate = dRate;

        const sh1Amt = sh1Qty * timeMins * sh1Rate;
        const sh2Amt = sh2Qty * timeMins * sh2Rate;
        let rateDiffAmt = 0;
        if (sh2Qty > 0 && prevSh2 <= thresh && cumSh2 > thresh && priorSingleMins > 0 && priorSingleRate > 0 && priorSingleRate < dRate) {
            rateDiffAmt = priorSingleMins * (dRate - priorSingleRate);
        }

        const totalAmt = sh1Amt + sh2Amt + rateDiffAmt;
        const cell = tr.querySelector('.k-labour-cell');
        const remAfter = Math.max(0, pend - (sh1Qty + sh2Qty));

        if (overLimit) {
            const overBy = (sh1Qty + sh2Qty) - pend;
            cell.innerHTML = `<span class="badge bg-danger">Exceeds pending (${pend}) by ${overBy}!</span>`;
        } else if (sh1Qty === 0 && sh2Qty === 0) {
            cell.innerHTML = pend > 0
                ? `<span class="text-muted small">${pend} pending</span>`
                : `<span class="text-muted small">—</span>`;
        } else {
            let lines = [];
            if (sh1Qty > 0) {
                lines.push(`<div class="small">☀️ <strong>Rs. ${sh1Amt.toFixed(2)}</strong> <span class="text-muted">@ ${sh1Rate.toFixed(2)}/m</span></div>`);
            }
            if (sh2Qty > 0) {
                lines.push(`<div class="small text-primary">🌙 <strong>Rs. ${sh2Amt.toFixed(2)}</strong> <span class="text-muted">@ ${sh2Rate.toFixed(2)}/m</span></div>`);
            }
            if (rateDiffAmt > 0) {
                lines.push(`<div class="badge bg-info-subtle text-info-emphasis border" style="font-size:0.68rem;">+Rate Diff: Rs. ${rateDiffAmt.toFixed(2)}</div>`);
            }
            if (isDoubleBonus && (sh1Qty > 0 || sh2Qty > 0)) {
                lines.push(`<div class="text-success fw-bold" style="font-size:0.7rem;">Double Shift (${dRate.toFixed(2)}/m)</div>`);
            }
            lines.push(`<div class="fw-bold text-success border-top mt-1 pt-1">Total: Rs. ${totalAmt.toFixed(2)}</div>`);
            if (target > 0) {
                lines.push(remAfter === 0
                    ? `<div class="badge bg-success-subtle text-success border mt-1" style="font-size:0.68rem;">0 pending (Complete)</div>`
                    : `<div class="badge bg-warning-subtle text-warning-emphasis border mt-1" style="font-size:0.68rem;">${remAfter} pcs pending</div>`);
            }
            cell.innerHTML = lines.join('');
        }

        tr.dataset.calcSh1Amt = sh1Amt.toFixed(2);
        tr.dataset.calcSh2Amt = sh2Amt.toFixed(2);
        tr.dataset.calcDiffAmt = rateDiffAmt.toFixed(2);
        updateKnittingFooter();
    }

    function updateKnittingFooter() {
        let globalSh1 = 0, globalSh2 = 0, globalAmt = 0, hasOver = false;
        knitMultiLotContainer.querySelectorAll('.knit-lot-card').forEach(card => {
            let lotSh1 = 0, lotSh2 = 0, lotAmt = 0;
            card.querySelectorAll('tr.knit-row').forEach(tr => {
                if (tr.dataset.overLimit === '1') hasOver = true;
                lotSh1 += Math.max(0, parseInt(tr.querySelector('.k-sh1-qty').value, 10) || 0);
                lotSh2 += Math.max(0, parseInt(tr.querySelector('.k-sh2-qty').value, 10) || 0);
                lotAmt += (parseFloat(tr.dataset.calcSh1Amt || 0) + parseFloat(tr.dataset.calcSh2Amt || 0) + parseFloat(tr.dataset.calcDiffAmt || 0));
            });
            const f1 = card.querySelector('.knit-lot-sh1');
            const f2 = card.querySelector('.knit-lot-sh2');
            const fa = card.querySelector('.knit-lot-amt');
            if (f1) f1.textContent = `${lotSh1} pcs`;
            if (f2) f2.textContent = `${lotSh2} pcs`;
            if (fa) fa.textContent = `Rs. ${lotAmt.toFixed(2)}`;
            globalSh1 += lotSh1;
            globalSh2 += lotSh2;
            globalAmt += lotAmt;
        });

        document.getElementById('knitGlobalSummaryBadge').textContent = `Sh1: ${globalSh1} pcs | Sh2: ${globalSh2} pcs | Rs. ${globalAmt.toFixed(2)}`;
        if (currentKnitData) {
            btnSaveKnitting.disabled = hasOver || (currentKnitData.lots_data || []).length === 0;
        }
    }

    function recalcAllKnittingRows() {
        knitMultiLotContainer.querySelectorAll('tr.knit-row').forEach(tr => {
            applyKnitRowLockState(tr);
            calcRowPreview(tr);
        });
    }

    knitAllowExtraChk?.addEventListener('change', recalcAllKnittingRows);
    knitOnlyOpsChk?.addEventListener('change', () => {
        knitMultiLotContainer.querySelectorAll('tr.knit-row').forEach(tr => {
            const s1 = tr.querySelector('.k-sh1-worker');
            const s2 = tr.querySelector('.k-sh2-worker');
            const v1 = s1.value, v2 = s2.value;
            s1.innerHTML = buildOperatorOptions(v1, '-- Select Op --');
            s2.innerHTML = buildOperatorOptions(v2, '-- Optional --');
        });
    });

    async function loadKnittingSheet() {
        const lotId = parseInt(knitLotSelect?.value || '0', 10) || 0;
        const incComp = knitShowCompletedChk?.checked ? 1 : 0;

        knitMultiLotContainer.innerHTML = `
            <div class="card-modern shadow-sm text-center py-5 text-muted">
                <div class="spinner-border spinner-border-sm text-primary me-2"></div>Loading lots &amp; parts...
            </div>`;
        try {
            const data = await apiGet({ action: 'get_knitting_sheet', lot_id: lotId, include_completed: incComp });
            currentKnitData = data;
            rateSettings = data.rate_settings;
            syncRateBadges();

            const lotsData = data.lots_data || [];
            if (lotsData.length === 0) {
                btnSaveKnitting.disabled = true;
                knitMultiLotContainer.innerHTML = `
                    <div class="card-modern shadow-sm text-center py-5 text-muted">
                        <i class="bi bi-check-circle-fill text-success fs-2 d-block mb-2"></i>
                        <div class="fw-bold text-dark">All active lots are completed for knitting!</div>
                        <div class="small">Tick <strong>Show Done Lots</strong> above or select a specific Lot to view completed entries.</div>
                    </div>`;
            } else {
                knitMultiLotContainer.innerHTML = lotsData.map(item => {
                    const lot = item.lot;
                    const elements = item.elements || [];
                    return `
                    <div class="card-modern shadow-sm mb-3 knit-lot-card ${item.is_complete ? 'border-success-subtle' : ''}" data-lot-id="${lot.id}">
                        <div class="card-modern-header py-2 px-3 bg-light d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span class="fw-bold fs-6 text-primary">LOT #${esc(lot.lot_number)}</span>
                                <span class="badge bg-white text-dark border fw-semibold">${esc(lot.product_name)}${lot.design_number ? ' (#' + esc(lot.design_number) + ')' : ''}</span>
                                <span class="badge bg-secondary-subtle text-secondary border">${esc(lot.single_size_name || 'Standard')}</span>
                                <span class="badge bg-dark">${lot.total_pieces} pcs</span>
                                <span class="badge bg-info-subtle text-info-emphasis border">${lot.total_colors || 0} colors</span>
                                ${item.is_complete ? '<span class="badge bg-success">COMPLETE</span>' : ''}
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2 btn-lot-fill-pend" data-lot-id="${lot.id}" title="Fill remaining pending into Sh1 for this lot">
                                    <i class="bi bi-magic me-1"></i>Fill Pending
                                </button>
                                <button type="button" class="btn btn-xs btn-outline-primary py-1 px-2 btn-lot-add-part" data-lot-id="${lot.id}" data-lot-number="${esc(lot.lot_number)}" data-product-name="${esc(lot.product_name)}" data-total="${lot.total_pieces}">
                                    <i class="bi bi-plus-circle me-1"></i>Add Part
                                </button>
                            </div>
                        </div>
                        <div class="card-modern-body p-0">
                            <div class="table-responsive">
                                <table class="table table-bordered table-hover align-middle mb-0" style="font-size: 0.83rem;">
                                    <thead class="table-light text-center">
                                        <tr>
                                            <th class="text-start" style="min-width: 140px;">Part / Element</th>
                                            <th style="min-width: 100px; width: 100px;">Target</th>
                                            <th style="min-width: 115px; width: 115px;">Done / Pend</th>
                                            <th style="min-width: 100px; width: 100px;">Time (m)</th>
                                            <th style="min-width: 155px;" class="bg-warning bg-opacity-10">☀️ Sh1 Operator</th>
                                            <th style="min-width: 115px; width: 115px;" class="bg-warning bg-opacity-10">☀️ Sh1 Qty</th>
                                            <th style="min-width: 155px;" class="bg-primary bg-opacity-10">🌙 Sh2 Operator</th>
                                            <th style="min-width: 115px; width: 115px;" class="bg-primary bg-opacity-10">🌙 Sh2 Qty</th>
                                            <th class="text-end" style="min-width: 145px;">Rate &amp; Labour</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        ${elements.length === 0 ? `
                                            <tr><td colspan="9" class="text-center py-3 text-muted">No parts configured yet. Click <strong>+ Add Part</strong> to add Front, Back, Bazo, etc.</td></tr>
                                        ` : elements.map(el => {
                                            const pend = Math.max(0, (parseInt(el.target_qty, 10) || 0) - (parseInt(el.total_done, 10) || 0));
                                            const isDone = (parseInt(el.target_qty, 10) > 0 && pend === 0);
                                            const tag = el.is_custom
                                                ? '<span class="badge bg-info-subtle text-info-emphasis border ms-1" style="font-size:0.65rem;">Custom</span>'
                                                : (el.source_tag === 'Design' ? '<span class="badge bg-primary-subtle text-primary border ms-1" style="font-size:0.65rem;">Design</span>' : '');
                                            return `
                                            <tr class="knit-row ${isDone ? 'table-success bg-opacity-25' : ''}"
                                                data-loe-id="${el.loe_id || 0}"
                                                data-el-id="${el.element_id || ''}"
                                                data-el-name="${esc(el.element_name)}"
                                                data-done="${el.total_done || 0}"
                                                data-prev-sh2="${el.sh2_done || 0}"
                                                data-prior-single-mins="${el.prior_single_mins || 0}"
                                                data-prior-single-rate="${el.prior_single_rate || 0}">
                                                <td class="fw-bold text-dark">${esc(el.element_name)} ${tag}</td>
                                                <td><input type="number" class="form-control form-control-sm text-center fw-semibold k-target" min="0" value="${el.target_qty}"></td>
                                                <td class="text-center">
                                                    <div class="fw-bold ${isDone ? 'text-success' : 'text-dark'}">${el.total_done} done</div>
                                                    <span class="badge ${isDone ? 'bg-success' : 'bg-warning-subtle text-warning-emphasis border'}" style="font-size:0.7rem;">
                                                        ${isDone ? 'COMPLETE' : `${pend} pending`}
                                                    </span>
                                                    ${(el.sh1_done > 0 || el.sh2_done > 0) ? `<div class="text-muted" style="font-size:0.65rem;">☀️${el.sh1_done} | 🌙${el.sh2_done}</div>` : ''}
                                                </td>
                                                <td><input type="number" class="form-control form-control-sm text-center fw-bold k-time" min="0" step="0.1" value="${el.time_minutes > 0 ? el.time_minutes : ''}" placeholder="min"></td>
                                                <td class="bg-warning bg-opacity-10"><select class="form-select form-select-sm k-sh1-worker">${buildOperatorOptions(el.sh1_worker_id, '-- Select Op --')}</select></td>
                                                <td class="bg-warning bg-opacity-10">
                                                    <div class="input-group input-group-sm">
                                                        <input type="number" class="form-control form-control-sm text-center fw-bold text-primary k-sh1-qty" min="0" value="0" data-pending="${pend}" onfocus="this.select()">
                                                        <button type="button" class="btn btn-outline-secondary px-1 k-fill-pend" title="Fill remaining (${pend})"><i class="bi bi-arrow-down-short"></i></button>
                                                    </div>
                                                </td>
                                                <td class="bg-primary bg-opacity-10"><select class="form-select form-select-sm k-sh2-worker">${buildOperatorOptions(el.sh2_worker_id, '-- Optional --')}</select></td>
                                                <td class="bg-primary bg-opacity-10">
                                                    <div class="input-group input-group-sm">
                                                        <input type="number" class="form-control form-control-sm text-center fw-bold text-primary k-sh2-qty" min="0" value="0" onfocus="this.select()">
                                                        <button type="button" class="btn btn-outline-secondary px-1 k-fill-sh2-pend" title="Fill remaining (${pend} - Sh1)"><i class="bi bi-arrow-down-short"></i></button>
                                                    </div>
                                                </td>
                                                <td class="text-end k-labour-cell"><span class="text-muted small">—</span></td>
                                            </tr>`;
                                        }).join('')}
                                    </tbody>
                                    ${elements.length > 0 ? `
                                    <tfoot class="table-light fw-bold">
                                        <tr>
                                            <td colspan="5" class="text-end text-muted small">Lot #${esc(lot.lot_number)} Summary:</td>
                                            <td class="text-center text-primary knit-lot-sh1">0 pcs</td>
                                            <td class="text-end text-muted small">Sh2:</td>
                                            <td class="text-center text-primary knit-lot-sh2">0 pcs</td>
                                            <td class="text-end text-success knit-lot-amt">Rs. 0.00</td>
                                        </tr>
                                    </tfoot>` : ''}
                                </table>
                            </div>
                        </div>
                    </div>`;
                }).join('');

                knitMultiLotContainer.querySelectorAll('tr.knit-row').forEach(tr => {
                    applyKnitRowLockState(tr);
                    const cardLotId = parseInt(tr.closest('.knit-lot-card')?.dataset?.lotId || '0', 10) || 0;
                    tr.querySelector('.k-target')?.addEventListener('input', () => {
                        if (cardLotId > 0) lastTouchedKnitLotId = cardLotId;
                        applyKnitRowLockState(tr);
                        calcRowPreview(tr);
                    });
                    tr.querySelectorAll('.k-time, .k-sh1-qty, .k-sh2-qty').forEach(inp => {
                        inp.addEventListener('input', () => {
                            if (cardLotId > 0) lastTouchedKnitLotId = cardLotId;
                            calcRowPreview(tr);
                        });
                    });
                    tr.querySelector('.k-fill-pend')?.addEventListener('click', () => {
                        if (cardLotId > 0) lastTouchedKnitLotId = cardLotId;
                        const qtyInp = tr.querySelector('.k-sh1-qty');
                        const sh2Val = Math.max(0, parseInt(tr.querySelector('.k-sh2-qty')?.value, 10) || 0);
                        const pendTotal = Math.max(0, parseInt(qtyInp.dataset.pending || '0', 10) || 0);
                        if (!qtyInp.disabled) {
                            qtyInp.value = Math.max(0, pendTotal - sh2Val);
                            calcRowPreview(tr);
                        }
                    });
                    tr.querySelector('.k-fill-sh2-pend')?.addEventListener('click', () => {
                        if (cardLotId > 0) lastTouchedKnitLotId = cardLotId;
                        const sh1Inp = tr.querySelector('.k-sh1-qty');
                        const sh2Inp = tr.querySelector('.k-sh2-qty');
                        const sh1Val = Math.max(0, parseInt(sh1Inp?.value, 10) || 0);
                        const pendTotal = Math.max(0, parseInt(sh1Inp.dataset.pending || '0', 10) || 0);
                        if (sh2Inp && !sh2Inp.disabled) {
                            sh2Inp.value = Math.max(0, pendTotal - sh1Val);
                            calcRowPreview(tr);
                        }
                    });
                });

                knitMultiLotContainer.querySelectorAll('.btn-lot-fill-pend').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const lotId = parseInt(btn.dataset.lotId || '0', 10) || 0;
                        if (lotId > 0) lastTouchedKnitLotId = lotId;
                        const card = btn.closest('.knit-lot-card');
                        card?.querySelectorAll('tr.knit-row').forEach(tr => {
                            const inp = tr.querySelector('.k-sh1-qty');
                            if (inp && !inp.disabled) {
                                const pend = parseInt(inp.dataset.pending || '0', 10);
                                if ((parseInt(inp.value, 10) || 0) === 0 && pend > 0) {
                                    inp.value = pend;
                                    calcRowPreview(tr);
                                }
                            }
                        });
                    });
                });

                knitMultiLotContainer.querySelectorAll('.btn-lot-add-part').forEach(btn => {
                    btn.addEventListener('click', () => {
                        openAddPartModal({
                            mode: 'knit',
                            lotId: parseInt(btn.dataset.lotId, 10) || 0,
                            lotNumber: btn.dataset.lotNumber || '',
                            productName: btn.dataset.productName || '',
                            defaultTarget: parseInt(btn.dataset.total || '0', 10) || 0
                        });
                    });
                });

                updateKnittingFooter();
            }

            // Render Saved Knitting History
            const hist = data.saved_entries || [];
            document.getElementById('knitHistCount').textContent = `${hist.length} entries`;
            const hTbody = document.getElementById('knitHistoryTbody');
            if (hist.length === 0) {
                hTbody.innerHTML = `<tr><td colspan="11" class="text-center py-3 text-muted">No knitting entries saved yet.</td></tr>`;
            } else {
                hTbody.innerHTML = hist.map(e => `
                    <tr>
                        <td class="fw-bold text-primary">${esc(e.entry_number)}</td>
                        <td>${esc(e.entry_date)}</td>
                        <td class="fw-semibold">#${esc(e.lot_number)}</td>
                        <td class="fw-semibold">${esc(e.element_label)}</td>
                        <td>${esc(e.worker_name)}</td>
                        <td><span class="badge ${e.shift === 'Night Shift' ? 'bg-primary-subtle text-primary' : 'bg-warning-subtle text-warning-emphasis'} border">${e.shift === 'Night Shift' ? '🌙 Sh2' : '☀️ Sh1'}</span></td>
                        <td class="text-center fw-bold">${e.good_qty}</td>
                        <td class="text-center">${parseFloat(e.minutes_per_piece) > 0 ? e.minutes_per_piece + 'm' : '—'}</td>
                        <td class="text-center">${parseFloat(e.worker_minute_rate) > 0 ? 'Rs.' + parseFloat(e.worker_minute_rate).toFixed(2) : '—'}</td>
                        <td class="text-end fw-bold text-success">Rs. ${parseFloat(e.labour_amount).toFixed(2)}</td>
                        <td class="text-end">
                            <a href="${window.BASE_URL}modules/production/edit.php?id=${e.id}" class="btn btn-xs btn-outline-primary py-0 px-1" title="Edit"><i class="bi bi-pencil"></i></a>
                            <button type="button" class="btn btn-xs btn-outline-danger py-0 px-1 btn-del-entry" data-id="${e.id}" data-src="knit" title="Delete &amp; Reverse"><i class="bi bi-trash"></i></button>
                        </td>
                    </tr>
                `).join('');
            }
        } catch (err) {
            knitMultiLotContainer.innerHTML = `<div class="alert alert-danger py-3">${esc(err.message)}</div>`;
        }
    }

    knitLotSelect?.addEventListener('change', () => {
        const lid = parseInt(knitLotSelect.value || '0', 10) || 0;
        if (lid > 0) lastTouchedKnitLotId = lid;
        loadKnittingSheet();
    });
    knitShowCompletedChk?.addEventListener('change', loadKnittingSheet);

    let pendingNewPartCtx = null;

    function openAddPartModal({ mode, lotId, lotNumber, productName, defaultTarget = 0 }) {
        addPartTargetLotId = lotId;
        if (mode === 'knit' && lotId > 0) lastTouchedKnitLotId = lotId;
        pendingNewPartCtx = { mode, lotId, lotNumber, productName, targetQty: defaultTarget, timeMinutes: 0, pressDivisor: 2.5 };

        const ctxLbl = document.getElementById('addPartContextLabel');
        if (ctxLbl) {
            ctxLbl.innerHTML = `Lot <strong>#${esc(lotNumber)}</strong> &bull; Product: <strong>${esc(productName)}</strong>`;
        }
        document.getElementById('newPartName').value = '';
        document.getElementById('newPartTarget').value = defaultTarget || 0;
        document.getElementById('newPartTime').value = '0';
        const divInp = document.getElementById('newPartDivisor');
        if (divInp) {
            divInp.value = '2.5';
            delete divInp.dataset.manualDiv;
        }

        const knitFields = document.getElementById('newPartKnitFields');
        const pressFields = document.getElementById('newPartPressFields');
        if (mode === 'press') {
            knitFields?.classList.add('d-none');
            pressFields?.classList.remove('d-none');
        } else {
            knitFields?.classList.remove('d-none');
            pressFields?.classList.add('d-none');
        }

        bootstrap.Modal.getOrCreateInstance(document.getElementById('addCustomPartModal')).show();
        setTimeout(() => document.getElementById('newPartName')?.focus(), 200);
    }

    document.getElementById('newPartDivisor')?.addEventListener('input', function() {
        this.dataset.manualDiv = '1';
    });
    document.getElementById('newPartName')?.addEventListener('input', function() {
        const divInp = document.getElementById('newPartDivisor');
        if (divInp && !divInp.dataset.manualDiv) {
            divInp.value = inferPressDivisor(this.value);
        }
    });

    document.getElementById('btnConfirmAddPart')?.addEventListener('click', function() {
        const ctx = pendingNewPartCtx || { mode: 'knit', lotId: addPartTargetLotId || parseInt(knitLotSelect.value, 10) || 0, lotNumber: '', productName: 'this product' };
        const lotId = ctx.lotId || 0;
        const name = document.getElementById('newPartName').value.trim();
        const target = parseInt(document.getElementById('newPartTarget').value, 10) || 0;
        const time = parseFloat(document.getElementById('newPartTime').value) || 0;
        const pressDiv = parseFloat(document.getElementById('newPartDivisor')?.value) || inferPressDivisor(name);

        if (!lotId || !name) {
            showAlert('danger', 'Please enter a part name.');
            return;
        }

        pendingNewPartCtx = Object.assign({}, ctx, {
            elementName: name,
            targetQty: target,
            timeMinutes: time,
            pressDivisor: pressDiv
        });

        document.getElementById('scopePartNameLbl').textContent = name;
        document.getElementById('scopeProductLbl').textContent = ctx.productName || 'this Product';
        document.getElementById('scopeLotLbl').textContent = ctx.lotNumber ? `Lot #${ctx.lotNumber}` : 'this Lot';

        bootstrap.Modal.getInstance(document.getElementById('addCustomPartModal'))?.hide();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmPartScopeModal')).show();
    });

    document.getElementById('btnScopeBack')?.addEventListener('click', function() {
        bootstrap.Modal.getInstance(document.getElementById('confirmPartScopeModal'))?.hide();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('addCustomPartModal')).show();
    });

    async function submitAddPartWithScope(savePermanent) {
        const ctx = pendingNewPartCtx;
        if (!ctx || !ctx.lotId || !ctx.elementName) return;

        const btnYes = document.getElementById('btnScopeSavePermanent');
        const btnNo = document.getElementById('btnScopeOnlyLot');
        if (btnYes) btnYes.disabled = true;
        if (btnNo) btnNo.disabled = true;

        try {
            const res = await apiPost('add_lot_element', {
                lot_id: ctx.lotId,
                element_name: ctx.elementName,
                target_qty: ctx.targetQty,
                time_minutes: ctx.timeMinutes,
                press_divisor: ctx.pressDivisor,
                save_permanent: savePermanent ? 1 : 0
            });
            bootstrap.Modal.getInstance(document.getElementById('confirmPartScopeModal'))?.hide();
            showAlert('success', res.message);

            if (ctx.mode === 'press') {
                if (pressPanelsTbodyEl) {
                    if (!pressPanelsTbodyEl.querySelector('tr.press-part-row')) {
                        pressPanelsTbodyEl.innerHTML = '';
                    }
                    const existsInTable = Array.from(pressPanelsTbodyEl.querySelectorAll('.press-part-name'))
                        .some(inp => inp.value.trim().toLowerCase() === ctx.elementName.toLowerCase());
                    if (!existsInTable) {
                        pressPanelsTbodyEl.insertAdjacentHTML('beforeend', makePressPartRowHtml(res.part || { name: ctx.elementName, qty: 0, divisor: ctx.pressDivisor }));
                        const qtyInp = pressPanelsTbodyEl.querySelector('tr.press-part-row:last-child .press-part-qty');
                        qtyInp?.focus();
                        recalcPressPreview();
                    }
                }
                // Force Knitting tab to refresh next time it is opened so both tabs match
                currentKnitData = null;
            } else {
                lastTouchedKnitLotId = ctx.lotId;
                await loadKnittingSheet();
                const pSel = document.getElementById('pressLotSelect');
                if (pSel) {
                    const curP = parseInt(pSel.value || '0', 10) || 0;
                    if (curP === 0 || curP === ctx.lotId) {
                        pSel.value = String(ctx.lotId);
                        if (pressState.loaded) {
                            await loadLotPressParts(ctx.lotId);
                        }
                    }
                }
            }
            pendingNewPartCtx = null;
        } catch (err) {
            showAlert('danger', err.message);
        } finally {
            if (btnYes) btnYes.disabled = false;
            if (btnNo) btnNo.disabled = false;
        }
    }

    document.getElementById('btnScopeSavePermanent')?.addEventListener('click', () => submitAddPartWithScope(true));
    document.getElementById('btnScopeOnlyLot')?.addEventListener('click', () => submitAddPartWithScope(false));

    btnSaveKnitting?.addEventListener('click', async function() {
        const entryDate = document.getElementById('knitDate').value;
        const lotsPayload = [];
        let hasAnyQty = false;

        knitMultiLotContainer.querySelectorAll('.knit-lot-card').forEach(card => {
            const lid = parseInt(card.dataset.lotId, 10) || 0;
            if (!lid) return;
            const rows = [];
            card.querySelectorAll('tr.knit-row').forEach(tr => {
                const sh1Qty = parseInt(tr.querySelector('.k-sh1-qty').value, 10) || 0;
                const sh2Qty = parseInt(tr.querySelector('.k-sh2-qty').value, 10) || 0;
                if (sh1Qty > 0 || sh2Qty > 0) hasAnyQty = true;
                rows.push({
                    loe_id: parseInt(tr.dataset.loeId || '0', 10),
                    element_id: tr.dataset.elId ? parseInt(tr.dataset.elId, 10) : null,
                    element_name: tr.dataset.elName,
                    target_qty: parseInt(tr.querySelector('.k-target').value, 10) || 0,
                    time_minutes: parseFloat(tr.querySelector('.k-time').value) || 0,
                    sh1_worker_id: parseInt(tr.querySelector('.k-sh1-worker').value, 10) || 0,
                    sh1_qty: sh1Qty,
                    sh2_worker_id: parseInt(tr.querySelector('.k-sh2-worker').value, 10) || 0,
                    sh2_qty: sh2Qty
                });
            });
            if (rows.length > 0) {
                lotsPayload.push({ lot_id: lid, rows });
            }
        });

        if (lotsPayload.length === 0) return;

        btnSaveKnitting.disabled = true;
        try {
            const res = await apiPost('save_knitting_entries', {
                entry_date: entryDate,
                allow_extra: knitAllowExtraChk?.checked ? 1 : 0,
                lots: lotsPayload
            });
            showAlert('success', res.message);
            await loadKnittingSheet();
        } catch (err) {
            showAlert('danger', err.message);
            btnSaveKnitting.disabled = false;
        }
    });

    // =========================================================================
    // TAB 3: GENERAL WORK (BY LOT ALL-OPS | BY OPERATION ALL-LOTS | MULTI-ROW)
    // =========================================================================
    const genByLotWrapper = document.getElementById('genByLotWrapper');
    const genByOpWrapper = document.getElementById('genByOpWrapper');
    const genMultiRowWrapper = document.getElementById('genMultiRowWrapper');
    const btnSubByLot = document.getElementById('btnSubByLot');
    const btnSubByOp = document.getElementById('btnSubByOperation');
    const btnSubMultiRow = document.getElementById('btnSubMultiRow');
    const lotOpLotSelect = document.getElementById('lotOpLotSelect');
    const lotOpTbody = document.getElementById('lotOpTbody');
    const opLotOpSelect = document.getElementById('opLotOpSelect');
    const opLotDefaultWorker = document.getElementById('opLotDefaultWorker');
    const opLotTbody = document.getElementById('opLotTbody');
    const genTbody = document.getElementById('generalWorkTbody');

    function switchGenSubMode(sub) {
        genByLotWrapper?.classList.add('d-none');
        genByOpWrapper?.classList.add('d-none');
        genMultiRowWrapper?.classList.add('d-none');
        if (btnSubByLot) btnSubByLot.className = 'btn btn-outline-secondary fw-semibold';
        if (btnSubByOp) btnSubByOp.className = 'btn btn-outline-secondary fw-semibold';
        if (btnSubMultiRow) btnSubMultiRow.className = 'btn btn-outline-secondary fw-semibold';

        if (sub === 'multi') {
            genMultiRowWrapper?.classList.remove('d-none');
            if (btnSubMultiRow) btnSubMultiRow.className = 'btn btn-success fw-bold';
            document.getElementById('genSubModeHint').textContent = 'Flexible row-by-row entry across multiple operations & lots';
        } else if (sub === 'by_op') {
            genByOpWrapper?.classList.remove('d-none');
            if (btnSubByOp) btnSubByOp.className = 'btn btn-success fw-bold';
            document.getElementById('genSubModeHint').textContent = 'Pick an operation (e.g. Safty, Katai, MallPress) to see all active lots together';
        } else {
            genByLotWrapper?.classList.remove('d-none');
            if (btnSubByLot) btnSubByLot.className = 'btn btn-success fw-bold';
            document.getElementById('genSubModeHint').textContent = 'Select a lot to see and enter all its operations together';
        }
    }

    btnSubByLot?.addEventListener('click', () => switchGenSubMode('by_lot'));
    btnSubByOp?.addEventListener('click', () => switchGenSubMode('by_op'));
    btnSubMultiRow?.addEventListener('click', () => switchGenSubMode('multi'));

    function recalcLotOpRow(tr) {
        const opId = parseInt(tr.dataset.opId, 10) || 0;
        const target = parseInt(tr.dataset.target, 10) || 0;
        const done = parseInt(tr.dataset.done, 10) || 0;
        const rate = Math.max(0, parseFloat(tr.querySelector('.lo-rate').value) || 0);
        const qty = Math.max(0, parseInt(tr.querySelector('.lo-qty').value, 10) || 0);
        const amt = calcGenRowAmount(opId, rate, qty);
        tr.querySelector('.lo-amount').textContent = `Rs. ${amt.toFixed(2)}`;
        const allowExtra = !!document.getElementById('lotOpAllowExtra')?.checked;
        const statusCell = tr.querySelector('.lo-status');
        const after = done + qty;
        if (qty === 0 && done >= target && target > 0) {
            statusCell.innerHTML = `<span class="badge bg-success">DONE</span>`;
        } else if (qty === 0) {
            statusCell.innerHTML = `<span class="text-muted small">—</span>`;
        } else if (after === target) {
            statusCell.innerHTML = `<span class="badge bg-success">CLEAR (${after}/${target})</span>`;
        } else if (after > target) {
            statusCell.innerHTML = `<span class="badge ${allowExtra ? 'bg-warning text-dark' : 'bg-danger'}">EXTRA +${after - target}</span>`;
        } else {
            statusCell.innerHTML = `<span class="badge bg-warning-subtle text-warning-emphasis border">Pend ${target - after}</span>`;
        }
        let totPcs = 0, totAmt = 0;
        lotOpTbody?.querySelectorAll('tr.lo-row').forEach(r => {
            const q = Math.max(0, parseInt(r.querySelector('.lo-qty').value, 10) || 0);
            const rt = Math.max(0, parseFloat(r.querySelector('.lo-rate').value) || 0);
            const oid = parseInt(r.dataset.opId, 10) || 0;
            totPcs += q;
            totAmt += calcGenRowAmount(oid, rt, q);
        });
        const badge = document.getElementById('lotOpBatchBadge');
        if (badge) badge.textContent = `Entered: ${totPcs} pcs | Rs. ${totAmt.toFixed(2)}`;
    }

    function renderLotOpSheet() {
        if (!lotOpTbody || !lotOpLotSelect) return;
        const lotId = parseInt(lotOpLotSelect.value, 10) || 0;
        const onlyMatched = !!document.getElementById('lotOpFilterWorkers')?.checked;
        const showCompleted = !!document.getElementById('lotOpShowCompleted')?.checked;
        const btnSave = document.getElementById('btnSaveLotOpBatch');
        const summaryEl = document.getElementById('lotOpSummary');

        const wfBadge = document.getElementById('lotOpWorkflowBadge');
        const wfBtn = document.getElementById('btnChangeLotWorkflow');

        if (!lotId) {
            lotOpTbody.innerHTML = `<tr><td colspan="10" class="text-center py-5 text-muted">Select a lot above to load all its operations.</td></tr>`;
            if (btnSave) btnSave.disabled = true;
            if (summaryEl) summaryEl.textContent = 'Select a lot to load all its workflow operations.';
            if (wfBadge) wfBadge.classList.add('d-none');
            if (wfBtn) wfBtn.classList.add('d-none');
            return;
        }
        const lot = (genState.lots || []).find(l => parseInt(l.id, 10) === lotId);
        if (!lot) return;

        // Show active workflow badge & Change Workflow button
        if (wfBadge) {
            let wfLabel = lot.product_workflow_name || '';
            if (!wfLabel && Array.isArray(genState.workflow_templates)) {
                const pTypeL = String(lot.product_type || '').toLowerCase();
                const pNameL = String(lot.product_name || '').toLowerCase();
                const matchedWt = genState.workflow_templates.find(wt =>
                    (pTypeL && String(wt.product_type || '').toLowerCase() === pTypeL) ||
                    (pNameL.includes('shawl') && String(wt.name || '').toLowerCase().includes('shawl'))
                );
                wfLabel = matchedWt ? matchedWt.name : 'Standard Workflow';
            }
            wfBadge.innerHTML = `<i class="bi bi-diagram-3 me-1"></i>Workflow: ${esc(wfLabel || 'Custom')}`;
            wfBadge.classList.remove('d-none');
        }
        if (wfBtn) wfBtn.classList.remove('d-none');

        const wfIds = (genState.lot_workflow_map && genState.lot_workflow_map[lotId]) ? genState.lot_workflow_map[lotId] : [];
        let opsToShow = [];
        if (wfIds.length > 0) {
            wfIds.forEach(oid => {
                const found = (genState.operations || []).find(o => parseInt(o.id, 10) === parseInt(oid, 10));
                if (found) opsToShow.push(found);
            });
        } else {
            opsToShow = (genState.operations || []).filter(o => o.code !== 'OP-PPRESS');
        }

        const rows = [];
        opsToShow.forEach(op => {
            const opId = parseInt(op.id, 10);
            const target = getGenTargetPcs(lot, opId);
            const done = (genState.done_map && genState.done_map[`${lotId}_${opId}`]) || 0;
            const pending = Math.max(0, target - done);
            if (!showCompleted && target > 0 && pending === 0) return;
            rows.push({ op, opId, target, done, pending });
        });

        if (summaryEl) {
            summaryEl.innerHTML = `<strong>LOT #${esc(lot.lot_number)}</strong> &bull; ${esc(lot.product_name)} &bull; <strong>${lot.total_pieces} pcs</strong> &bull; <span class="text-primary">${rows.length} operation(s)</span>`;
        }
        if (rows.length === 0) {
            lotOpTbody.innerHTML = `<tr><td colspan="10" class="text-center py-4 text-muted">All operations for this lot are completed! Tick <strong>Show Done</strong> to view.</td></tr>`;
            if (btnSave) btnSave.disabled = true;
            document.getElementById('lotOpBatchBadge').textContent = 'Entered: 0 pcs | Rs. 0.00';
            return;
        }
        if (btnSave) btnSave.disabled = false;

        lotOpTbody.innerHTML = rows.map((item, idx) => {
            const op = item.op;
            const isComplete = (item.target > 0 && item.pending === 0);
            const opPool = getWorkersForOperation(item.opId, onlyMatched);
            const defW = opPool.length === 1 ? parseInt(opPool[0].id, 10) : 0;
            const r = getEffectiveOpRate(item.opId, defW);
            const rStr = r.toFixed(4).replace(/\.?0+$/, '');
            return `
            <tr class="lo-row ${isComplete ? 'table-success bg-opacity-25' : ''}"
                data-op-id="${item.opId}" data-target="${item.target}" data-done="${item.done}" data-pending="${item.pending}">
                <td class="text-center text-muted fw-bold">${idx + 1}</td>
                <td>
                    <div class="fw-bold text-dark">${esc(op.name)}</div>
                    <div class="small text-muted">${esc(op.dept_name || op.code)}</div>
                </td>
                <td class="text-center fw-bold">${item.target}</td>
                <td class="text-center fw-semibold text-success">${item.done}</td>
                <td class="text-center">
                    <span class="badge ${isComplete ? 'bg-success' : 'bg-warning-subtle text-warning-emphasis border'}">${isComplete ? 'DONE' : item.pending}</span>
                </td>
                <td>
                    <select class="form-select form-select-sm lo-worker">${buildFilteredWorkerOptions(item.opId, defW, onlyMatched, '-- Select Worker --')}</select>
                </td>
                <td><input type="number" class="form-control form-control-sm text-end fw-semibold lo-rate" min="0" step="0.01" value="${rStr}"></td>
                <td>
                    <div class="input-group input-group-sm">
                        <input type="number" class="form-control form-control-sm text-center fw-bold text-primary lo-qty" min="0" step="1" value="" placeholder="0" onfocus="this.select()">
                        <button type="button" class="btn btn-outline-secondary px-1 lo-fill" title="Fill pending (${item.pending})"><i class="bi bi-arrow-down-short"></i></button>
                    </div>
                </td>
                <td class="text-end fw-bold text-success lo-amount">Rs. 0.00</td>
                <td class="text-center lo-status"><span class="badge ${isComplete ? 'bg-success' : 'text-muted small'}">${isComplete ? 'DONE' : '—'}</span></td>
            </tr>`;
        }).join('');

        lotOpTbody.querySelectorAll('tr.lo-row').forEach(tr => {
            const opId = parseInt(tr.dataset.opId, 10) || 0;
            tr.querySelector('.lo-worker')?.addEventListener('change', function() {
                const wId = parseInt(this.value, 10) || 0;
                const r = getEffectiveOpRate(opId, wId);
                tr.querySelector('.lo-rate').value = r.toFixed(4).replace(/\.?0+$/, '');
                recalcLotOpRow(tr);
            });
            tr.querySelector('.lo-rate')?.addEventListener('input', () => recalcLotOpRow(tr));
            tr.querySelector('.lo-qty')?.addEventListener('input', () => recalcLotOpRow(tr));
            tr.querySelector('.lo-fill')?.addEventListener('click', () => {
                tr.querySelector('.lo-qty').value = tr.dataset.pending || 0;
                recalcLotOpRow(tr);
            });
        });
        document.getElementById('lotOpBatchBadge').textContent = 'Entered: 0 pcs | Rs. 0.00';
    }

    lotOpLotSelect?.addEventListener('change', renderLotOpSheet);
    document.getElementById('lotOpFilterWorkers')?.addEventListener('change', renderLotOpSheet);
    document.getElementById('lotOpShowCompleted')?.addEventListener('change', renderLotOpSheet);
    document.getElementById('lotOpAllowExtra')?.addEventListener('change', () => {
        lotOpTbody?.querySelectorAll('tr.lo-row').forEach(tr => recalcLotOpRow(tr));
    });

    document.getElementById('btnChangeLotWorkflow')?.addEventListener('click', function() {
        const lotId = parseInt(lotOpLotSelect?.value || '0', 10) || 0;
        const lot = (genState.lots || []).find(l => parseInt(l.id, 10) === lotId);
        if (!lot) return;

        const sel = document.getElementById('cwTemplateSelect');
        const preview = document.getElementById('cwTemplatePreview');
        const ctxEl = document.getElementById('cwLotProductContext');
        const lotNumLbl = document.getElementById('cwLotNumLbl');
        const prodNameLbl = document.getElementById('cwProdNameLbl');

        if (ctxEl) ctxEl.innerHTML = `Changing workflow for <strong class="text-primary">LOT #${esc(lot.lot_number)}</strong> (${esc(lot.product_name)})`;
        if (lotNumLbl) lotNumLbl.textContent = `LOT #${lot.lot_number}`;
        if (prodNameLbl) prodNameLbl.textContent = lot.product_name || 'Product';
        const scopeLotRadio = document.getElementById('cwScopeLot');
        if (scopeLotRadio) scopeLotRadio.checked = true;

        const templates = genState.workflow_templates || [];
        if (sel) {
            sel.innerHTML = templates.map(wt =>
                `<option value="${wt.id}">${esc(wt.name)} (${wt.step_count} steps · ${esc(wt.product_type || 'General')})</option>`
            ).join('');
            if (lot.default_workflow_template_id && templates.some(wt => String(wt.id) === String(lot.default_workflow_template_id))) {
                sel.value = String(lot.default_workflow_template_id);
            }
            const updatePreview = () => {
                const wt = templates.find(t => String(t.id) === String(sel.value));
                if (preview) preview.textContent = wt && wt.steps_preview ? wt.steps_preview : 'No steps configured.';
            };
            sel.onchange = updatePreview;
            updatePreview();
        }

        const modalEl = document.getElementById('changeLotWorkflowModal');
        if (modalEl && window.bootstrap) {
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    });

    document.getElementById('btnApplyLotWorkflow')?.addEventListener('click', async function() {
        const lotId = parseInt(lotOpLotSelect?.value || '0', 10) || 0;
        const templateId = parseInt(document.getElementById('cwTemplateSelect')?.value || '0', 10) || 0;
        const scope = document.querySelector('input[name="cwScope"]:checked')?.value || 'lot';
        if (!lotId || !templateId) return;

        const btn = this;
        const origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Applying...';
        try {
            const res = await apiPost({
                action: 'change_lot_workflow',
                lot_id: lotId,
                template_id: templateId,
                scope: scope
            });
            const modalEl = document.getElementById('changeLotWorkflowModal');
            if (modalEl && window.bootstrap) {
                bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            }
            showAlert('success', res.message || 'Workflow updated successfully!');
            await loadGeneralWork(false);
        } catch (err) {
            showAlert('danger', err.message || 'Failed to change workflow.');
        } finally {
            btn.disabled = false;
            btn.innerHTML = origHtml;
        }
    });

    document.getElementById('btnSaveLotOpBatch')?.addEventListener('click', async function() {
        const lotId = parseInt(lotOpLotSelect?.value || '0', 10) || 0;
        const entryDate = document.getElementById('lotOpDate')?.value;
        if (!lotId) return;
        const rows = [];
        let missingWorkerOp = '';
        lotOpTbody?.querySelectorAll('tr.lo-row').forEach(tr => {
            const qty = Math.max(0, parseInt(tr.querySelector('.lo-qty').value, 10) || 0);
            if (qty <= 0) return;
            const wId = parseInt(tr.querySelector('.lo-worker').value, 10) || 0;
            if (wId <= 0) {
                missingWorkerOp = tr.querySelector('.fw-bold.text-dark')?.textContent || 'an operation';
                return;
            }
            rows.push({
                entry_date: entryDate,
                lot_id: lotId,
                sub_lot_label: '',
                worker_id: wId,
                operation_id: parseInt(tr.dataset.opId, 10),
                rate: parseFloat(tr.querySelector('.lo-rate').value) || 0,
                qty,
                notes: ''
            });
        });
        if (missingWorkerOp) {
            showAlert('danger', `Please select a Worker for ${missingWorkerOp}.`);
            return;
        }
        if (rows.length === 0) {
            showAlert('danger', 'Please enter Qty > 0 for at least one operation.');
            return;
        }
        const btn = this;
        btn.disabled = true;
        try {
            const res = await apiPost('save_general_work_batch', {
                rows,
                allow_extra: document.getElementById('lotOpAllowExtra')?.checked ? 1 : 0
            });
            showAlert('success', res.message);
            await loadGeneralWork(false);
        } catch (err) {
            showAlert('danger', err.message);
        } finally {
            btn.disabled = false;
        }
    });

    function getWorkersForOperation(opId, onlyMatched = true) {
        const mapped = (opId > 0 && genState.op_worker_map && genState.op_worker_map[opId]) ? genState.op_worker_map[opId] : [];
        if (!onlyMatched || mapped.length === 0) {
            return genState.workers;
        }
        const set = new Set(mapped.map(id => parseInt(id, 10)));
        return genState.workers.filter(w => set.has(parseInt(w.id, 10)));
    }

    function getGenRateSource() {
        return document.querySelector('input[name="genRateSource"]:checked')?.value || 'operation';
    }

    function buildFilteredWorkerOptions(opId, selectedId, onlyMatched = true, emptyLabel = '-- Worker --') {
        const pool = getWorkersForOperation(opId, onlyMatched);
        const sel = parseInt(selectedId, 10) || 0;
        const showProfRate = getGenRateSource() === 'worker';
        let html = `<option value="">${esc(emptyLabel)}</option>`;
        pool.forEach(w => {
            const id = parseInt(w.id, 10);
            const profTxt = showProfRate ? ` [Rs.${parseFloat(w.default_rate || 0).toFixed(2)}/pc]` : '';
            html += `<option value="${id}" ${id === sel ? 'selected' : ''}>${esc(w.name)}${w.department_name ? ' (' + esc(w.department_name) + ')' : ''}${profTxt}</option>`;
        });
        return html;
    }

    function getEffectiveOpRate(opId, workerId) {
        if (getGenRateSource() === 'worker') {
            if (workerId <= 0) return 0;
            const w = (genState.workers || []).find(x => parseInt(x.id, 10) === parseInt(workerId, 10));
            return w ? Math.max(0, parseFloat(w.default_rate || 0)) : 0;
        }
        const op = genState.operations.find(o => parseInt(o.id, 10) === opId);
        if (!op) return 0;
        const ovrKey = `${opId}_${workerId}`;
        let r = (workerId > 0 && genState.rate_overrides[ovrKey] !== undefined)
            ? parseFloat(genState.rate_overrides[ovrKey])
            : parseFloat(op.per_piece_rate);
        if (workerId > 0 && genState.rate_overrides[ovrKey] !== undefined && op.is_dozen) {
            r = r / 12.0;
        }
        return r;
    }

    function calcGenRowAmount(opId, rate, qty) {
        const op = genState.operations.find(o => parseInt(o.id, 10) === opId);
        if (op && op.is_dozen && Math.abs(rate - parseFloat(op.per_piece_rate)) < 0.001) {
            return (qty * parseFloat(op.raw_rate)) / 12.0;
        }
        return qty * rate;
    }

    function updateOpLotSummary(op, opPool, onlyMatched) {
        if (!op) return;
        const unitTxt = op.is_dozen ? `Rs. ${op.raw_rate}/dz (${parseFloat(op.per_piece_rate).toFixed(2)}/pc)` : `Rs. ${parseFloat(op.per_piece_rate).toFixed(2)}/pc`;
        const wCountTxt = opPool.length > 0 ? `${opPool.length} ${onlyMatched ? 'matched' : 'total'} worker(s)` : 'All workers shown';
        const srcBadge = getGenRateSource() === 'worker'
            ? `Rate Source: <strong class="text-success">Operator / Worker Profile (Workers &rarr; Default Piece Rate)</strong>`
            : `Operation Rate: <strong class="text-primary">${unitTxt}</strong> <a href="${window.BASE_URL}modules/settings/operations.php" target="_blank" class="ms-1 small text-decoration-underline">(Change in Settings &rarr; Operations)</a>`;
        document.getElementById('opLotRateSummary').innerHTML = `<strong>${esc(op.name)}</strong> &bull; ${srcBadge} &bull; <span class="text-primary">${wCountTxt}</span>`;
    }

    function getGenTargetPcs(lot, opId) {
        if (!lot) return 0;
        const key = `${lot.id}_${opId}`;
        if (genState.op_target_map && genState.op_target_map[key] !== undefined) {
            return parseInt(genState.op_target_map[key], 10) || 0;
        }
        return parseInt(lot.total_pieces, 10) || 0;
    }

    // --- SUB-MODE A: BY OPERATION (ALL ACTIVE LOTS) ---
    function renderOpLotSheet() {
        const opId = parseInt(opLotOpSelect.value, 10) || 0;
        const onlyMatched = !!document.getElementById('opLotFilterWorkers').checked;
        const showCompleted = !!document.getElementById('opLotShowCompleted').checked;
        const btnSaveOpLot = document.getElementById('btnSaveOpLotBatch');

        if (!opId) {
            opLotDefaultWorker.innerHTML = `<option value="">-- Select Worker --</option>`;
            opLotTbody.innerHTML = `<tr><td colspan="11" class="text-center py-5 text-muted">Select an operation above (e.g. Cutting) to load all active lots row-by-row.</td></tr>`;
            document.getElementById('opLotRateSummary').textContent = 'Select an operation to load all active lots.';
            btnSaveOpLot.disabled = true;
            return;
        }

        const op = genState.operations.find(o => parseInt(o.id, 10) === opId);
        const opPool = getWorkersForOperation(opId, onlyMatched);
        const defaultWId = opPool.length === 1 ? parseInt(opPool[0].id, 10) : (parseInt(opLotDefaultWorker.value, 10) || 0);
        opLotDefaultWorker.innerHTML = buildFilteredWorkerOptions(opId, defaultWId, onlyMatched, '-- Select Worker --');
        updateOpLotSummary(op, opPool, onlyMatched);

        const onlyWorkflowOps = !!document.getElementById('opLotOnlyActiveOps')?.checked;
        const rows = [];
        genState.lots.forEach(l => {
            const lotId = parseInt(l.id, 10);
            if (onlyWorkflowOps) {
                const wfIds = (genState.lot_workflow_map && Array.isArray(genState.lot_workflow_map[lotId]))
                    ? genState.lot_workflow_map[lotId]
                    : [];
                if (wfIds.length > 0 && !wfIds.includes(opId)) {
                    return;
                }
            }
            const totalPcs = getGenTargetPcs(l, opId);
            const done = genState.done_map[`${lotId}_${opId}`] || 0;
            const pending = Math.max(0, totalPcs - done);
            if (!showCompleted && totalPcs > 0 && pending === 0) {
                return;
            }
            rows.push({ lot: l, lotId, totalPcs, done, pending });
        });

        if (rows.length === 0) {
            opLotTbody.innerHTML = `<tr><td colspan="11" class="text-center py-4 text-muted">No pending lots include this operation in their workflow. Tick <strong>Show Done</strong> if already completed.</td></tr>`;
            btnSaveOpLot.disabled = true;
            document.getElementById('opLotBatchBadge').textContent = 'Entered: 0 pcs | Rs. 0.00';
            return;
        }

        btnSaveOpLot.disabled = false;
        const initRate = getEffectiveOpRate(opId, defaultWId);
        const initRateStr = initRate.toFixed(4).replace(/\.?0+$/, '');

        opLotTbody.innerHTML = rows.map((item, idx) => {
            const l = item.lot;
            const isComplete = (item.totalPcs > 0 && item.pending === 0);
            return `
            <tr class="ol-row ${isComplete ? 'table-success bg-opacity-25' : ''}"
                data-lot-id="${item.lotId}"
                data-total="${item.totalPcs}"
                data-done="${item.done}"
                data-pending="${item.pending}">
                <td class="text-center text-muted fw-bold">${idx + 1}</td>
                <td>
                    <div class="fw-bold text-primary">LOT #${esc(l.lot_number)}</div>
                    <div class="small text-muted">${esc(l.product_name)}${l.design_number ? ' · #' + esc(l.design_number) : ''}</div>
                </td>
                <td class="text-center fw-bold">${item.totalPcs}</td>
                <td class="text-center fw-semibold text-success">${item.done}</td>
                <td class="text-center">
                    <span class="badge ${isComplete ? 'bg-success' : 'bg-warning-subtle text-warning-emphasis border'}">${isComplete ? 'DONE' : item.pending}</span>
                </td>
                <td>
                    <select class="form-select form-select-sm ol-worker">${buildFilteredWorkerOptions(opId, defaultWId, onlyMatched, '-- Select Worker --')}</select>
                </td>
                <td><input type="text" class="form-control form-control-sm ol-sublot" placeholder="opt."></td>
                <td><input type="number" class="form-control form-control-sm text-end fw-semibold ol-rate" min="0" step="0.01" value="${initRateStr}"></td>
                <td>
                    <div class="input-group input-group-sm">
                        <input type="number" class="form-control form-control-sm text-center fw-bold text-primary ol-qty" min="0" step="1" value="" placeholder="0" onfocus="this.select()">
                        <button type="button" class="btn btn-outline-secondary px-1 ol-fill" title="Fill pending (${item.pending})"><i class="bi bi-arrow-down-short"></i></button>
                    </div>
                </td>
                <td class="text-end fw-bold text-success ol-amount">Rs. 0.00</td>
                <td class="text-center ol-status"><span class="text-muted small">—</span></td>
            </tr>`;
        }).join('');

        opLotTbody.querySelectorAll('tr.ol-row').forEach(tr => {
            tr.querySelector('.ol-worker').addEventListener('change', () => {
                const wId = parseInt(tr.querySelector('.ol-worker').value, 10) || 0;
                const r = getEffectiveOpRate(opId, wId);
                tr.querySelector('.ol-rate').value = r.toFixed(4).replace(/\.?0+$/, '');
                recalcOpLotRow(tr);
            });
            tr.querySelector('.ol-rate').addEventListener('input', () => recalcOpLotRow(tr));
            tr.querySelector('.ol-qty').addEventListener('input', () => recalcOpLotRow(tr));
            tr.querySelector('.ol-fill').addEventListener('click', () => {
                const pend = parseInt(tr.dataset.pending || '0', 10);
                tr.querySelector('.ol-qty').value = pend;
                recalcOpLotRow(tr);
            });
        });
        updateOpLotBadge();
    }

    function recalcOpLotRow(tr) {
        const opId = parseInt(opLotOpSelect.value, 10) || 0;
        const allowExtra = !!document.getElementById('opLotAllowExtra').checked;
        const total = parseInt(tr.dataset.total || '0', 10);
        const done = parseInt(tr.dataset.done || '0', 10);
        const rate = Math.max(0, parseFloat(tr.querySelector('.ol-rate').value) || 0);
        const qty = Math.max(0, parseInt(tr.querySelector('.ol-qty').value, 10) || 0);
        const amt = calcGenRowAmount(opId, rate, qty);
        tr.querySelector('.ol-amount').textContent = `Rs. ${amt.toFixed(2)}`;

        const stCell = tr.querySelector('.ol-status');
        if (qty <= 0) {
            stCell.innerHTML = `<span class="text-muted small">—</span>`;
            tr.classList.remove('table-danger');
        } else if (total > 0) {
            const after = done + qty;
            if (after === total) {
                stCell.innerHTML = `<span class="badge bg-success">CLEAR (${after}/${total})</span>`;
                tr.classList.remove('table-danger');
            } else if (after > total) {
                stCell.innerHTML = `<span class="badge bg-danger">EXTRA +${after - total}</span>`;
                tr.classList.toggle('table-danger', !allowExtra);
            } else {
                stCell.innerHTML = `<span class="badge bg-warning-subtle text-warning-emphasis border">Pend ${total - after}</span>`;
                tr.classList.remove('table-danger');
            }
        }
        updateOpLotBadge();
    }

    function updateOpLotBadge() {
        const opId = parseInt(opLotOpSelect.value, 10) || 0;
        let pcs = 0, amt = 0;
        opLotTbody.querySelectorAll('tr.ol-row').forEach(tr => {
            const q = Math.max(0, parseInt(tr.querySelector('.ol-qty').value, 10) || 0);
            const r = Math.max(0, parseFloat(tr.querySelector('.ol-rate').value) || 0);
            pcs += q;
            amt += calcGenRowAmount(opId, r, q);
        });
        document.getElementById('opLotBatchBadge').textContent = `Entered: ${pcs} pcs | Rs. ${amt.toFixed(2)}`;
    }

    document.getElementById('opLotOnlyActiveOps')?.addEventListener('change', () => {
        populateOpLotOpSelect();
        renderOpLotSheet();
    });
    opLotOpSelect?.addEventListener('change', renderOpLotSheet);
    document.getElementById('opLotFilterWorkers')?.addEventListener('change', renderOpLotSheet);
    document.getElementById('opLotShowCompleted')?.addEventListener('change', renderOpLotSheet);

    function refreshAllGenRates() {
        const opId = parseInt(opLotOpSelect?.value || '0', 10) || 0;
        const onlyMatched = !!document.getElementById('opLotFilterWorkers')?.checked;
        if (opId > 0) {
            const curDefW = opLotDefaultWorker.value;
            opLotDefaultWorker.innerHTML = buildFilteredWorkerOptions(opId, curDefW, onlyMatched, '-- Select Worker --');
            const op = genState.operations.find(o => parseInt(o.id, 10) === opId);
            const opPool = getWorkersForOperation(opId, onlyMatched);
            updateOpLotSummary(op, opPool, onlyMatched);
            opLotTbody.querySelectorAll('tr.ol-row').forEach(tr => {
                const sel = tr.querySelector('.ol-worker');
                const wId = parseInt(sel.value, 10) || 0;
                sel.innerHTML = buildFilteredWorkerOptions(opId, wId, onlyMatched, '-- Select Worker --');
                const r = getEffectiveOpRate(opId, wId);
                tr.querySelector('.ol-rate').value = r.toFixed(4).replace(/\.?0+$/, '');
                recalcOpLotRow(tr);
            });
        }
        genTbody.querySelectorAll('tr.gen-row').forEach(tr => {
            const rOpId = parseInt(tr.querySelector('.g-op').value, 10) || 0;
            const selW = tr.querySelector('.g-worker');
            const rWId = parseInt(selW.value, 10) || 0;
            selW.innerHTML = buildFilteredWorkerOptions(rOpId, rWId, true);
            resolveGenRowRate(tr, true);
        });
    }

    document.querySelectorAll('input[name="genRateSource"]').forEach(radio => {
        radio.addEventListener('change', refreshAllGenRates);
    });
    document.getElementById('opLotAllowExtra')?.addEventListener('change', () => {
        opLotTbody.querySelectorAll('tr.ol-row').forEach(tr => recalcOpLotRow(tr));
    });

    document.getElementById('btnApplyWorkerAllLots')?.addEventListener('click', () => {
        const wId = opLotDefaultWorker.value;
        const opId = parseInt(opLotOpSelect.value, 10) || 0;
        if (!wId) {
            showAlert('danger', 'Please select a worker first.');
            return;
        }
        opLotTbody.querySelectorAll('tr.ol-row').forEach(tr => {
            const sel = tr.querySelector('.ol-worker');
            sel.value = wId;
            const r = getEffectiveOpRate(opId, parseInt(wId, 10) || 0);
            tr.querySelector('.ol-rate').value = r.toFixed(4).replace(/\.?0+$/, '');
            recalcOpLotRow(tr);
        });
    });

    document.getElementById('btnSaveOpLotBatch')?.addEventListener('click', async function() {
        const opId = parseInt(opLotOpSelect.value, 10) || 0;
        const entryDate = document.getElementById('opLotDate').value;
        if (!opId) return;

        const rows = [];
        let missingWorkerLot = '';
        opLotTbody.querySelectorAll('tr.ol-row').forEach(tr => {
            const qty = Math.max(0, parseInt(tr.querySelector('.ol-qty').value, 10) || 0);
            if (qty <= 0) return;
            const wId = parseInt(tr.querySelector('.ol-worker').value, 10) || 0;
            if (wId <= 0) {
                missingWorkerLot = tr.querySelector('.text-primary')?.textContent || 'a lot';
                return;
            }
            rows.push({
                entry_date: entryDate,
                lot_id: parseInt(tr.dataset.lotId, 10),
                sub_lot_label: tr.querySelector('.ol-sublot').value.trim(),
                worker_id: wId,
                operation_id: opId,
                rate: parseFloat(tr.querySelector('.ol-rate').value) || 0,
                qty,
                notes: ''
            });
        });

        if (missingWorkerLot) {
            showAlert('danger', `Please select a Worker for ${missingWorkerLot}.`);
            return;
        }
        if (rows.length === 0) {
            showAlert('danger', 'Please enter Qty > 0 for at least one lot.');
            return;
        }

        const btn = this;
        btn.disabled = true;
        try {
            const res = await apiPost('save_general_work_batch', {
                rows,
                allow_extra: document.getElementById('opLotAllowExtra').checked ? 1 : 0
            });
            showAlert('success', res.message);
            await loadGeneralWork(false);
        } catch (err) {
            showAlert('danger', err.message);
        } finally {
            btn.disabled = false;
        }
    });

    // --- SUB-MODE B: MULTI-OPERATION SHEET (DARZIDETAIL) ---
    function buildGenLotOptions(selectedId) {
        let html = `<option value="">-- Lot --</option>`;
        const sel = parseInt(selectedId, 10) || 0;
        genState.lots.forEach(l => {
            const id = parseInt(l.id, 10);
            html += `<option value="${id}" data-total="${l.total_pieces}" ${id === sel ? 'selected' : ''}>#${esc(l.lot_number)} — ${esc(l.product_name)} (${l.total_pieces})</option>`;
        });
        return html;
    }

    function buildGenOpOptions(selectedId) {
        let html = `<option value="">-- Work Code / Op --</option>`;
        const sel = parseInt(selectedId, 10) || 0;
        genState.operations.forEach(op => {
            const id = parseInt(op.id, 10);
            const unitTxt = op.is_dozen ? `Rs.${op.raw_rate}/dz (${parseFloat(op.per_piece_rate).toFixed(2)}/pc)` : `Rs.${parseFloat(op.per_piece_rate).toFixed(2)}/pc`;
            html += `<option value="${id}" ${id === sel ? 'selected' : ''}>${esc(op.name)} [${esc(op.code)}] — ${unitTxt}</option>`;
        });
        return html;
    }

    function resolveGenRowRate(tr, forceUpdateRate = false) {
        const opId = parseInt(tr.querySelector('.g-op').value, 10) || 0;
        const wId = parseInt(tr.querySelector('.g-worker').value, 10) || 0;
        const rateInp = tr.querySelector('.g-rate');
        if (forceUpdateRate && opId > 0) {
            const r = getEffectiveOpRate(opId, wId);
            rateInp.value = r.toFixed(4).replace(/\.?0+$/, '');
        }
        recalcGenRow(tr);
    }

    function recalcGenRow(tr) {
        const lotId = parseInt(tr.querySelector('.g-lot').value, 10) || 0;
        const opId = parseInt(tr.querySelector('.g-op').value, 10) || 0;
        const rate = Math.max(0, parseFloat(tr.querySelector('.g-rate').value) || 0);
        const qty = Math.max(0, parseInt(tr.querySelector('.g-qty').value, 10) || 0);
        const amt = calcGenRowAmount(opId, rate, qty);

        tr.querySelector('.g-amount').textContent = `Rs. ${amt.toFixed(2)}`;

        const statusCell = tr.querySelector('.g-status');
        if (lotId > 0 && opId > 0) {
            const lot = genState.lots.find(l => parseInt(l.id, 10) === lotId);
            const lotTot = getGenTargetPcs(lot, opId);
            const prevDone = genState.done_map[`${lotId}_${opId}`] || 0;
            const afterTotal = prevDone + qty;
            if (lotTot > 0) {
                if (afterTotal === lotTot) {
                    statusCell.innerHTML = `<span class="badge bg-success">CLEAR (${afterTotal}/${lotTot})</span>`;
                } else if (afterTotal > lotTot) {
                    statusCell.innerHTML = `<span class="badge bg-danger">EXTRA +${afterTotal - lotTot} (${afterTotal}/${lotTot})</span>`;
                } else {
                    statusCell.innerHTML = `<span class="badge bg-warning-subtle text-warning-emphasis border">Pend ${lotTot - afterTotal} (${afterTotal}/${lotTot})</span>`;
                }
            } else {
                statusCell.innerHTML = `<span class="badge bg-light text-dark border">${afterTotal} pcs</span>`;
            }
        } else {
            statusCell.innerHTML = `<span class="text-muted small">—</span>`;
        }
        updateGenBatchTotal();
    }

    function updateGenBatchTotal() {
        let totPcs = 0, totAmt = 0;
        genTbody.querySelectorAll('tr.gen-row').forEach(tr => {
            const opId = parseInt(tr.querySelector('.g-op').value, 10) || 0;
            const qty = Math.max(0, parseInt(tr.querySelector('.g-qty').value, 10) || 0);
            const rate = Math.max(0, parseFloat(tr.querySelector('.g-rate').value) || 0);
            totPcs += qty;
            totAmt += calcGenRowAmount(opId, rate, qty);
        });
        document.getElementById('genBatchTotalBadge').textContent = `Batch Total: ${totPcs} pcs | Rs. ${totAmt.toFixed(2)}`;
    }

    function renumberGenRows() {
        genTbody.querySelectorAll('tr.gen-row').forEach((tr, i) => {
            tr.querySelector('.g-idx').textContent = i + 1;
        });
    }

    function addGenRow(prefill = {}) {
        const defDate = prefill.entry_date || document.getElementById('genDefaultDate').value;
        const initOpId = parseInt(prefill.operation_id || '0', 10) || 0;
        const tr = document.createElement('tr');
        tr.className = 'gen-row';
        tr.innerHTML = `
            <td class="text-center text-muted fw-bold g-idx">1</td>
            <td><input type="date" class="form-control form-control-sm g-date" value="${esc(defDate)}"></td>
            <td><select class="form-select form-select-sm g-lot">${buildGenLotOptions(prefill.lot_id || '')}</select></td>
            <td><input type="text" class="form-control form-control-sm g-sublot" placeholder="e.g. 1, 2" value="${esc(prefill.sub_lot_label || '')}"></td>
            <td><select class="form-select form-select-sm g-op">${buildGenOpOptions(initOpId)}</select></td>
            <td><select class="form-select form-select-sm g-worker">${buildFilteredWorkerOptions(initOpId, prefill.worker_id || '', true)}</select></td>
            <td><input type="number" class="form-control form-control-sm text-end fw-semibold g-rate" min="0" step="0.01" value="${prefill.rate || '0'}"></td>
            <td><input type="number" class="form-control form-control-sm text-center fw-bold text-primary g-qty" min="0" step="1" value="${prefill.qty || ''}" placeholder="0"></td>
            <td class="text-end fw-bold text-success g-amount">Rs. 0.00</td>
            <td class="text-center g-status"><span class="text-muted small">—</span></td>
            <td><input type="text" class="form-control form-control-sm g-notes" placeholder="Note"></td>
            <td class="text-center">
                <button type="button" class="btn btn-xs btn-outline-danger py-0 px-1 g-del-row" title="Remove row"><i class="bi bi-x-lg"></i></button>
            </td>
        `;
        genTbody.appendChild(tr);
        renumberGenRows();

        tr.querySelector('.g-lot').addEventListener('change', () => recalcGenRow(tr));
        tr.querySelector('.g-op').addEventListener('change', () => {
            const newOpId = parseInt(tr.querySelector('.g-op').value, 10) || 0;
            const curW = tr.querySelector('.g-worker').value;
            tr.querySelector('.g-worker').innerHTML = buildFilteredWorkerOptions(newOpId, curW, true);
            const pool = getWorkersForOperation(newOpId, true);
            if (!tr.querySelector('.g-worker').value && pool.length === 1) {
                tr.querySelector('.g-worker').value = pool[0].id;
            }
            resolveGenRowRate(tr, true);
        });
        tr.querySelector('.g-worker').addEventListener('change', () => resolveGenRowRate(tr, true));
        tr.querySelector('.g-rate').addEventListener('input', () => recalcGenRow(tr));
        tr.querySelector('.g-qty').addEventListener('input', () => recalcGenRow(tr));
        tr.querySelector('.g-qty').addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (tr === genTbody.lastElementChild) addGenRow({ entry_date: tr.querySelector('.g-date').value });
                tr.nextElementSibling?.querySelector('.g-lot')?.focus();
            }
        });
        tr.querySelector('.g-del-row').addEventListener('click', () => {
            if (genTbody.querySelectorAll('tr.gen-row').length > 1) {
                tr.remove();
                renumberGenRows();
                updateGenBatchTotal();
            } else {
                tr.querySelector('.g-qty').value = '';
                recalcGenRow(tr);
            }
        });

        if (initOpId > 0) {
            resolveGenRowRate(tr, true);
        }
    }

    function renderGenHistory(rows) {
        const hTbody = document.getElementById('generalHistoryTbody');
        if (!rows || rows.length === 0) {
            hTbody.innerHTML = `<tr><td colspan="10" class="text-center py-4 text-muted">No general work entries recorded yet.</td></tr>`;
            return;
        }
        hTbody.innerHTML = rows.map(e => `
            <tr>
                <td class="fw-bold text-primary">${esc(e.entry_number)}</td>
                <td>${esc(e.entry_date)}</td>
                <td class="fw-semibold">#${esc(e.lot_number)} <span class="text-muted small">(${esc(e.product_name)})</span></td>
                <td>${e.sub_lot_label ? `<span class="badge bg-light text-dark border">${esc(e.sub_lot_label)}</span>` : '—'}</td>
                <td class="fw-semibold">${esc(e.worker_name)}</td>
                <td>${esc(e.op_name)} <span class="text-muted small">[${esc(e.op_code)}]</span></td>
                <td class="text-center fw-bold">${e.good_qty}</td>
                <td class="text-end">Rs. ${parseFloat(e.rate).toFixed(2)}</td>
                <td class="text-end fw-bold text-success">Rs. ${parseFloat(e.labour_amount).toFixed(2)}</td>
                <td class="text-end">
                    <a href="${window.BASE_URL}modules/production/edit.php?id=${e.id}" class="btn btn-xs btn-outline-primary py-0 px-1" title="Edit"><i class="bi bi-pencil"></i></a>
                    <button type="button" class="btn btn-xs btn-outline-danger py-0 px-1 btn-del-entry" data-id="${e.id}" data-src="gen" title="Delete &amp; Reverse"><i class="bi bi-trash"></i></button>
                </td>
            </tr>
        `).join('');
    }

    function populateOpLotOpSelect(preferredOpId = '') {
        if (!opLotOpSelect) return;
        const onlyWorkflowOps = !!document.getElementById('opLotOnlyActiveOps')?.checked;
        const activeOpSet = new Set();
        if (onlyWorkflowOps && genState.lot_workflow_map) {
            (genState.lots || []).forEach(l => {
                const wfIds = genState.lot_workflow_map[parseInt(l.id, 10)];
                if (Array.isArray(wfIds)) {
                    wfIds.forEach(oid => activeOpSet.add(parseInt(oid, 10)));
                }
            });
        }
        const opsList = (genState.operations || []).filter(op => {
            if (!onlyWorkflowOps || activeOpSet.size === 0) return true;
            return activeOpSet.has(parseInt(op.id, 10));
        });

        const prevOp = preferredOpId || opLotOpSelect.value || (INITIAL_OP_ID > 0 && INITIAL_TAB === 'general' ? String(INITIAL_OP_ID) : '');
        opLotOpSelect.innerHTML = `<option value="">-- Choose Operation (e.g. Cutting, Safety, Button...) --</option>` +
            opsList.map(op => {
                const unitTxt = op.is_dozen ? `Rs.${op.raw_rate}/dz` : `Rs.${parseFloat(op.per_piece_rate).toFixed(2)}/pc`;
                return `<option value="${op.id}">${esc(op.name)} [${esc(op.code)}] — ${unitTxt}</option>`;
            }).join('');
        if (prevOp && opsList.some(op => String(op.id) === String(prevOp))) {
            opLotOpSelect.value = prevOp;
        } else if (opsList.length > 0) {
            opLotOpSelect.value = opsList[0].id;
        }
    }

    async function loadGeneralWork(resetRows = false) {
        try {
            const fLot = document.getElementById('genFilterLot').value;
            const fWorker = document.getElementById('genFilterWorker').value;
            const data = await apiGet({ action: 'get_general_work_init', lot_id: fLot, worker_id: fWorker });
            genState = Object.assign({}, data, { loaded: true });
            renderGenHistory(data.recent_entries);

            // Populate By-Lot selector preserving current choice
            if (lotOpLotSelect) {
                const prevLot = lotOpLotSelect.value || (INITIAL_LOT_ID > 0 ? String(INITIAL_LOT_ID) : '');
                lotOpLotSelect.innerHTML = `<option value="">-- Choose Active Lot --</option>` +
                    (data.lots || []).map(l => `<option value="${l.id}">LOT #${esc(l.lot_number)} — ${esc(l.product_name)} (${l.total_pieces} pcs)</option>`).join('');
                if (prevLot && (data.lots || []).some(l => String(l.id) === String(prevLot))) {
                    lotOpLotSelect.value = prevLot;
                } else if (data.lots && data.lots.length > 0) {
                    lotOpLotSelect.value = data.lots[0].id;
                }
                renderLotOpSheet();
            }

            // Populate By-Operation selector preserving current choice
            populateOpLotOpSelect();
            renderOpLotSheet();

            // If user opened directly from a specific operation (e.g. + Record Work on MallPress), show By Operation
            if (!genState._subInitDone) {
                genState._subInitDone = true;
                if (INITIAL_OP_ID > 0 && INITIAL_TAB === 'general') {
                    switchGenSubMode('by_op');
                } else {
                    switchGenSubMode('by_lot');
                }
            }

            if (resetRows || genTbody.children.length === 0) {
                genTbody.innerHTML = '';
                const firstPrefill = {};
                if (INITIAL_LOT_ID > 0) firstPrefill.lot_id = INITIAL_LOT_ID;
                if (INITIAL_OP_ID > 0 && INITIAL_TAB === 'general') firstPrefill.operation_id = INITIAL_OP_ID;
                addGenRow(firstPrefill);
                addGenRow({});
                addGenRow({});
                updateGenBatchTotal();
            } else {
                genTbody.querySelectorAll('tr.gen-row').forEach(tr => {
                    const curOp = tr.querySelector('.g-op').value;
                    tr.querySelector('.g-op').innerHTML = buildGenOpOptions(curOp);
                    recalcGenRow(tr);
                });
            }
        } catch (err) {
            showAlert('danger', err.message);
        }
    }

    document.getElementById('btnGenAdd1Row')?.addEventListener('click', () => addGenRow({}));
    document.getElementById('btnGenAdd5Rows')?.addEventListener('click', () => { for (let i = 0; i < 5; i++) addGenRow({}); });
    document.getElementById('genFilterLot')?.addEventListener('change', () => loadGeneralWork(false));
    document.getElementById('genFilterWorker')?.addEventListener('change', () => loadGeneralWork(false));
    document.getElementById('btnGenReloadHist')?.addEventListener('click', () => loadGeneralWork(false));

    document.getElementById('btnConfirmQuickOp')?.addEventListener('click', async function() {
        const name = document.getElementById('qaOpName').value.trim();
        if (!name) {
            showAlert('danger', 'Work name is required.');
            return;
        }
        try {
            const res = await apiPost('quick_add_operation', {
                name,
                code: document.getElementById('qaOpCode').value.trim(),
                default_rate: document.getElementById('qaOpRate').value,
                rate_unit: document.getElementById('qaOpUnit').value,
                department_id: document.getElementById('qaOpDept').value,
                description: document.getElementById('qaOpDesc').value.trim()
            });
            genState.operations.push(res.operation);
            if (res.operation.matched_worker_ids) {
                genState.op_worker_map[res.operation.id] = res.operation.matched_worker_ids;
            }
            const curOpLotVal = opLotOpSelect.value;
            const unitTxt = res.operation.is_dozen ? `Rs.${res.operation.raw_rate}/dz` : `Rs.${parseFloat(res.operation.per_piece_rate).toFixed(2)}/pc`;
            opLotOpSelect.insertAdjacentHTML('beforeend', `<option value="${res.operation.id}">${esc(res.operation.name)} [${esc(res.operation.code)}] — ${unitTxt}</option>`);
            if (!curOpLotVal) opLotOpSelect.value = res.operation.id;
            renderOpLotSheet();

            genTbody.querySelectorAll('tr.gen-row').forEach(tr => {
                const cur = tr.querySelector('.g-op').value;
                tr.querySelector('.g-op').innerHTML = buildGenOpOptions(cur);
            });
            bootstrap.Modal.getInstance(document.getElementById('quickAddOpModal'))?.hide();
            document.getElementById('qaOpName').value = '';
            document.getElementById('qaOpCode').value = '';
            document.getElementById('qaOpDesc').value = '';
            showAlert('success', res.message);
        } catch (err) {
            showAlert('danger', err.message);
        }
    });

    document.getElementById('btnSaveGeneralBatch')?.addEventListener('click', async function() {
        const rows = [];
        let hasPartial = false;
        genTbody.querySelectorAll('tr.gen-row').forEach((tr, idx) => {
            const lotId = parseInt(tr.querySelector('.g-lot').value, 10) || 0;
            const workerId = parseInt(tr.querySelector('.g-worker').value, 10) || 0;
            const opId = parseInt(tr.querySelector('.g-op').value, 10) || 0;
            const qty = parseInt(tr.querySelector('.g-qty').value, 10) || 0;
            if (lotId === 0 && workerId === 0 && opId === 0 && qty === 0) {
                return;
            }
            if (lotId === 0 || workerId === 0 || opId === 0 || qty <= 0) {
                hasPartial = idx + 1;
                return;
            }
            rows.push({
                entry_date: tr.querySelector('.g-date').value,
                lot_id: lotId,
                sub_lot_label: tr.querySelector('.g-sublot').value.trim(),
                worker_id: workerId,
                operation_id: opId,
                rate: parseFloat(tr.querySelector('.g-rate').value) || 0,
                qty,
                notes: tr.querySelector('.g-notes').value.trim()
            });
        });

        if (hasPartial) {
            showAlert('danger', `Row #${hasPartial} is incomplete. Fill Lot, Work Code, Worker & Qty > 0.`);
            return;
        }
        if (rows.length === 0) {
            showAlert('danger', 'Please fill at least one row before saving.');
            return;
        }

        const btn = this;
        btn.disabled = true;
        try {
            const res = await apiPost('save_general_work_batch', {
                rows,
                allow_extra: document.getElementById('genAllowExtra').checked ? 1 : 0
            });
            showAlert('success', res.message);
            await loadGeneralWork(true);
        } catch (err) {
            showAlert('danger', err.message);
        } finally {
            btn.disabled = false;
        }
    });

    // =========================================================================
    // TAB 2: PANEL PRESS (DYNAMIC PRODUCT ELEMENTS + LALA WEIGHTED FORMULA)
    // =========================================================================
    const STANDARD_PRESS_PARTS = [
        { name: 'Front',  qty: 0, divisor: 2.5 },
        { name: 'Back',   qty: 0, divisor: 2.5 },
        { name: 'Bazo',   qty: 0, divisor: 2.5 },
        { name: 'Pocket', qty: 0, divisor: 4 },
        { name: 'Tape',   qty: 0, divisor: 12 },
        { name: 'Back 2', qty: 0, divisor: 1 }
    ];

    function inferPressDivisor(name) {
        const n = String(name || '').trim().toLowerCase();
        if (!n) return 2.5;
        if (n.includes('tape') || n.includes('dori') || n.includes('patta')) return 12;
        if (n.includes('pocket')) return 4;
        if (/\bback\s*2\b/.test(n) || n.includes('back2') || n.includes('shawl') || n.includes('شال')) return 1;
        return 2.5;
    }

    function makePressPartRowHtml(part) {
        const name = String(part.name || '');
        const qty = parseFloat(part.qty || 0);
        const fullQty = (part.full_qty !== undefined && part.full_qty !== null) ? parseFloat(part.full_qty) : qty;
        const lotTotal = parseFloat(part.lot_total_qty || 0);
        const pressedQty = parseFloat(part.already_pressed_qty || 0);
        const pendingQty = parseFloat(part.pending_qty ?? lotTotal);
        const hasDiv = (part.divisor !== undefined && part.divisor !== null && part.divisor !== '');
        const div = hasDiv ? Math.max(0, parseFloat(part.divisor) || 0) : inferPressDivisor(name);
        const colors = Math.max(1, parseInt(document.getElementById('pressColors')?.value, 10) || 1);
        const totalPcs = Math.round(qty * colors * 100) / 100;

        let infoBadge = '';
        if (lotTotal > 0) {
            if (pressedQty > 0 && pendingQty <= 0) {
                infoBadge = `<div class="text-success fw-semibold" style="font-size:0.68rem;">✓ Pressed ${pressedQty}/${lotTotal}</div>`;
            } else if (pressedQty > 0) {
                infoBadge = `<div class="text-warning-emphasis fw-semibold" style="font-size:0.68rem;">Lot: ${lotTotal} · Pressed: ${pressedQty} · Pend: ${pendingQty}</div>`;
            } else {
                infoBadge = `<div class="text-muted" style="font-size:0.68rem;">Lot Total: ${lotTotal} pcs</div>`;
            }
        }

        return `
        <tr class="press-part-row" data-full-qty="${fullQty}">
            <td>
                <input type="text" class="form-control form-control-sm fw-semibold press-part-name" value="${esc(name)}" placeholder="Part name...">
                ${infoBadge}
            </td>
            <td>
                <input type="number" class="form-control form-control-sm text-center fw-bold press-part-qty" min="0" step="any" value="${qty}">
            </td>
            <td>
                <input type="number" class="form-control form-control-sm text-center fw-bold text-info-emphasis press-part-total" min="0" step="any" value="${totalPcs}" title="Total pieces across all colors (Qty × Colors)">
            </td>
            <td>
                <input type="number" class="form-control form-control-sm text-center press-part-div" min="0" step="any" value="${div}" title="2.5, 2, 1, 4, 12 or 0 (Skip)">
            </td>
            <td class="text-end fw-semibold text-primary press-row-weighted">0.00</td>
            <td class="text-center">
                <button type="button" class="btn btn-xs btn-outline-danger py-0 px-1 btn-remove-press-part" title="Remove part"><i class="bi bi-x-lg"></i></button>
            </td>
        </tr>`;
    }

    function setPressSourceBadge(source, label) {
        const badge = document.getElementById('pressPartsSourceBadge');
        if (!badge) return;
        badge.className = 'badge border ';
        if (source === 'product') {
            badge.className += 'bg-success-subtle text-success-emphasis border-success-subtle';
            badge.textContent = label || 'Product Elements';
        } else if (source === 'design') {
            badge.className += 'bg-primary-subtle text-primary-emphasis border-primary-subtle';
            badge.textContent = label || 'Design Elements';
        } else {
            badge.className += 'bg-info-subtle text-info-emphasis border-info-subtle';
            badge.textContent = label || 'Standard LALA';
        }
    }

    function renderPressPanelRows(parts, source = 'standard', badgeLabel = '') {
        const tbody = document.getElementById('pressPanelsTbody');
        if (!tbody) return;
        const list = Array.isArray(parts) && parts.length > 0 ? parts : STANDARD_PRESS_PARTS;
        tbody.innerHTML = list.map(makePressPartRowHtml).join('');
        setPressSourceBadge(source, badgeLabel);
        recalcPressPreview();
    }

    function recalcPressPreview() {
        const c = Math.max(0, parseInt(document.getElementById('pressColors')?.value, 10) || 0);
        const rateDz = Math.max(0, parseFloat(document.getElementById('pressRateDz')?.value) || 0);

        let weightedTotal = 0;
        const activeRows = [];

        document.querySelectorAll('#pressPanelsTbody tr.press-part-row').forEach(tr => {
            const name = tr.querySelector('.press-part-name')?.value.trim() || 'Part';
            const qty = Math.max(0, parseFloat(tr.querySelector('.press-part-qty')?.value) || 0);
            const totInp = tr.querySelector('.press-part-total');
            if (totInp && document.activeElement !== totInp) {
                totInp.value = Math.round(qty * c * 100) / 100;
            }
            const rawDiv = tr.querySelector('.press-part-div')?.value;
            const div = (rawDiv !== undefined && rawDiv !== '') ? Math.max(0, parseFloat(rawDiv) || 0) : 1;

            const w = (c > 0 && qty > 0 && div > 0) ? ((qty * c) / div) : 0;
            weightedTotal += w;
            const wCell = tr.querySelector('.press-row-weighted');
            if (wCell) wCell.textContent = w.toFixed(2);

            if (qty > 0) {
                const divFmt = Number.isInteger(div) ? String(div) : String(parseFloat(div.toFixed(2)));
                activeRows.push({ name, qty, div: divFmt, isZeroDiv: (div === 0), weighted: w });
            }
        });

        const brkTbody = document.getElementById('pressPrevBreakdownTbody');
        if (brkTbody) {
            if (activeRows.length === 0) {
                brkTbody.innerHTML = `<tr><td colspan="2" class="text-muted fst-italic">Enter part quantities to see weighted breakdown...</td></tr>`;
            } else {
                brkTbody.innerHTML = activeRows.map(r => `
                    <tr>
                        <td class="text-muted">${esc(r.name)} (${r.isZeroDiv ? `${r.qty} × ${c} · Div 0 = Skip` : `${r.qty} × ${c} ÷ ${r.div}`})</td>
                        <td class="text-end fw-bold">${r.weighted.toFixed(2)}</td>
                    </tr>`).join('');
            }
        }

        const dozens = weightedTotal / 12.0;
        const amount = dozens * rateDz;

        document.getElementById('pressPrevWeighted').textContent = `${weightedTotal.toFixed(2)} pcs`;
        document.getElementById('pressPrevDozens').textContent = `${dozens.toFixed(2)} dz`;
        document.getElementById('pressPrevAmount').textContent = `Rs. ${amount.toFixed(2)}`;
    }

    async function loadLotPressParts(lotId) {
        if (!lotId || parseInt(lotId, 10) <= 0) {
            renderPressPanelRows(STANDARD_PRESS_PARTS, 'standard', 'Standard LALA');
            return;
        }
        try {
            const data = await apiGet({ action: 'get_lot_press_parts', lot_id: lotId });
            if (data.colors && parseInt(data.colors, 10) > 0) {
                document.getElementById('pressColors').value = data.colors;
            }
            const srcLabel = data.source === 'product'
                ? `${data.product_name} (Product Elements)`
                : (data.source === 'design' ? `${data.product_name} (Design Elements)` : 'Standard LALA');
            renderPressPanelRows(data.parts || STANDARD_PRESS_PARTS, data.source || 'standard', srcLabel);
        } catch (err) {
            showAlert('danger', err.message);
        }
    }

    document.getElementById('pressColors')?.addEventListener('input', recalcPressPreview);
    document.getElementById('pressRateDz')?.addEventListener('input', recalcPressPreview);

    const pressPanelsTbodyEl = document.getElementById('pressPanelsTbody');
    pressPanelsTbodyEl?.addEventListener('input', function(e) {
        const tr = e.target.closest('tr.press-part-row');
        if (!tr) return;
        if (e.target.classList.contains('press-part-total')) {
            const c = Math.max(1, parseInt(document.getElementById('pressColors')?.value, 10) || 1);
            const tot = Math.max(0, parseFloat(e.target.value) || 0);
            const qtyInp = tr.querySelector('.press-part-qty');
            if (qtyInp) qtyInp.value = Math.round((tot / c) * 10000) / 10000;
        } else if (e.target.classList.contains('press-part-div')) {
            e.target.dataset.manualDiv = '1';
        } else if (e.target.classList.contains('press-part-name')) {
            const divInp = tr.querySelector('.press-part-div');
            if (divInp && !divInp.dataset.manualDiv) {
                divInp.value = inferPressDivisor(e.target.value);
            }
        }
        recalcPressPreview();
    });

    pressPanelsTbodyEl?.addEventListener('click', function(e) {
        const btn = e.target.closest('.btn-remove-press-part');
        if (!btn) return;
        const rows = pressPanelsTbodyEl.querySelectorAll('tr.press-part-row');
        if (rows.length <= 1) {
            showAlert('warning', 'At least one part row is required.');
            return;
        }
        btn.closest('tr.press-part-row')?.remove();
        recalcPressPreview();
    });

    document.getElementById('btnAddPressPart')?.addEventListener('click', function() {
        if (!pressPanelsTbodyEl) return;
        const lSel = document.getElementById('pressLotSelect');
        const lotId = parseInt(lSel?.value || '0', 10) || 0;
        if (lotId > 0) {
            const opt = lSel.options[lSel.selectedIndex];
            openAddPartModal({
                mode: 'press',
                lotId,
                lotNumber: opt?.dataset?.lotNumber || '',
                productName: opt?.dataset?.productName || 'Product',
                defaultTarget: 0
            });
            return;
        }
        if (!pressPanelsTbodyEl.querySelector('tr.press-part-row')) {
            pressPanelsTbodyEl.innerHTML = '';
        }
        pressPanelsTbodyEl.insertAdjacentHTML('beforeend', makePressPartRowHtml({ name: '', qty: 0, divisor: 2.5 }));
        const lastRow = pressPanelsTbodyEl.querySelector('tr.press-part-row:last-child .press-part-name');
        lastRow?.focus();
        recalcPressPreview();
    });

    document.getElementById('btnFillFullLotPress')?.addEventListener('click', function() {
        document.querySelectorAll('#pressPanelsTbody tr.press-part-row').forEach(tr => {
            const fullQty = parseFloat(tr.dataset.fullQty || '0');
            const qtyInp = tr.querySelector('.press-part-qty');
            if (qtyInp && fullQty > 0) {
                qtyInp.value = fullQty;
            }
        });
        recalcPressPreview();
    });

    document.getElementById('btnLoadStdPressParts')?.addEventListener('click', function() {
        renderPressPanelRows(STANDARD_PRESS_PARTS, 'standard', 'Standard LALA');
    });

    document.getElementById('pressLotSelect')?.addEventListener('change', function() {
        const opt = this.options[this.selectedIndex];
        const col = opt?.dataset?.colors;
        if (col && parseInt(col, 10) > 0) {
            document.getElementById('pressColors').value = col;
        }
        loadLotPressParts(this.value);
    });

    function formatPressHistoryBreakdown(pd) {
        if (!pd || typeof pd !== 'object') return '-';
        const c = pd.colors || 0;
        if (Array.isArray(pd.panels) && pd.panels.length > 0) {
            const partsStr = pd.panels
                .filter(p => parseFloat(p.qty || 0) > 0)
                .map(p => `${p.name}:${p.qty}`)
                .join(' ');
            return `C:${c} | ${partsStr || '-'}`;
        }
        return `C:${c} | F:${pd.front || 0} B:${pd.back || 0} Bz:${pd.bazo || 0} P:${pd.pocket || 0} T:${pd.tape || 0}`;
    }

    function hasEnteredPressQty() {
        return Array.from(document.querySelectorAll('#pressPanelsTbody .press-part-qty'))
            .some(inp => (parseFloat(inp.value) || 0) > 0);
    }

    async function loadPanelPress(refreshParts = false) {
        try {
            const data = await apiGet({ action: 'get_panel_press_init' });
            pressState = Object.assign({}, data, { loaded: true });

            const wSel = document.getElementById('pressWorkerSelect');
            const prevW = wSel.value;
            wSel.innerHTML = `<option value="">-- Select Press Worker --</option>` +
                (data.workers || []).map(w => `<option value="${w.id}">${esc(w.name)}${w.department_name ? ' (' + esc(w.department_name) + ')' : ''}</option>`).join('');
            if (prevW) {
                wSel.value = prevW;
            } else if (data.workers && data.workers.length > 0) {
                wSel.value = data.workers[0].id;
            }

            const lSel = document.getElementById('pressLotSelect');
            if (lSel && Array.isArray(data.lots)) {
                let prevLot = lSel.value;
                if (!prevLot && lastTouchedKnitLotId > 0) {
                    prevLot = String(lastTouchedKnitLotId);
                } else if (!prevLot && knitLotSelect && parseInt(knitLotSelect.value || '0', 10) > 0) {
                    prevLot = knitLotSelect.value;
                }
                lSel.innerHTML = `<option value="">-- Select Lot --</option>` +
                    data.lots.map(l => `<option value="${l.id}" data-colors="${Math.max(1, parseInt(l.total_colors || 1, 10))}" data-lot-number="${esc(l.lot_number)}" data-product-name="${esc(l.product_name)}">LOT #${esc(l.lot_number)} — ${esc(l.product_name)} (${l.total_colors || 1} col)</option>`).join('');
                if (prevLot) {
                    lSel.value = prevLot;
                    const opt = lSel.options[lSel.selectedIndex];
                    if (opt?.dataset?.colors) {
                        document.getElementById('pressColors').value = opt.dataset.colors;
                    }
                }
            }

            if (pressPanelsTbodyEl) {
                const hasRows = !!pressPanelsTbodyEl.querySelector('tr.press-part-row');
                if (lSel && lSel.value && (!hasEnteredPressQty() || !hasRows)) {
                    await loadLotPressParts(lSel.value);
                } else if (!hasRows) {
                    renderPressPanelRows(STANDARD_PRESS_PARTS, 'standard', 'Standard LALA');
                }
            }

            const hist = data.recent_entries || [];
            document.getElementById('pressHistCount').textContent = `${hist.length} entries`;
            const tbody = document.getElementById('pressHistoryTbody');
            if (hist.length === 0) {
                tbody.innerHTML = `<tr><td colspan="8" class="text-center py-4 text-muted">No panel press entries recorded yet.</td></tr>`;
            } else {
                tbody.innerHTML = hist.map(e => {
                    let pd = {};
                    try { pd = JSON.parse(e.press_details_json || '{}'); } catch (ex) {}
                    const bText = formatPressHistoryBreakdown(pd);
                    return `
                    <tr>
                        <td class="fw-bold text-primary">${esc(e.entry_number)}</td>
                        <td>${esc(e.entry_date)}</td>
                        <td class="fw-semibold">#${esc(e.lot_number)} <span class="text-muted small">(${esc(e.product_name)})</span></td>
                        <td>${esc(e.worker_name)}</td>
                        <td class="small text-muted">${esc(bText)}</td>
                        <td class="text-center fw-bold text-info-emphasis">${parseFloat(pd.dozens || 0).toFixed(2)} dz</td>
                        <td class="text-end fw-bold text-success">Rs. ${parseFloat(e.labour_amount).toFixed(2)}</td>
                        <td class="text-end">
                            <button type="button" class="btn btn-xs btn-outline-danger py-0 px-1 btn-del-entry" data-id="${e.id}" data-src="press" title="Delete &amp; Reverse"><i class="bi bi-trash"></i></button>
                        </td>
                    </tr>`;
                }).join('');
            }
            recalcPressPreview();
        } catch (err) {
            showAlert('danger', err.message);
        }
    }

    document.getElementById('btnSavePressEntry')?.addEventListener('click', async function() {
        const panels = [];
        document.querySelectorAll('#pressPanelsTbody tr.press-part-row').forEach(tr => {
            const name = tr.querySelector('.press-part-name')?.value.trim() || 'Part';
            const qty = Math.max(0, parseFloat(tr.querySelector('.press-part-qty')?.value) || 0);
            const rawDiv = tr.querySelector('.press-part-div')?.value;
            const divisor = (rawDiv !== undefined && rawDiv !== '') ? Math.max(0, parseFloat(rawDiv) || 0) : 2.5;
            panels.push({ name, qty, divisor });
        });

        const btn = this;
        btn.disabled = true;
        try {
            const res = await apiPost('save_panel_press', {
                entry_date: document.getElementById('pressDate').value,
                lot_id: document.getElementById('pressLotSelect').value,
                worker_id: document.getElementById('pressWorkerSelect').value,
                colors: document.getElementById('pressColors').value,
                panels,
                rate_per_dozen: document.getElementById('pressRateDz').value,
                notes: document.getElementById('pressNotes').value.trim()
            });
            showAlert('success', res.message);
            document.querySelectorAll('#pressPanelsTbody .press-part-qty').forEach(inp => {
                inp.value = '0';
            });
            document.getElementById('pressNotes').value = '';
            await loadPanelPress();
        } catch (err) {
            showAlert('danger', err.message);
        } finally {
            btn.disabled = false;
        }
    });

    // =========================================================================
    // SHARED DELETE / REVERSE HANDLER
    // =========================================================================
    document.addEventListener('click', async function(e) {
        const btn = e.target.closest('.btn-del-entry');
        if (!btn) return;
        const entryId = btn.dataset.id;
        const src = btn.dataset.src;
        if (!confirm('Delete this production entry and reverse its worker ledger credit?')) return;
        try {
            const res = await apiPost('delete_entry', { entry_id: entryId });
            showAlert('success', res.message);
            if (src === 'knit') await loadKnittingSheet();
            else if (src === 'gen') await loadGeneralWork(false);
            else if (src === 'press') await loadPanelPress();
        } catch (err) {
            showAlert('danger', err.message);
        }
    });

    // =========================================================================
    // TAB SWITCHING & INITIAL LOAD
    // =========================================================================
    document.getElementById('tabBtnOperator')?.addEventListener('shown.bs.tab', () => {
        if (!currentKnitData) loadKnittingSheet();
    });
    document.getElementById('tabBtnGeneral')?.addEventListener('shown.bs.tab', () => {
        if (!genState.loaded) loadGeneralWork(true);
    });
    document.getElementById('tabBtnPress')?.addEventListener('shown.bs.tab', () => {
        loadPanelPress(true);
    });

    if (INITIAL_TAB === 'general') {
        loadGeneralWork(true);
    } else if (INITIAL_TAB === 'press') {
        loadPanelPress();
    } else {
        loadKnittingSheet();
    }
});
</script>
