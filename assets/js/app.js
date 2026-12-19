/**
 * Garment Manufacturing ERP - Core Frontend Scripts (Native Vanilla JS)
 */

document.addEventListener('DOMContentLoaded', function() {
    // Mobile sidebar toggle
    const sidebar = document.querySelector('.app-sidebar');
    const backdrop = document.getElementById('sidebarBackdrop');
    const toggles = document.querySelectorAll('#sidebarToggle, #sidebarMobileClose');

    toggles.forEach(btn => {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            if (sidebar) sidebar.classList.toggle('show');
            if (backdrop) backdrop.classList.toggle('d-none');
        });
    });

    if (backdrop) {
        backdrop.addEventListener('click', function() {
            if (sidebar) sidebar.classList.remove('show');
            this.classList.add('d-none');
        });
    }

    // Auto-dismiss alerts after 5 seconds
    setTimeout(function() {
        document.querySelectorAll('.alert-dismissible').forEach(alert => {
            alert.style.transition = 'opacity 0.5s ease';
            alert.style.opacity = '0';
            setTimeout(() => alert.remove(), 500);
        });
    }, 5000);

    // Number formatting helper
    window.formatMoney = function(amount) {
        return 'Rs. ' + parseFloat(amount || 0).toLocaleString('en-PK', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    };

    // Print helper
    document.querySelectorAll('.btn-print-trigger').forEach(btn => {
        btn.addEventListener('click', () => window.print());
    });

    // Hash-based Tab Switching
    function activateTabFromHash() {
        const hash = window.location.hash;
        if (hash) {
            const cleanHash = hash.replace('#', '');
            const targetButton = document.querySelector(`[data-bs-target="#${cleanHash}Tab"]`) || 
                                 document.querySelector(`[data-bs-target="#${cleanHash}"]`) ||
                                 document.querySelector(`[href="#${cleanHash}"]`);
            if (targetButton && window.bootstrap && bootstrap.Tab) {
                bootstrap.Tab.getOrCreateInstance(targetButton).show();
            }
        }
    }
    activateTabFromHash();
    window.addEventListener('hashchange', activateTabFromHash);

    // Initialize System-Wide Searchable Select Boxes (Lots & Key Entities)
    initSearchableSelects();

    // Initialize System-Wide DataTables (Search, Sort, Pagination)
    initDataTables();

    // Initialize System-Wide Two-Way Synchronization between Payment Method and Accounts
    initPaymentAccountSync();

    // Hook to dynamically initialize modals when opened
    document.addEventListener('shown.bs.modal', function(e) {
        if (e.target) initPaymentAccountSync(e.target);
    });
});

/**
 * Universal Searchable Select Component for Lots, Workers/Operators, Operations & Dropdowns across the system
 */
