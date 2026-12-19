<?php
/**
 * Shared Datalist + Manage Elements Catalog Modal (Edit / Merge / Delete)
 * Requires $db (PDO) to be available in scope.
 */
$elementCatalog = get_garment_element_catalog($db);
?>
<datalist id="garmentElementsDatalist">
    <?php foreach ($elementCatalog as $catEl): ?>
        <option value="<?= clean($catEl['name']) ?>">
    <?php endforeach; ?>
</datalist>

<!-- Manage Elements Catalog Modal -->
<div class="modal fade" id="manageElementsCatalogModal" tabindex="-1" aria-labelledby="manageElementsCatalogModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="manageElementsCatalogModalLabel">
                        <i class="bi bi-sliders text-primary me-2"></i>Manage Elements List (Edit, Merge & Delete)
                    </h5>
                    <div class="small text-muted">Fix spelling mistakes, merge duplicates, or delete unwanted names from the autocomplete suggestions list.</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="catalogFeedbackAlert" class="alert d-none py-2 small mb-3"></div>

                <!-- Add New Element Row -->
                <div class="p-3 bg-light border rounded-3 mb-3">
                    <div class="small fw-bold text-dark mb-2">
                        <i class="bi bi-plus-circle text-primary me-1"></i>Add New Element to Suggestions List
                    </div>
                    <div class="row g-2 align-items-end">
                        <div class="col-12 col-md-3">
                            <label class="form-label small fw-semibold mb-1">Element Name *</label>
                            <input type="text" id="catNewName" class="form-control form-control-sm" placeholder="e.g. V-Neck Trim, Moday">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1">Pcs / Garment</label>
                            <input type="number" step="any" min="0" id="catNewQty" class="form-control form-control-sm" value="1">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1">Pcs / Palla</label>
                            <input type="number" step="any" min="0.01" id="catNewPpp" class="form-control form-control-sm" value="1">
                        </div>
                        <div class="col-4 col-md-1">
                            <label class="form-label small fw-semibold mb-1">Rate</label>
                            <input type="number" step="any" min="0" id="catNewRpp" class="form-control form-control-sm" value="0">
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="form-label small fw-semibold mb-1" title="2.5, 2, 1, 4, 12 or 0 (Skip)">LALA Div (÷)</label>
                            <input type="number" step="any" min="0" id="catNewPressDiv" class="form-control form-control-sm" placeholder="Auto (e.g. 2.5, 2, 1, 0)">
                        </div>
                        <div class="col-4 col-md-2 d-grid">
                            <button type="button" id="btnCatAddNew" class="btn btn-primary btn-sm fw-semibold">
                                <i class="bi bi-plus-lg me-1"></i>Add
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Search Filter -->
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="input-group input-group-sm" style="max-width: 340px;">
                        <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" id="catSearchInput" class="form-control" placeholder="Search element name or typo...">
                    </div>
                    <span class="badge bg-light text-dark border" id="catTotalBadge"><?= count($elementCatalog) ?> Elements in List</span>
                </div>

                <!-- Catalog Table -->
                <div class="table-responsive border rounded-3">
                    <table class="table table-hover table-sm align-middle mb-0" id="elementCatalogTable">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 40px;" class="text-center">#</th>
                                <th>Element Name & Rule</th>
                                <th class="text-center" style="width: 90px;">Pcs/Garment</th>
                                <th class="text-center" style="width: 85px;">Pcs/Palla</th>
                                <th class="text-center" style="width: 90px;">Rate/Palla</th>
                                <th class="text-center" style="width: 80px;">SAM (m)</th>
                                <th class="text-center" style="width: 105px;" title="LALA Panel Press Divisor (2.5, 2, 1, 4, 12, or 0 = Skip)">LALA Div (÷)</th>
                                <th class="text-center" style="width: 105px;">Used In</th>
                                <th class="text-end" style="width: 150px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="elementCatalogTbody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <span class="small text-muted me-auto">
                    <i class="bi bi-lightbulb text-warning me-1"></i>Renaming a typo to an existing name will automatically merge them across products.
                </span>
                <button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const ajaxUrl = '<?= BASE_URL ?>modules/settings/ajax_elements.php';
    const csrfToken = '<?= csrf_token() ?>';
    let catalogData = <?= json_encode($elementCatalog, JSON_UNESCAPED_UNICODE) ?>;
    let editingCatalogId = null;

    const datalistEl = document.getElementById('garmentElementsDatalist');
    const modalEl = document.getElementById('manageElementsCatalogModal');
    const tbodyEl = document.getElementById('elementCatalogTbody');
    const searchEl = document.getElementById('catSearchInput');
    const totalBadgeEl = document.getElementById('catTotalBadge');
    const alertEl = document.getElementById('catalogFeedbackAlert');

    function esc(str) {
        return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]));
    }

    function ruleBadge(name) {
        const t = (name || '').trim();
        if (!t) return '';
        if (/(sleeve|بازو|bazu|aasteen|آستین)/i.test(t)) {
            return '<span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:0.65rem;">With Sleeves Only</span>';
        }
        if (/(moday|armhole|موڈھ|موڈے)/i.test(t) && /(neck|gala|collar|گلا|گلہ|\bv\b)/i.test(t)) {
            return '<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle" style="font-size:0.65rem;">Neck (All) + Moday (Sando)</span>';
        }
        if (/(moday|armhole|موڈھ|موڈے)/i.test(t)) {
            return '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="font-size:0.65rem;">Sleeveless (Sando) Only</span>';
        }
        return '<span class="badge bg-success-subtle text-success-emphasis border border-success-subtle" style="font-size:0.65rem;">Both (Baazu + Sando)</span>';
    }

    function showFeedback(msg, type = 'success') {
        if (!alertEl) return;
        alertEl.className = `alert alert-${type} py-2 small mb-3`;
        alertEl.textContent = msg;
        alertEl.classList.remove('d-none');
    }

    window.getCatalogPressDivisor = function(name) {
        const key = String(name || '').trim().toLowerCase();
        if (!key) return '';
        const found = catalogData.find(c => String(c.name || '').trim().toLowerCase() === key);
        if (!found || found.default_press_divisor === null || found.default_press_divisor === undefined || found.default_press_divisor === '') {
            return '';
        }
        return String(parseFloat(found.default_press_divisor));
    };

    function refreshDatalistAndInputs(oldName = null, newName = null, newPressDiv = null, syncProducts = false) {
        if (datalistEl) {
            datalistEl.innerHTML = catalogData.map(c => `<option value="${esc(c.name)}">`).join('');
        }
        const matchTarget = (oldName || newName || '').trim().toLowerCase();
        if (matchTarget) {
            document.querySelectorAll('input[name="element_name[]"]').forEach(inp => {
                const cur = inp.value.trim().toLowerCase();
                if (oldName && newName && cur === oldName.trim().toLowerCase()) {
                    if (oldName !== newName) {
                        inp.value = newName;
                        inp.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                    if (syncProducts) {
                        const row = inp.closest('tr');
                        const divInp = row ? row.querySelector('.el-press-div-input') : null;
                        if (divInp) divInp.value = newPressDiv !== null && newPressDiv !== undefined ? newPressDiv : '';
                    }
                }
            });
        }
    }

    function renderCatalogTable() {
        if (!tbodyEl) return;
        const q = (searchEl ? searchEl.value : '').trim().toLowerCase();
        const filtered = q ? catalogData.filter(c => (c.name || '').toLowerCase().includes(q)) : catalogData;

        if (totalBadgeEl) {
            totalBadgeEl.textContent = `${catalogData.length} Elements in List`;
        }

        if (filtered.length === 0) {
            tbodyEl.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">No matching elements found.</td></tr>';
            return;
        }

        tbodyEl.innerHTML = filtered.map((item, idx) => {
            const isEditing = Number(editingCatalogId) === Number(item.id);
            const usedCount = Number(item.product_count || 0);
            const usedBadge = usedCount > 0
                ? `<span class="badge bg-primary-subtle text-primary border border-primary-subtle">${usedCount} product${usedCount > 1 ? 's' : ''}</span>`
                : `<span class="badge bg-light text-muted border">Unused</span>`;
            const divVal = (item.default_press_divisor !== null && item.default_press_divisor !== undefined && item.default_press_divisor !== '')
                ? String(parseFloat(item.default_press_divisor))
                : '';
            const divBadge = divVal === ''
                ? '<span class="badge bg-light text-secondary border">Auto</span>'
                : (parseFloat(divVal) === 0
                    ? '<span class="badge bg-secondary-subtle text-secondary border">0 (Skip)</span>'
                    : `<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">÷ ${divVal}</span>`);

            if (isEditing) {
                return `
                    <tr class="table-warning" data-id="${item.id}">
                        <td class="text-center fw-bold text-muted">${idx + 1}</td>
                        <td>
                            <input type="text" class="form-control form-control-sm fw-bold cat-edit-name" value="${esc(item.name)}" autocomplete="off">
                            <div class="form-check mt-1">
                                <input class="form-check-input cat-edit-sync" type="checkbox" id="catSync_${item.id}" checked>
                                <label class="form-check-label small text-dark" for="catSync_${item.id}">
                                    Also update spelling &amp; LALA divisor on Products (${usedCount})
                                </label>
                            </div>
                        </td>
                        <td><input type="number" step="any" min="0" class="form-control form-control-sm text-center cat-edit-qty" value="${item.default_qty}"></td>
                        <td><input type="number" step="any" min="0.01" class="form-control form-control-sm text-center cat-edit-ppp" value="${item.default_pieces_per_palla}"></td>
                        <td><input type="number" step="any" min="0" class="form-control form-control-sm text-center cat-edit-rpp" value="${item.default_rate_per_palla}"></td>
                        <td><input type="number" step="any" min="0" class="form-control form-control-sm text-center cat-edit-sam" value="${item.default_sam_minutes}"></td>
                        <td><input type="number" step="any" min="0" class="form-control form-control-sm text-center fw-bold cat-edit-press-div" value="${esc(divVal)}" placeholder="Auto"></td>
                        <td class="text-center">${usedBadge}</td>
                        <td class="text-end">
                            <div class="btn-group btn-group-sm">
                                <button type="button" class="btn btn-success btn-cat-save" title="Save changes"><i class="bi bi-check-lg"></i> Save</button>
                                <button type="button" class="btn btn-outline-secondary btn-cat-cancel" title="Cancel"><i class="bi bi-x-lg"></i></button>
                            </div>
                        </td>
                    </tr>
                `;
            }

            return `
                <tr data-id="${item.id}">
                    <td class="text-center text-muted fw-semibold">${idx + 1}</td>
                    <td>
                        <div class="fw-semibold text-dark">${esc(item.name)}</div>
                        <div>${ruleBadge(item.name)}</div>
                    </td>
                    <td class="text-center fw-semibold">${parseFloat(item.default_qty)}</td>
                    <td class="text-center">${parseFloat(item.default_pieces_per_palla)}</td>
                    <td class="text-center">Rs. ${parseFloat(item.default_rate_per_palla).toFixed(0)}</td>
                    <td class="text-center">${parseFloat(item.default_sam_minutes)}</td>
                    <td class="text-center">${divBadge}</td>
                    <td class="text-center">${usedBadge}</td>
                    <td class="text-end">
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-primary btn-cat-edit" title="Edit / Fix Spelling"><i class="bi bi-pencil"></i> Edit</button>
                            <button type="button" class="btn btn-outline-danger btn-cat-delete" title="Delete from List"><i class="bi bi-trash"></i></button>
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    async function postAction(action, payload) {
        const fd = new FormData();
        fd.append('action', action);
        fd.append('csrf_token', csrfToken);
        Object.entries(payload).forEach(([k, v]) => fd.append(k, v));

        const res = await fetch(ajaxUrl, { method: 'POST', body: fd });
        const data = await res.json();
        return { ok: res.ok, status: res.status, data };
    }

    if (searchEl) {
        searchEl.addEventListener('input', renderCatalogTable);
    }

    if (modalEl) {
        modalEl.addEventListener('show.bs.modal', async function() {
            editingCatalogId = null;
            if (alertEl) alertEl.classList.add('d-none');
            try {
                const res = await fetch(`${ajaxUrl}?action=list`);
                const data = await res.json();
                if (data.status === 'success' && Array.isArray(data.catalog)) {
                    catalogData = data.catalog;
                    refreshDatalistAndInputs();
                }
            } catch (e) {}
            renderCatalogTable();
        });
    }

    const btnAddNew = document.getElementById('btnCatAddNew');
    if (btnAddNew) {
        btnAddNew.addEventListener('click', async function() {
            const nameEl = document.getElementById('catNewName');
            const name = (nameEl ? nameEl.value : '').trim();
            if (!name) {
                showFeedback('Please enter an element name.', 'danger');
                return;
            }
            const { ok, data } = await postAction('create', {
                name,
                default_qty: document.getElementById('catNewQty').value || 1,
                default_pieces_per_palla: document.getElementById('catNewPpp').value || 1,
                default_rate_per_palla: document.getElementById('catNewRpp').value || 0,
                default_sam_minutes: 0,
                default_press_divisor: document.getElementById('catNewPressDiv').value.trim(),
            });
            if (ok && data.status === 'success') {
                catalogData = data.catalog;
                if (nameEl) nameEl.value = '';
                const divEl = document.getElementById('catNewPressDiv');
                if (divEl) divEl.value = '';
                refreshDatalistAndInputs();
                renderCatalogTable();
                showFeedback(data.message, 'success');
            } else {
                showFeedback(data.message || 'Could not add element.', 'danger');
            }
        });
    }

    if (tbodyEl) {
        tbodyEl.addEventListener('click', async function(e) {
            const tr = e.target.closest('tr[data-id]');
            if (!tr) return;
            const id = Number(tr.getAttribute('data-id'));

            if (e.target.closest('.btn-cat-edit')) {
                editingCatalogId = id;
                renderCatalogTable();
                const inp = tbodyEl.querySelector(`tr[data-id="${id}"] .cat-edit-name`);
                if (inp) inp.focus();
                return;
            }

            if (e.target.closest('.btn-cat-cancel')) {
                editingCatalogId = null;
                renderCatalogTable();
                return;
            }

            if (e.target.closest('.btn-cat-save')) {
                const payload = {
                    id,
                    name: tr.querySelector('.cat-edit-name').value.trim(),
                    default_qty: tr.querySelector('.cat-edit-qty').value || 1,
                    default_pieces_per_palla: tr.querySelector('.cat-edit-ppp').value || 1,
                    default_rate_per_palla: tr.querySelector('.cat-edit-rpp').value || 0,
                    default_sam_minutes: tr.querySelector('.cat-edit-sam').value || 0,
                    default_press_divisor: tr.querySelector('.cat-edit-press-div').value.trim(),
                    sync_products: tr.querySelector('.cat-edit-sync').checked ? 1 : 0,
                };
                if (!payload.name) {
                    showFeedback('Element name cannot be empty.', 'danger');
                    return;
                }

                let resp = await postAction('update', payload);
                if (!resp.ok && resp.data && resp.data.can_merge) {
                    if (confirm(resp.data.message)) {
                        payload.merge_duplicate = 1;
                        resp = await postAction('update', payload);
                    } else {
                        return;
                    }
                }

                if (resp.ok && resp.data.status === 'success') {
                    catalogData = resp.data.catalog;
                    editingCatalogId = null;
                    refreshDatalistAndInputs(resp.data.old_name, resp.data.new_name, payload.default_press_divisor, !!payload.sync_products);
                    renderCatalogTable();
                    showFeedback(resp.data.message, 'success');
                } else {
                    showFeedback(resp.data.message || 'Failed to update element.', 'danger');
                }
                return;
            }

            if (e.target.closest('.btn-cat-delete')) {
                const item = catalogData.find(c => Number(c.id) === id);
                const label = item ? item.name : 'this element';
                if (!confirm(`Delete "${label}" from the suggestions list?`)) return;

                const resp = await postAction('delete', { id });
                if (resp.ok && resp.data.status === 'success') {
                    catalogData = resp.data.catalog;
                    if (editingCatalogId === id) editingCatalogId = null;
                    refreshDatalistAndInputs();
                    renderCatalogTable();
                    showFeedback(resp.data.message, 'warning');
                } else {
                    showFeedback(resp.data.message || 'Failed to delete element.', 'danger');
                }
            }
        });
    }
});
</script>
