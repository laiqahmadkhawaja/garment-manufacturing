<!-- SHARED EDIT CUSTOMER MODAL (Opening Balance locked once ledger starts) -->
<div class="modal fade" id="editCustomerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <form method="POST" action="<?= BASE_URL ?>modules/customers/index.php">
                <input type="hidden" name="action" value="update_customer">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="customer_id" id="edit_cust_id" value="0">
                <input type="hidden" name="redirect_to" id="edit_cust_redirect" value="<?= clean($custEditRedirect ?? 'index') ?>">

                <div class="modal-header bg-light">
                    <h6 class="modal-title fw-bold text-dark">
                        <i class="bi bi-pencil-square text-primary me-1"></i> Edit Customer Details
                    </h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body p-4">
                    <div class="row g-3">
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-semibold">Customer Code *</label>
                            <input type="text" name="code" id="edit_cust_code" class="form-control form-control-sm text-uppercase fw-bold" required>
                        </div>
                        <div class="col-12 col-sm-8">
                            <label class="form-label small fw-semibold">Customer / Party Name *</label>
                            <input type="text" name="name" id="edit_cust_name" class="form-control form-control-sm fw-semibold" required>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold">Contact Person</label>
                            <input type="text" name="contact_person" id="edit_cust_contact" class="form-control form-control-sm">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold">Phone Number</label>
                            <input type="text" name="phone" id="edit_cust_phone" class="form-control form-control-sm">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold">City / Destination</label>
                            <input type="text" name="city" id="edit_cust_city" class="form-control form-control-sm">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold">
                                Opening Receivable (Rs.)
                                <span class="badge bg-secondary-subtle text-secondary border ms-1 d-none" id="custOpeningLockBadge"><i class="bi bi-lock-fill"></i> Locked</span>
                            </label>
                            <input type="number" step="0.01" name="opening_balance" id="edit_cust_opening" class="form-control form-control-sm text-end fw-bold" value="0.00">
                            <div class="form-text small d-none text-danger" id="custOpeningLockHint">Ledger started — opening balance cannot be edited.</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Outlet Address</label>
                            <input type="text" name="address" id="edit_cust_address" class="form-control form-control-sm">
                        </div>
                    </div>
                </div>

                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-bold px-4">
                        <i class="bi bi-check2-circle me-1"></i> Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const modalEl = document.getElementById('editCustomerModal');
    if (!modalEl) return;

    document.addEventListener('click', function(e) {
        const btn = e.target.closest('.btn-edit-customer');
        if (!btn) return;
        try {
            const c = JSON.parse(btn.getAttribute('data-customer') || '{}');
            document.getElementById('edit_cust_id').value = c.id || 0;
            document.getElementById('edit_cust_code').value = c.code || '';
            document.getElementById('edit_cust_name').value = c.name || '';
            document.getElementById('edit_cust_contact').value = c.contact_person || '';
            document.getElementById('edit_cust_phone').value = c.phone || '';
            document.getElementById('edit_cust_city').value = c.city || '';
            document.getElementById('edit_cust_address').value = c.address || '';

            const openInp = document.getElementById('edit_cust_opening');
            const lockBadge = document.getElementById('custOpeningLockBadge');
            const lockHint = document.getElementById('custOpeningLockHint');
            const isLocked = !!c.ledger_locked;
            if (openInp) {
                openInp.value = parseFloat(c.opening_balance || 0).toFixed(2);
                openInp.readOnly = isLocked;
                openInp.classList.toggle('bg-light', isLocked);
                openInp.classList.toggle('text-muted', isLocked);
            }
            if (lockBadge) lockBadge.classList.toggle('d-none', !isLocked);
            if (lockHint) lockHint.classList.toggle('d-none', !isLocked);

            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        } catch (err) {}
    });
});
</script>