function initSearchableSelects(container = document) {
    const selectors = [
        // Lots
        'select[name="lot_id"]',
        'select#pe_lot_id',
        'select#return_lot_id',
        'select.lot-select',
        'select.searchable-lot',

        // Workers & Operators
        'select[name="worker_id"]',
        'select[name="operator_id"]',
        'select[name="night_operator_id"]',
        'select[name="day_worker_id"]',
        'select[name="night_worker_id"]',
        'select[name="cutting_worker_id"]',
        'select#pe_worker_id',
        'select#cut_worker_id',
        'select#op_single_day_worker',
        'select#op_double_day_worker',
        'select#op_double_night_worker',
        'select#workerSelect',
        'select.worker-select',
        'select.operator-select',

        // Operations & Stages
        'select[name="operation_id"]',
        'select#pe_operation_id',
        'select.operation-select',

        // Explicit opt-in
        'select.searchable-select',
        'select[data-searchable="true"]'
    ].join(', ');

    const selects = container.querySelectorAll(selectors);

    selects.forEach(select => {
        // Skip already initialized, explicitly opted-out, or static config selects
        if (select.dataset.searchableInit === 'true' || select.dataset.searchable === 'false') {
            return;
        }
        if (select.name === 'worker_type' || select.id === 'wrk_type') {
            return;
        }
        select.dataset.searchableInit = 'true';

        // Detect Entity Category
        let entityType = 'generic';
        const nameOrId = ((select.name || '') + ' ' + (select.id || '') + ' ' + (select.className || '')).toLowerCase();
        if (nameOrId.includes('lot')) {
            entityType = 'lot';
        } else if (nameOrId.includes('worker') || nameOrId.includes('operator') || nameOrId.includes('artisan') || nameOrId.includes('cutter')) {
            entityType = 'worker';
        } else if (nameOrId.includes('operation') || nameOrId.includes('stage')) {
            entityType = 'operation';
        }

        let searchPlaceholder = 'Type to filter options...';
        let emptyNoticeHtml = '<i class="bi bi-search me-1"></i> No matching options found';
        let defaultPlaceholder = '-- Select Option --';

        if (entityType === 'lot') {
            searchPlaceholder = 'Type lot # or product to filter...';
            emptyNoticeHtml = '<i class="bi bi-inbox me-1"></i> No matching lots found';
            defaultPlaceholder = '-- Select Lot --';
        } else if (entityType === 'worker') {
            searchPlaceholder = 'Type worker name, code (WRK-), or wage type...';
            emptyNoticeHtml = '<i class="bi bi-person-x me-1"></i> No matching workers/operators found';
            defaultPlaceholder = '-- Select Worker / Operator --';
        } else if (entityType === 'operation') {
            searchPlaceholder = 'Type stage name, #, or dept to filter...';
            emptyNoticeHtml = '<i class="bi bi-gear me-1"></i> No matching operations found';
            defaultPlaceholder = '-- Select Operation / Stage --';
        }

        const isSm = select.classList.contains('form-select-sm') || select.classList.contains('input-sm');
        let placeholder = select.getAttribute('placeholder') || defaultPlaceholder;
        if (select.options.length > 0 && select.options[0].value === '') {
            placeholder = select.options[0].textContent.trim();
        }

        // Create Wrapper
        const wrapper = document.createElement('div');
        wrapper.className = 'searchable-lot-wrapper position-relative';

        // Hide native select offscreen while maintaining form submit and DOM accessibility
        select.classList.add('searchable-native-hidden');

        // Create Trigger Button (avoid Bootstrap .form-select class so we don't render double chevrons)
        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'btn searchable-lot-trigger text-start d-flex justify-content-between align-items-center w-100 ' + 
                            (isSm ? 'form-select-sm ' : '');
        if (select.classList.contains('fw-bold')) trigger.classList.add('fw-bold');
        if (select.classList.contains('fw-semibold')) trigger.classList.add('fw-semibold');
        if (select.classList.contains('text-dark')) trigger.classList.add('text-dark');
        trigger.setAttribute('aria-expanded', 'false');

        const labelSpan = document.createElement('span');
        labelSpan.className = 'searchable-lot-label text-truncate me-2';
        
        const chevron = document.createElement('i');
        chevron.className = 'bi bi-chevron-down text-muted small ms-auto flex-shrink-0';
        
        trigger.appendChild(labelSpan);
        trigger.appendChild(chevron);

        // Create Dropdown Menu
        const dropdown = document.createElement('div');
        dropdown.className = 'searchable-lot-dropdown dropdown-menu p-2 shadow-lg border';
        dropdown.style.display = 'none';
        dropdown.style.position = 'absolute';
        dropdown.style.top = '100%';
        dropdown.style.left = '0';

        // Search Input Container
        const searchBox = document.createElement('div');
        searchBox.className = 'position-relative mb-2';
        searchBox.innerHTML = `
            <i class="bi bi-search position-absolute top-50 start-0 translate-middle-y ms-2 text-muted small" style="pointer-events: none;"></i>
            <input type="text" class="form-control form-control-sm ps-4 searchable-lot-search-input" placeholder="${searchPlaceholder}" autocomplete="off">
        `;
        const searchInput = searchBox.querySelector('input');

        // Options List
        const listContainer = document.createElement('div');
        listContainer.className = 'searchable-lot-list';

        // Empty Search Notice
        const emptyNotice = document.createElement('div');
        emptyNotice.className = 'searchable-lot-empty text-center text-muted small py-3 d-none';
        emptyNotice.innerHTML = emptyNoticeHtml;

        dropdown.appendChild(searchBox);
        dropdown.appendChild(listContainer);
        dropdown.appendChild(emptyNotice);

        // Insert into DOM
        select.parentNode.insertBefore(wrapper, select);
        wrapper.appendChild(select);
        wrapper.appendChild(trigger);
        wrapper.appendChild(dropdown);

        function updateTriggerLabel() {
            if (select.options.length > 0 && select.options[0].value === '') {
                placeholder = select.options[0].textContent.trim();
            }
            const selectedOpt = select.options[select.selectedIndex];
            if (selectedOpt && selectedOpt.value !== '') {
                labelSpan.textContent = selectedOpt.textContent.trim();
                labelSpan.classList.remove('text-muted');
                trigger.classList.add('has-value');
            } else {
                labelSpan.textContent = placeholder;
                labelSpan.classList.add('text-muted');
                trigger.classList.remove('has-value');
            }
        }

        function buildOptionsList() {
            listContainer.innerHTML = '';
            const opts = Array.from(select.options);

            opts.forEach((opt, idx) => {
                const item = document.createElement('div');
                item.className = 'searchable-lot-item';
                item.dataset.value = opt.value;
                item.dataset.index = idx;
                item.dataset.text = (opt.textContent || '').trim().toLowerCase();

                const isSelected = (opt.value === select.value) || (select.selectedIndex === idx && opt.value !== '');
                if (isSelected && opt.value !== '') {
                    item.classList.add('active');
                }

                const rawText = opt.textContent.trim();
                if (opt.value === '') {
                    item.innerHTML = `<span class="text-muted fst-italic">${rawText}</span>`;
                } else if (entityType === 'lot') {
                    const lotMatch = rawText.match(/^(LOT\s*#?[^—\-\(\[\s]+)(.*)$/i);
                    if (lotMatch) {
                        const lotBadge = lotMatch[1].trim();
                        const remainder = lotMatch[2].replace(/^[\s—\-]+/, '').trim();
                        item.innerHTML = `
                            <div class="d-flex align-items-center gap-2 text-truncate w-100">
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle lot-badge flex-shrink-0">${lotBadge}</span>
                                <span class="text-truncate flex-grow-1">${remainder}</span>
                            </div>
                        `;
                    } else {
                        item.innerHTML = `<span class="text-truncate">${rawText}</span>`;
                    }
                } else if (entityType === 'worker') {
                    const wrkMatch = rawText.match(/^([^\(]+?)(?:\s*\(([^)]+)\))?(.*)$/);
                    if (wrkMatch && wrkMatch[2]) {
                        const name = wrkMatch[1].trim();
                        const code = wrkMatch[2].trim();
                        const details = (wrkMatch[3] || '').trim().replace(/^[\s—\-]+/, '');
                        
                        let detailsHtml = '';
                        if (details.includes('Minute Rate')) {
                            detailsHtml = `<span class="badge bg-success-subtle text-success border small flex-shrink-0 ms-auto">${details}</span>`;
                        } else if (details.includes('Piece Rate')) {
                            detailsHtml = `<span class="badge bg-primary-subtle text-primary border small flex-shrink-0 ms-auto">${details}</span>`;
                        } else if (details) {
                            detailsHtml = `<span class="small text-muted flex-shrink-0 ms-auto">${details}</span>`;
                        }

                        item.innerHTML = `
                            <div class="d-flex align-items-center gap-2 text-truncate w-100">
                                <span class="badge bg-light text-dark border small flex-shrink-0 worker-code-badge font-monospace">${code}</span>
                                <span class="fw-semibold text-truncate flex-grow-1">${name}</span>
                                ${detailsHtml}
                            </div>
                        `;
                    } else {
                        item.innerHTML = `<span class="text-truncate">${rawText}</span>`;
                    }
                } else if (entityType === 'operation') {
                    const opMatch = rawText.match(/^(\s*↳?\s*\d+\.?)\s*(.*)$/);
                    if (opMatch) {
                        const seq = opMatch[1].trim();
                        const remainder = opMatch[2].trim();
                        item.innerHTML = `
                            <div class="d-flex align-items-center gap-2 text-truncate w-100">
                                <span class="badge bg-primary-subtle text-primary border small flex-shrink-0 op-seq-badge font-monospace">${seq}</span>
                                <span class="text-truncate flex-grow-1">${remainder}</span>
                            </div>
                        `;
                    } else {
                        item.innerHTML = `<span class="text-truncate">${rawText}</span>`;
                    }
                } else {
                    item.innerHTML = `<span class="text-truncate">${rawText}</span>`;
                }

                item.addEventListener('click', function(e) {
                    e.stopPropagation();
                    chooseOption(opt.value);
                });

                listContainer.appendChild(item);
            });

            updateTriggerLabel();
        }

        function chooseOption(val) {
            select.value = val;
            updateTriggerLabel();

            listContainer.querySelectorAll('.searchable-lot-item').forEach(it => {
                it.classList.toggle('active', it.dataset.value === String(val));
            });

            closeDropdown();
            trigger.classList.remove('is-invalid');

            // Dispatch events to trigger any attached listeners
            select.dispatchEvent(new Event('input', { bubbles: true }));
            select.dispatchEvent(new Event('change', { bubbles: true }));

            // Support inline onchange
            if (typeof select.onchange === 'function') {
                select.onchange.call(select, new Event('change'));
            }
        }

        function openDropdown() {
            if (select.disabled) return;

            document.querySelectorAll('.searchable-lot-dropdown').forEach(d => {
                if (d !== dropdown) d.style.display = 'none';
            });
            document.querySelectorAll('.searchable-lot-trigger').forEach(t => {
                if (t !== trigger) {
                    t.classList.remove('show');
                    t.setAttribute('aria-expanded', 'false');
                }
            });
            document.querySelectorAll('.searchable-lot-wrapper').forEach(w => {
                if (w !== wrapper) {
                    w.classList.remove('show');
                    w.style.zIndex = '';
                }
            });

            wrapper.classList.add('show');
            wrapper.style.zIndex = '99999';

            const parentCard = wrapper.closest('.card, .card-modern, .card-modern-body');
            if (parentCard) {
                parentCard.style.overflow = 'visible';
                parentCard.style.zIndex = '9999';
            }
            const parentRow = wrapper.closest('.row');
            if (parentRow) {
                parentRow.style.zIndex = '9999';
            }

            dropdown.style.display = 'block';
            dropdown.style.zIndex = '100000';
            trigger.classList.add('show');
            trigger.setAttribute('aria-expanded', 'true');

            // Prevent dropdown from overflowing right edge of viewport
            dropdown.style.left = '0';
            dropdown.style.right = 'auto';
            const rect = dropdown.getBoundingClientRect();
            if (rect.right > window.innerWidth - 10) {
                dropdown.style.left = 'auto';
                dropdown.style.right = '0';
            }

            searchInput.value = '';
            filterItems('');
            setTimeout(() => searchInput.focus(), 60);

            updateTriggerLabel();
            const activeItem = listContainer.querySelector('.searchable-lot-item.active');
            if (activeItem) {
                activeItem.scrollIntoView({ block: 'nearest' });
            }
        }

        function closeDropdown() {
            dropdown.style.display = 'none';
            trigger.classList.remove('show');
            trigger.setAttribute('aria-expanded', 'false');
            wrapper.classList.remove('show');
            wrapper.style.zIndex = '';

            const parentCard = wrapper.closest('.card, .card-modern, .card-modern-body');
            if (parentCard) {
                parentCard.style.zIndex = '';
            }
            const parentRow = wrapper.closest('.row');
            if (parentRow) {
                parentRow.style.zIndex = '';
            }
        }

        function filterItems(query) {
            const q = query.trim().toLowerCase();
            const items = listContainer.querySelectorAll('.searchable-lot-item');
            let visibleCount = 0;

            items.forEach(it => {
                const text = it.dataset.text || '';
                const matches = (q === '') || text.includes(q);
                if (matches) {
                    it.style.display = 'flex';
                    visibleCount++;
                } else {
                    it.style.display = 'none';
                }
                it.classList.remove('highlighted');
            });

            if (visibleCount === 0) {
                emptyNotice.classList.remove('d-none');
            } else {
                emptyNotice.classList.add('d-none');
            }
        }

        trigger.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            if (dropdown.style.display === 'block') {
                closeDropdown();
            } else {
                openDropdown();
            }
        });

        searchInput.addEventListener('input', function() {
            filterItems(this.value);
        });

        // Keyboard navigation inside search input
        searchInput.addEventListener('keydown', function(e) {
            const visibleItems = Array.from(listContainer.querySelectorAll('.searchable-lot-item')).filter(it => it.style.display !== 'none');
            const highlighted = listContainer.querySelector('.searchable-lot-item.highlighted');
            let currentIndex = highlighted ? visibleItems.indexOf(highlighted) : -1;

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (visibleItems.length > 0) {
                    if (highlighted) highlighted.classList.remove('highlighted');
                    currentIndex = (currentIndex + 1) % visibleItems.length;
                    visibleItems[currentIndex].classList.add('highlighted');
                    visibleItems[currentIndex].scrollIntoView({ block: 'nearest' });
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (visibleItems.length > 0) {
                    if (highlighted) highlighted.classList.remove('highlighted');
                    currentIndex = (currentIndex - 1 + visibleItems.length) % visibleItems.length;
                    visibleItems[currentIndex].classList.add('highlighted');
                    visibleItems[currentIndex].scrollIntoView({ block: 'nearest' });
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (highlighted) {
                    highlighted.click();
                } else if (visibleItems.length > 0) {
                    visibleItems[0].click();
                }
            } else if (e.key === 'Escape') {
                e.preventDefault();
                closeDropdown();
                trigger.focus();
            }
        });

        trigger.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown') {
                e.preventDefault();
                openDropdown();
            }
        });

        // When original select value changes programmatically
        select.addEventListener('change', function() {
            updateTriggerLabel();
            listContainer.querySelectorAll('.searchable-lot-item').forEach(it => {
                it.classList.toggle('active', it.dataset.value === String(select.value));
            });
        });

        // Form validation feedback
        select.addEventListener('invalid', function() {
            trigger.classList.add('is-invalid');
            trigger.focus();
        });

        // Dynamic mutation observer for options
        const observer = new MutationObserver(function() {
            buildOptionsList();
        });
        observer.observe(select, { childList: true });

        // Intercept property setters so programmatic changes (.value = ..., .selectedIndex = ...) automatically sync UI
        try {
            const origValueDesc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
            if (origValueDesc && origValueDesc.set) {
                Object.defineProperty(select, 'value', {
                    get: function() {
                        return origValueDesc.get.call(this);
                    },
                    set: function(newVal) {
                        origValueDesc.set.call(this, newVal);
                        updateTriggerLabel();
                        listContainer.querySelectorAll('.searchable-lot-item').forEach(it => {
                            it.classList.toggle('active', it.dataset.value === String(newVal));
                        });
                    },
                    configurable: true
                });
            }

            const origIndexDesc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'selectedIndex');
            if (origIndexDesc && origIndexDesc.set) {
                Object.defineProperty(select, 'selectedIndex', {
                    get: function() {
                        return origIndexDesc.get.call(this);
                    },
                    set: function(newIdx) {
                        origIndexDesc.set.call(this, newIdx);
                        updateTriggerLabel();
                        const currentVal = this.value;
                        listContainer.querySelectorAll('.searchable-lot-item').forEach(it => {
                            it.classList.toggle('active', it.dataset.value === String(currentVal));
                        });
                    },
                    configurable: true
                });
            }

            const origDisabledDesc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'disabled');
            if (origDisabledDesc && origDisabledDesc.set) {
                Object.defineProperty(select, 'disabled', {
                    get: function() {
                        return origDisabledDesc.get.call(this);
                    },
                    set: function(val) {
                        origDisabledDesc.set.call(this, val);
                        trigger.disabled = !!val;
                        if (val) trigger.classList.add('disabled');
                        else trigger.classList.remove('disabled');
                    },
                    configurable: true
                });
            }

            if (select.disabled) {
                trigger.disabled = true;
                trigger.classList.add('disabled');
            }

            const origFocus = select.focus;
            select.focus = function(options) {
                if (trigger) trigger.focus(options);
                else if (origFocus) origFocus.call(this, options);
            };
        } catch (e) {
            console.debug('Searchable select property descriptor hook skipped:', e);
        }

        // Initial build
        buildOptionsList();
    });

    // Global outside click handler
    if (!window._searchableLotGlobalClickBound) {
        window._searchableLotGlobalClickBound = true;
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.searchable-lot-wrapper')) {
                document.querySelectorAll('.searchable-lot-dropdown').forEach(d => d.style.display = 'none');
                document.querySelectorAll('.searchable-lot-trigger').forEach(t => {
                    t.classList.remove('show');
                    t.setAttribute('aria-expanded', 'false');
                });
                document.querySelectorAll('.searchable-lot-wrapper').forEach(w => {
                    w.classList.remove('show');
                    w.style.zIndex = '';
                });
                document.querySelectorAll('.card, .card-modern, .row').forEach(el => {
                    if (el.style.zIndex === '9999') el.style.zIndex = '';
                });
            }
        });
    }
}
window.initSearchableSelects = initSearchableSelects;

