@props([
    'tableKey',
    'tableId',
    'buttonClass' => 'btn btn-outline-secondary btn-sm',
    'buttonText' => null,
    'icon' => 'fas fa-cog',
    'showIcon' => true,
    'title' => 'Customize Columns & Order',
])

@php
    $safeKey = \Illuminate\Support\Str::slug($tableKey, '-');
    $modalId = 'table-col-modal-' . $safeKey;
    $user = auth()->user();
    $canCustomizeLayout = $user && (
        $user->hasRole(['Owner', 'Super Admin', 'Admin', 'Administrator']) ||
        $user->can('layout-customizer.customize') ||
        $user->can('layout.customize')
    );
    $savedPrefs = $user ? (\App\Models\UserTablePreference::getResolvedForUser($user, $tableKey) ?? []) : [];
    $isModalTable = str_starts_with($tableKey, 'modal.');
    $allRoles = $canCustomizeLayout ? \Spatie\Permission\Models\Role::orderBy('name')->get() : collect();
@endphp

<div class="d-inline-block table-customizer-wrapper position-relative" 
     id="customizer-wrapper-{{ $safeKey }}"
     data-table-key="{{ $tableKey }}"
     data-table-id="{{ $tableId }}"
     data-is-modal-table="{{ $isModalTable ? '1' : '0' }}"
     data-saved-prefs='@json($savedPrefs)'>

    @if($canCustomizeLayout)
    <button type="button" 
            class="{{ $buttonClass }} btn-table-customizer-trigger" 
            @if(!$isModalTable)
            data-toggle="modal" 
            data-target="#{{ $modalId }}" 
            @endif
            tabindex="-1"
            title="{{ $title }}">
        @if($showIcon) <i class="{{ $icon }}"></i> @endif
        @if(!empty($buttonText)) <span class="ml-1">{{ $buttonText }}</span> @endif
    </button>

    @if($isModalTable)
    <div class="table-customizer-popover card shadow-lg border" 
         id="{{ $modalId }}" 
         style="display: none; position: fixed; width: 380px; max-width: 95vw; z-index: 2050; border-radius: 8px;">
        <div class="card-header bg-light py-2 px-3 d-flex justify-content-between align-items-center border-bottom">
            <span class="font-weight-bold text-dark" style="font-size: 13px;">
                <i class="fas fa-sliders-h text-primary mr-1"></i> Customize Columns & Order
            </span>
            <button type="button" class="close btn-close-customizer" aria-label="Close" style="font-size: 18px; line-height: 1;">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
        <div class="card-body p-3">
            <div class="alert alert-info py-1 px-2 small mb-2" style="font-size: 11px;">
                <i class="fas fa-info-circle mr-1"></i> 
                Tick columns to show/hide. Change <strong>Order</strong> numbers (or use arrows) to arrange left-to-right. Settings persist across all devices.
            </div>

            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="small font-weight-bold text-muted text-uppercase" style="font-size: 11px;">Available Columns</span>
                <div>
                    <button type="button" class="btn btn-xs btn-link p-0 mr-2 text-decoration-none btn-select-all" style="font-size: 11px;">Select All</button>
                    <button type="button" class="btn btn-xs btn-link p-0 text-decoration-none btn-deselect-all text-muted" style="font-size: 11px;">Deselect All</button>
                </div>
            </div>

            <div class="list-group list-group-flush border rounded col-customizer-list mb-3" style="max-height: 260px; overflow-y: auto;">
                {{-- Items populated dynamically via JavaScript based on table <th> --}}
            </div>

            <div class="role-target-box bg-light border rounded p-2 mb-2">
                <div class="d-flex flex-wrap align-items-center justify-content-between">
                    <div class="d-flex align-items-center mb-1 mb-sm-0">
                        <label class="small font-weight-bold text-dark mb-0 mr-2" style="font-size: 11px;">
                            <i class="fas fa-users-cog text-primary mr-1"></i> Apply To:
                        </label>
                        <select class="form-control form-control-sm sel-layout-target py-0" style="height: 28px; font-size: 11px; width: auto; min-width: 170px;">
                            <option value="user">My Account Only</option>
                            <optgroup label="Role Standard Layouts">
                                @foreach($allRoles as $r)
                                    <option value="role:{{ $r->id }}">All {{ $r->name }} Users</option>
                                @endforeach
                                <option value="role:all">All System Roles (Global)</option>
                            </optgroup>
                        </select>
                    </div>
                    <div class="custom-control custom-checkbox">
                        <input type="checkbox" class="custom-control-input chk-sync-role-users" id="sync-users-pop-{{ $safeKey }}" checked>
                        <label class="custom-control-label small text-muted font-weight-normal" for="sync-users-pop-{{ $safeKey }}" style="font-size: 11px;">
                            Reset user overrides
                        </label>
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-between align-items-center pt-2 border-top">
                <button type="button" class="btn btn-outline-danger btn-xs btn-reset-customizer" title="Restore default columns">
                    <i class="fas fa-undo mr-1"></i> Reset
                </button>
                <div>
                    <button type="button" class="btn btn-secondary btn-xs mr-1 btn-close-customizer">Cancel</button>
                    <button type="button" class="btn btn-primary btn-xs btn-save-customizer font-weight-bold">
                        <i class="fas fa-save mr-1"></i> Save View
                    </button>
                </div>
            </div>
        </div>
    </div>
    @else
    <div class="modal fade table-customizer-modal" id="{{ $modalId }}" tabindex="-1" role="dialog" aria-labelledby="{{ $modalId }}Label" aria-hidden="true" style="z-index: 1065;">
        <div class="modal-dialog modal-dialog-scrollable modal-dialog-centered" role="document">
            <div class="modal-content shadow border-0">
                <div class="modal-header bg-light py-2">
                    <h5 class="modal-title font-weight-bold h6 mb-0" id="{{ $modalId }}Label">
                        <i class="fas fa-sliders-h text-primary mr-1"></i> Customize Columns & Order
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body p-3">
                    <div class="alert alert-info py-2 px-3 small mb-3">
                        <i class="fas fa-info-circle mr-1"></i> 
                        Tick columns to show/hide. Change the <strong>Order</strong> numbers (or use arrows) to arrange columns left-to-right. Settings persist across all devices.
                    </div>

                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="small font-weight-bold text-muted text-uppercase">Available Columns</span>
                        <div>
                            <button type="button" class="btn btn-xs btn-link p-0 mr-2 text-decoration-none btn-select-all">Select All</button>
                            <button type="button" class="btn btn-xs btn-link p-0 text-decoration-none btn-deselect-all text-muted">Deselect All</button>
                        </div>
                    </div>

                    <div class="list-group list-group-flush border rounded col-customizer-list" style="max-height: 360px; overflow-y: auto;">
                        {{-- Items populated dynamically via JavaScript based on table <th> --}}
                    </div>
                </div>
                <div class="modal-footer bg-light py-2 d-flex flex-column">
                    <div class="role-target-box bg-white border rounded p-2 mb-2 w-100">
                        <div class="d-flex flex-wrap align-items-center justify-content-between">
                            <div class="d-flex align-items-center mb-1 mb-sm-0">
                                <label class="small font-weight-bold text-dark mb-0 mr-2" style="font-size: 12px;">
                                    <i class="fas fa-users-cog text-primary mr-1"></i> Apply Layout To:
                                </label>
                                <select class="form-control form-control-sm sel-layout-target py-0" style="height: 30px; font-size: 12px; width: auto; min-width: 190px;">
                                    <option value="user">My Account Only (Personal)</option>
                                    <optgroup label="Role Standard Layouts">
                                        @foreach($allRoles as $r)
                                            <option value="role:{{ $r->id }}">All {{ $r->name }} Users</option>
                                        @endforeach
                                        <option value="role:all">All System Roles (Global)</option>
                                    </optgroup>
                                </select>
                            </div>
                            <div class="custom-control custom-checkbox">
                                <input type="checkbox" class="custom-control-input chk-sync-role-users" id="sync-users-modal-{{ $safeKey }}" checked>
                                <label class="custom-control-label small text-muted font-weight-normal" for="sync-users-modal-{{ $safeKey }}" style="font-size: 12px;">
                                    Reset existing user overrides
                                </label>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex justify-content-between align-items-center w-100">
                        <button type="button" class="btn btn-outline-danger btn-sm btn-reset-customizer" title="Restore default columns">
                            <i class="fas fa-undo mr-1"></i> Reset to Default
                        </button>
                        <div>
                            <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-primary btn-sm btn-save-customizer">
                                <i class="fas fa-save mr-1"></i> Save View
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    @endif
    @endif
