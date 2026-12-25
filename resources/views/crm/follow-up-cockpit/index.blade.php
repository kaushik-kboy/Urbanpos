@extends('adminlte::page')

@section('title', 'Daily Follow-Up Cockpit')

@section('content_header')
    <div class="d-flex align-items-center justify-content-between flex-wrap">
        <div>
            <h1 class="m-0 font-weight-bold text-dark">
                <i class="fas fa-heartbeat text-danger mr-2"></i>Daily Follow-Up Cockpit
            </h1>
            <small class="text-muted">Smart Consumption Cycles, Medicine Health Check-ins &amp; Automated Re-Order Attribution</small>
        </div>
        <div class="d-flex align-items-center mt-2 mt-md-0">
            <span class="badge {{ $mode === 'live' ? 'badge-success' : 'badge-warning text-dark' }} px-3 py-2 mr-2" style="font-size: 0.85rem;">
                <i class="fas {{ $mode === 'live' ? 'fa-broadcast-tower' : 'fa-flask' }} mr-1"></i>
                Scheduler: {{ $mode === 'live' ? 'LIVE AUTO-SEND' : 'DRY-RUN PREVIEW' }} (10:30 AM – 6:30 PM IST)
            </span>
            <a href="{{ route('follow-up-cockpit.bulk-classify') }}" class="btn btn-outline-primary btn-sm mr-2">
                <i class="fas fa-tags mr-1"></i> Item Lifecycle Auto-Tag
            </a>
            <button type="button" class="btn btn-outline-secondary btn-sm mr-2" data-toggle="modal" data-target="#cockpitSettingsModal">
                <i class="fas fa-cog mr-1"></i> Mode &amp; Templates
            </button>
            <form action="{{ route('follow-up-cockpit.run-now') }}" method="POST" class="d-inline">
                @csrf
                <input type="hidden" name="dry_run" value="{{ $mode === 'live' ? '0' : '1' }}">
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="fas fa-play mr-1"></i> Run Scan Now
                </button>
            </form>
        </div>
    </div>
@stop