/**
 * Toast notifications
 */
function showToast(message, type = 'success') {
    const icon = type === 'success' ? 'bi-check-circle-fill text-success' : 
                 type === 'danger' ? 'bi-exclamation-triangle-fill text-danger' : 
                 type === 'warning' ? 'bi-exclamation-circle-fill text-warning' : 'bi-info-circle-fill text-primary';
                 
    let container = document.getElementById('toastContainer');
    if (!container) {
        container = document.createElement('div');
        container.id = 'toastContainer';
        container.className = 'toast-container position-fixed bottom-0 end-0 p-3';
        container.style.zIndex = '1090';
        document.body.appendChild(container);
    }

    const toastEl = document.createElement('div');
    toastEl.className = 'toast align-items-center text-bg-light border-0 shadow-lg mb-2';
    toastEl.setAttribute('role', 'alert');
    toastEl.setAttribute('aria-live', 'assertive');
    toastEl.setAttribute('aria-atomic', 'true');
    toastEl.setAttribute('data-bs-delay', '4000');
    toastEl.innerHTML = `
        <div class="d-flex">
            <div class="toast-body d-flex align-items-center gap-2">
                <i class="bi ${icon} fs-5"></i>
                <span class="fw-medium">${message}</span>
            </div>
            <button type="button" class="btn-close me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
        </div>
    `;
    container.appendChild(toastEl);
    if (window.bootstrap && bootstrap.Toast) {
        const bsToast = new bootstrap.Toast(toastEl);
        bsToast.show();
        toastEl.addEventListener('hidden.bs.toast', () => toastEl.remove());
    }
}

