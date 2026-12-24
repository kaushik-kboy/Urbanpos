<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>POS Terminal - UrbanPOS</title>

    <!-- Google Fonts: Inter -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- FontAwesome & Bootstrap 4 via CDN/Vendor -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@5.15.4/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css">

    <!-- UrbanPets UI 2.0 Design Tokens & Theme -->
    <link rel="stylesheet" href="{{ asset('css/urbanpets-theme.css') }}?v={{ file_exists(public_path('css/urbanpets-theme.css')) ? filemtime(public_path('css/urbanpets-theme.css')) : '1.0' }}">
    <!-- Custom POS Terminal Styles -->
    <link rel="stylesheet" href="{{ asset('css/pos-terminal.css') }}?v={{ file_exists(public_path('css/pos-terminal.css')) ? filemtime(public_path('css/pos-terminal.css')) : '1.0' }}">
</head>
<body class="pos-terminal-body">

<div class="pos-wrapper">

    <!-- Top Slim Navigation Header -->
    <header class="pos-navbar">
        <div class="d-flex align-items-center">
            <div class="pos-brand mr-4">
                <i class="fas fa-cash-register mr-2"></i>UrbanPOS <span class="badge badge-success ml-2 font-weight-normal small">Terminal</span>
            </div>
            @php
                $user = auth()->user();
                $isGlobalAdmin = ! $user || $user->branch_id === null || $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator', 'Manager']) || $user->email === 'admin@urbanpos.com';
                $firstBrKey = ($branches instanceof \Illuminate\Support\Collection) ? $branches->keys()->first() : (is_array($branches) ? (array_key_first($branches) ?? 1) : 1);
                $firstBrVal = ($branches instanceof \Illuminate\Support\Collection) ? $branches->first() : (is_array($branches) ? (reset($branches) ?: 'Branch') : 'Branch');
                $activeBrId = (! $isGlobalAdmin && $user?->branch_id)
                    ? (int) $user->branch_id
                    : (int) (session('active_branch_id') ?: ($user?->branch_id ?: ($firstBrKey ?? 1)));
                $activeBrName = $branches[$activeBrId] ?? ($user?->branch?->name ?? ($firstBrVal ?? 'Branch'));
            @endphp
            <div class="pos-meta-item d-none d-md-inline-flex align-items-center" title="Store Branch">
                <i class="fas fa-store text-info mr-1"></i>
                @if($isGlobalAdmin && count($branches) > 1)
                    <select id="posBranchSelect" class="bg-transparent border-0 text-white font-weight-bold" style="outline:none; cursor:pointer;" title="Switch Store Branch">
                        @foreach ($branches as $bId => $bName)
                            <option value="{{ $bId }}" @selected($bId == $activeBrId) class="text-dark">{{ $bName }}</option>
                        @endforeach
                    </select>
                @else
                    <span class="text-white font-weight-bold ml-1">{{ $activeBrName }}</span>
                    <select id="posBranchSelect" class="d-none" style="display: none !important;">
                        @foreach ($branches as $bId => $bName)
                            <option value="{{ $bId }}" @selected($bId == $activeBrId) class="text-dark">{{ $bName }}</option>
                        @endforeach
                    </select>
                @endif
            </div>
            <div class="pos-meta-item d-inline-flex align-items-center" title="Logged in User: {{ auth()->user()?->name }}">
                <i class="fas fa-user-check text-warning mr-1"></i>
                <span class="text-white font-weight-bold ml-1">{{ auth()->user()?->name ?? 'Cashier' }}</span>
                <input type="hidden" id="posBillerSelect" value="{{ auth()->id() }}">
            </div>
            @if(isset($activeTillSession))
                <div class="pos-meta-item">
                    <span class="badge badge-success px-2 py-1"><i class="fas fa-unlock-alt mr-1"></i> Till: Open</span>
                </div>
            @endif
        </div>

        <div class="d-flex align-items-center">
            <div id="posClock" class="pos-meta-item font-weight-bold d-none d-lg-inline-flex">
                00:00:00
            </div>
            @if($posLockEnabled)
            <button type="button" class="btn btn-warning btn-sm mr-2 font-weight-bold shadow-none" id="btnPosLockScreen" onclick="if(window.lockPosScreen) window.lockPosScreen();" title="Lock Screen (Ctrl + L)">
                <i class="fas fa-lock mr-1"></i> Lock (Ctrl+L)
            </button>
            @endif
            @if($isGlobalAdmin)
            <button type="button" class="btn btn-sm mr-2 font-weight-bold shadow-none {{ $posLockEnabled ? 'btn-outline-warning text-white' : 'btn-outline-secondary text-light' }}" id="btnAdminToggleLock" onclick="toggleAdminPosLock()" title="Admin Control: POS Lock is {{ $posLockEnabled ? 'ON' : 'OFF' }} across all terminals. Click to toggle.">
                <i class="fas fa-shield-alt mr-1"></i> Lock Feature: <span>{{ $posLockEnabled ? 'ON' : 'OFF' }}</span>
            </button>
            @endif
            <button type="button" class="btn btn-outline-light btn-sm mr-2 shadow-none" onclick="toggleFullscreen()" title="Toggle Fullscreen (F11)">
                <i class="fas fa-expand"></i>
            </button>
            <a href="{{ route('home') }}" class="btn btn-danger btn-sm font-weight-bold" title="Exit POS Counter">
                <i class="fas fa-sign-out-alt mr-1"></i> Exit Admin
            </a>
        </div>
    </header>
    @if(isset($editBill))
    <div class="pos-view-mode-banner py-2 px-3 d-flex justify-content-between align-items-center" style="background: linear-gradient(90deg, #1e293b, #0f172a); color: #38bdf8; border-bottom: 2px solid #0284c7;">
        <div>
            <i class="fas {{ (isset($isViewOnly) && $isViewOnly) ? 'fa-eye text-info' : 'fa-edit text-warning' }} mr-2"></i>
            <strong class="text-white">{{ (isset($isViewOnly) && $isViewOnly) ? 'Viewing POS Bill:' : 'Editing POS Bill:' }} #{{ $editBill->bill_number }}</strong>
            @if(isset($isViewOnly) && $isViewOnly)
                <span class="badge badge-warning text-dark ml-2"><i class="fas fa-lock mr-1"></i> Read-Only View Mode</span>
            @else
                <span class="badge badge-info text-white ml-2"><i class="fas fa-pen mr-1"></i> Edit Mode</span>
            @endif
            <span class="text-light ml-2 small d-none d-md-inline">Date: {{ $editBill->bill_date?->format('d-m-Y h:i A') }} | Branch: {{ $editBill->branch?->name }} | Customer: {{ $editBill->customer?->name }}</span>
            @if($editBill->payments && $editBill->payments->count() > 1)
                <span class="badge badge-warning text-dark ml-2 py-1 px-2 font-weight-bold" style="font-size: 0.82rem;">
                    <i class="fas fa-layer-group mr-1"></i>Split:
                    @foreach($editBill->payments as $p)
                        {{ $p->tenderType?->name ?? 'Mode' }}: ₹{{ number_format($p->amount, 2) }}{{ !$loop->last ? ' | ' : '' }}
                    @endforeach
                </span>
            @elseif($editBill->payment_type)
                <span class="badge badge-secondary ml-2 py-1 px-2 font-weight-bold" style="font-size: 0.82rem;">
                    Mode: {{ $editBill->payment_type }}
                </span>
            @endif
        </div>
        <div>
            <a href="{{ route('sales.sales-bills.receipt', $editBill->id) }}?from=pos" target="_blank" class="btn btn-warning btn-sm font-weight-bold py-1 px-3 mr-2 shadow-sm">
                <i class="fas fa-print mr-1"></i> Print Bill
            </a>
            <a href="{{ route('pos.terminal') }}" class="btn btn-primary btn-sm font-weight-bold py-1 px-3 shadow-sm">
                <i class="fas fa-plus-circle mr-1"></i> New Bill / Terminal
            </a>
        </div>
    </div>
    @endif

    <!-- Main 2-Pane Kiosk Layout -->
    <main class="pos-workspace">

        <!-- LEFT PANE: Scanner & Cart List (68%) -->
        <section class="pos-left-pane">
            
            <!-- Barcode Scanner Bar -->
            <div class="pos-scan-bar" id="posScannerContainer">
                <div class="pos-scanner-input-group d-flex align-items-center">
                    <div class="pos-scanner-field-wrapper position-relative flex-grow-1">
                        <i class="fas fa-barcode pos-scanner-icon"></i>
                        <input type="text" id="posScanInput" class="pos-scanner-input w-100" placeholder="Scan Barcode or Search Item Name / SKU / Code... (Click or Press F2 for Item List)" autocomplete="off" autofocus>
                        <span class="pos-scanner-tag"><i class="fas fa-bolt text-warning mr-1"></i>Auto Scan</span>
                    </div>
                    <button type="button" class="btn btn-primary btn-sm px-3 ml-2 font-weight-bold shadow-sm text-nowrap d-flex align-items-center" id="pos-btn-item-lookup" onclick="if(window.openPosItemSearchModal) window.openPosItemSearchModal();" title="Open Item List Popup (F2)" style="border-radius: 8px; height: 48px; font-size: 0.95rem;">
                        <i class="fas fa-search-plus mr-1"></i> Item List (F2)
                    </button>
                    <button type="button" class="btn btn-success btn-sm px-3 ml-2 font-weight-bold shadow-sm text-nowrap d-flex align-items-center" id="pos-btn-quick-item" data-toggle="modal" data-target="#posQuickItemModal" title="Quick Create New Item & Bill Immediately" style="border-radius: 8px; height: 48px; font-size: 0.95rem;">
                        <i class="fas fa-plus-circle mr-1"></i> Quick Item
                    </button>
                </div>
                <!-- Live Search Suggestions Dropdown -->
                <div id="posSearchResults" class="pos-search-results"></div>
            </div>

            <!-- Cart Table List -->
            <div class="pos-cart-container">
                <table class="pos-cart-table table table-sm table-hover mb-0">
                    <thead>
                        <tr>
                            <th class="text-center" style="width: 35px;">#</th>
                            <th class="text-center" style="width: 75px;">Code</th>
                            <th>Description</th>
                            <th class="text-center" style="width: 70px;" title="Click row cell to edit quantity">Qty</th>
                            <th class="text-right" style="width: 80px;" title="Click row cell to edit selling price">Sell</th>
                            @if($branch?->gst_billing_enabled ?? true)
                                <th class="text-right" style="width: 80px;">MRP</th>
                                <th class="text-right" style="width: 60px;">Disc %</th>
                                <th class="text-right" style="width: 80px;">Disc Amt</th>
                                <th class="text-right" style="width: 55px;">GST %</th>
                            @endif
                            <th class="text-right" style="width: 95px;">Net Amount</th>
                            <th class="text-center" style="width: 65px;"></th>
                        </tr>
                    </thead>
                    <tbody id="posCartBody">
                        <!-- Populated dynamically via JS -->
                    </tbody>
                </table>

                <!-- Empty Cart State Notice -->
                <div id="posEmptyCart" class="pos-empty-cart">
                    <i class="fas fa-shopping-basket"></i>
                    <h5 class="font-weight-bold text-dark mb-1">Cart is Empty</h5>
                    <p class="small text-muted mb-0">Use barcode scanner or search items above to begin adding products.</p>
                </div>
            </div>

            <!-- Bottom Quick Action Bar -->
            <footer class="pos-action-bar">
                <div class="d-flex align-items-center">
                    <button type="button" class="btn btn-outline-warning btn-sm mr-2 font-weight-bold shadow-sm text-dark d-none" onclick="if(window.posTriggerAction) window.posTriggerAction('tag_pet');" title="Tag Pet to Sale (F1)">
                        <i class="fas fa-paw mr-1 text-warning"></i> Pet (F1)
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-sm mr-2 font-weight-bold shadow-sm" onclick="if(window.posTriggerAction) window.posTriggerAction('new_entry');" title="Create New Record (F3)">
                        <i class="fas fa-plus mr-1"></i> New (F3)
                    </button>
                    <button type="button" class="btn btn-outline-secondary btn-sm mr-2 font-weight-bold shadow-sm" onclick="if(window.posTriggerAction) window.posTriggerAction('edit_entry');" title="Edit Record (F4)">
                        <i class="fas fa-edit mr-1"></i> Edit (F4)
                    </button>
                    <button type="button" class="btn btn-outline-success btn-sm mr-2 font-weight-bold shadow-sm" onclick="if(window.posTriggerAction) window.posTriggerAction('save_form');" title="Save Bill / Tender (F6)">
                        <i class="fas fa-save mr-1"></i> Save (F6)
                    </button>
                    <button type="button" class="btn btn-outline-info btn-sm mr-2 font-weight-bold shadow-sm" style="color: #6C3BE8; border-color: #6C3BE8;" onclick="if(window.posTriggerAction) window.posTriggerAction('view_records');" title="View Records / List (F7)">
                        <i class="fas fa-list mr-1"></i> View (F7)
                    </button>
                    <button type="button" class="btn btn-outline-warning btn-sm mr-2 font-weight-bold shadow-sm" onclick="if(window.posTriggerAction) window.posTriggerAction('print_form');" title="Print Slip (F8)">
                        <i class="fas fa-print mr-1"></i> Print (F8)
                    </button>
                    <button type="button" class="btn btn-outline-dark btn-sm mr-2 font-weight-bold shadow-sm" onclick="if(window.posTriggerAction) window.posTriggerAction('close_modal');" title="Close / Back (F10)">
                        <i class="fas fa-times mr-1"></i> Close (F10)
                    </button>
                    <div class="border-right mx-2" style="height: 24px;"></div>
                    <button type="button" id="posHoldBtn" class="btn btn-outline-secondary btn-sm mr-2 font-weight-bold shadow-sm" title="Park Current Bill (Alt+H)">
                        <i class="fas fa-pause-circle mr-1 text-warning"></i> Hold (Alt+H)
                    </button>
                    <button type="button" id="posRecallBtn" class="btn btn-outline-info btn-sm mr-2 font-weight-bold shadow-sm" title="Recall Held Bill (Alt+R)">
                        <i class="fas fa-play-circle mr-1"></i> Recall (Alt+R)
                        <span id="posHeldCountBadge" class="badge badge-warning ml-1" style="display: none;">0</span>
                    </button>
                    <button type="button" id="posClearBtn" class="btn btn-outline-danger btn-sm font-weight-bold shadow-sm" title="Reset All / Clear Terminal (F9)">
                        <i class="fas fa-undo mr-1"></i> Reset Terminal (F9)
                    </button>
                </div>
            </footer>

        </section>

        <!-- RIGHT PANE: Customer, Totals & Tender (32%) -->
        <aside class="pos-right-pane">

            <!-- Customer Details Card -->
            <div class="pos-customer-card" id="posCustomerCard">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <label class="font-weight-bold text-muted small text-uppercase mb-0">
                        <i class="fas fa-user mr-1 text-primary"></i> Customer
                        @if(isset($editBill))
                            <span class="badge badge-warning text-dark ml-1 font-weight-bold" style="font-size: 0.68rem;" title="Customer cannot be changed on edit"><i class="fas fa-lock"></i> Locked</span>
                        @endif
                    </label>
                    <div class="d-flex align-items-center" style="gap: 6px;">
                        <div class="d-flex align-items-center">
                            <label class="text-muted mr-1 font-weight-bold mb-0" style="font-size: 0.70rem; text-transform: uppercase;">Purchase Type:</label>
                            <div class="d-flex align-items-center bg-light border rounded px-2" style="height: 28px; cursor: not-allowed;" title="Purchase Type is fixed from Customer Master and cannot be changed in POS">
                                <i class="fas fa-lock text-secondary mr-1" style="font-size: 0.68rem;"></i>
                                <span id="posPurchaseTypeBadge" class="font-weight-bold text-dark" style="font-size: 0.78rem;">{{ isset($editBill) ? ($editBill->purchase_type ?? 'Local') : (isset($defaultCustomer) ? ($defaultCustomer->sales_type ?? 'Local') : 'Local') }}</span>
                            </div>
                            <select id="posPurchaseTypeSelect" class="d-none" disabled>
                                <option value="Local" @selected(isset($editBill) ? (($editBill->purchase_type ?? 'Local') === 'Local') : true)>Local</option>
                                <option value="Interstate" @selected(isset($editBill) ? (($editBill->purchase_type ?? '') === 'Interstate') : false)>Interstate</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- Customer Search Select (ALWAYS VISIBLE as in Sales Bill) -->
                <div id="posCustomerSearchWrapper" class="mb-2">
                    <select id="posCustomerSelect" class="form-control form-control-sm select2" {{ isset($editBill) ? 'disabled' : '' }}>
                        <option value="">-- Search customer by name or mobile --</option>
                        @if($defaultCustomer)
                            <option value="{{ $defaultCustomer->id }}" selected>{{ $defaultCustomer->mobile ? "{$defaultCustomer->name} ({$defaultCustomer->mobile})" : $defaultCustomer->name }}</option>
                        @endif
                    </select>
                    @if(isset($editBill))
                        <input type="hidden" id="posLockedCustomerId" value="{{ $editBill->customer_id }}">
                    @endif
                </div>

                <!-- Selected Customer Profile Card -->
                <div id="posSelectedCustomerBox" class="pos-selected-cust-box" style="{{ $defaultCustomer ? '' : 'display: none;' }}">
                    <div class="d-flex justify-content-between align-items-center">
                        <div class="pos-selected-cust-info">
                            <div class="pos-selected-cust-name font-weight-bold text-dark text-truncate" id="posSelectedCustName">
                                {{ $defaultCustomer?->name ?? 'Select Customer' }}
                            </div>
                            <div class="pos-selected-cust-mobile text-muted small mt-1" id="posSelectedCustMobile">
                                <i class="fas fa-phone-alt text-success mr-1"></i>
                                <span>{{ $defaultCustomer?->mobile ?: 'No mobile' }}</span>
                            </div>
                        </div>
                        <div class="d-flex align-items-center">
                            <button type="button" id="posEditCustomerBtn" class="btn btn-sm btn-outline-primary p-1 shadow-none" title="Edit Customer Details" style="width: 32px; height: 32px; border-radius: 6px; display: inline-flex; align-items: center; justify-content: center;">
                                <i class="fas fa-edit" style="font-size: 0.95rem;"></i>
                            </button>
                        </div>
                    </div>

                    {{-- Customer Outstanding / Ledger Pending Balance Badge --}}
                    @php
                        $defaultBal = $defaultCustomer ? $defaultCustomer->getOutstandingBalance() : ['amount' => 0.0, 'formatted' => '₹ 0.00', 'unpaid_bills_count' => 0, 'is_pending' => false];
                    @endphp
                    <div id="posCustomerOutstandingWrapper" class="mt-2 pt-2 border-top d-flex justify-content-between align-items-center" style="font-size: 0.85rem;" title="Customer Ledger Balance (Click to open in Indian Pet Company)">
                        <span class="text-muted small font-weight-bold">
                            <i class="fas fa-book-open mr-1 text-primary"></i> Ledger:
                        </span>
                        <div id="posCustomerOutstandingBadgeContainer" style="cursor: pointer;" title="Click to view Customer Ledger in Indian Pet Company">
                            @if(!empty($defaultBal['is_pending']))
                                <span class="badge badge-danger px-2 py-1 font-weight-bold shadow-sm" id="posCustomerOutstandingBadge" style="font-size: 0.82rem; border-radius: 6px;">
                                    <i class="fas fa-exclamation-circle mr-1"></i> Pending: {{ $defaultBal['formatted'] }}
                                </span>
                            @else
                                <span class="badge badge-success px-2 py-1 font-weight-bold shadow-sm" id="posCustomerOutstandingBadge" style="font-size: 0.82rem; border-radius: 6px;">
                                    <i class="fas fa-check-circle mr-1"></i> Pending: ₹ 0.00
                                </span>
                            @endif
                        </div>
                    </div>

                    <!-- Customer Delivery / Multiple Addresses Section (Hidden for shop-only billing) -->
                    <div id="posSelectedCustAddresses" class="mt-2 pt-2 border-top d-none">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="text-muted small font-weight-bold">
                                <i class="fas fa-map-marker-alt mr-1 text-danger"></i> Delivery Address:
                            </span>
                            <div class="d-flex align-items-center">
                                <a href="#" id="posCustMapLinkBtn" target="_blank" rel="noopener" class="btn btn-xs btn-outline-danger py-0 px-2 mr-1 font-weight-bold" style="display: none; font-size: 0.72rem;" title="Open in Google Maps">
                                    <i class="fas fa-map-marked-alt mr-1"></i> Map
                                </a>
                                <span id="posCustAddressBadge" class="badge badge-light border text-dark font-weight-bold" style="font-size: 0.72rem;">Home</span>
                            </div>
                        </div>
                        <select id="posCustAddressSelect" class="form-control form-control-sm" style="font-size: 0.8rem;">
                            <!-- Populated dynamically via JS -->
                        </select>
                        <div id="posCustAddressPreview" class="small text-muted mt-1 text-truncate" style="font-size: 0.75rem;"></div>
                    </div>

                    <!-- Customer Pet Details (Above Invoices & Favorites) -->
                    @php
                        $defaultPetSummary = $defaultCustomer && $defaultCustomer->pets ? $defaultCustomer->pets->map(fn($p) => $p->name ? ($p->breed?->name ? "{$p->name} ({$p->breed->name})" : ($p->petType?->name ? "{$p->name} ({$p->petType->name})" : $p->name)) : ($p->breed?->name ?? ($p->petType?->name ?? 'Pet')))->filter()->implode(', ') : '';
                    @endphp
                    <!-- Customer Pet Tagging & Details (F1 Shortcut) -->
                    @php
                        $defaultPetSummary = $defaultCustomer && $defaultCustomer->pets ? $defaultCustomer->pets->map(fn($p) => $p->name ? ($p->breed?->name ? "{$p->name} ({$p->breed->name})" : ($p->petType?->name ? "{$p->name} ({$p->petType->name})" : $p->name)) : ($p->breed?->name ?? ($p->petType?->name ?? 'Pet')))->filter()->implode(', ') : '';
                        $activePetId = isset($editBill) ? $editBill->customer_pet_id : ($defaultCustomer && $defaultCustomer->pets && $defaultCustomer->pets->count() === 1 ? $defaultCustomer->pets->first()->id : null);
                    @endphp
                    <div id="posSelectedCustPets" class="pos-selected-cust-pets mt-2 pt-2 border-top d-none">
                        <input type="hidden" id="posTaggedPetId" value="{{ $activePetId ?? '' }}">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <div class="d-flex align-items-center text-dark small font-weight-bold">
                                <i class="fas fa-paw text-warning mr-1" style="font-size: 0.95rem;"></i>
                                <span>Tag Pet for Sale:</span>
                            </div>
                            <span class="badge badge-warning text-dark font-weight-bold" style="font-size: 0.72rem; cursor: pointer;" onclick="if(window.posTagPet) window.posTagPet();" title="Press F1 to switch/tag pet">
                                Press F1
                            </span>
                        </div>

                        <!-- Active Tagged Pet Indicator -->
                        <div id="posActiveTaggedPetBox" class="p-1 mb-1 rounded bg-light border d-flex justify-content-between align-items-center" style="font-size: 0.8rem;">
                            <div class="text-truncate">
                                <span class="badge badge-success mr-1"><i class="fas fa-check"></i> Tagged</span>
                                <strong id="posActiveTaggedPetName" class="text-dark">None</strong>
                            </div>
                            <button type="button" class="btn btn-xs btn-link text-danger p-0 ml-1 font-weight-bold" id="posClearTaggedPetBtn" title="Untag Pet" style="text-decoration: none;">
                                &times; Untag
                            </button>
                        </div>

                        <!-- Quick Pet Selection Chips -->
                        <div id="posCustPetChips" class="d-flex flex-wrap gap-1 mb-1">
                            @if($defaultCustomer && $defaultCustomer->pets)
                                @foreach($defaultCustomer->pets as $pet)
                                    <button type="button" 
                                            class="btn btn-xs btn-outline-primary pos-pet-chip mr-1 mb-1 font-weight-bold {{ $activePetId == $pet->id ? 'active' : '' }}" 
                                            data-id="{{ $pet->id }}" 
                                            data-name="{{ $pet->name ?: 'Pet' }}" 
                                            data-breed="{{ $pet->breed?->name ?: ($pet->petType?->name ?: '') }}"
                                            style="border-radius: 12px; font-size: 0.75rem;">
                                        🐾 {{ $pet->name ?: 'Pet' }} {{ $pet->breed ? '('.$pet->breed->name.')' : '' }}
                                    </button>
                                @endforeach
                            @endif
                        </div>

                        <div id="posPetSelectDropdownWrapper" class="mt-1" style="display: none;">
                            <select id="posPetSelectDropdown" class="form-control form-control-sm" style="font-size: 0.8rem;">
                                <option value="">-- Select Pet to Tag (or None) --</option>
                                @if($defaultCustomer && $defaultCustomer->pets)
                                    @foreach($defaultCustomer->pets as $pet)
                                        <option value="{{ $pet->id }}" @selected($activePetId == $pet->id)>
                                            {{ $pet->name ?: 'Pet' }} {{ $pet->breed ? '('.$pet->breed->name.')' : '' }} [{{ $pet->petType?->name ?: 'Pet' }}]
                                        </option>
                                    @endforeach
                                @endif
                            </select>
                        </div>
                    </div>

                    <!-- Automobile Vehicle & Mechanic Quick Entry -->
                    <div id="posVehicleDetailsBox" class="mt-2 pt-2 border-top">
                        <div class="d-flex align-items-center text-dark small font-weight-bold mb-1">
                            <i class="fas fa-car text-primary mr-1"></i>
                            <span>Vehicle &amp; Mechanic Details</span>
                        </div>
                        <div class="row no-gutters" style="gap: 4px;">
                            <div class="col">
                                <input type="text" id="pos_vehicle_no" class="form-control form-control-sm text-uppercase" value="{{ $editBill->vehicle_no ?? '' }}" placeholder="Vehicle No (GJ-08-...)" style="font-size: 0.78rem;">
                            </div>
                            <div class="col">
                                <input type="text" id="pos_vehicle_model" class="form-control form-control-sm" value="{{ $editBill->vehicle_model ?? '' }}" placeholder="Car Model (Bolero/Swift)" style="font-size: 0.78rem;">
                            </div>
                        </div>
                        <div class="mt-1">
                            <input type="text" id="pos_mechanic_name" class="form-control form-control-sm" value="{{ $editBill->mechanic_name ?? '' }}" placeholder="Mechanic / Fitter Name (Optional)" style="font-size: 0.78rem;">
                        </div>
                    </div>
                </div>

                <!-- Customer Quick Actions: Invoices & Favorites -->
                <div id="posCustomerInvoicesSection" class="pos-cust-invoices-section mt-2" style="{{ $defaultCustomer ? '' : 'display: none;' }}">
                    <div class="row g-1">
                        <div class="col-6 pr-1">
                            <button type="button" id="posViewCustomerInvoicesBtn" class="pos-total-invoices-btn w-100 d-flex justify-content-between align-items-center py-1 px-2" title="Click to view customer invoices">
                                <div class="d-flex align-items-center">
                                    <i class="fas fa-file-invoice text-info mr-1" style="font-size: 0.95rem;"></i>
                                    <span class="font-weight-600 text-dark small">Invoices</span>
                                </div>
                                <span class="badge badge-light border font-weight-bold text-dark px-1" id="posCustomerTotalInvoicesCount">0</span>
                            </button>
                        </div>
                        <div class="col-6 pl-1">
                            <button type="button" id="posViewCustomerFavoritesBtn" class="pos-total-invoices-btn w-100 d-flex justify-content-between align-items-center py-1 px-2 border-warning" title="Click to view favorite purchased products">
                                <div class="d-flex align-items-center">
                                    <i class="fas fa-star text-warning mr-1" style="font-size: 0.95rem;"></i>
                                    <span class="font-weight-600 text-dark small">Favorites</span>
                                </div>
                                <span class="badge badge-warning text-dark font-weight-bold px-1" id="posCustomerFavoritesCount">⭐ Top</span>
                            </button>
                        </div>
                    </div>
                </div>

                <div id="posLoyaltyBadge" class="badge badge-light border px-2 py-1 mt-2 text-dark font-weight-bold w-100 text-left" style="display: none;">
                    <i class="fas fa-coins text-warning mr-1"></i> Loyalty: 0 pts
                </div>
            </div>

            <!-- Financial Summary Box -->
            <div class="pos-summary-card">
                <div class="pos-summary-line">
                    <span>Total Quantity</span>
                    <span id="posItemsCountBadge" class="font-weight-bold text-dark">0 units</span>
                </div>
                <div class="pos-summary-line">
                    <span>Subtotal</span>
                    <span id="posSubtotal" class="font-weight-bold text-dark">₹ 0.00</span>
                </div>
                <div class="pos-summary-line">
                    <span>Item Discount</span>
                    <span id="posDiscount" class="text-danger">- ₹ 0.00</span>
                </div>
                <!-- Bill Discount Field (Point 2: Bill Discount field like sales bill) -->
                <div class="pos-summary-line align-items-center py-1">
                    <span class="text-danger font-weight-bold"><i class="fas fa-tag mr-1"></i> Bill Discount</span>
                    <div style="width: 130px;">
                        <div class="input-group input-group-sm">
                            <div class="input-group-prepend">
                                <span class="input-group-text bg-white px-1 font-weight-bold text-danger">₹</span>
                            </div>
                            <input type="number" step="0.01" min="0" id="posBillDiscount" class="form-control text-right text-danger font-weight-bold" placeholder="0.00" value="{{ isset($editBill) && $editBill->bill_discount > 0 ? (float)$editBill->bill_discount : '' }}" {{ (isset($isViewOnly) && $isViewOnly) ? 'disabled' : '' }} title="Bill Discount (Amount deducted from total bill)">
                        </div>
                    </div>
                </div>
                <div class="pos-summary-line">
                    @php
                        $posBranchGst = $branch?->gst_billing_enabled ?? true;
                    @endphp
                    <span id="posTaxLabel">{{ !$posBranchGst ? 'Tax (Without GST / Estimate)' : ((isset($editBill) && $editBill->sales_type === 'Interstate') ? 'Tax (IGST Included)' : 'Tax (GST Included)') }}</span>
                    <span id="posGst" class="text-muted">₹ 0.00</span>
                </div>
                <div class="pos-summary-line">
                    <span>Round Off</span>
                    <span id="posRoundOff" class="text-muted">+ ₹ 0.00</span>
                </div>
            </div>

            <!-- POS Remarks / Order Notes Field (Point 3: pos remarks ka field) -->
            <div class="pos-remarks-card p-2 bg-white rounded border mb-2 shadow-sm">
                <label for="posRemarks" class="small font-weight-bold text-muted mb-1 d-flex justify-content-between align-items-center">
                    <span><i class="fas fa-comment-alt text-info mr-1"></i> POS Remarks</span>
                    <span class="text-muted font-weight-normal" style="font-size: 0.70rem;">Notes</span>
                </label>
                <input type="text" id="posRemarks" class="form-control form-control-sm" placeholder="Enter remarks or special instructions..." value="{{ isset($editBill) ? ($editBill->remarks ?? '') : '' }}" {{ (isset($isViewOnly) && $isViewOnly) ? 'disabled' : '' }} maxlength="255">
            </div>

            <!-- Fulfillment & Sales Type Selection (Hidden for Automobile Store) -->
            <div class="pos-fulfillment-salestype-card p-2 bg-white rounded border mb-2 shadow-sm d-none">
                <div class="form-row">
                    <div class="col-6 pr-1">
                        <label for="posFulfillmentSelect" class="small font-weight-bold text-muted mb-1 d-flex align-items-center" style="font-size: 0.75rem;">
                            <i class="fas fa-truck text-primary mr-1"></i> Fulfillment <span class="text-danger ml-1">*</span>
                        </label>
                        <select id="posFulfillmentSelect" class="form-control form-control-sm font-weight-bold text-dark" style="height: 30px; font-size: 0.80rem; border-radius: 6px;" {{ (isset($isViewOnly) && $isViewOnly) ? 'disabled' : '' }}>
                            <option value="">-- Select Fulfillment --</option>
                            <option value="Delivery" @selected(isset($editBill) && in_array($editBill->delivery_type ?? ($editBill->fulfillment ?? ''), ['Delivery', 'Delivered']))>Delivery</option>
                            <option value="Pick Up" @selected(!isset($editBill) || in_array($editBill->delivery_type ?? ($editBill->fulfillment ?? ''), ['Pick Up', 'Store Pickup']))>Pick Up</option>
                            <option value="Other" @selected(isset($editBill) && ($editBill->delivery_type ?? ($editBill->fulfillment ?? '')) === 'Other')>Other</option>
                        </select>
                    </div>
                    <div class="col-6 pl-1">
                        <label for="posSalesTypeSelect" class="small font-weight-bold text-muted mb-1 d-flex align-items-center" style="font-size: 0.75rem;">
                            <i class="fas fa-tag text-info mr-1"></i> Sales Type <span class="text-danger ml-1">*</span>
                        </label>
                        <select id="posSalesTypeSelect" class="form-control form-control-sm font-weight-bold text-dark" style="height: 30px; font-size: 0.80rem; border-radius: 6px;" {{ (isset($isViewOnly) && $isViewOnly) ? 'disabled' : '' }} title="Sales Bill Type (Branch-wise)">
                            <option value="">-- Select Sales Type --</option>
                            @foreach($salesTypes as $stKey => $stName)
                                <option value="{{ $stName }}" @selected((isset($editBill) && ($editBill->sales_type === $stName)) || ((!isset($editBill) || empty($editBill->sales_type)) && $loop->first))>{{ $stName }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>

            <!-- Grand Total LED Display Card -->
            <div class="pos-total-display">
                <div class="pos-total-label">Total Amount Payable</div>
                <div id="posGrandTotal" class="pos-total-amount">₹ 0.00</div>
            </div>

            <!-- Tender Selector Pills -->
            <div class="pos-tender-grid">
                <button type="button" class="pos-tender-btn" data-mode="Cash">
                    <i class="fas fa-money-bill-wave text-success"></i>
                    <span>Cash (Alt+C)</span>
                </button>
                <button type="button" class="pos-tender-btn" data-mode="UPI">
                    <i class="fas fa-qrcode text-primary"></i>
                    <span>UPI (Alt+U)</span>
                </button>
                <button type="button" class="pos-tender-btn" data-mode="Card">
                    <i class="fas fa-credit-card text-info"></i>
                    <span>Card (Alt+D)</span>
                </button>
                <button type="button" class="pos-tender-btn" data-mode="Credit" id="posTenderCreditBtn">
                    <i class="fas fa-hand-holding-usd text-danger"></i>
                    <span>Credit (Alt+E)</span>
                </button>
                <button type="button" class="pos-tender-btn" data-mode="Split" id="posTenderSplitBtn">
                    <i class="fas fa-layer-group text-warning"></i>
                    <span>Split (Alt+S)</span>
                </button>
            </div>

            <!-- Credit Tender Controls -->
            <div id="posCreditSection" style="display: none;" class="p-3 bg-light rounded border mb-2 text-center">
                <div class="text-danger font-weight-bold mb-1"><i class="fas fa-hand-holding-usd mr-1"></i> Customer Credit Sale</div>
                <div class="small text-muted">The bill amount will be debited to customer's account balance.</div>
            </div>

            <!-- Cash Tender Controls -->
            <div id="posCashSection" style="display: none;">
                <div class="form-group mb-2">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="small font-weight-bold text-muted mb-0">Cash Tendered (₹)</label>
                        <span class="small font-weight-bold text-success">Change Due: <span id="posChangeDue">₹ 0.00</span></span>
                    </div>
                    <input type="number" id="posCashReceived" class="form-control form-control-lg font-weight-bold text-right" placeholder="Enter Cash Received">
                </div>
            </div>

            <!-- Dynamic UPI QR Code Section -->
            <div id="posUpiSection" style="display: none;" class="text-center p-3 bg-light rounded border mb-2">
                <h6 class="font-weight-bold text-dark mb-1"><i class="fas fa-qrcode mr-1 text-primary"></i> Scan UPI to Pay</h6>
                <div class="font-weight-bold text-success h5 mb-2" id="posUpiQrAmount">₹ 0.00</div>
                <img id="posUpiQrImage" src="" alt="UPI QR" style="width: 150px; height: 150px; border: 2px solid #cbd5e1; border-radius: 8px; background: white; padding: 4px;" class="mb-2">
                <div class="small text-muted">Supports PhonePe, Google Pay, Paytm & Any UPI App</div>
            </div>

            <!-- Split Payment Summary Section (Visible when Split is active) -->
            <div id="posSplitSection" style="display: none;" class="p-3 bg-light rounded border mb-2">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="font-weight-bold text-dark mb-0 small text-uppercase"><i class="fas fa-layer-group mr-1 text-warning"></i> Split Breakdown</h6>
                    <button type="button" class="btn btn-xs btn-outline-primary font-weight-bold" id="posEditSplitBtn">
                        <i class="fas fa-edit mr-1"></i> Edit Split
                    </button>
                </div>
                <div class="small">
                    <div class="d-flex justify-content-between mb-1" id="posSplitRowCash" style="display: none;">
                        <span class="text-muted"><i class="fas fa-money-bill-wave text-success mr-1"></i> Cash:</span>
                        <strong class="text-dark" id="posSplitDispCash">₹ 0.00</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1" id="posSplitRowCard" style="display: none;">
                        <span class="text-muted"><i class="fas fa-credit-card text-info mr-1"></i> Card:</span>
                        <strong class="text-dark" id="posSplitDispCard">₹ 0.00</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1" id="posSplitRowWallet" style="display: none;">
                        <span class="text-muted"><i class="fas fa-qrcode text-primary mr-1"></i> <span id="posSplitDispWalletType">UPI</span>:</span>
                        <strong class="text-dark" id="posSplitDispWallet">₹ 0.00</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1" id="posSplitRowCredit" style="display: none;">
                        <span class="text-muted"><i class="fas fa-hand-holding-usd text-danger mr-1"></i> Due/Credit:</span>
                        <strong class="text-danger" id="posSplitDispCredit">₹ 0.00</strong>
                    </div>
                    <div class="border-top pt-1 mt-1 d-flex justify-content-between font-weight-bold">
                        <span>Total Split:</span>
                        <span class="text-success" id="posSplitDispTotal">₹ 0.00</span>
                    </div>
                </div>
            </div>

            <!-- Save Action Buttons (Task 5: Save, Save & WhatsApp, Save & Print, Cancel) -->
            <div class="pos-save-actions-wrap mt-2">
                @if(isset($isViewOnly) && $isViewOnly && isset($editBill))
                    <div class="pos-view-actions-card p-3 bg-light rounded border text-center my-2 shadow-sm">
                        <div class="text-info font-weight-bold mb-2"><i class="fas fa-eye mr-1"></i> Bill #{{ $editBill->bill_number }} (Read Only)</div>
                        <div class="d-flex mb-2" style="gap: 6px;">
                            <a href="{{ route('sales.sales-bills.receipt', $editBill->id) }}?from=pos" target="_blank" class="btn btn-warning font-weight-bold flex-fill py-2 shadow-sm">
                                <i class="fas fa-print mr-1"></i> Print Receipt
                            </a>
                            <a href="{{ route('pos.terminal') }}" class="btn btn-primary font-weight-bold flex-fill py-2 shadow-sm">
                                <i class="fas fa-plus mr-1"></i> New Sale
                            </a>
                        </div>
                    </div>
                @endif
                <div class="d-flex mb-2" style="gap: 6px; {{ (isset($isViewOnly) && $isViewOnly) ? 'display: none !important;' : '' }}">
                    <button type="button" id="posBtnSaveOnly" class="btn btn-success font-weight-bold flex-fill py-2 shadow-sm" disabled title="Save Bill without print">
                        <i class="fas fa-save mr-1"></i> Save
                    </button>
                    <button type="button" id="posBtnSaveWhatsApp" class="btn text-white font-weight-bold flex-fill py-2 shadow-sm" style="background-color: #25D366; border-color: #25D366;" disabled title="Save & Send WhatsApp invoice">
                        <i class="fab fa-whatsapp mr-1"></i> Save & WhatsApp
                    </button>
                </div>
                <button type="button" id="posPayBtn" class="pos-pay-btn mb-2" disabled style="{{ (isset($isViewOnly) && $isViewOnly) ? 'display: none !important;' : '' }}">
                    <i class="fas fa-print mr-2"></i> Save & Print (F6)
                </button>
                <button type="button" id="posBtnCancelTender" class="btn btn-outline-secondary btn-block btn-sm font-weight-bold py-1" title="Cancel / Reset tender" style="{{ (isset($isViewOnly) && $isViewOnly) ? 'display: none !important;' : '' }}">
                    <i class="fas fa-times mr-1"></i> Cancel
                </button>
            </div>

        </aside>

    </main>

</div>

<!-- Customer Create / Edit Modal with Full 4 Tabs & Master Fields -->
<div class="modal fade" id="posAddCustomerModal" tabindex="-1" role="dialog" aria-labelledby="posCustomerModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" role="document">
        <div class="modal-content shadow-lg border-0" style="border-radius: 12px; overflow: hidden;">
            <div class="modal-header py-3 px-4 text-white d-flex justify-content-between align-items-center" style="background-color: var(--pos-header-bg);">
                <h5 class="modal-title font-weight-bold mb-0" id="posCustomerModalTitle">
                    <i class="fas fa-user-plus mr-2"></i> Add Customer
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close" style="opacity: 0.9;">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            
            <form id="posQuickCustomerForm" autocomplete="off">
                <input type="hidden" id="posCustId" name="id" value="">
                <input type="hidden" id="posCustFormMethod" name="_method" value="POST">

                <div class="modal-body p-4">
                    <!-- Error Alert -->
                    <div id="posCustFormAlert" class="alert alert-danger d-none py-2 px-3 mb-3">
                        <i class="fas fa-exclamation-triangle mr-2"></i>
                        <span id="posCustFormAlertText"></span>
                    </div>

                    <!-- Tabs Navigation -->
                    <ul class="nav nav-tabs font-weight-bold mb-3" id="posCustTabNav" role="tablist">
                        <li class="nav-item">
                            <a class="nav-link active" id="pos-tab-general-link" data-toggle="tab" href="#pos-tab-general" role="tab">
                                <i class="fas fa-user mr-1 text-primary"></i> General
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" id="pos-tab-contact-link" data-toggle="tab" href="#pos-tab-contact" role="tab">
                                <i class="fas fa-address-book mr-1 text-success"></i> Contact Details
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" id="pos-tab-others-link" data-toggle="tab" href="#pos-tab-others" role="tab">
                                <i class="fas fa-sliders-h mr-1 text-info"></i> Others
                            </a>
                        </li>
                        <li class="nav-item d-none">
                            <a class="nav-link" id="pos-tab-pets-link" data-toggle="tab" href="#pos-tab-pets" role="tab">
                                <i class="fas fa-paw mr-1 text-warning"></i> Pet Details
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" id="pos-tab-custom-fields-link" data-toggle="tab" href="#pos-tab-custom-fields" role="tab">
                                <i class="fas fa-sliders-h mr-1" style="color: #6f42c1;"></i> Custom Fields
                            </a>
                        </li>
                    </ul>

                    <!-- Tab Contents -->
                    <div class="tab-content pt-2" id="posCustTabContent">
                        <!-- 1. General Tab -->
                        <div class="tab-pane fade show active" id="pos-tab-general" role="tabpanel">
                            <div class="d-flex justify-content-between align-items-center mb-2 pb-1 border-bottom">
                                <h6 class="font-weight-bold text-muted text-uppercase small mb-0"><i class="fas fa-user-tag mr-1 text-primary"></i> General Fields</h6>
                                <x-form-layout-customizer
                                    form-key="pos.customer.general"
                                    container-id="pos-cust-general-grid"
                                    button-class="btn btn-outline-secondary btn-xs font-weight-bold"
                                    title="Customize General Fields Layout"
                                />
                            </div>
                            <div class="row form-fields-grid" id="pos-cust-general-grid">
                                <div class="field-wrapper col-md-3 mb-3" data-field="title" data-label="Title" data-default-order="1">
                                    <label class="font-weight-600 small mb-1">Title</label>
                                    <select name="title" id="posCust_title" class="form-control form-control-sm">
                                        <option value="Mr" selected>Mr</option>
                                        <option value="Ms">Ms</option>
                                        <option value="Mrs">Mrs</option>
                                        <option value="M/s">M/s</option>
                                        <option value="Dr">Dr</option>
                                    </select>
                                </div>
                                <div class="field-wrapper col-md-5 mb-3" data-field="name" data-label="Name" data-default-order="2" data-core="1">
                                    <label class="font-weight-600 small mb-1">Name <span class="text-danger">*</span></label>
                                    <input type="text" name="name" id="posCust_name" class="form-control form-control-sm" required placeholder="Customer Name">
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="mobile" data-label="Mobile Number" data-default-order="3" data-core="1">
                                    <label class="font-weight-600 small mb-1">Mobile Number <span class="text-danger">*</span></label>
                                    <input type="text" name="mobile" id="posCust_mobile" class="form-control form-control-sm" required maxlength="10" placeholder="10-digit mobile">
                                </div>

                                <div class="field-wrapper col-md-4 mb-3" data-field="customer_category_id" data-label="Category" data-default-order="4">
                                    <label class="font-weight-600 small mb-1">Category</label>
                                    <select name="customer_category_id" id="posCust_customer_category_id" class="form-control form-control-sm">
                                        <option value="">Select a category</option>
                                        @if(isset($customerCategories))
                                             @foreach($customerCategories as $catId => $catName)
                                                 <option value="{{ $catId }}">{{ $catName }}</option>
                                             @endforeach
                                        @endif
                                    </select>
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="customer_code" data-label="Customer Id" data-default-order="5">
                                    <label class="font-weight-600 small mb-1">Customer Id / Code</label>
                                    <input type="text" name="customer_code" id="posCust_customer_code" class="form-control form-control-sm" placeholder="Auto / Custom Code">
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="sales_type" data-label="Purchase Type" data-default-order="6">
                                    <label class="font-weight-600 small mb-1">Purchase Type</label>
                                    <select name="sales_type" id="posCust_sales_type" class="form-control form-control-sm">
                                        <option value="Local" selected>Local (Intra-state)</option>
                                        <option value="Interstate">Interstate</option>
                                    </select>
                                </div>

                                <div class="field-wrapper col-md-4 mb-3" data-field="payment_mode" data-label="Payment Mode" data-default-order="7">
                                    <label class="font-weight-600 small mb-1">Payment Mode</label>
                                    <select name="payment_mode" id="posCust_payment_mode" class="form-control form-control-sm">
                                        <option value="Cash Only" selected>Cash Only</option>
                                        <option value="No Credit">No Credit</option>
                                        <option value="Credit Only">Credit Only</option>
                                        <option value="Both Cash and Credit">Both Cash and Credit</option>
                                        <option value="Cash on Delivery">Cash on Delivery</option>
                                    </select>
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="credit_limit" data-label="Credit Limit" data-default-order="8">
                                    <label class="font-weight-600 small mb-1">Credit Limit (₹)</label>
                                    <input type="number" step="0.01" name="credit_limit" id="posCust_credit_limit" class="form-control form-control-sm" value="1000000">
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="credit_balance" data-label="Credit Balance" data-default-order="9">
                                    <label class="font-weight-600 small mb-1">Credit Balance (₹)</label>
                                    <input type="number" step="0.01" name="credit_balance" id="posCust_credit_balance" class="form-control form-control-sm" value="0">
                                </div>

                                <div class="field-wrapper col-md-4 mb-3" data-field="monthly_credit_balance" data-label="Monthly Credit Balance" data-default-order="10">
                                    <label class="font-weight-600 small mb-1">Monthly Credit Balance (₹)</label>
                                    <input type="number" step="0.01" name="monthly_credit_balance" id="posCust_monthly_credit_balance" class="form-control form-control-sm" value="0">
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="credit_days" data-label="Credit Days" data-default-order="11">
                                    <label class="font-weight-600 small mb-1">Credit Days</label>
                                    <input type="number" name="credit_days" id="posCust_credit_days" class="form-control form-control-sm" value="1000">
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="branch_id" data-label="Branch" data-default-order="12">
                                    <label class="font-weight-600 small mb-1">Branch</label>
                                    <select name="branch_id" id="posCust_branch_id" class="form-control form-control-sm">
                                        @if($isGlobalAdmin)
                                            <option value="">All Branches</option>
                                            @if(isset($branches))
                                                @foreach($branches as $bId => $bName)
                                                    <option value="{{ $bId }}" @selected($bId == $activeBrId)>{{ $bName }}</option>
                                                @endforeach
                                            @endif
                                        @else
                                            @if(isset($branches) && isset($branches[$activeBrId]))
                                                <option value="{{ $activeBrId }}" selected>{{ $branches[$activeBrId] }}</option>
                                            @elseif($user?->branch)
                                                <option value="{{ $user->branch_id }}" selected>{{ $user->branch->name }}</option>
                                            @endif
                                        @endif
                                    </select>
                                </div>

                                <div class="field-wrapper col-md-3 mb-3" data-field="status" data-label="Status" data-default-order="13">
                                    <label class="font-weight-600 small mb-1">Status</label>
                                    <select name="status" id="posCust_status" class="form-control form-control-sm">
                                        <option value="1" selected>Active</option>
                                        <option value="0">Inactive</option>
                                    </select>
                                </div>
                                <div class="field-wrapper col-md-3 mb-3" data-field="gst_type" data-label="GST Type" data-default-order="14">
                                    <label class="font-weight-600 small mb-1">GST Type</label>
                                    <select name="gst_type" id="posCust_gst_type" class="form-control form-control-sm">
                                        @php
                                            $posGstTypes = \App\Models\GstType::where('status', true)->orderBy('name')->pluck('name', 'name');
                                            if ($posGstTypes->isEmpty()) {
                                                $posGstTypes = collect(['Un Register' => 'Un Register', 'Regular' => 'Regular', 'Composite' => 'Composite']);
                                            }
                                        @endphp
                                        @foreach($posGstTypes as $gtVal => $gtText)
                                            <option value="{{ $gtVal }}" {{ $gtVal === 'Un Register' ? 'selected' : '' }}>{{ $gtText }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field-wrapper col-md-3 mb-3" data-field="sms_consent" data-label="SMS Consent" data-default-order="15">
                                    <label class="font-weight-600 small mb-1">SMS Consent</label>
                                    <select name="sms_consent" id="posCust_sms_consent" class="form-control form-control-sm">
                                        <option value="1" selected>Yes</option>
                                        <option value="0">No</option>
                                    </select>
                                </div>
                                <div class="field-wrapper col-md-3 mb-3" data-field="sales_formula" data-label="Sales Formula" data-default-order="16">
                                    <label class="font-weight-600 small mb-1">Sales Formula</label>
                                    <input type="text" name="sales_formula" id="posCust_sales_formula" class="form-control form-control-sm" placeholder="Optional">
                                </div>
                            </div>
                        </div>

                        <!-- 2. Contact Details Tab -->
                        <div class="tab-pane fade" id="pos-tab-contact" role="tabpanel">
                            <!-- Section A: Multiple Delivery & Physical Addresses -->
                            <div class="mb-3 pb-2 border-bottom">
                                <div class="d-flex flex-wrap justify-content-between align-items-center mb-2" style="gap: 8px;">
                                    <div>
                                        <h6 class="font-weight-bold text-dark mb-0">
                                            <i class="fas fa-map-marked-alt text-primary mr-1"></i> Delivery &amp; Physical Addresses
                                            <span class="badge badge-primary ml-1" id="pos-addr-count-badge">0</span>
                                        </h6>
                                        <small class="text-muted">Manage multiple locations (Home, Office, Shop, etc.). Primary address syncs with billing &amp; Follow-Up CRM.</small>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold shadow-sm text-nowrap" id="posAddAddressRowBtn">
                                        <i class="fas fa-plus mr-1"></i> Add Address
                                    </button>
                                </div>
                                <div id="pos-cust-address-rows"></div>
                            </div>

                            <!-- Hidden legacy top-level address fields (auto-mirrored from Primary Address card by backend & kept as area/state template source) -->
                            <div class="d-none">
                                <input type="text" name="address1" id="posCust_address1">
                                <select name="area_id" id="posCust_area_id">
                                    <option value="">-- Select Area --</option>
                                    @if(isset($areas))
                                        @foreach($areas as $aId => $aName)
                                            <option value="{{ $aId }}">{{ $aName }}</option>
                                        @endforeach
                                    @endif
                                </select>
                                <select name="state" id="posCust_state">
                                    <option value="">-- Select State --</option>
                                    <optgroup label="⭐ Top States">
                                        <option value="Gujarat" selected>Gujarat</option>
                                        <option value="Rajasthan">Rajasthan</option>
                                        <option value="Maharashtra">Maharashtra</option>
                                    </optgroup>
                                    <optgroup label="Other States & UTs">
                                        @foreach(\App\Helpers\IndianStates::states() as $stVal => $stLabel)
                                            @if(!in_array($stVal, ['Gujarat', 'Rajasthan', 'Maharashtra']))
                                                <option value="{{ $stVal }}">{{ $stLabel }}</option>
                                            @endif
                                        @endforeach
                                    </optgroup>
                                </select>
                                <select name="city" id="posCust_city">
                                    <option value="">-- Select City --</option>
                                    <option value="Ahmedabad" selected>Ahmedabad</option>
                                </select>
                                <input type="text" name="postal_code" id="posCust_postal_code">
                                <input type="url" name="google_map_link" id="posCust_google_map_link">
                                <div id="posCust_map_preview_btn"><a href="#" id="posCust_map_link_anchor"></a></div>
                            </div>

                            <!-- Section B: Communication & Tax Details -->
                            <div class="d-flex justify-content-between align-items-center mb-2 pb-1 border-bottom">
                                <h6 class="font-weight-bold text-muted text-uppercase small mb-0"><i class="fas fa-address-book mr-1 text-success"></i> Contact &amp; Tax Details</h6>
                                <x-form-layout-customizer
                                    form-key="pos.customer.contact"
                                    container-id="pos-cust-contact-grid"
                                    button-class="btn btn-outline-secondary btn-xs font-weight-bold"
                                    title="Customize Contact Details Layout"
                                />
                            </div>

                            <div class="row form-fields-grid" id="pos-cust-contact-grid">
                                <div class="field-wrapper col-md-4 mb-3" data-field="phone" data-label="Landline / Phone" data-default-order="1">
                                    <label class="font-weight-600 small mb-1">Landline / Phone</label>
                                    <input type="text" name="phone" id="posCust_phone" class="form-control form-control-sm" placeholder="Phone">
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="std_code" data-label="STD Code" data-default-order="2">
                                    <label class="font-weight-600 small mb-1">STD Code</label>
                                    <input type="text" name="std_code" id="posCust_std_code" class="form-control form-control-sm" placeholder="STD Code">
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="country" data-label="Country" data-default-order="3">
                                    <label class="font-weight-600 small mb-1">Country</label>
                                    <input type="text" name="country" id="posCust_country" class="form-control form-control-sm" value="India">
                                </div>

                                <div class="field-wrapper col-md-6 mb-3" data-field="email" data-label="Email" data-default-order="4">
                                    <label class="font-weight-600 small mb-1">Email</label>
                                    <input type="email" name="email" id="posCust_email" class="form-control form-control-sm" placeholder="email@example.com">
                                </div>
                                <div class="field-wrapper col-md-6 mb-3" data-field="gst_no" data-label="GSTIN" data-default-order="5">
                                    <label class="font-weight-600 small mb-1">GSTIN</label>
                                    <input type="text" name="gst_no" id="posCust_gst_no" class="form-control form-control-sm" maxlength="15" placeholder="e.g. 22AAAAA0000A1Z5" style="text-transform: uppercase;" oninput="this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 15);">
                                </div>

                                <div class="field-wrapper col-md-6 mb-3" data-field="aadhar_no" data-label="Aadhar No" data-default-order="6">
                                    <label class="font-weight-600 small mb-1">Aadhar No</label>
                                    <input type="text" name="aadhar_no" id="posCust_aadhar_no" class="form-control form-control-sm" placeholder="Aadhar number">
                                </div>
                                <div class="field-wrapper col-md-6 mb-3" data-field="pan_no" data-label="PAN No" data-default-order="7">
                                    <label class="font-weight-600 small mb-1">PAN No</label>
                                    <input type="text" name="pan_no" id="posCust_pan_no" class="form-control form-control-sm" placeholder="PAN number">
                                </div>

                                <div class="field-wrapper col-md-12 mb-2" data-field="remarks" data-label="Remarks" data-default-order="8">
                                    <label class="font-weight-600 small mb-1">Remarks</label>
                                    <textarea name="remarks" id="posCust_remarks" class="form-control form-control-sm" rows="2" placeholder="Additional customer notes..."></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- 3. Others Tab -->
                        <div class="tab-pane fade" id="pos-tab-others" role="tabpanel">
                            <div class="d-flex justify-content-between align-items-center mb-2 pb-1 border-bottom">
                                <h6 class="font-weight-bold text-muted text-uppercase small mb-0"><i class="fas fa-sliders-h mr-1 text-info"></i> Other Details</h6>
                                <x-form-layout-customizer
                                    form-key="pos.customer.others"
                                    container-id="pos-cust-others-grid"
                                    button-class="btn btn-outline-secondary btn-xs font-weight-bold"
                                    title="Customize Other Details Layout"
                                />
                            </div>
                            <div class="row form-fields-grid" id="pos-cust-others-grid">
                                <div class="field-wrapper col-md-4 mb-3" data-field="gender" data-label="Gender" data-default-order="1">
                                    <label class="font-weight-600 small mb-1">Gender</label>
                                    <select name="gender" id="posCust_gender" class="form-control form-control-sm">
                                        <option value="">Select</option>
                                        <option value="Male">Male</option>
                                        <option value="Female">Female</option>
                                    </select>
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="customer_type" data-label="Customer Type" data-default-order="2" data-core="1">
                                    <label class="font-weight-600 small mb-1">Customer Type <span class="text-danger">*</span></label>
                                    <select name="customer_type" id="posCust_customer_type" class="form-control form-control-sm" required>
                                        <option value="RETAIL INVOICE" selected>RETAIL INVOICE</option>
                                        <option value="TAX INVOICE">TAX INVOICE</option>
                                        <option value="EXEMPTED">EXEMPTED</option>
                                        <option value="E-COMMERCE">E-COMMERCE</option>
                                    </select>
                                </div>
                                <div class="field-wrapper col-md-4 mb-3" data-field="exempted_reason" data-label="Exempted Reason" data-default-order="3">
                                    <label class="font-weight-600 small mb-1">Exempted Reason</label>
                                    <select name="exempted_reason" id="posCust_exempted_reason" class="form-control form-control-sm">
                                        <option value="">Select</option>
                                        <option value="Other exemption">Other exemption</option>
                                        <option value="SEZ-Exempt">SEZ-Exempt</option>
                                        <option value="SEZ-LUT">SEZ-LUT</option>
                                        <option value="BOND">BOND</option>
                                        <option value="SEZ-Taxable">SEZ-Taxable</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- 4. Pet Details Tab -->
                        <div class="tab-pane fade" id="pos-tab-pets" role="tabpanel">
                            <div id="pos-pet-rows">
                                <!-- Dynamic Pet Rows -->
                            </div>
                            <button type="button" id="pos-add-pet-detail" class="btn btn-sm btn-outline-primary font-weight-bold">
                                <i class="fas fa-plus-circle mr-1"></i> Add Pet Detail
                            </button>
                        </div>

                        <!-- 5. Custom Fields Tab -->
                        <div class="tab-pane fade" id="pos-tab-custom-fields" role="tabpanel">
                            <div class="row px-2">
                                <x-custom-fields-renderer module="Customer" :showHeader="false" colClass="col-md-6 mb-3" />
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer py-2 px-4 bg-light d-flex justify-content-between">
                    <button type="button" class="btn btn-secondary btn-sm px-3" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm font-weight-bold px-4" id="posSaveCustomerBtn">
                        <i class="fas fa-save mr-1"></i> Save Customer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Sales Bills List Modal -->
<div class="modal fade" id="posListModal" tabindex="-1" role="dialog" aria-labelledby="posListModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered" role="document">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 12px; height: 80vh; display: flex; flex-direction: column;">
            <div class="modal-header py-3 px-4 bg-light border-bottom">
                <h5 class="modal-title font-weight-bold text-dark mb-0" id="posListModalLabel">
                    <i class="fas fa-list text-primary mr-2"></i> Sales Bills List
                </h5>
                <button type="button" class="close text-muted" data-dismiss="modal" aria-label="Close" style="outline: none;">
                    <span aria-hidden="true"><i class="fas fa-times"></i></span>
                </button>
            </div>
            <div class="modal-body p-0" style="flex: 1; overflow: hidden; position: relative;">
                <div id="posListLoader" style="position: absolute; top:0; left:0; width:100%; height:100%; display:none; justify-content:center; align-items:center; background: rgba(255,255,255,0.8); z-index: 10;">
                    <div class="spinner-border text-primary" role="status"></div>
                </div>
                <iframe id="posListIframe" src="" style="width: 100%; height: 100%; border: none;" onload="document.getElementById('posListLoader').style.display='none'; try { this.contentWindow.focus(); } catch(e){}"></iframe>
            </div>
        </div>
    </div>
</div>

<!-- Pet Row Template for Dynamic Adding in POS Modal -->
<template id="pos-pet-row-template">
    <div class="pos-pet-row border rounded p-3 mb-3 bg-light position-relative">
        <input type="hidden" name="pets[__INDEX__][id]" class="pos-pet-id" value="">
        <input type="hidden" name="pets[__INDEX__][_delete]" class="pos-pet-delete-flag" value="0">
        
        <div class="row">
            <div class="col-md-3 mb-2">
                <label class="font-weight-600 small mb-1">Breed</label>
                <select name="pets[__INDEX__][breed_id]" class="form-control form-control-sm pos-pet-breed">
                    <option value="">NA</option>
                    @if(isset($breeds))
                        @foreach ($breeds as $bId => $bName)
                            <option value="{{ $bId }}">{{ $bName }}</option>
                        @endforeach
                    @endif
                </select>
            </div>
            <div class="col-md-3 mb-2">
                <label class="font-weight-600 small mb-1">Pet Type</label>
                <select name="pets[__INDEX__][pet_type_id]" class="form-control form-control-sm pos-pet-type">
                    <option value="">NA</option>
                    @if(isset($petTypes))
                        @foreach ($petTypes as $ptId => $ptName)
                            <option value="{{ $ptId }}">{{ $ptName }}</option>
                        @endforeach
                    @endif
                </select>
            </div>
            <div class="col-md-3 mb-2">
                <label class="font-weight-600 small mb-1">Name</label>
                <input type="text" name="pets[__INDEX__][name]" class="form-control form-control-sm pos-pet-name" placeholder="Pet Name">
            </div>
            <div class="col-md-3 mb-2">
                <label class="font-weight-600 small mb-1">Gender <span class="text-danger">*</span></label>
                <select name="pets[__INDEX__][gender]" class="form-control form-control-sm pos-pet-gender" required>
                    <option value="Male" selected>Male</option>
                    <option value="Female">Female</option>
                </select>
            </div>
            <div class="col-md-4 mb-2">
                <label class="font-weight-600 small mb-1">Birth Date <small class="text-muted">(DD-MM-YYYY or MM-YYYY)</small></label>
                <input type="text" name="pets[__INDEX__][birth_date]" class="form-control form-control-sm pos-pet-birthdate" placeholder="DD-MM-YYYY or MM-YYYY" maxlength="10" autocomplete="off">
            </div>
            <div class="col-md-8 mb-2">
                <label class="font-weight-600 small mb-1">Remarks</label>
                <textarea name="pets[__INDEX__][remarks]" rows="1" class="form-control form-control-sm pos-pet-remarks" placeholder="Notes, allergy, etc."></textarea>
            </div>
        </div>
        <div class="text-right mt-1">
            <button type="button" class="btn btn-xs btn-outline-danger pos-remove-pet-btn">
                <i class="fas fa-trash mr-1"></i> Remove Pet
            </button>
        </div>
    </div>
</template>

<!-- Customer Invoices History Modal (Matching Screenshot 2) -->
<div class="modal fade" id="posCustomerInvoicesModal" tabindex="-1" role="dialog" aria-labelledby="posCustomerInvoicesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document" style="max-width: 760px;">
        <div class="modal-content cim-modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
            <div class="modal-header border-0 pb-1 pt-4 px-4 d-flex justify-content-between align-items-start">
                <div>
                    <h4 class="font-weight-bold text-dark mb-1" id="posCustomerInvoicesModalLabel" style="font-size: 1.35rem; letter-spacing: -0.2px;">Customer invoices</h4>
                    <div class="text-muted font-weight-500 small" id="cimSubtitle">Select a customer</div>
                </div>
                <button type="button" class="close text-muted" data-dismiss="modal" aria-label="Close" style="outline: none;">
                    <span aria-hidden="true" style="font-size: 1.5rem;">&times;</span>
                </button>
            </div>
            
            <div class="modal-body px-4 pt-2 pb-3">
                <!-- Search Box -->
                <div class="cim-search-container mb-3">
                    <div class="cim-search-input-group">
                        <i class="fas fa-search cim-search-icon"></i>
                        <input type="text" id="cimSearchInput" class="cim-search-input" placeholder="Search date, invoice number, or amount" autocomplete="off">
                    </div>
                </div>

                <!-- Loading State -->
                <div id="cimLoadingState" class="text-center py-4 d-none">
                    <i class="fas fa-circle-notch fa-spin fa-2x text-primary"></i>
                    <p class="mt-2 text-muted small">Loading customer invoices...</p>
                </div>

                <!-- Empty State -->
                <div id="cimEmptyState" class="text-center py-4 d-none">
                    <i class="fas fa-receipt fa-2x text-muted mb-2"></i>
                    <p class="text-muted small mb-0">No invoices found for this customer.</p>
                </div>

                <!-- Invoices Table -->
                <div class="cim-table-responsive" id="cimTableContainer">
                    <table class="cim-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Invoice</th>
                                <th>Items</th>
                                <th>Total</th>
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="cimTableBody">
                            <!-- Populated dynamically via JS -->
                        </tbody>
                    </table>
                </div>

                <!-- Pagination & Summary Row -->
                <div class="d-flex justify-content-between align-items-center mt-3 pt-2 border-top">
                    <div id="cimInvoiceCountLabel" class="font-weight-bold text-dark small">0 invoices</div>
                    <div class="d-flex align-items-center">
                        <button type="button" id="cimPrevBtn" class="cim-page-btn mr-2" disabled>Prev</button>
                        <button type="button" id="cimNextBtn" class="cim-page-btn" disabled>Next</button>
                    </div>
                </div>
            </div>

            <div class="modal-footer border-0 px-4 pb-4 pt-0 justify-content-end">
                <button type="button" class="btn cim-close-btn" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Customer Favorite Products Modal -->
<div class="modal fade" id="posCustomerFavoritesModal" tabindex="-1" role="dialog" aria-labelledby="posCustomerFavoritesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document" style="max-width: 840px;">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
            <div class="modal-header bg-dark text-white py-3 px-4 d-flex justify-content-between align-items-center">
                <div>
                    <h5 class="modal-title font-weight-bold mb-0 text-white" id="posCustomerFavoritesModalLabel">
                        <i class="fas fa-star text-warning mr-2"></i>Favorite Products Purchased
                    </h5>
                    <small class="text-light" id="cfmSubtitle">Customer's top purchased items (Click "+ Add" to add to current bill)</small>
                </div>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close" style="outline: none;">
                    <span aria-hidden="true" style="font-size: 1.5rem;">&times;</span>
                </button>
            </div>
            
            <div class="modal-body p-3">
                <!-- Search Filter in Favorites -->
                <div class="input-group input-group-sm mb-3">
                    <div class="input-group-prepend">
                        <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
                    </div>
                    <input type="text" id="cfmSearchInput" class="form-control" placeholder="Filter favorite items by name or code..." autocomplete="off">
                </div>

                <!-- Loading State -->
                <div id="cfmLoadingState" class="text-center py-4 d-none">
                    <i class="fas fa-circle-notch fa-spin fa-2x text-warning"></i>
                    <p class="mt-2 text-muted small">Loading favorite products...</p>
                </div>

                <!-- Empty State -->
                <div id="cfmEmptyState" class="text-center py-4 d-none">
                    <i class="fas fa-shopping-basket fa-2x text-muted mb-2"></i>
                    <p class="text-muted small mb-0">No purchase history found for this customer.</p>
                </div>

                <!-- Favorites Table -->
                <div class="table-responsive" id="cfmTableContainer" style="max-height: 420px; overflow-y: auto;">
                    <table class="table table-sm table-bordered table-hover mb-0" id="cfmTable">
                        <thead class="thead-light">
                            <tr>
                                <th style="width: 40px;" class="text-center">#</th>
                                <th>Product Name</th>
                                <th style="width: 120px;" class="text-center">Code</th>
                                <th style="width: 100px;" class="text-right">Price</th>
                                <th style="width: 90px;" class="text-center">Stock</th>
                                <th style="width: 130px;" class="text-center bg-warning text-dark font-weight-bold">Purchased Qty</th>
                                <th style="width: 90px;" class="text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody id="cfmTableBody">
                            <!-- Populated via AJAX -->
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="modal-footer border-0 px-4 pb-3 pt-0 justify-content-end">
                <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Item Search & Selection Modal (F2) -->
<div class="modal fade" id="pos-item-search-modal" tabindex="-1" role="dialog" aria-labelledby="posItemSearchLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl" role="document">
        <div class="modal-content shadow-lg border-0" style="border-radius: 12px; overflow: hidden;">
            <div class="modal-header bg-dark text-white py-2 px-3 align-items-center">
                <h5 class="modal-title font-weight-bold mb-0" id="posItemSearchLabel" style="font-size: 1.1rem;">
                    <i class="fas fa-boxes mr-2 text-warning"></i>Select Item (F2) — Real-time Stock Lookup
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-3 bg-light">
                <!-- Filters -->
                <div class="row mb-3 bg-white p-2 rounded shadow-sm mx-0 align-items-center">
                    <div class="col-md-5 mb-1 mb-md-0">
                        <div class="input-group input-group-sm">
                            <div class="input-group-prepend">
                                <span class="input-group-text bg-light text-primary font-weight-bold"><i class="fas fa-search"></i></span>
                            </div>
                            <input type="text" id="pos-isl-filter-name" class="form-control form-control-sm font-weight-bold" placeholder="Search product name, code or barcode…" autocomplete="off">
                        </div>
                    </div>
                    <div class="col-md-3 mb-1 mb-md-0">
                        <div class="input-group input-group-sm">
                            <div class="input-group-prepend">
                                <span class="input-group-text bg-light"><i class="fas fa-barcode"></i></span>
                            </div>
                            <input type="text" id="pos-isl-filter-code" class="form-control form-control-sm" placeholder="Filter by code…" autocomplete="off">
                        </div>
                    </div>
                    <div class="col-md-2 mb-1 mb-md-0 d-flex align-items-center">
                        <div class="custom-control custom-checkbox ml-1">
                            <input type="checkbox" class="custom-control-input" id="pos-isl-filter-all-products">
                            <label class="custom-control-label font-weight-bold text-dark small" for="pos-isl-filter-all-products" style="cursor: pointer; user-select: none;">
                                <i class="fas fa-layer-group text-primary mr-1"></i>Show All
                            </label>
                        </div>
                    </div>
                    <div class="col-md-2 text-right d-flex justify-content-end align-items-center">
                        <x-table-column-customizer table-key="modal.pos.item-search" table-id="pos-isl-items-table" button-class="btn btn-sm btn-outline-secondary font-weight-bold px-2 mr-1" button-text="Columns" title="Customize Columns & Order" />
                        <button type="button" id="pos-isl-btn-clear" class="btn btn-sm btn-outline-secondary font-weight-bold px-2" title="Clear Filters">
                            <i class="fas fa-times mr-1"></i>Clear
                        </button>
                    </div>
                </div>

                <!-- Loading / No-results states -->
                <div id="pos-isl-loading" class="text-center py-4 d-none">
                    <i class="fas fa-circle-notch fa-spin fa-2x text-primary"></i>
                    <p class="mt-2 text-muted font-weight-bold">Loading items from branch inventory…</p>
                </div>
                <div id="pos-isl-no-results" class="text-center py-4 d-none">
                    <i class="fas fa-inbox fa-2x text-muted"></i>
                    <p class="mt-2 text-muted font-weight-bold">No items found.</p>
                </div>

                <!-- Items Table -->
                <div class="table-responsive bg-white rounded shadow-sm" id="pos-isl-table-wrap" style="max-height: 480px; overflow-y: auto;">
                    <table class="table table-sm table-bordered table-hover mb-0" id="pos-isl-items-table">
                        <thead class="bg-dark text-white sticky-top" style="z-index: 2;">
                            <tr>
                                <th class="text-center" style="width: 40px;" data-col-key="seq">#</th>
                                <th class="text-center" style="width: 140px;" data-col-key="code">Code / Barcode</th>
                                <th data-col-key="name">Product Name</th>
                                <th class="text-right" style="width: 110px;" data-col-key="qty">Qty (Stock)</th>
                                <th class="text-right" style="width: 100px;" data-col-key="sell_price">Sell Price</th>
                                <th class="text-right" style="width: 100px;" data-col-key="mrp">MRP</th>
                                <th class="text-center" style="width: 90px;" data-col-key="action">Action</th>
                            </tr>
                        </thead>
                        <tbody id="pos-isl-items-body">
                            <!-- Populated dynamically -->
                        </tbody>
                    </table>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-2 px-1">
                    <small class="text-muted font-weight-bold" id="pos-isl-count-label"></small>
                    <small class="text-muted"><kbd>↑</kbd> <kbd>↓</kbd> to Navigate &bull; <kbd>Enter</kbd> to Select &bull; <kbd>Esc</kbd> to Close</small>
                </div>
            </div>
            <div class="modal-footer py-2 px-3 bg-white justify-content-between">
                <span class="text-muted small"><i class="fas fa-info-circle mr-1 text-primary"></i>Active Branch: <strong class="text-dark">{{ $activeBrName ?? ($branch->name ?? 'Default Branch') }}</strong></span>
                <button type="button" class="btn btn-secondary btn-sm px-3 font-weight-bold" data-dismiss="modal">Close (Esc)</button>
            </div>
        </div>
    </div>
</div>

<!-- POS Multiple Batches Selection Modal -->
<div class="modal fade" id="pos-batch-modal" tabindex="-1" role="dialog" aria-labelledby="posBatchModalLabel" aria-hidden="true" data-backdrop="static">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content shadow-lg border-0" style="border-radius: 12px; overflow: hidden;">
            <div class="modal-header bg-primary text-white py-2 px-3 align-items-center">
                <h5 class="modal-title font-weight-bold mb-0" id="posBatchModalLabel" style="font-size: 1.1rem;">
                    <i class="fas fa-layer-group mr-2 text-warning"></i> Multiple Batches Available — Select Batch
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close" style="opacity: 0.9;">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-3 bg-light">
                <div class="alert alert-info py-2 mb-3 small font-weight-bold">
                    Item: <span id="pos-modal-item-title" class="text-dark font-weight-bold"></span> | 
                    Code: <span id="pos-modal-item-code" class="text-dark font-weight-bold"></span>
                </div>
                <div class="table-responsive bg-white rounded shadow-sm" style="max-height: 400px; overflow-y: auto;">
                    <table class="table table-sm table-bordered table-hover mb-0" id="pos-modal-batches-table">
                        <thead class="bg-dark text-white sticky-top" style="z-index: 2;">
                            <tr>
                                <th class="text-center" style="width: 40px;">#</th>
                                <th>Product Name</th>
                                <th class="text-center" style="width: 120px;">Batch No</th>
                                <th class="text-center" style="width: 130px;">Expiry</th>
                                <th class="text-right" style="width: 85px;">Stock</th>
                                <th class="text-right" style="width: 95px;">Sell Price</th>
                                <th class="text-right" style="width: 95px;">MRP</th>
                                <th class="text-center" style="width: 90px;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="pos-modal-batches-body">
                            <!-- Populated dynamically via JS -->
                        </tbody>
                    </table>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-2 px-1">
                    <small class="text-muted"><kbd>↑</kbd> <kbd>↓</kbd> to Navigate &bull; <kbd>Enter</kbd> to Select &bull; <kbd>Esc</kbd> to Close</small>
                </div>
            </div>
            <div class="modal-footer py-2 px-3 bg-white justify-content-end">
                <button type="button" class="btn btn-secondary btn-sm px-3 font-weight-bold" data-dismiss="modal">Close (Esc)</button>
            </div>
        </div>
    </div>
</div>

<!-- POS Batch Split / Insufficient Batch Stock Modal -->
<div class="modal fade" id="pos-batch-split-modal" tabindex="-1" role="dialog" aria-labelledby="posBatchSplitModalLabel" aria-hidden="true" data-backdrop="static">
    <div class="modal-dialog modal-dialog-centered" role="document" style="max-width: 620px;">
        <div class="modal-content shadow-lg border-0" style="border-radius: 12px; overflow: hidden;">
            <div class="modal-header bg-warning py-2 px-3 align-items-center text-dark">
                <h5 class="modal-title font-weight-bold mb-0" id="posBatchSplitModalLabel" style="font-size: 1.1rem;">
                    <i class="fas fa-boxes mr-2 text-dark"></i> Batch Stock Limit — Split Across Batches
                </h5>
                <button type="button" class="close text-dark" data-dismiss="modal" aria-label="Close" style="opacity: 0.9;">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-3 bg-light">
                <div class="alert alert-light border py-2 mb-3 small">
                    <div class="font-weight-bold text-dark" id="pos-split-modal-item-name" style="font-size: 1rem;"></div>
                    <div class="text-muted mt-1">
                        Requested Quantity: <strong class="text-primary font-weight-bold" id="pos-split-modal-req-qty"></strong> | 
                        Current Batch (<span id="pos-split-modal-curr-batch"></span>): <strong class="text-danger font-weight-bold" id="pos-split-modal-curr-avail"></strong> available
                    </div>
                </div>

                <div class="card border-0 shadow-sm mb-3">
                    <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                        <span class="font-weight-bold small text-dark"><i class="fas fa-layer-group text-primary mr-1"></i> Suggested Batch Distribution</span>
                        <span class="badge badge-success font-weight-bold px-2 py-1" id="pos-split-modal-total-badge"></span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0" id="pos-split-modal-table">
                                <thead class="bg-light text-dark small font-weight-bold">
                                    <tr>
                                        <th>Batch No</th>
                                        <th class="text-center" style="width: 110px;">Expiry</th>
                                        <th class="text-right" style="width: 90px;">Allocate Qty</th>
                                        <th class="text-right" style="width: 90px;">Price</th>
                                    </tr>
                                </thead>
                                <tbody id="pos-split-modal-body">
                                    <!-- Populated dynamically via JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <p class="small text-muted mb-0" id="pos-split-modal-note">
                    <i class="fas fa-info-circle text-primary mr-1"></i>
                    Clicking <strong>Split & Add</strong> will split this item into separate cart lines for each batch with their respective MRP and expiry dates.
                </p>
            </div>
            <div class="modal-footer py-2 px-3 bg-white justify-content-between">
                <div>
                    <button type="button" class="btn btn-outline-secondary btn-sm px-2 font-weight-bold" id="pos-btn-split-manual">
                        <i class="fas fa-list mr-1"></i>Select Batches Manually
                    </button>
                    <button type="button" class="btn btn-outline-warning btn-sm px-2 font-weight-bold" id="pos-btn-split-keep-max">
                        Keep Max Available
                    </button>
                </div>
                <div>
                    <button type="button" class="btn btn-secondary btn-sm px-3 font-weight-bold mr-1" data-dismiss="modal">Cancel (Esc)</button>
                    <button type="button" class="btn btn-success btn-sm px-3 font-weight-bold shadow-sm" id="pos-btn-split-confirm">
                        <i class="fas fa-check mr-1"></i>Split & Add (Enter)
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- POS Split Payment / Multi-Tender Modal -->
<div class="modal fade" id="posSplitModal" tabindex="-1" role="dialog" aria-labelledby="posSplitModalTitle" aria-hidden="true" data-backdrop="static">
    <div class="modal-dialog modal-dialog-centered" role="document" style="max-width: 520px;">
        <div class="modal-content shadow-lg border-0" style="border-radius: 12px; overflow: hidden;">
            <div class="modal-header py-3 px-4 text-white" style="background-color: var(--pos-header-bg, #1e293b);">
                <div class="d-flex align-items-center">
                    <i class="fas fa-layer-group text-warning mr-2" style="font-size: 1.2rem;"></i>
                    <h5 class="modal-title font-weight-bold mb-0" id="posSplitModalTitle">Split Payment (Multi-Tender)</h5>
                </div>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close" style="opacity: 0.9;">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            
            <div class="modal-body p-4 bg-light">
                <!-- Bill Amount Banner -->
                <div class="d-flex justify-content-between align-items-center p-3 mb-3 bg-white rounded border shadow-sm">
                    <div>
                        <span class="text-muted small text-uppercase font-weight-bold">Bill Total</span>
                        <h3 class="font-weight-bold text-dark mb-0" id="posSplitBillTotal">₹ 0.00</h3>
                    </div>
                    <div class="text-right">
                        <span class="text-muted small text-uppercase font-weight-bold">Remaining</span>
                        <h4 class="font-weight-bold mb-0 text-danger" id="posSplitRemaining">₹ 0.00</h4>
                    </div>
                </div>

                <!-- Split Input Rows -->
                <div class="bg-white p-3 rounded border mb-3 shadow-sm">
                    <!-- Cash Input -->
                    <div class="form-group row mb-2 align-items-center">
                        <label for="posSplitCashInput" class="col-sm-4 col-form-label font-weight-bold text-dark small mb-0">
                            <i class="fas fa-money-bill-wave text-success mr-1"></i> Cash (Alt+A)
                        </label>
                        <div class="col-sm-8">
                            <div class="input-group input-group-sm">
                                <div class="input-group-prepend"><span class="input-group-text font-weight-bold">₹</span></div>
                                <input type="number" step="any" min="0" id="posSplitCashInput" class="form-control font-weight-bold text-right split-input" placeholder="0.00" autocomplete="off">
                                <div class="input-group-append">
                                    <button class="btn btn-outline-secondary btn-split-fill" type="button" data-target="#posSplitCashInput" title="Fill Remaining Balance">Max</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Card Input -->
                    <div class="form-group row mb-2 align-items-center">
                        <label for="posSplitCardInput" class="col-sm-4 col-form-label font-weight-bold text-dark small mb-0">
                            <i class="fas fa-credit-card text-info mr-1"></i> Card (Alt+C)
                        </label>
                        <div class="col-sm-8">
                            <div class="input-group input-group-sm">
                                <div class="input-group-prepend"><span class="input-group-text font-weight-bold">₹</span></div>
                                <input type="number" step="any" min="0" id="posSplitCardInput" class="form-control font-weight-bold text-right split-input" placeholder="0.00" autocomplete="off">
                                <div class="input-group-append">
                                    <button class="btn btn-outline-secondary btn-split-fill" type="button" data-target="#posSplitCardInput" title="Fill Remaining Balance">Max</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- UPI / Wallet Input -->
                    <div class="form-group row mb-2 align-items-center">
                        <label for="posSplitWalletInput" class="col-sm-4 col-form-label font-weight-bold text-dark small mb-0">
                            <i class="fas fa-qrcode text-primary mr-1"></i> UPI / Wallet (Alt+W)
                        </label>
                        <div class="col-sm-8">
                            <div class="input-group input-group-sm mb-1">
                                <div class="input-group-prepend"><span class="input-group-text font-weight-bold">₹</span></div>
                                <input type="number" step="any" min="0" id="posSplitWalletInput" class="form-control font-weight-bold text-right split-input" placeholder="0.00" autocomplete="off">
                                <div class="input-group-append">
                                    <button class="btn btn-outline-secondary btn-split-fill" type="button" data-target="#posSplitWalletInput" title="Fill Remaining Balance">Max</button>
                                </div>
                            </div>
                            <div class="d-flex align-items-center">
                                <span class="small text-muted mr-2 font-weight-600">Type:</span>
                                <select id="posSplitWalletType" class="form-control form-control-sm py-0" style="height: 28px; font-size: 0.82rem;">
                                    <option value="GPAY" selected>Google Pay (GPAY)</option>
                                    <option value="PHONEPE">PhonePe</option>
                                    <option value="PAYTM">Paytm</option>
                                    <option value="PINELAB">Pine Labs</option>
                                    <option value="BHARATPE">BharatPe</option>
                                    <option value="OTHER">Other UPI</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- Credit / Due Input -->
                    <div class="form-group row mb-0 align-items-center">
                        <label for="posSplitCreditInput" class="col-sm-4 col-form-label font-weight-bold text-dark small mb-0">
                            <i class="fas fa-hand-holding-usd text-danger mr-1"></i> Credit / Due
                        </label>
                        <div class="col-sm-8">
                            <div class="input-group input-group-sm">
                                <div class="input-group-prepend"><span class="input-group-text font-weight-bold">₹</span></div>
                                <input type="number" step="any" min="0" id="posSplitCreditInput" class="form-control font-weight-bold text-right split-input" placeholder="0.00" autocomplete="off">
                                <div class="input-group-append">
                                    <button class="btn btn-outline-secondary btn-split-fill" type="button" data-target="#posSplitCreditInput" title="Fill Remaining Balance">Max</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Error Notice -->
                <div id="posSplitAlert" class="alert alert-danger py-2 px-3 mb-0 small font-weight-bold d-none">
                    <i class="fas fa-exclamation-triangle mr-1"></i> <span id="posSplitAlertText"></span>
                </div>
            </div>

            <div class="modal-footer py-2 px-4 bg-white d-flex justify-content-between">
                <button type="button" class="btn btn-secondary font-weight-bold btn-sm" data-dismiss="modal">
                    Cancel (Esc)
                </button>
                <button type="button" id="posSplitConfirmBtn" class="btn btn-success font-weight-bold px-4 btn-sm">
                    <i class="fas fa-check-circle mr-1"></i> Confirm Split (Enter)
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Fullscreen POS Quick Lock Screen Overlay -->
<div id="posLockOverlay" style="display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(15, 23, 42, 0.94); backdrop-filter: blur(14px); z-index: 999999; align-items: center; justify-content: center; flex-direction: column;">
    <div class="card shadow-lg border-0 text-center" style="width: 360px; border-radius: 16px; background: #ffffff; padding: 28px 24px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.55);">
        <div class="mb-3">
            <div style="width: 70px; height: 70px; margin: 0 auto; background: linear-gradient(135deg, #3b82f6, #1d4ed8); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-size: 28px; box-shadow: 0 10px 15px -3px rgba(59, 130, 246, 0.4);">
                <i class="fas fa-lock"></i>
            </div>
        </div>
        <h4 class="font-weight-bold text-dark mb-1">Terminal Locked</h4>
        <p class="text-muted small mb-3">Cashier: <strong class="text-dark">{{ auth()->user()->name }}</strong></p>

        <!-- PIN Display Dots -->
        <div class="d-flex justify-content-center align-items-center mb-3" id="posPinDotsContainer">
            <span class="pos-pin-dot mr-2" style="width: 16px; height: 16px; border-radius: 50%; border: 2px solid #94a3b8; display: inline-block;"></span>
            <span class="pos-pin-dot mr-2" style="width: 16px; height: 16px; border-radius: 50%; border: 2px solid #94a3b8; display: inline-block;"></span>
            <span class="pos-pin-dot mr-2" style="width: 16px; height: 16px; border-radius: 50%; border: 2px solid #94a3b8; display: inline-block;"></span>
            <span class="pos-pin-dot" style="width: 16px; height: 16px; border-radius: 50%; border: 2px solid #94a3b8; display: inline-block;"></span>
        </div>

        <div id="posPinError" class="alert alert-danger py-1 px-2 small font-weight-bold mb-3" style="display: none;"></div>

        <!-- Numeric Keypad Grid -->
        <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-bottom: 15px;">
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="1">1</button>
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="2">2</button>
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="3">3</button>
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="4">4</button>
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="5">5</button>
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="6">6</button>
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="7">7</button>
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="8">8</button>
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="9">9</button>
            <button type="button" class="btn btn-outline-danger font-weight-bold py-2" style="font-size: 14px; border-radius: 10px;" id="posPinClearBtn">Clear</button>
            <button type="button" class="btn btn-light font-weight-bold pos-pin-btn py-2" style="font-size: 20px; border-radius: 10px;" data-digit="0">0</button>
            <button type="button" class="btn btn-outline-secondary font-weight-bold py-2" style="font-size: 16px; border-radius: 10px;" id="posPinBackspaceBtn"><i class="fas fa-backspace"></i></button>
        </div>

        <div class="small text-muted">
            <span>Enter 4-digit PIN to unlock. (Default: <code>0000</code>)</span>
        </div>
    </div>
</div>

<!-- Scripts -->
<script src="https://cdn.jsdelivr.net/npm/jquery@3.6.4/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
    window.APP_URL = (function() {
        var url = "{{ url('/') }}";
        if (window.location.protocol === 'https:' && url.indexOf('http:') === 0) {
            url = url.replace(/^http:/, 'https:');
        }
        try {
            var u = new URL(url);
            if (u.hostname !== window.location.hostname) {
                return window.location.origin + u.pathname.replace(/\/+$/, '');
            }
        } catch (e) {}
        return url.replace(/\/+$/, '');
    })();
    window.CSRF_TOKEN = "{{ csrf_token() }}";
    window.STORE_NAME = "{{ config('app.name', 'UrbanPOS') }}";
    window.POS_LOCK_VERIFY_URL = "{{ route('pos.verify-pin') }}";
    window.BRANCH_UPI_ID = "{{ $branch->upi_id ?? '' }}";
    window.BRANCH_UPI_NAME = "{{ $branch->upi_payee_name ?? ($branch->name ?? 'Ramdev Car Accessories') }}";
    window.BRANCH_GST_ENABLED = {{ ($branch?->gst_billing_enabled ?? true) ? 'true' : 'false' }};
    window.ISL_URL = "{{ route('sales.sales-bills.item-list') }}";
    window.CUSTOMER_SEARCH_URL = "{{ route('sales.sales-bills.customer-search') }}";
    window.CUSTOMER_INVOICES_URL = "{{ url('sales/sales-bills/customer-invoices') }}";
    window.CUSTOMER_QUICK_SAVE_URL = "{{ route('sales.sales-bills.quick-customer') }}";
    window.CUSTOMER_QUICK_BASE_URL = "{{ url('sales/sales-bills/quick-customer') }}";
    window.CUSTOMER_EDIT_BASE_URL = "{{ url('sales/sales-bills/quick-customer') }}";
    window.INITIAL_CUSTOMER = {!! json_encode($defaultCustomer ? [
        'id' => $defaultCustomer->id,
        'name' => $defaultCustomer->name,
        'mobile' => $defaultCustomer->mobile ?? '',
        'sales_type' => 'Retail',
        'purchase_type' => $defaultCustomer->sales_type ?? 'Local',
        'edit_url' => url("sales/sales-bills/quick-customer/{$defaultCustomer->id}"),
        'pets_summary' => $defaultPetSummary,
        'outstanding_amount' => $defaultBal['amount'] ?? 0.0,
        'outstanding_formatted' => $defaultBal['formatted'] ?? '₹ 0.00',
        'is_pending' => $defaultBal['is_pending'] ?? false,
        'outstanding' => $defaultBal ?? null,
    ] : null) !!};
    window.EDIT_BILL = {!! isset($editBill) ? json_encode($editBill) : 'null' !!};
    window.NEXT_BILL_NUMBER = "{{ $nextBillNumber ?? '' }}";
    window.TENDER_TYPES = {!! json_encode($tenderTypes ?? []) !!};
    window.ALL_BRANCH_STAFF = {!! json_encode($allBranchStaff ?? []) !!};
    window.ALL_BRANCH_SALES_TYPES = {!! json_encode($allBranchSalesTypes ?? []) !!};
    window.CURRENT_USER_BRANCH_ID = {{ (int) $activeBrId }};
    window.IS_GLOBAL_ADMIN = {{ $isGlobalAdmin ? 'true' : 'false' }};
    window.POS_LOCK_ENABLED = {{ $posLockEnabled ? 'true' : 'false' }};
    window.POS_TOGGLE_LOCK_URL = "{{ route('pos.toggle-lock-setting') }}";
    window.IS_VIEW_ONLY = {{ (isset($isViewOnly) && $isViewOnly) ? 'true' : 'false' }};
    @php
        $dynSvc = app(\App\Services\DynamicValidationService::class);
        $isSellPriceReadonly = $dynSvc->isFieldReadonly('sales_bills', 'sell_price');
        $salesBillConfigs = $dynSvc->getConfigsForModule('sales_bills')->values();
    @endphp
    window.DYNAMIC_FORM_MODULE = 'sales_bills';
    window.DYNAMIC_FORM_CONFIGS = {!! $salesBillConfigs->toJson() !!};
    window.IS_SELL_PRICE_READONLY = {{ $isSellPriceReadonly ? 'true' : 'false' }};

    function toggleAdminPosLock() {
        if (!confirm('Toggle POS Screen Lock feature for all terminals?')) return;
        const csrfToken = window.CSRF_TOKEN || $('meta[name="csrf-token"]').attr('content');
        fetch(window.POS_TOGGLE_LOCK_URL, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            },
            body: JSON.stringify({ _token: csrfToken })
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                alert(data.message);
                window.location.reload();
            } else {
                alert(data.message || 'Failed to toggle lock setting.');
            }
        })
        .catch(err => {
            alert('Network error while toggling lock setting.');
        });
    }

    function syncPosBranchSalesTypes(branchId) {
        const stSelect = document.getElementById('posSalesTypeSelect');
        if (!stSelect || !window.ALL_BRANCH_SALES_TYPES || !window.ALL_BRANCH_SALES_TYPES.length) return;
        const currentVal = stSelect.value;
        const bId = parseInt(branchId, 10);
        let filtered = window.ALL_BRANCH_SALES_TYPES.filter(st => parseInt(st.branch_id, 10) === bId && !['local', 'interstate'].includes(String(st.name).toLowerCase()));
        if (!filtered.length) {
            filtered = window.ALL_BRANCH_SALES_TYPES.filter(st => !['local', 'interstate'].includes(String(st.name).toLowerCase()));
        }

        stSelect.innerHTML = '';
        const defaultOpt = document.createElement('option');
        defaultOpt.value = '';
        defaultOpt.textContent = '-- Select Sales Type --';
        stSelect.appendChild(defaultOpt);

        filtered.forEach(st => {
            const opt = document.createElement('option');
            opt.value = st.name;
            opt.textContent = st.name;
            if (currentVal && st.name === currentVal) {
                opt.selected = true;
            }
            stSelect.appendChild(opt);
        });

        if (currentVal && filtered.some(st => st.name === currentVal)) {
            stSelect.value = currentVal;
        } else if (filtered.length > 0 && stSelect.closest('.d-none')) {
            stSelect.value = filtered[0].name;
        } else {
            stSelect.value = '';
        }
        if (window.posEngine && window.posEngine.setSalesType) {
            window.posEngine.setSalesType(stSelect.value);
        }
    }

    // Update POS Biller / Staff options based on selected branch
    function syncPosBranchStaff(branchId) {
        const billerSelect = document.getElementById('posBillerSelect');
        if (!billerSelect || billerSelect.tagName !== 'SELECT' || !window.ALL_BRANCH_STAFF || !window.ALL_BRANCH_STAFF.length) return;
        const currentVal = billerSelect.value;
        const bId = parseInt(branchId, 10);
        
        // Filter users assigned to this branch or global users (branch_id null)
        const filtered = window.ALL_BRANCH_STAFF.filter(u => u.branch_id === null || parseInt(u.branch_id, 10) === bId);
        // Sort branch-specific staff first, then global staff
        filtered.sort((a, b) => {
            const aMatch = parseInt(a.branch_id, 10) === bId ? 0 : 1;
            const bMatch = parseInt(b.branch_id, 10) === bId ? 0 : 1;
            if (aMatch !== bMatch) return aMatch - bMatch;
            return a.name.localeCompare(b.name);
        });

        billerSelect.innerHTML = '';
        filtered.forEach(u => {
            const opt = document.createElement('option');
            opt.value = u.id;
            opt.className = 'text-dark';
            opt.textContent = u.name;
            if (String(u.id) === String(currentVal)) {
                opt.selected = true;
            }
            billerSelect.appendChild(opt);
        });

        if (!billerSelect.value && filtered.length > 0) {
            billerSelect.value = filtered[0].id;
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        const branchSelect = document.getElementById('posBranchSelect');
        if (branchSelect) {
            branchSelect.addEventListener('change', function () {
                const newBranchId = this.value;
                syncPosBranchStaff(newBranchId);
                syncPosBranchSalesTypes(newBranchId);
                const csrfToken = window.CSRF_TOKEN || $('meta[name="csrf-token"]').attr('content');
                fetch((window.APP_URL || '') + '/active-branch', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({ branch_id: newBranchId, _token: csrfToken })
                }).then(() => {
                    localStorage.setItem('urbanpos_active_branch_id', String(newBranchId));
                    window.location.reload();
                }).catch(() => {
                    localStorage.setItem('urbanpos_active_branch_id', String(newBranchId));
                    window.location.reload();
                });
            });
            syncPosBranchStaff(branchSelect.value);
            syncPosBranchSalesTypes(branchSelect.value);
        }

        $('#posListModal').on('show.bs.modal', function () {
            const iframe = document.getElementById('posListIframe');
            if (iframe) {
                let src = iframe.getAttribute('src') || '';
                let mode = src.includes('mode=edit') ? 'edit' : 'view';
                let listUrl = (window.APP_URL || '') + '/sales/sales-bills?is_iframe=1&mode=' + mode + '&_t=' + Date.now();
                const loader = document.getElementById('posListLoader');
                if (loader) loader.style.display = 'flex';
                iframe.src = listUrl;
            }
        });

        $('#posListModal').on('shown.bs.modal', function () {
            const iframe = document.getElementById('posListIframe');
            if (iframe && iframe.contentWindow) {
                try {
                    iframe.contentWindow.focus();
                } catch (e) {}
            }
        });
    });

    // Digital Clock
    function updateClock() {
        const el = document.getElementById('posClock');
        if (el) {
            const now = new Date();
            el.innerHTML = '<i class="fas fa-clock mr-1 text-info"></i> ' + now.toLocaleTimeString();
        }
    }
    setInterval(updateClock, 1000);
    updateClock();

    // Fullscreen Toggle
    function toggleFullscreen() {
        if (!document.fullscreenElement) {
            document.documentElement.requestFullscreen().catch(() => {});
        } else {
            if (document.exitFullscreen) {
                document.exitFullscreen().catch(() => {});
            }
        }
    }