</div>

@once
@push('css')
<style>
    .col-customizer-list .list-group-item {
        transition: background-color 0.15s ease-in-out;
    }
    .col-customizer-list .list-group-item:hover {
        background-color: #f8f9fa;
    }
    .table-col-hidden {
        display: none !important;
    }
    .table-customizer-modal {
        z-index: 1065 !important;
    }
    .table-customizer-popover {
        box-shadow: 0 10px 30px rgba(0,0,0,0.25) !important;
    }
</style>
@endpush

@push('js')
<script>
(function() {
    if (window.TableCustomizerEngineInitialized) return;
    window.TableCustomizerEngineInitialized = true;

    function slugify(text) {
        return text.toString().toLowerCase().trim()
            .replace(/\s+/g, '-')
            .replace(/[^\w\-]+/g, '')
            .replace(/\-\-+/g, '-');
    }

    function initTableCustomizer(wrapper) {
        const tableKey = wrapper.getAttribute('data-table-key');
        const tableId = wrapper.getAttribute('data-table-id');
        const isPopover = wrapper.getAttribute('data-is-modal-table') === '1' || !!wrapper.closest('.modal');
        let savedPrefs = [];
        try {
            savedPrefs = JSON.parse(wrapper.getAttribute('data-saved-prefs') || '[]');
        } catch (e) {
            savedPrefs = [];
        }

        const table = document.getElementById(tableId) || document.querySelector(`table[data-customizer-id="${tableId}"]`) || wrapper.closest('.card')?.querySelector('table');
        if (!table) return;

        const thead = table.querySelector('thead');
        if (!thead) return;

        const headerRow = thead.querySelector('tr');
        if (!headerRow) return;

        const thList = Array.from(headerRow.children).filter(el => el.tagName === 'TH');
        if (thList.length === 0) return;

        // 1. Tag each original TH with a unique data-col-key and original order index
        const colDefinitions = [];
        thList.forEach((th, idx) => {
            let colKey = th.getAttribute('data-col-key');
            if (!colKey) {
                const label = th.innerText.trim();
                colKey = label ? slugify(label) : ('col-' + idx);
                // Ensure uniqueness
                if (colDefinitions.some(c => c.key === colKey)) {
                    colKey = colKey + '-' + idx;
                }
                th.setAttribute('data-col-key', colKey);
            }
            th.setAttribute('data-orig-idx', idx);

            const labelLower = th.innerText.trim().toLowerCase();
            const isActionCol = ['actions', 'action', 'select'].includes(labelLower) || th.hasAttribute('data-no-hide');
            colDefinitions.push({
                key: colKey,
                label: th.innerText.trim() || ('Column ' + (idx + 1)),
                origIndex: idx,
                canHide: !isActionCol
            });
        });

        // 2. Tag each TD in tbody and tfoot with corresponding data-col-key
        function tagBodyCells() {
            const rows = table.querySelectorAll('tbody tr, tfoot:not([data-customizer-ignore]) tr:not([data-customizer-ignore])');
            rows.forEach(tr => {
                // Skip empty-state rows or colspan summary/footer rows
                if (tr.querySelector('[colspan]')) return;

                Array.from(tr.children).forEach((td, idx) => {
                    const existingKey = td.getAttribute('data-col-key');
                    const correspondingTh = thList[idx];
                    // If td has no key or its key doesn't match any known TH column, self-heal from corresponding TH
                    if (!existingKey || !colDefinitions.some(c => c.key === existingKey)) {
                        if (correspondingTh) {
                            td.setAttribute('data-col-key', correspondingTh.getAttribute('data-col-key'));
                        }
                    }
                });
            });
        }
        tagBodyCells();

        // 3. Apply Column Preferences to DOM
        function applyPreferences(prefs) {
            if (!prefs || prefs.length === 0) {
                // Reset to original order and show all
                colDefinitions.forEach(c => {
                    const th = headerRow.querySelector(`th[data-col-key="${c.key}"]`);
                    if (th) {
                        th.classList.remove('table-col-hidden');
                        th.style.removeProperty('display');
                    }
                    table.querySelectorAll(`td[data-col-key="${c.key}"]`).forEach(td => {
                        td.classList.remove('table-col-hidden');
                        td.style.removeProperty('display');
                    });
                });

                // Sort THs back by origIndex
                const sortedThs = Array.from(headerRow.children).sort((a, b) => {
                    return parseInt(a.getAttribute('data-orig-idx') || 0) - parseInt(b.getAttribute('data-orig-idx') || 0);
                });
                sortedThs.forEach(th => headerRow.appendChild(th));

                // Sort TDs in rows back
                table.querySelectorAll('tbody tr, tfoot:not([data-customizer-ignore]) tr:not([data-customizer-ignore])').forEach(tr => {
                    if (tr.children.length === 1 && tr.children[0].hasAttribute('colspan')) {
                        tr.children[0].setAttribute('colspan', colDefinitions.length);
                        return;
                    }
                    const sortedTds = Array.from(tr.children).sort((a, b) => {
                        const keyA = a.getAttribute('data-col-key');
                        const keyB = b.getAttribute('data-col-key');
                        const defA = colDefinitions.find(c => c.key === keyA);
                        const defB = colDefinitions.find(c => c.key === keyB);
                        return (defA ? defA.origIndex : 0) - (defB ? defB.origIndex : 0);
                    });
                    sortedTds.forEach(td => tr.appendChild(td));
                });
                return;
            }

            // Create a sorted list based on prefs order
            const prefMap = new Map();
            prefs.forEach(p => prefMap.set(p.key, p));

            const orderedCols = [...colDefinitions].sort((a, b) => {
                const orderA = prefMap.has(a.key) ? prefMap.get(a.key).order : (a.origIndex + 1);
                const orderB = prefMap.has(b.key) ? prefMap.get(b.key).order : (b.origIndex + 1);
                return orderA - orderB;
            });

            tagBodyCells();

            // Reorder TH in header
            orderedCols.forEach(col => {
                const th = headerRow.querySelector(`th[data-col-key="${col.key}"]`);
                if (th) {
                    headerRow.appendChild(th);
                    const isVisible = prefMap.has(col.key) ? prefMap.get(col.key).visible : true;
                    if (isVisible) {
                        th.classList.remove('table-col-hidden');
                        th.style.removeProperty('display');
                    } else {
                        th.classList.add('table-col-hidden');
                        th.style.setProperty('display', 'none', 'important');
                    }
                }
            });

            // Reorder TDs in all rows
            let visibleCount = 0;
            orderedCols.forEach(col => {
                const isVisible = prefMap.has(col.key) ? prefMap.get(col.key).visible : true;
                if (isVisible) visibleCount++;
            });

            table.querySelectorAll('tbody tr, tfoot:not([data-customizer-ignore]) tr:not([data-customizer-ignore])').forEach(tr => {
                if (tr.children.length === 1 && tr.children[0].hasAttribute('colspan')) {
                    tr.children[0].setAttribute('colspan', visibleCount > 0 ? visibleCount : 1);
                    return;
                }
                if (tr.querySelector('[colspan]')) {
                    return;
                }

                orderedCols.forEach(col => {
                    const td = tr.querySelector(`td[data-col-key="${col.key}"]`);
                    if (td) {
                        tr.appendChild(td);
                        const isVisible = prefMap.has(col.key) ? prefMap.get(col.key).visible : true;
                        if (isVisible) {
                            td.classList.remove('table-col-hidden');
                            td.style.removeProperty('display');
                        } else {
                            td.classList.add('table-col-hidden');
                            td.style.setProperty('display', 'none', 'important');
                        }
                    }
                });
            });

            syncTfootColspans();
        }

        function syncTfootColspans() {
            const origThs = Array.from(headerRow.children).filter(el => el.tagName === 'TH').sort((a, b) => {
                return parseInt(a.getAttribute('data-orig-idx') || 0, 10) - parseInt(b.getAttribute('data-orig-idx') || 0, 10);
            });
            table.querySelectorAll('tfoot:not([data-customizer-ignore]) tr:not([data-customizer-ignore])').forEach(tr => {
                if (!tr.querySelector('[colspan]')) return;
                const cells = Array.from(tr.children);
                if (!tr.hasAttribute('data-tfoot-mapped')) {
                    let cursor = 0;
                    cells.forEach(td => {
                        const span = parseInt(td.getAttribute('colspan') || '1', 10);
                        td.setAttribute('data-orig-start', String(cursor));
                        td.setAttribute('data-orig-span', String(span));
                        cursor += span;
                    });
                    tr.setAttribute('data-tfoot-mapped', '1');
                }
                cells.forEach(td => {
                    const start = parseInt(td.getAttribute('data-orig-start') || '0', 10);
                    const span = parseInt(td.getAttribute('data-orig-span') || '1', 10);
                    let visCount = 0;
                    for (let idx = start; idx < start + span && idx < origThs.length; idx++) {
                        const th = origThs[idx];
                        if (th && !th.classList.contains('table-col-hidden') && !th.classList.contains('d-none')) {
                            visCount++;
                        }
                    }
                    if (visCount === 0 || td.classList.contains('d-none')) {
                        td.classList.add('table-col-hidden');
                        td.style.setProperty('display', 'none', 'important');
                    } else {
                        td.classList.remove('table-col-hidden');
                        td.style.removeProperty('display');
                        if (visCount > 1) {
                            td.setAttribute('colspan', String(visCount));
                        } else {
                            td.removeAttribute('colspan');
                        }
                    }
                });
            });
        }

        // Apply saved preferences immediately on page load
        if (savedPrefs && savedPrefs.length > 0) {
            applyPreferences(savedPrefs);
        } else {
            syncTfootColspans();
        }

        // Observe table body for dynamically added rows (Add Row button, barcode scan, template clones)
        const tBody = table.querySelector('tbody');
        if (tBody && window.MutationObserver) {
            let isApplying = false;
            const rowObserver = new MutationObserver(() => {
                if (isApplying) return;
                isApplying = true;
                setTimeout(() => {
                    tagBodyCells();
                    if (savedPrefs && savedPrefs.length > 0) {
                        applyPreferences(savedPrefs);
                    }
                    isApplying = false;
                }, 15);
            });
            rowObserver.observe(tBody, { childList: true });
        }

        // 4. Populate List when Customizer is opened
        const modal = wrapper.querySelector('.modal');
        const popover = wrapper.querySelector('.table-customizer-popover');
        const listContainer = wrapper.querySelector('.col-customizer-list');

        function buildModalList() {
            if (!listContainer) return;
            listContainer.innerHTML = '';
            const currentPrefsMap = new Map();
            if (savedPrefs && savedPrefs.length > 0) {
                savedPrefs.forEach(p => currentPrefsMap.set(p.key, p));
            }

            const activeSortedCols = [...colDefinitions].sort((a, b) => {
                const orderA = currentPrefsMap.has(a.key) ? currentPrefsMap.get(a.key).order : (a.origIndex + 1);
                const orderB = currentPrefsMap.has(b.key) ? currentPrefsMap.get(b.key).order : (b.origIndex + 1);
                return orderA - orderB;
            });

            activeSortedCols.forEach((col, idx) => {
                const isVisible = currentPrefsMap.has(col.key) ? currentPrefsMap.get(col.key).visible : true;
                const orderVal = currentPrefsMap.has(col.key) ? currentPrefsMap.get(col.key).order : (idx + 1);

                const item = document.createElement('div');
                item.className = 'list-group-item d-flex align-items-center justify-content-between p-2';
                item.setAttribute('data-key', col.key);

                item.innerHTML = `
                    <div class="custom-control custom-checkbox mr-2">
                        <input type="checkbox" class="custom-control-input col-toggle" id="chk-${safeKeyForId(tableKey)}-${col.key}" 
                               ${isVisible ? 'checked' : ''} ${!col.canHide ? 'disabled checked' : ''}>
                        <label class="custom-control-label font-weight-normal text-dark" for="chk-${safeKeyForId(tableKey)}-${col.key}">
                            ${col.label} ${!col.canHide ? '<span class="badge badge-light ml-1">Fixed</span>' : ''}
                        </label>
                    </div>
                    <div class="d-flex align-items-center">
                        <label class="small text-muted mb-0 mr-1">Order:</label>
                        <input type="number" class="form-control form-control-sm col-order text-center" 
                               style="width: 55px;" min="1" max="99" value="${orderVal}">
                        <div class="btn-group-vertical ml-1">
                            <button type="button" class="btn btn-xs btn-outline-secondary btn-order-up" style="padding: 1px 4px; line-height: 1;"><i class="fas fa-chevron-up"></i></button>
                            <button type="button" class="btn btn-xs btn-outline-secondary btn-order-down" style="padding: 1px 4px; line-height: 1;"><i class="fas fa-chevron-down"></i></button>
                        </div>
                    </div>
                `;
                listContainer.appendChild(item);
            });

            attachItemEvents();
        }

        function safeKeyForId(str) {
            return String(str || '').replace(/[^a-zA-Z0-9_-]/g, '-');
        }

        function attachItemEvents() {
            if (!listContainer) return;
            const items = Array.from(listContainer.querySelectorAll('.list-group-item'));
            items.forEach(item => {
                const upBtn = item.querySelector('.btn-order-up');
                const downBtn = item.querySelector('.btn-order-down');

                upBtn.onclick = function() {
                    const prev = item.previousElementSibling;
                    if (prev) {
                        listContainer.insertBefore(item, prev);
                        recalculateOrderInputs();
                    }
                };

                downBtn.onclick = function() {
                    const next = item.nextElementSibling;
                    if (next) {
                        listContainer.insertBefore(next, item);
                        recalculateOrderInputs();
                    }
                };
            });
        }

        function recalculateOrderInputs() {
            if (!listContainer) return;
            const items = listContainer.querySelectorAll('.list-group-item');
            items.forEach((item, i) => {
                const input = item.querySelector('.col-order');
                if (input) input.value = (i + 1);
            });
        }

        function closeCustomizer() {
            if (popover) {
                popover.style.display = 'none';
            }
            if (modal) {
                $(modal).modal('hide');
            }
        }

        // Popover positioning & toggle logic
        if (isPopover && popover) {
            const triggerBtn = wrapper.querySelector('.btn-table-customizer-trigger');
            if (triggerBtn) {
                triggerBtn.removeAttribute('data-toggle');
                triggerBtn.removeAttribute('data-target');

                triggerBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();

                    const isCurrentlyOpen = popover.style.display !== 'none';
                    // Hide any other open popovers
                    document.querySelectorAll('.table-customizer-popover').forEach(p => p.style.display = 'none');

                    if (!isCurrentlyOpen) {
                        buildModalList();
                        popover.style.display = 'block';

                        // Calculate fixed positioning relative to trigger button
                        const rect = triggerBtn.getBoundingClientRect();
                        const popWidth = 380;
                        let left = rect.right - popWidth;
                        if (left < 10) left = 10;
                        if (left + popWidth > window.innerWidth - 10) {
                            left = window.innerWidth - popWidth - 10;
                        }

                        let top = rect.bottom + 6;
                        const popHeight = popover.offsetHeight || 380;
                        if (top + popHeight > window.innerHeight - 10) {
                            top = Math.max(10, rect.top - popHeight - 6);
                        }

                        popover.style.top = top + 'px';
                        popover.style.left = left + 'px';
                        popover.style.right = 'auto';
                    }
                });
            }

            // Close buttons inside popover
            popover.querySelectorAll('.btn-close-customizer').forEach(btn => {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    popover.style.display = 'none';
                });
            });
        } else if (modal) {
            // On Regular Modal Show, rebuild list
            $(modal).on('show.bs.modal', function() {
                buildModalList();
            });
        }

        // Select All / Deselect All
        const btnSelectAll = wrapper.querySelector('.btn-select-all');
        const btnDeselectAll = wrapper.querySelector('.btn-deselect-all');

        if (btnSelectAll) {
            btnSelectAll.onclick = function() {
                listContainer.querySelectorAll('.col-toggle:not(:disabled)').forEach(chk => chk.checked = true);
            };
        }

        if (btnDeselectAll) {
            btnDeselectAll.onclick = function() {
                listContainer.querySelectorAll('.col-toggle:not(:disabled)').forEach(chk => chk.checked = false);
            };
        }

        // Save Preferences Button
        const btnSave = wrapper.querySelector('.btn-save-customizer');
        if (btnSave) {
            btnSave.onclick = function() {
                const items = Array.from(listContainer.querySelectorAll('.list-group-item'));
                const newPrefs = items.map(item => {
                    const key = item.getAttribute('data-key');
                    const visible = item.querySelector('.col-toggle').checked;
                    const order = parseInt(item.querySelector('.col-order').value || '1', 10);
                    return { key, order, visible };
                });

                // Apply immediately to current DOM
                savedPrefs = newPrefs;
                applyPreferences(newPrefs);
                closeCustomizer();

                // Extract Target Role Options if configured
                let targetType = 'user';
                let targetRoleId = null;
                let syncUsers = false;

                const targetSelect = (popover && popover.style.display !== 'none')
                    ? popover.querySelector('.sel-layout-target')
                    : (modal ? modal.querySelector('.sel-layout-target') : wrapper.querySelector('.sel-layout-target'));

                if (targetSelect) {
                    const selVal = targetSelect.value || 'user';
                    if (selVal.startsWith('role:')) {
                        const parts = selVal.split(':');
                        if (parts[1] === 'all') {
                            targetType = 'all_roles';
                        } else {
                            targetType = 'role';
                            targetRoleId = parseInt(parts[1], 10);
                        }
                    }
                }

                const syncCheckbox = (popover && popover.style.display !== 'none')
                    ? popover.querySelector('.chk-sync-role-users')
                    : (modal ? modal.querySelector('.chk-sync-role-users') : wrapper.querySelector('.chk-sync-role-users'));
                if (syncCheckbox && syncCheckbox.checked) {
                    syncUsers = true;
                }

                // Save to database asynchronously
                btnSave.disabled = true;
                const originalHtml = btnSave.innerHTML;
                btnSave.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Saving...';

                fetch('{{ route('tools.table-preferences.store') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        table_key: tableKey,
                        preferences: newPrefs,
                        target_type: targetType,
                        target_role_id: targetRoleId,
                        sync_users: syncUsers
                    })
                })
                .then(r => r.json())
                .then(data => {
                    btnSave.disabled = false;
                    btnSave.innerHTML = originalHtml;
                    if (data.status === 'success') {
                        if (window.toastr) {
                            toastr.success(data.message || 'Column layout saved permanently across devices!');
                        }
                    } else if (data.message) {
                        if (window.toastr) {
                            toastr.warning(data.message);
                        } else {
                            alert(data.message);
                        }
                    }
                })
                .catch(err => {
                    console.error('Error saving table preferences:', err);
                    btnSave.disabled = false;
                    btnSave.innerHTML = originalHtml;
                });
            };
        }

        // Reset Preferences Button
        const btnReset = wrapper.querySelector('.btn-reset-customizer');
        if (btnReset) {
            btnReset.onclick = function(e) {
                if (e) e.preventDefault();
                if (!confirm('Are you sure you want to reset this table to default layout?')) return;

                const origHtml = btnReset.innerHTML;
                btnReset.disabled = true;
                btnReset.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Resetting...';

                let targetType = 'user';
                let targetRoleId = null;
                const targetSelect = (popover && popover.style.display !== 'none')
                    ? popover.querySelector('.sel-layout-target')
                    : (modal ? modal.querySelector('.sel-layout-target') : wrapper.querySelector('.sel-layout-target'));

                if (targetSelect) {
                    const selVal = targetSelect.value || 'user';
                    if (selVal.startsWith('role:')) {
                        const parts = selVal.split(':');
                        if (parts[1] === 'all') {
                            targetType = 'all_roles';
                        } else {
                            targetType = 'role';
                            targetRoleId = parseInt(parts[1], 10);
                        }
                    }
                }

                savedPrefs = [];
                wrapper.setAttribute('data-saved-prefs', '[]');
                applyPreferences([]);
                closeCustomizer();

                fetch('{{ route('tools.table-preferences.reset') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        table_key: tableKey,
                        target_type: targetType,
                        target_role_id: targetRoleId
                    })
                })
                .then(r => r.json().catch(() => null).then(data => ({ ok: r.ok, data })))
                .then(({ ok, data }) => {
                    if (!ok) {
                        throw new Error((data && data.message) || 'Failed to reset table columns.');
                    }
                    if (window.toastr) {
                        toastr.info('Table columns reset to default.');
                    }
                    setTimeout(() => {
                        window.location.reload();
                    }, 200);
                })
                .catch(err => {
                    console.error('Error resetting table preferences:', err);
                    btnReset.disabled = false;
                    btnReset.innerHTML = origHtml;
                    if (window.toastr) {
                        toastr.error('Could not reset table columns. Please try again.');
                    } else {
                        alert('Could not reset table columns. Please try again.');
                    }
                });
            };
        }

        window.TableCustomizers = window.TableCustomizers || {};
        window.TableCustomizers[tableId] = {
            apply: function() {
                tagBodyCells();
                if (savedPrefs && savedPrefs.length > 0) {
                    applyPreferences(savedPrefs);
                }
            },
            reset: function() {
                applyPreferences([]);
            }
        };
    }

    // Dismiss popovers on click outside
    document.addEventListener('mousedown', function(e) {
        if (!e.target.closest('.table-customizer-popover') && !e.target.closest('.btn-table-customizer-trigger')) {
            document.querySelectorAll('.table-customizer-popover').forEach(p => p.style.display = 'none');
        }
    });

    window.applyTablePreferences = function(tableId) {
        if (window.TableCustomizers && window.TableCustomizers[tableId]) {
            window.TableCustomizers[tableId].apply();
        }
    };

    function initAllTableCustomizers() {
        document.querySelectorAll('.table-customizer-wrapper').forEach(wrapper => {
            initTableCustomizer(wrapper);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAllTableCustomizers);
    } else {
        initAllTableCustomizers();
    }
})();
</script>
@endpush
@endonce