/**
 * Universal Two-Way Synchronization between Payment Method and Cash/Bank Accounts
 * Criteria:
 * 1. If user selects "Cash" in Payment Method: ONLY Cash accounts are shown in Accounts dropdown.
 * 2. If user selects "Bank Transfer", "Cheque", or "Online": ONLY Bank accounts are shown in Accounts dropdown.
 * 3. If user selects a Cash account first: Payment Method automatically becomes "Cash".
 * 4. If user selects a Bank account first: Payment Method automatically becomes "Bank Transfer" (or keeps "Cheque" if already set).
 */
function initPaymentAccountSync(container = document) {
    const explicitPairs = [
        ['#global_payment_method', '#global_account_id'],
        ['#m_payment_method', '#m_account_id'],
        ['#bulk_payment_method', '#bulk_account_id'],
        ['#dispPaymentMethod', '#dispAccountId'],
        ['#purPaymentMethod', '#purAccountId'],
        ['select[name="payment_method"]', 'select[name="account_id"]']
    ];

    const boundElements = new Set();

    // Check specific pairs
    explicitPairs.forEach(([mSel, aSel]) => {
        const mEls = container.querySelectorAll(mSel);
        const aEls = container.querySelectorAll(aSel);
        if (mEls.length === 1 && aEls.length === 1) {
            const mEl = mEls[0];
            const aEl = aEls[0];
            if (!boundElements.has(mEl) && !boundElements.has(aEl)) {
                bindPaymentAccountPair(mEl, aEl);
                boundElements.add(mEl);
                boundElements.add(aEl);
            }
        }
    });

    // Check forms, modals, or card blocks containing both
    const scopes = container.querySelectorAll ? container.querySelectorAll('form, .modal, .card, .card-modern') : [];
    scopes.forEach(scope => {
        const mEls = scope.querySelectorAll('select[name="payment_method"]');
        const aEls = scope.querySelectorAll('select[name="account_id"]');
        if (mEls.length === 1 && aEls.length === 1) {
            const mEl = mEls[0];
            const aEl = aEls[0];
            if (!boundElements.has(mEl) && !boundElements.has(aEl)) {
                bindPaymentAccountPair(mEl, aEl);
                boundElements.add(mEl);
                boundElements.add(aEl);
            }
        }
    });
}