@section('content')
    @if (session('status'))
        <div class="alert alert-success alert-dismissible fade show">
            <i class="fas fa-check-circle mr-1"></i> {{ session('status') }}
            <button type="button" class="close" data-dismiss="alert">&times;</button>
        </div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger alert-dismissible fade show">
            <i class="fas fa-exclamation-triangle mr-1"></i> {{ session('error') }}
            <button type="button" class="close" data-dismiss="alert">&times;</button>
        </div>
    @endif

    {{-- Top KPI Cards --}}
    <div class="row mb-3">
        <div class="col-md-3 col-6">
            <div class="small-box bg-danger shadow-sm">
                <div class="inner">
                    <h3>{{ $healthDueCount }}</h3>
                    <p>Today's Health Checks (Day 6/9)</p>
                </div>
                <div class="icon"><i class="fas fa-stethoscope"></i></div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="small-box bg-info shadow-sm">
                <div class="inner">
                    <h3>{{ $foodDueCount }}</h3>
                    <p>Food &amp; Preventive Due</p>
                </div>
                <div class="icon"><i class="fas fa-bone"></i></div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="small-box bg-success shadow-sm">
                <div class="inner">
                    <h3>₹{{ number_format($convertedRevenue, 0) }}</h3>
                    <p>Converted Sales ({{ $convertedCount }} bills · {{ $conversionRatePct }}%)</p>
                </div>
                <div class="icon"><i class="fas fa-chart-line"></i></div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="small-box bg-secondary shadow-sm">
                <div class="inner">
                    <h3>{{ $autoCancelledCount }}</h3>
                    <p>Auto-Cancelled (Already Bought)</p>
                </div>
                <div class="icon"><i class="fas fa-shield-alt"></i></div>
            </div>
        </div>
    </div>

    {{-- Filters + Navigation Tabs --}}
    <div class="card shadow-sm">
        <div class="card-header p-2 bg-light">
            <div class="d-flex justify-content-between align-items-center flex-wrap">
                <ul class="nav nav-pills mb-2 mb-md-0">
                    <li class="nav-item">
                        <a class="nav-link {{ $tab === 'health' ? 'active bg-danger' : '' }}"
                           href="{{ route('follow-up-cockpit.index', array_merge(request()->query(), ['tab' => 'health'])) }}">
                            🏥 Today's Health Checks <span class="badge badge-light ml-1">{{ $healthDueCount }}</span>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ $tab === 'food' ? 'active' : '' }}"
                           href="{{ route('follow-up-cockpit.index', array_merge(request()->query(), ['tab' => 'food'])) }}">
                            🥣 Food &amp; Preventive Due <span class="badge badge-light ml-1">{{ $foodDueCount }}</span>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ $tab === 'conversions' ? 'active bg-success' : '' }}"
                           href="{{ route('follow-up-cockpit.index', array_merge(request()->query(), ['tab' => 'conversions'])) }}">
                            📈 Conversion &amp; Re-order Sales
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link {{ $tab === 'preview' ? 'active bg-warning text-dark' : '' }}"
                           href="{{ route('follow-up-cockpit.index', array_merge(request()->query(), ['tab' => 'preview'])) }}">
                            🧪 Preview &amp; Logs <span class="badge badge-light ml-1">{{ $previewCount }}</span>
                        </a>
                    </li>
                </ul>

                <form method="GET" action="{{ route('follow-up-cockpit.index') }}" class="form-inline">
                    <input type="hidden" name="tab" value="{{ $tab }}">
                    @if ($branches->count() > 1)
                        <select name="branch_id" class="form-control form-control-sm mr-2" onchange="this.form.submit()">
                            <option value="">All Branches</option>
                            @foreach ($branches as $bId => $bName)
                                <option value="{{ $bId }}" @selected((string) $branchId === (string) $bId)>{{ $bName }}</option>
                            @endforeach
                        </select>
                    @endif
                    @if ($tab === 'conversions')
                        <input type="month" name="month" value="{{ $month }}" class="form-control form-control-sm mr-2" onchange="this.form.submit()">
                    @endif
                    <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm mr-1" placeholder="Customer / Pet / Item…">
                    <button type="submit" class="btn btn-sm btn-outline-primary"><i class="fas fa-search"></i></button>
                </form>
            </div>
        </div>

        <div class="card-body p-0">
            @if ($tab === 'health' || $tab === 'food')
                <div class="table-responsive">
                    <table class="table table-hover table-striped mb-0">
                        <thead class="thead-light">
                            <tr>
                                <th>Customer</th>
                                <th>Pet</th>
                                <th>Item &amp; Stage</th>
                                <th>Due / Cycle</th>
                                <th>Last Bill</th>
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($reminders as $rem)
                                <tr>
                                    <td>
                                        <div class="font-weight-bold text-dark">{{ $rem->customer?->name ?? 'Customer' }}</div>
                                        <div class="small text-muted">
                                            <i class="fas fa-phone mr-1"></i>{{ $rem->customer?->mobile ?: ($rem->customer?->phone ?: '—') }}
                                            @if ($rem->branch)
                                                · <span class="badge badge-light border">{{ $rem->branch->name }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td>
                                        @php
                                            $petName = $rem->pet?->name ?? ($rem->customer?->pets?->first()?->name ?? null);
                                        @endphp
                                        @if ($petName)
                                            <span class="badge badge-info px-2 py-1"><i class="fas fa-paw mr-1"></i>{{ $petName }}</span>
                                        @else
                                            <span class="text-muted small">—</span>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="font-weight-bold">{{ $rem->item?->name ?? 'Item' }}</div>
                                        <span class="badge {{ $rem->isHealthCategory() ? 'badge-danger' : 'badge-primary' }}">
                                            {{ \App\Models\ConsumptionReminder::STAGE_LABELS[$rem->reminder_stage] ?? $rem->reminder_stage }}
                                        </span>
                                        @if ($rem->status === 'snoozed')
                                            <span class="badge badge-warning text-dark">Snoozed</span>
                                        @elseif ($rem->status === 'dry_run_ready')
                                            <span class="badge badge-secondary">Preview Logged</span>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="font-weight-bold {{ $rem->scheduled_for?->isPast() ? 'text-danger' : 'text-dark' }}">
                                            {{ $rem->scheduled_for?->format('d M Y') }}
                                        </div>
                                        <small class="text-muted">📅 {{ $rem->cycle_days }}d ({{ $rem->cycle_source }}) · Due {{ $rem->due_date?->format('d M') }}</small>
                                    </td>
                                    <td>
                                        @if ($rem->salesBill)
                                            <a href="{{ route('sales.sales-bills.show', $rem->sales_bill_id) }}" class="small font-weight-bold">#{{ $rem->salesBill->bill_number }}</a>
                                            <div class="small text-muted">{{ $rem->salesBill->bill_date?->format('d M Y') }}</div>
                                        @endif
                                    </td>
                                    <td class="text-right text-nowrap">
                                        <button type="button"
                                                class="btn btn-xs btn-outline-success mr-1"
                                                onclick="openCallLogModal({{ $rem->id }}, '{{ addslashes($rem->customer?->name ?? 'Customer') }}')">
                                            <i class="fas fa-phone mr-1"></i> Log Call
                                        </button>
                                        <form action="{{ route('follow-up-cockpit.send-whatsapp', $rem) }}" method="POST" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-xs btn-success mr-1" title="Send WhatsApp now via ChatOnClick">
                                                <i class="fab fa-whatsapp mr-1"></i> WhatsApp
                                            </button>
                                        </form>
                                        <form action="{{ route('follow-up-cockpit.snooze', $rem) }}" method="POST" class="d-inline">
                                            @csrf
                                            <input type="hidden" name="days" value="2">
                                            <button type="submit" class="btn btn-xs btn-outline-warning text-dark mr-1" title="Snooze 2 days">
                                                <i class="far fa-clock"></i> +2d
                                            </button>
                                        </form>
                                        <form action="{{ route('follow-up-cockpit.decline', $rem) }}" method="POST" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-xs btn-outline-secondary" title="Mark closed / declined">
                                                <i class="fas fa-times"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">
                                        <i class="fas fa-check-circle text-success mr-1"></i> No pending items due in this queue right now.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if (method_exists($reminders, 'links'))
                    <div class="p-3">{{ $reminders->links() }}</div>
                @endif
            @elseif ($tab === 'preview')
                <div class="table-responsive">
                    <table class="table table-hover table-sm mb-0">
                        <thead class="thead-light">
                            <tr>
                                <th>Date / Time</th>
                                <th>Channel</th>
                                <th>Customer</th>
                                <th>Pet</th>
                                <th>Message / Note</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($previewLogs as $log)
                                <tr>
                                    <td class="small text-nowrap">{{ $log->dispatched_at?->format('d M Y h:i A') ?? $log->sent_date?->format('d M Y') }}</td>
                                    <td><span class="badge {{ $log->channel === 'whatsapp' ? 'badge-success' : ($log->channel === 'call' ? 'badge-primary' : 'badge-warning text-dark') }}">{{ strtoupper($log->channel) }}</span></td>
                                    <td class="font-weight-bold">{{ $log->customer?->name ?? 'Customer' }} <small class="text-muted">{{ $log->customer?->mobile }}</small></td>
                                    <td>{{ $log->pet_name ?: '—' }}</td>
                                    <td class="small" style="max-width: 420px;">{{ $log->message_preview }}</td>
                                    <td>
                                        <span class="badge {{ $log->status === 'sent' ? 'badge-success' : ($log->status === 'failed' ? 'badge-danger' : 'badge-secondary') }}">{{ $log->status }}</span>
                                        @if ($log->error_message)
                                            <div class="small text-danger">{{ $log->error_message }}</div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-center text-muted py-4">No preview or dispatch logs yet. Click "Run Scan Now" to generate dry-run previews.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if (method_exists($previewLogs, 'links'))
                    <div class="p-3">{{ $previewLogs->links() }}</div>
                @endif
            @else
                @if ($staffLeaderboard->isNotEmpty())
                    <div class="p-3 bg-light border-bottom">
                        <h6 class="font-weight-bold mb-2"><i class="fas fa-trophy text-warning mr-1"></i> Staff Call Conversion Summary ({{ $month }})</h6>
                        <div class="row">
                            @foreach ($staffLeaderboard as $row)
                                <div class="col-md-3 col-6 mb-2">
                                    <div class="p-2 bg-white border rounded small">
                                        <div class="font-weight-bold">{{ $row->calledBy?->name ?? 'Staff' }}</div>
                                        <div class="text-success font-weight-bold">₹{{ number_format((float) $row->revenue, 0) }}</div>
                                        <div class="text-muted">{{ $row->converted_calls }}/{{ $row->total_calls }} calls converted</div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead class="thead-light">
                            <tr>
                                <th>Customer</th>
                                <th>Reminder Item</th>
                                <th>Re-Order Bill</th>
                                <th>Converted On</th>
                                <th class="text-right">Recovered Sales (₹)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($convertedList as $conv)
                                <tr>
                                    <td class="font-weight-bold">{{ $conv->customer?->name }} <small class="text-muted">{{ $conv->customer?->mobile }}</small></td>
                                    <td>{{ $conv->item?->name }} <span class="badge badge-light border">{{ $conv->reminder_stage }}</span></td>
                                    <td>
                                        @if ($conv->convertedBill)
                                            <a href="{{ route('sales.sales-bills.show', $conv->converted_sales_bill_id) }}" class="font-weight-bold">#{{ $conv->convertedBill->bill_number }}</a>
                                        @endif
                                    </td>
                                    <td class="small">{{ $conv->converted_at?->format('d M Y h:i A') }}</td>
                                    <td class="text-right font-weight-bold text-success">₹{{ number_format((float) $conv->converted_amount, 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center text-muted py-4">No converted re-order sales recorded in {{ $month }} yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if (method_exists($convertedList, 'links'))
                    <div class="p-3">{{ $convertedList->links() }}</div>
                @endif
            @endif
        </div>
    </div>

    {{-- Call Log Modal --}}
    <div class="modal fade" id="callLogModal" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <form id="callLogForm" method="POST" class="modal-content">
                @csrf
                <div class="modal-header bg-success text-white py-2">
                    <h5 class="modal-title font-weight-bold"><i class="fas fa-phone mr-2"></i>Log Call — <span id="callModalCustomer"></span></h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label class="font-weight-bold">Call Outcome</label>
                        <select name="call_outcome" class="form-control" required>
                            <option value="Pet Recovering Well">Pet Recovering Well</option>
                            <option value="Advised Vet Visit">Advised Vet Visit</option>
                            <option value="Re-order Confirmed (Delivery)">Re-order Confirmed (Home Delivery)</option>
                            <option value="Will Visit Store Soon">Will Visit Store Soon</option>
                            <option value="Already Purchased Elsewhere">Already Purchased Elsewhere</option>
                            <option value="No Answer / Callback">No Answer / Callback</option>
                        </select>
                    </div>
                    <div class="form-group mb-0">
                        <label class="font-weight-bold">Notes</label>
                        <textarea name="call_notes" class="form-control" rows="3" placeholder="Optional customer feedback…"></textarea>
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success btn-sm">Save Call Log</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Settings Modal --}}
    <div class="modal fade" id="cockpitSettingsModal" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <form action="{{ route('follow-up-cockpit.toggle-mode') }}" method="POST" class="modal-content">
                @csrf
                <div class="modal-header bg-dark text-white py-2">
                    <h5 class="modal-title font-weight-bold"><i class="fas fa-cog mr-2"></i>Scheduler Mode &amp; Meta Templates</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label class="font-weight-bold">Dispatch Mode</label>
                        <select name="mode" class="form-control">
                            <option value="dry_run" @selected($mode === 'dry_run')>Dry-Run Preview Only (Safe Testing — No WhatsApp Sent)</option>
                            <option value="live" @selected($mode === 'live')>Live Auto-Send (ChatOnClick 10:30 AM – 6:30 PM IST)</option>
                        </select>
                    </div>
                    <hr>
                    <small class="text-muted d-block mb-2">Optional ChatOnClick Meta Template Names (leave blank to send direct personalized text message):</small>
                    <div class="form-group mb-2">
                        <label class="small font-weight-bold mb-0">Food Replenishment Template</label>
                        <input type="text" name="consumption_tpl_food" class="form-control form-control-sm" value="{{ \App\Models\PosSetting::get('consumption_tpl_food', '') }}" placeholder="e.g. ipc_food_refill_due">
                    </div>
                    <div class="form-group mb-2">
                        <label class="small font-weight-bold mb-0">Acute Medicine Day 6 Health Check Template</label>
                        <input type="text" name="consumption_tpl_acute_health" class="form-control form-control-sm" value="{{ \App\Models\PosSetting::get('consumption_tpl_acute_health', '') }}" placeholder="e.g. ipc_pet_health_check">
                    </div>
                    <div class="form-group mb-2">
                        <label class="small font-weight-bold mb-0">Acute Medicine Day 9 Vet Follow-Up Template</label>
                        <input type="text" name="consumption_tpl_acute_vet" class="form-control form-control-sm" value="{{ \App\Models\PosSetting::get('consumption_tpl_acute_vet', '') }}" placeholder="e.g. ipc_vet_followup">
                    </div>
                    <div class="form-group mb-2">
                        <label class="small font-weight-bold mb-0">Preventive Care (Tick / Flea) Template</label>
                        <input type="text" name="consumption_tpl_preventive" class="form-control form-control-sm" value="{{ \App\Models\PosSetting::get('consumption_tpl_preventive', '') }}" placeholder="e.g. ipc_tick_flea_due">
                    </div>
                    <div class="form-group mb-0">
                        <label class="small font-weight-bold mb-0">Chronic / Supplement Refill Template</label>
                        <input type="text" name="consumption_tpl_supplement" class="form-control form-control-sm" value="{{ \App\Models\PosSetting::get('consumption_tpl_supplement', '') }}" placeholder="e.g. ipc_supplement_due">
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary btn-sm">Save Settings</button>
                </div>
            </form>
        </div>
    </div>
@stop

@section('js')
<script>
function openCallLogModal(reminderId, customerName) {
    var base = @json(url('follow-up-cockpit'));
    document.getElementById('callLogForm').action = base + '/' + reminderId + '/log-call';
    document.getElementById('callModalCustomer').textContent = customerName;
    $('#callLogModal').modal('show');
}
</script>
@stop