</script>

<div class="modal fade" id="posQuickItemModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success text-white py-2">
                <h6 class="modal-title font-weight-bold"><i class="fas fa-plus-circle mr-1"></i> Quick Item (Local / Urgent Purchase)</h6>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <form id="posQuickItemForm">
                <div class="modal-body p-3">
                    <div id="posQuickItemErr" class="alert alert-danger py-1 px-2 small d-none"></div>
                    <div class="form-group mb-2 position-relative">
                        <label class="small font-weight-bold mb-1">Item Name <span class="text-danger">*</span></label>
                        <input type="text" id="posQi_name" class="form-control form-control-sm" required autocomplete="off" placeholder="Type to search existing item or enter new name...">
                        <div id="posQi_suggestions" class="pos-search-results d-none" style="top: 100%; left: 0; right: 0; z-index: 1060; max-height: 280px; display: block;"></div>
                    </div>
                    <div class="row">
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">Sell Price (₹) <span class="text-danger">*</span></label>
                            <input type="number" step="0.01" min="0" id="posQi_sell" class="form-control form-control-sm" required placeholder="0.00">
                        </div>
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">MRP (₹)</label>
                            <input type="number" step="0.01" min="0" id="posQi_mrp" class="form-control form-control-sm" placeholder="Same as Sell">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">Buy / Cost Price (₹)</label>
                            <input type="number" step="0.01" min="0" id="posQi_cost" class="form-control form-control-sm" placeholder="0.00 (Optional)">
                        </div>
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">Barcode / Part No</label>
                            <input type="text" id="posQi_part" class="form-control form-control-sm" placeholder="Optional">
                        </div>
                    </div>
                    @if($branch?->gst_billing_enabled ?? true)
                    @php
                        $posQiGstTaxes = \App\Models\GstTax::where('status', true)->orderBy('percentage')->get(['id', 'description', 'percentage']);
                    @endphp
                    <div class="row">
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">GST %</label>
                            <select id="posQi_gst" class="form-control form-control-sm">
                                @foreach($posQiGstTaxes as $gt)
                                    <option value="{{ $gt->id }}" @selected((float)$gt->percentage == 0)>{{ $gt->description }} ({{ (float)$gt->percentage }}%)</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 form-group mb-2">
                            <label class="small font-weight-bold mb-1">HSN Code</label>
                            <input type="text" id="posQi_hsn" class="form-control form-control-sm" placeholder="4/6/8 digits (Optional)">
                        </div>
                    </div>
                    @endif
                    <small class="text-muted"><i class="fas fa-info-circle mr-1"></i> Negative stock will be enabled automatically; you can enter the Purchase Invoice later.</small>
                </div>
                <div class="modal-footer bg-light py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
                    <button type="submit" id="posQi_submitBtn" class="btn btn-success btn-sm font-weight-bold"><i class="fas fa-check mr-1"></i> Create & Add to Bill</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="{{ asset('js/indian-states-cities.js') }}"></script>