function bindPaymentAccountPair(methodSelect, accountSelect) {
    if (!methodSelect || !accountSelect || methodSelect._syncBound) return;
    methodSelect._syncBound = true;
    accountSelect._syncBound = true;

    function getOptionType(opt) {
        if (!opt) return 'placeholder';
        if (opt.dataset && opt.dataset.type) return opt.dataset.type.toLowerCase();
        const val = String(opt.value || '').trim();
        const txt = (opt.textContent || '').toLowerCase();
        if (txt.includes('cash') || txt.includes('drawer') || txt.includes('petty') || txt.includes('روکڑ') || txt.includes('کیش') || txt.includes('register')) {
            return 'cash';
        }
        if (val === '' || val === '0') {
            if (txt.includes('direct') || txt.includes('drawer') || txt.includes('cash')) return 'cash';
            return 'placeholder';
        }
        return 'bank';
    }

    function getMethodType(val) {
        const str = String(val || '').toLowerCase();
        if (str.includes('cash') || str.includes('نقد') || str.includes('کیش')) {
            return 'cash';
        }
        if (str.includes('bank') || str.includes('بینک') || str.includes('transfer') || str.includes('online') || str.includes('cheque') || str.includes('چیک') || str.includes('mobile') || str.includes('draft') || str.includes('jazz') || str.includes('easy')) {
            return 'bank';
        }
        return 'cash';
    }

    // Cache original options from accountSelect
    const cachedOptions = Array.from(accountSelect.options).map(opt => ({
        value: opt.value,
        text: opt.textContent,
        type: getOptionType(opt),
        disabled: opt.disabled,
        selected: opt.selected
    }));

    let isUpdating = false;

    function filterAccountDropdown(targetType, preserveCurrent = true) {
        const currentVal = accountSelect.value;
        accountSelect.innerHTML = '';

        let foundCurrent = false;
        let firstTypeMatch = null;

        cachedOptions.forEach(optData => {
            if (optData.type === 'placeholder' || optData.type === targetType) {
                const opt = document.createElement('option');
                opt.value = optData.value;
                opt.textContent = optData.text;
                opt.dataset.type = optData.type;
                opt.disabled = optData.disabled;

                if (preserveCurrent && optData.value === currentVal) {
                    opt.selected = true;
                    foundCurrent = true;
                }
                if (!firstTypeMatch && optData.type === targetType && (optData.value !== '' || optData.type === 'cash')) {
                    firstTypeMatch = opt;
                }
                accountSelect.appendChild(opt);
            }
        });

        if (!foundCurrent && firstTypeMatch) {
            firstTypeMatch.selected = true;
        }
    }

    // Event 1: Payment Method changed by user
    methodSelect.addEventListener('change', function() {
        if (isUpdating) return;
        isUpdating = true;
        try {
            const mType = getMethodType(this.value);
            filterAccountDropdown(mType, false);
        } finally {
            isUpdating = false;
        }
    });

    // Event 2: Account changed by user
    accountSelect.addEventListener('change', function() {
        if (isUpdating) return;
        isUpdating = true;
        try {
            const selectedOpt = this.selectedOptions[0];
            const accType = getOptionType(selectedOpt);

            if (accType === 'cash') {
                for (let i = 0; i < methodSelect.options.length; i++) {
                    if (getMethodType(methodSelect.options[i].value) === 'cash') {
                        methodSelect.selectedIndex = i;
                        break;
                    }
                }
                filterAccountDropdown('cash', true);
            } else if (accType === 'bank') {
                const curM = String(methodSelect.value || '').toLowerCase();
                // Keep Cheque if already Cheque
                if (!curM.includes('cheque') && !curM.includes('چیک')) {
                    for (let i = 0; i < methodSelect.options.length; i++) {
                        const val = methodSelect.options[i].value.toLowerCase();
                        if (val.includes('bank transfer') || val.includes('bank') || val.includes('online')) {
                            methodSelect.selectedIndex = i;
                            break;
                        }
                    }
                }
                filterAccountDropdown('bank', true);
            }
        } finally {
            isUpdating = false;
        }
    });

    // Initial Sync
    const currentOpt = accountSelect.selectedOptions[0];
    const initialAccType = getOptionType(currentOpt);
    if (accountSelect.value && (initialAccType === 'cash' || initialAccType === 'bank')) {
        accountSelect.dispatchEvent(new Event('change'));
    } else {
        const initialMType = getMethodType(methodSelect.value);
        filterAccountDropdown(initialMType, true);
    }
}

