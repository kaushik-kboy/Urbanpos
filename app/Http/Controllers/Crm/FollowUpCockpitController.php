<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\ConsumptionReminder;
use App\Models\ConsumptionReminderLog;
use App\Models\Item;
use App\Models\PosSetting;
use App\Services\Consumption\ConsumptionCycleService;
use App\Services\Consumption\ConsumptionReminderDispatcher;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class FollowUpCockpitController extends Controller
{
    public function index(Request $request): View
    {
        $tab = $request->string('tab')->toString() ?: 'health';
        $branchId = $this->resolvedBranchId($request);
        $search = trim((string) $request->input('search', ''));
        $month = trim((string) $request->input('month', now('Asia/Kolkata')->format('Y-m')));

        try {
            $monthStart = Carbon::createFromFormat('Y-m', $month, 'Asia/Kolkata')->startOfMonth();
        } catch (\Throwable) {
            $month = now('Asia/Kolkata')->format('Y-m');
            $monthStart = now('Asia/Kolkata')->startOfMonth();
        }
        $monthEnd = $monthStart->copy()->endOfMonth();

        $todayStr = now('Asia/Kolkata')->toDateString();
        $dayAfterStr = now('Asia/Kolkata')->addDays(2)->toDateString();

        // Tab Counts (active customers only)
        $healthDueCount = ConsumptionReminder::where('consumption_category', ConsumptionReminder::CAT_ACUTE_MEDICINE)
            ->whereIn('status', ConsumptionReminder::ACTIVE_QUEUE_STATUSES)
            ->whereDate('scheduled_for', '<=', $todayStr)
            ->whereHas('customer', fn ($cq) => $cq->where('status', true))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->count();

        $foodDueCount = ConsumptionReminder::whereIn('consumption_category', [
            ConsumptionReminder::CAT_FOOD,
            ConsumptionReminder::CAT_PREVENTIVE_CARE,
            ConsumptionReminder::CAT_SUPPLEMENT,
        ])
            ->whereIn('status', ConsumptionReminder::ACTIVE_QUEUE_STATUSES)
            ->whereDate('scheduled_for', '<=', $dayAfterStr)
            ->whereHas('customer', fn ($cq) => $cq->where('status', true))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->count();

        $previewCount = ConsumptionReminderLog::where('channel', 'dry_run')
            ->whereDate('sent_date', $todayStr)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->count();

        // Conversion & Anti-Spam Stats for selected month
        $monthBase = ConsumptionReminder::whereBetween('scheduled_for', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        $sentCount = (clone $monthBase)->whereIn('status', [
            ConsumptionReminder::STATUS_SENT,
            ConsumptionReminder::STATUS_CONSOLIDATED,
            ConsumptionReminder::STATUS_CALLED,
        ])->count();

        $convertedCount = (clone $monthBase)->whereNotNull('converted_sales_bill_id')->count();
        $convertedRevenue = (float) ((clone $monthBase)->whereNotNull('converted_sales_bill_id')->sum('converted_amount') ?? 0);
        $autoCancelledCount = (clone $monthBase)->whereIn('status', [
            ConsumptionReminder::STATUS_CANCELLED_EARLY,
            ConsumptionReminder::STATUS_CANCELLED_RETURNED,
        ])->count();
        $conversionRatePct = $sentCount > 0 ? round(($convertedCount / $sentCount) * 100, 1) : 0.0;

        // Build tab list query
        $reminders = collect();
        $previewLogs = collect();
        $convertedList = collect();
        $staffLeaderboard = collect();

        if ($tab === 'health') {
            $reminders = $this->baseReminderQuery($branchId, $search)
                ->where('consumption_category', ConsumptionReminder::CAT_ACUTE_MEDICINE)
                ->whereIn('status', ConsumptionReminder::ACTIVE_QUEUE_STATUSES)
                ->whereDate('scheduled_for', '<=', $todayStr)
                ->orderBy('scheduled_for')
                ->paginate(25)
                ->withQueryString();
        } elseif ($tab === 'food') {
            $reminders = $this->baseReminderQuery($branchId, $search)
                ->whereIn('consumption_category', [
                    ConsumptionReminder::CAT_FOOD,
                    ConsumptionReminder::CAT_PREVENTIVE_CARE,
                    ConsumptionReminder::CAT_SUPPLEMENT,
                ])
                ->whereIn('status', ConsumptionReminder::ACTIVE_QUEUE_STATUSES)
                ->whereDate('scheduled_for', '<=', $dayAfterStr)
                ->orderBy('scheduled_for')
                ->paginate(25)
                ->withQueryString();
        } elseif ($tab === 'preview') {
            $previewLogs = ConsumptionReminderLog::with(['customer', 'branch', 'reminder.item'])
                ->whereIn('channel', ['dry_run', 'whatsapp', 'call'])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($search !== '', function ($q) use ($search) {
                    $q->whereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%")->orWhere('mobile', 'like', "%{$search}%"));
                })
                ->latest('id')
                ->paginate(25)
                ->withQueryString();
        } else {
            $convertedList = $this->baseReminderQuery($branchId, $search)
                ->with(['convertedBill', 'calledBy'])
                ->whereBetween('converted_at', [$monthStart, $monthEnd])
                ->whereNotNull('converted_sales_bill_id')
                ->orderByDesc('converted_at')
                ->paginate(25)
                ->withQueryString();

            $staffLeaderboard = ConsumptionReminder::query()
                ->select('called_by_user_id', DB::raw('COUNT(*) as total_calls'), DB::raw('SUM(CASE WHEN converted_sales_bill_id IS NOT NULL THEN 1 ELSE 0 END) as converted_calls'), DB::raw('COALESCE(SUM(converted_amount), 0) as revenue'))
                ->with('calledBy:id,name')
                ->whereNotNull('called_by_user_id')
                ->whereBetween('called_at', [$monthStart, $monthEnd])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->groupBy('called_by_user_id')
                ->orderByDesc('revenue')
                ->get();
        }

        $branches = Branch::where('status', true)->orderBy('name')->pluck('name', 'id');
        $mode = strtolower((string) PosSetting::get('consumption_reminders_mode', 'dry_run'));

        return view('crm.follow-up-cockpit.index', compact(
            'tab',
            'branchId',
            'search',
            'month',
            'branches',
            'mode',
            'healthDueCount',
            'foodDueCount',
            'previewCount',
            'sentCount',
            'convertedCount',
            'convertedRevenue',
            'autoCancelledCount',
            'conversionRatePct',
            'reminders',
            'previewLogs',
            'convertedList',
            'staffLeaderboard'
        ));
    }

    public function logCall(Request $request, ConsumptionReminder $reminder): RedirectResponse
    {
        $validated = $request->validate([
            'call_outcome' => ['required', 'string', 'max:120'],
            'call_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $now = now('Asia/Kolkata');

        $reminder->update([
            'status' => ConsumptionReminder::STATUS_CALLED,
            'called_by_user_id' => auth()->id(),
            'called_at' => $now,
            'call_outcome' => $validated['call_outcome'],
            'call_notes' => $validated['call_notes'] ?? null,
        ]);

        ConsumptionReminderLog::create([
            'customer_id' => $reminder->customer_id,
            'branch_id' => $reminder->branch_id,
            'consumption_reminder_id' => $reminder->id,
            'channel' => 'call',
            'pet_name' => $reminder->pet?->name,
            'message_preview' => "[{$validated['call_outcome']}] " . ($validated['call_notes'] ?? ''),
            'status' => 'sent',
            'sent_date' => $now->toDateString(),
            'dispatched_at' => $now,
        ]);

        return back()->with('status', 'Call follow-up logged.');
    }

    public function sendWhatsApp(ConsumptionReminder $reminder, ConsumptionReminderDispatcher $dispatcher): RedirectResponse
    {
        $res = $dispatcher->sendManualWhatsApp($reminder);
        if ($res['success'] ?? false) {
            return back()->with('status', 'WhatsApp reminder dispatched successfully.');
        }

        return back()->with('error', 'WhatsApp failed: ' . ($res['error'] ?? 'Unknown error'));
    }

    public function snooze(Request $request, ConsumptionReminder $reminder): RedirectResponse
    {
        $days = max(1, min(14, $request->integer('days', 2)));
        $newDate = now('Asia/Kolkata')->addDays($days)->toDateString();

        $reminder->update([
            'status' => ConsumptionReminder::STATUS_SNOOZED,
            'scheduled_for' => $newDate,
            'call_notes' => trim(($reminder->call_notes ?? '') . " | Snoozed +{$days}d"),
        ]);

        return back()->with('status', "Reminder snoozed until {$newDate}.");
    }

    public function decline(ConsumptionReminder $reminder): RedirectResponse
    {
        $reminder->update([
            'status' => ConsumptionReminder::STATUS_DECLINED,
            'called_by_user_id' => auth()->id(),
            'called_at' => now('Asia/Kolkata'),
            'call_outcome' => 'Customer Declined / Already Restocked',
        ]);

        return back()->with('status', 'Reminder marked as declined / closed.');
    }

    public function toggleMode(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'in:dry_run,live'],
            'consumption_tpl_food' => ['nullable', 'string', 'max:120'],
            'consumption_tpl_acute_health' => ['nullable', 'string', 'max:120'],
            'consumption_tpl_acute_vet' => ['nullable', 'string', 'max:120'],
            'consumption_tpl_preventive' => ['nullable', 'string', 'max:120'],
            'consumption_tpl_supplement' => ['nullable', 'string', 'max:120'],
        ]);

        PosSetting::set('consumption_reminders_mode', $validated['mode'], 'Consumption reminder dispatch mode (dry_run|live)');
        foreach ([
            'consumption_tpl_food',
            'consumption_tpl_acute_health',
            'consumption_tpl_acute_vet',
            'consumption_tpl_preventive',
            'consumption_tpl_supplement',
        ] as $tplKey) {
            PosSetting::set($tplKey, trim((string) ($validated[$tplKey] ?? '')), $tplKey);
        }

        return back()->with('status', 'Reminder scheduler settings updated (' . strtoupper($validated['mode']) . ' mode).');
    }

    public function runNow(Request $request, ConsumptionReminderDispatcher $dispatcher): RedirectResponse
    {
        $dryRun = $request->boolean('dry_run', true);
        $stats = $dispatcher->dispatchDue(now(), $dryRun, ignoreTimeWindow: true);

        return back()->with('status', sprintf(
            'Scheduler run (%s): %d customers processed | DryRun=%d | Sent=%d | Consolidated=%d | AutoCancelled=%d',
            $stats['mode'],
            $stats['processed_customers'],
            $stats['dry_run'],
            $stats['sent'],
            $stats['consolidated'],
            $stats['auto_cancelled']
        ));
    }

    public function bulkClassify(Request $request, ConsumptionCycleService $cycleService): View
    {
        $search = trim((string) $request->input('search', ''));
        $filter = $request->string('filter')->toString() ?: 'untagged';

        $query = Item::with(['categoryValue', 'departmentValue'])
            ->where('status', true)
            ->when($search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('item_code', 'like', "%{$search}%"))
            ->when($filter === 'untagged', fn ($q) => $q->whereNull('consumption_category'))
            ->when($filter === 'tagged', fn ($q) => $q->whereNotNull('consumption_category'))
            ->orderBy('name');

        $items = $query->paginate(50)->withQueryString();

        $suggestions = [];
        foreach ($items as $item) {
            $suggestions[$item->id] = $cycleService->inferClassificationFromItem($item);
        }

        return view('crm.follow-up-cockpit.bulk-classify', compact('items', 'suggestions', 'search', 'filter'));
    }

    public function saveBulkClassify(Request $request): RedirectResponse
    {
        $rows = $request->input('items', []);
        $updated = 0;

        foreach ($rows as $itemId => $row) {
            if (empty($row['apply'])) {
                continue;
            }

            $category = $row['consumption_category'] ?: null;
            if (! in_array($category, [
                ConsumptionReminder::CAT_FOOD,
                ConsumptionReminder::CAT_ACUTE_MEDICINE,
                ConsumptionReminder::CAT_PREVENTIVE_CARE,
                ConsumptionReminder::CAT_SUPPLEMENT,
                null,
            ], true)) {
                continue;
            }

            $species = $row['pet_species'] ?: null;
            $grams = ! empty($row['pack_weight_grams']) ? max(1, (int) $row['pack_weight_grams']) : null;
            $days = ! empty($row['default_cycle_days']) ? min(365, max(1, (int) $row['default_cycle_days'])) : null;
            $multiply = isset($row['multiply_cycle_by_qty'])
                ? (bool) $row['multiply_cycle_by_qty']
                : ($category !== ConsumptionReminder::CAT_ACUTE_MEDICINE);

            Item::where('id', (int) $itemId)->update([
                'consumption_category' => $category,
                'pet_species' => $species,
                'pack_weight_grams' => $grams,
                'default_cycle_days' => $days,
                'multiply_cycle_by_qty' => $multiply,
            ]);
            $updated++;
        }

        return back()->with('status', "Updated consumption lifecycle rules for {$updated} item(s).");
    }

    protected function baseReminderQuery(?int $branchId, string $search)
    {
        return ConsumptionReminder::with(['customer.pets.petType', 'pet', 'item', 'branch', 'salesBill'])
            ->whereHas('customer', fn ($cq) => $cq->where('status', true))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->whereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%")->orWhere('mobile', 'like', "%{$search}%"))
                        ->orWhereHas('item', fn ($iq) => $iq->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('pet', fn ($pq) => $pq->where('name', 'like', "%{$search}%"));
                });
            });
    }

    protected function resolvedBranchId(Request $request): ?int
    {
        $user = $request->user();
        if ($user && $user->branch_id !== null && ! $user->hasRole(['Owner', 'Admin', 'Super Admin', 'Administrator']) && $user->email !== 'admin@urbanpos.com') {
            return (int) $user->branch_id;
        }

        return $request->filled('branch_id') ? $request->integer('branch_id') : null;
    }
}