<script>
$(document).ready(function () {
    if (typeof initIndianStateCity === 'function') {
        initIndianStateCity('#posCust_state', '#posCust_city', 'Gujarat', 'Ahmedabad');
    }

    $('#posQuickItemModal').on('shown.bs.modal', function () {
        $('#posQuickItemErr').addClass('d-none').text('');
        $('#posQi_suggestions').addClass('d-none').empty();
        $('#posQi_name').focus();
    });

    let posQiTimer = null;
    $('#posQi_name').on('input', function () {
        const q = $.trim($(this).val());
        clearTimeout(posQiTimer);
        const $box = $('#posQi_suggestions');
        if (q.length < 2) {
            $box.addClass('d-none').empty();
            return;
        }
        posQiTimer = setTimeout(function () {
            $.get('{{ route("sales.sales-bills.item-list") }}', {
                search: q,
                show_all: 1,
                branch_id: $('#posBranchSelect').val() || ''
            }, function (res) {
                const items = res && res.items ? res.items.slice(0, 8) : [];
                $box.empty();
                if (!items.length) {
                    $box.addClass('d-none');
                    return;
                }
                items.forEach(function (it) {
                    const stk = parseFloat(it.stock || 0);
                    const stkBadge = stk > 0
                        ? '<span class="badge badge-success">Stock: ' + stk + '</span>'
                        : '<span class="badge badge-danger">Stock: 0</span>';
                    const $row = $('<div class="pos-search-item"></div>');
                    const $left = $('<div></div>');
                    $left.append($('<strong class="text-dark"></strong>').text(it.name));
                    const $meta = $('<div class="small text-muted"></div>');
                    $meta.append('Code: ').append($('<code></code>').text(it.item_code || it.code || '-')).append(' &bull; ' + stkBadge);
                    $left.append($meta);
                    const $right = $('<div class="text-right text-nowrap ml-3"></div>')
                        .append($('<strong class="text-primary" style="font-size: 1rem;"></strong>').text('₹ ' + parseFloat(it.sell_price || 0).toFixed(2)));
                    $row.append($left).append($right);
                    $row.on('click', function () {
                        if (typeof window.posAddItemToCart === 'function') {
                            window.posAddItemToCart(it);
                        }
                        $('#posQuickItemForm')[0].reset();
                        $box.addClass('d-none').empty();
                        $('#posQuickItemModal').modal('hide');
                    });
                    $box.append($row);
                });
                $box.removeClass('d-none');
            });
        }, 200);
    });

    $('#posQuickItemForm').on('submit', function (e) {
        e.preventDefault();
        const $btn = $('#posQi_submitBtn').prop('disabled', true);
        $('#posQuickItemErr').addClass('d-none').text('');

        $.ajax({
            url: '{{ route("sales.sales-bills.quick-item") }}',
            method: 'POST',
            data: {
                _token: window.CSRF_TOKEN || $('meta[name="csrf-token"]').attr('content'),
                branch_id: $('#posBranchSelect').val() || '',
                name: $('#posQi_name').val(),
                sell_price: $('#posQi_sell').val(),
                mrp: $('#posQi_mrp').val(),
                cost_price: $('#posQi_cost').val(),
                part_number: $('#posQi_part').val(),
                gst_tax_id: $('#posQi_gst').val() || '',
                hsn_code: $('#posQi_hsn').val() || ''
            },
            success: function (res) {
                if (res && res.item && typeof window.posAddItemToCart === 'function') {
                    window.posAddItemToCart(res.item);
                    $('#posQuickItemForm')[0].reset();
                    $('#posQuickItemModal').modal('hide');
                }
            },
            error: function (xhr) {
                let msg = xhr.responseJSON?.message || 'Unable to create item.';
                if (xhr.responseJSON?.errors) {
                    msg = Object.values(xhr.responseJSON.errors).flat().join(' ');
                }
                $('#posQuickItemErr').removeClass('d-none').text(msg);
            },
            complete: function () {
                $btn.prop('disabled', false);
            }
        });
    });
});
</script>
<script src="{{ asset('js/pos-telemetry.js') }}?v={{ file_exists(public_path('js/pos-telemetry.js')) ? filemtime(public_path('js/pos-telemetry.js')) : '1.0' }}"></script>
<script src="{{ asset('js/pos-hotkeys.js') }}?v={{ file_exists(public_path('js/pos-hotkeys.js')) ? filemtime(public_path('js/pos-hotkeys.js')) : '1.0' }}"></script>
<script src="{{ asset('js/pos-terminal.js') }}?v={{ file_exists(public_path('js/pos-terminal.js')) ? filemtime(public_path('js/pos-terminal.js')) : '1.0' }}"></script>
</body>
</html>