/**
 * Universal Native DataTable Engine (Zero-dependency, DOM-safe for editable tables & AJAX tables)
 */
function initDataTables(container = document) {
    const tables = container.querySelectorAll('table');
    tables.forEach(table => setupSingleDataTable(table));
}
window.initDataTables = initDataTables;

window.refreshDataTable = function(target) {
    const table = typeof target === 'string' ? document.querySelector(target) : target;
    if (!table) return;
    if (table._dtState && typeof table._dtState.render === 'function') {
        table._dtState.render();
    } else {
        setupSingleDataTable(table);
    }
};

function setupSingleDataTable(table) {
    if (!table || table.dataset.dtInitialized === '1') return;

    // Exclusions: explicit opt-out, print/sheet tables, inside modals (unless opted in)
    if (table.classList.contains('no-datatable') ||
        table.classList.contains('sheet-table') ||
        table.dataset.datatable === 'false') {
        return;
    }
    if (table.closest('.modal') && table.dataset.datatable !== 'true') return;
    if (table.closest('.print-sheet') && table.dataset.datatable !== 'true') return;

    const thead = table.querySelector('thead');
    const tbody = table.querySelector('tbody');
    if (!thead || !tbody) return;

    const headerRows = thead.querySelectorAll('tr');
    if (!headerRows.length) return;
    const headerRow = headerRows[headerRows.length - 1];
    const ths = Array.from(headerRow.querySelectorAll('th'));
    if (ths.length < 3 && table.dataset.datatable !== 'true') return;

    // Skip complex multi-colspan headers unless explicitly opted in
    if (table.dataset.datatable !== 'true' && ths.some(th => (parseInt(th.getAttribute('colspan') || '1', 10) > 1))) {
        return;
    }

    table.dataset.dtInitialized = '1';

    const hasEditableControls = !!tbody.querySelector('input:not([type="hidden"]), select, textarea') ||
        table.id === 'opLotTable' || table.id === 'lotOpTable' || table.id === 'generalWorkTable';
    const defaultLen = table.dataset.dtPageLength || (hasEditableControls ? 'all' : '25');

    const state = {
        search: '',
        page: 1,
        pageLength: defaultLen === 'all' ? 'all' : (parseInt(defaultLen, 10) || 25),
        sortCol: -1,
        sortDir: 'asc',
        internalMutating: false
    };

    // Build Top Toolbar
    const toolbar = document.createElement('div');
    toolbar.className = 'dt-toolbar no-print';
    toolbar.innerHTML = `
        <div class="dt-length">
            <span>Show</span>
            <select class="form-select form-select-sm dt-len-select" aria-label="Entries per page">
                <option value="10">10</option>
                <option value="25">25</option>
                <option value="50">50</option>
                <option value="100">100</option>
                <option value="all">All</option>
            </select>
            <span>entries</span>
        </div>
        <div class="dt-search">
            <label class="mb-0 text-muted fw-semibold">Search:</label>
            <input type="search" class="form-control form-control-sm dt-search-input" placeholder="Search table...">
        </div>
    `;

    const lenSelect = toolbar.querySelector('.dt-len-select');
    const searchInput = toolbar.querySelector('.dt-search-input');
    lenSelect.value = String(state.pageLength);

    // Build Bottom Footer
    const footer = document.createElement('div');
    footer.className = 'dt-footer no-print';
    footer.innerHTML = `
        <div class="dt-info"></div>
        <nav aria-label="Table pagination"><ul class="pagination pagination-sm"></ul></nav>
    `;
    const infoEl = footer.querySelector('.dt-info');
    const pagEl = footer.querySelector('.pagination');

    // Insert toolbar & footer around .table-responsive if present, else around table
    const hostEl = table.closest('.table-responsive') || table;
    if (hostEl.parentNode) {
        hostEl.parentNode.insertBefore(toolbar, hostEl);
        if (hostEl.nextSibling) {
            hostEl.parentNode.insertBefore(footer, hostEl.nextSibling);
        } else {
            hostEl.parentNode.appendChild(footer);
        }
    }

    // Helper: extract cell text/value for sorting & searching
    function getCellValue(td) {
        if (!td) return '';
        const dataSort = td.getAttribute('data-sort');
        if (dataSort !== null) return dataSort.trim();

        const inp = td.querySelector('input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"])');
        if (inp) return String(inp.value || '').trim();

        const sel = td.querySelector('select');
        if (sel) {
            const opt = sel.options[sel.selectedIndex];
            return opt ? opt.text.trim() : String(sel.value || '').trim();
        }
        return (td.innerText || td.textContent || '').trim();
    }

    function getRowSearchText(tr) {
        let txt = (tr.innerText || tr.textContent || '').toLowerCase();
        tr.querySelectorAll('input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"])').forEach(inp => {
            if (inp.value) txt += ' ' + String(inp.value).toLowerCase();
        });
        tr.querySelectorAll('select').forEach(sel => {
            const opt = sel.options[sel.selectedIndex];
            if (opt && opt.text) txt += ' ' + opt.text.toLowerCase();
        });
        return txt;
    }

    function parseSortable(val) {
        const cleaned = String(val || '')
            .replace(/Rs\.?/gi, '')
            .replace(/,/g, '')
            .replace(/\/pc/gi, '')
            .replace(/\bpcs?\b/gi, '')
            .replace(/%/g, '')
            .trim();
        if (cleaned !== '' && /^-?\d+(\.\d+)?$/.test(cleaned)) {
            return { isNum: true, num: parseFloat(cleaned), str: val };
        }
        return { isNum: false, num: 0, str: String(val || '') };
    }

    function getDataRows() {
        return Array.from(tbody.querySelectorAll(':scope > tr'));
    }

    function isPlaceholderRow(tr) {
        const tds = tr.querySelectorAll(':scope > td');
        return tds.length === 1 && parseInt(tds[0].getAttribute('colspan') || '1', 10) > 1;
    }

    // Configure sortable headers
    ths.forEach((th, colIdx) => {
        const title = (th.innerText || th.textContent || '').trim();
        const lower = title.toLowerCase();
        const hasCheckbox = !!th.querySelector('input[type="checkbox"]');
        if (th.dataset.dtSortable === 'false' || !title || hasCheckbox || lower === 'action' || lower === 'actions') {
            return;
        }
        th.classList.add('dt-sortable');
        const ind = document.createElement('span');
        ind.className = 'dt-sort-ind';
        ind.textContent = '⇅';
        th.appendChild(ind);

        th.addEventListener('click', function() {
            if (state.sortCol === colIdx) {
                state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc';
            } else {
                state.sortCol = colIdx;
                state.sortDir = 'asc';
            }
            ths.forEach(h => {
                h.classList.remove('dt-sort-asc', 'dt-sort-desc');
                const iEl = h.querySelector('.dt-sort-ind');
                if (iEl) iEl.textContent = '⇅';
            });
            th.classList.add(state.sortDir === 'asc' ? 'dt-sort-asc' : 'dt-sort-desc');
            ind.textContent = state.sortDir === 'asc' ? '▲' : '▼';

            sortRows();
            state.page = 1;
            render();
        });
    });

    function sortRows() {
        if (state.sortCol < 0) return;
        const rows = getDataRows();
        if (rows.length <= 1 || (rows.length === 1 && isPlaceholderRow(rows[0]))) return;

        const normalRows = rows.filter(r => !isPlaceholderRow(r));
        const placeholderRows = rows.filter(r => isPlaceholderRow(r));

        normalRows.sort((a, b) => {
            const valA = getCellValue(a.children[state.sortCol]);
            const valB = getCellValue(b.children[state.sortCol]);
            const pA = parseSortable(valA);
            const pB = parseSortable(valB);

            let cmp = 0;
            if (pA.isNum && pB.isNum) {
                cmp = pA.num - pB.num;
            } else {
                cmp = pA.str.localeCompare(pB.str, undefined, { numeric: true, sensitivity: 'base' });
            }
            return state.sortDir === 'asc' ? cmp : -cmp;
        });

        state.internalMutating = true;
        try {
            const frag = document.createDocumentFragment();
            normalRows.forEach(r => frag.appendChild(r));
            placeholderRows.forEach(r => frag.appendChild(r));
            tbody.appendChild(frag);
        } finally {
            state.internalMutating = false;
        }
    }

    function render() {
        const allRows = getDataRows();
        const isOnlyPlaceholder = allRows.length === 0 || (allRows.length === 1 && isPlaceholderRow(allRows[0]));

        if (isOnlyPlaceholder) {
            allRows.forEach(r => r.classList.remove('dt-hidden-search', 'dt-hidden-page'));
            infoEl.textContent = 'Showing 0 entries';
            pagEl.innerHTML = '';
            return;
        }

        const q = state.search.trim().toLowerCase();
        const dataRows = allRows.filter(r => !isPlaceholderRow(r));
        const matchedRows = [];

        dataRows.forEach(r => {
            if (!q || getRowSearchText(r).includes(q)) {
                r.classList.remove('dt-hidden-search');
                matchedRows.push(r);
            } else {
                r.classList.add('dt-hidden-search');
                r.classList.remove('dt-hidden-page');
            }
        });

        const totalMatched = matchedRows.length;
        const totalAll = dataRows.length;
        const perPage = state.pageLength === 'all' ? (totalMatched || 1) : state.pageLength;
        const totalPages = Math.max(1, Math.ceil(totalMatched / perPage));
        if (state.page > totalPages) state.page = totalPages;
        if (state.page < 1) state.page = 1;

        const startIdx = (state.page - 1) * perPage;
        const endIdx = state.pageLength === 'all' ? totalMatched : Math.min(startIdx + perPage, totalMatched);

        matchedRows.forEach((r, idx) => {
            if (state.pageLength === 'all' || (idx >= startIdx && idx < endIdx)) {
                r.classList.remove('dt-hidden-page');
            } else {
                r.classList.add('dt-hidden-page');
            }
        });

        if (totalMatched === 0) {
            infoEl.textContent = `Showing 0 to 0 of 0 entries (filtered from ${totalAll} total entries)`;
        } else {
            infoEl.textContent = `Showing ${startIdx + 1} to ${endIdx} of ${totalMatched} entries` +
                (q ? ` (filtered from ${totalAll} total entries)` : '');
        }

        renderPagination(totalPages);
    }

    function renderPagination(totalPages) {
        pagEl.innerHTML = '';
        if (totalPages <= 1 || state.pageLength === 'all') return;

        function addPageBtn(label, targetPage, disabled = false, active = false) {
            const li = document.createElement('li');
            li.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
            const a = document.createElement('a');
            a.className = 'page-link';
            a.href = '#';
            a.textContent = label;
            a.addEventListener('click', function(e) {
                e.preventDefault();
                if (!disabled && !active) {
                    state.page = targetPage;
                    render();
                }
            });
            li.appendChild(a);
            pagEl.appendChild(li);
        }

        addPageBtn('Prev', state.page - 1, state.page === 1, false);

        const maxVisible = 5;
        let startP = Math.max(1, state.page - 2);
        let endP = Math.min(totalPages, startP + maxVisible - 1);
        if (endP - startP < maxVisible - 1) {
            startP = Math.max(1, endP - maxVisible + 1);
        }

        if (startP > 1) {
            addPageBtn('1', 1, false, state.page === 1);
            if (startP > 2) {
                const dots = document.createElement('li');
                dots.className = 'page-item disabled';
                dots.innerHTML = '<span class="page-link">...</span>';
                pagEl.appendChild(dots);
            }
        }

        for (let p = startP; p <= endP; p++) {
            addPageBtn(String(p), p, false, p === state.page);
        }

        if (endP < totalPages) {
            if (endP < totalPages - 1) {
                const dots = document.createElement('li');
                dots.className = 'page-item disabled';
                dots.innerHTML = '<span class="page-link">...</span>';
                pagEl.appendChild(dots);
            }
            addPageBtn(String(totalPages), totalPages, false, state.page === totalPages);
        }

        addPageBtn('Next', state.page + 1, state.page === totalPages, false);
    }

    searchInput.addEventListener('input', function() {
        state.search = this.value;
        state.page = 1;
        render();
    });

    lenSelect.addEventListener('change', function() {
        state.pageLength = this.value === 'all' ? 'all' : (parseInt(this.value, 10) || 25);
        state.page = 1;
        render();
    });

    // Auto-refresh when tbody is dynamically updated (AJAX / JS rendering)
    let mutTimer = null;
    const observer = new MutationObserver(() => {
        if (state.internalMutating) return;
        clearTimeout(mutTimer);
        mutTimer = setTimeout(() => {
            if (state.sortCol >= 0) sortRows();
            render();
        }, 20);
    });
    observer.observe(tbody, { childList: true });

    state.render = render;
    table._dtState = state;
    render();
}
