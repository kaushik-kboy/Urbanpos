<?php

namespace App\Services\Consumption;

use App\Models\ConsumptionReminder;
use App\Models\Item;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ConsumptionCycleService
{
    public const MAX_CYCLE_DAYS = 120;
    public const MIN_CYCLE_DAYS = 2;

    /**
     * Resolve effective consumption/care cycle days for a customer + item + qty combination.
     *
     * Priority order:
     *  1) Staff inline override on POS screen
     *  2) Level 1: Customer's historical inter-purchase interval (for recurring items)
     *  3) Level 2: Item Master default_cycle_days -> Pack Weight rule -> Category default
     *  4) Level 3: Quantity multiplier (when item->multiply_cycle_by_qty is enabled & non-acute)
     *
     * @return array{
     *     applicable: bool,
     *     category: ?string,
     *     pet_species: ?string,
     *     base_days: ?int,
     *     cycle_days: ?int,
     *     due_date: ?string,
     *     source: ?string,
     *     multiply_by_qty: bool
     * }
     */
    public function resolveCycle(
        Item $item,
        ?int $customerId = null,
        float $qty = 1.0,
        ?int $staffOverrideDays = null,
        ?int $excludeBillId = null,
        ?string $billDate = null
    ): array {
        $category = $item->consumption_category;
        $refDate = $billDate ? Carbon::parse($billDate)->startOfDay() : now('Asia/Kolkata')->startOfDay();

        if ($staffOverrideDays !== null && $staffOverrideDays > 0) {
            $days = min(365, max(1, $staffOverrideDays));

            return [
                'applicable' => true,
                'category' => $category ?: ConsumptionReminder::CAT_FOOD,
                'pet_species' => $item->pet_species,
                'base_days' => $days,
                'cycle_days' => $days,
                'due_date' => $refDate->copy()->addDays($days)->toDateString(),
                'source' => 'staff_override',
                'multiply_by_qty' => (bool) ($item->multiply_cycle_by_qty ?? true),
            ];
        }

        if (blank($category)) {
            return [
                'applicable' => false,
                'category' => null,
                'pet_species' => null,
                'base_days' => null,
                'cycle_days' => null,
                'due_date' => null,
                'source' => null,
                'multiply_by_qty' => true,
            ];
        }

        // Level 1: Historical Inter-Purchase Gap (for recurring consumables, not acute illnesses)
        $baseDays = null;
        $source = null;

        if ($customerId && $category !== ConsumptionReminder::CAT_ACUTE_MEDICINE) {
            $historicalDays = $this->calculateHistoricalGapDays($customerId, $item, $excludeBillId);
            if ($historicalDays !== null) {
                $baseDays = $historicalDays;
                $source = 'historical';
            }
        }

        // Level 2: SKU / Pack-Size Master Rule
        if ($baseDays === null) {
            if ($item->default_cycle_days && (int) $item->default_cycle_days > 0) {
                $baseDays = (int) $item->default_cycle_days;
                $source = 'master';
            } else {
                [$ruleDays, $ruleSource] = $this->resolveMasterRuleDays($item, $category);
                $baseDays = $ruleDays;
                $source = $ruleSource;
            }
        }

        // Level 3: Quantity Multiplier
        $shouldMultiply = (bool) ($item->multiply_cycle_by_qty ?? true)
            && $category !== ConsumptionReminder::CAT_ACUTE_MEDICINE;

        $effectiveQty = $shouldMultiply ? max(1, (int) round($qty)) : 1;
        $finalDays = min(self::MAX_CYCLE_DAYS, max(self::MIN_CYCLE_DAYS, $baseDays * $effectiveQty));

        return [
            'applicable' => true,
            'category' => $category,
            'pet_species' => $item->pet_species,
            'base_days' => $baseDays,
            'cycle_days' => $finalDays,
            'due_date' => $refDate->copy()->addDays($finalDays)->toDateString(),
            'source' => $source,
            'multiply_by_qty' => $shouldMultiply,
        ];
    }

    /**
     * Level 1: Compute median per-unit purchase gap in days for this customer on this SKU (or category+species fallback).
     */
    public function calculateHistoricalGapDays(int $customerId, Item $item, ?int $excludeBillId = null): ?int
    {
        $history = DB::table('sales_bill_items as sbi')
            ->join('sales_bills as sb', 'sbi.sales_bill_id', '=', 'sb.id')
            ->where('sb.customer_id', $customerId)
            ->where('sbi.item_id', $item->id)
            ->where(function ($q) {
                $q->whereNull('sb.status')->orWhere('sb.status', '!=', 'Cancelled');
            })
            ->when($excludeBillId, fn ($q) => $q->where('sb.id', '!=', $excludeBillId))
            ->where('sb.bill_date', '>=', now()->subMonths(6)->toDateString())
            ->orderBy('sb.bill_date', 'asc')
            ->orderBy('sb.id', 'asc')
            ->get(['sb.id', 'sb.bill_date', 'sbi.qty']);

        if ($history->count() < 2) {
            return null;
        }

        // Aggregate multiple rows on same bill date into one purchase event
        $events = [];
        foreach ($history as $row) {
            $dateStr = Carbon::parse($row->bill_date)->toDateString();
            if (! isset($events[$dateStr])) {
                $events[$dateStr] = ['date' => $dateStr, 'qty' => 0.0];
            }
            $events[$dateStr]['qty'] += max(1.0, (float) $row->qty);
        }

        $events = array_values($events);
        if (count($events) < 2) {
            return null;
        }

        $perUnitGaps = [];
        for ($i = 1; $i < count($events); $i++) {
            $prevDate = Carbon::parse($events[$i - 1]['date']);
            $currDate = Carbon::parse($events[$i]['date']);
            $diffDays = $prevDate->diffInDays($currDate);

            if ($diffDays >= 2 && $diffDays <= self::MAX_CYCLE_DAYS) {
                $prevQty = max(1.0, (float) $events[$i - 1]['qty']);
                $perUnitGaps[] = max(self::MIN_CYCLE_DAYS, (int) round($diffDays / $prevQty));
            }
        }

        if ($perUnitGaps === []) {
            return null;
        }

        sort($perUnitGaps);
        $mid = intdiv(count($perUnitGaps), 2);
        $median = (count($perUnitGaps) % 2 === 1)
            ? $perUnitGaps[$mid]
            : (int) round(($perUnitGaps[$mid - 1] + $perUnitGaps[$mid]) / 2);

        return min(self::MAX_CYCLE_DAYS, max(self::MIN_CYCLE_DAYS, $median));
    }

    /**
     * Level 2: Pack-size & category defaults when no explicit item->default_cycle_days is saved.
     *
     * @return array{0: int, 1: string}
     */
    protected function resolveMasterRuleDays(Item $item, string $category): array
    {
        if ($category === ConsumptionReminder::CAT_ACUTE_MEDICINE) {
            return [9, 'master'];
        }

        if ($category === ConsumptionReminder::CAT_PREVENTIVE_CARE) {
            $nameLower = mb_strtolower((string) $item->name);
            if (str_contains($nameLower, 'bravecto') || str_contains($nameLower, '90')) {
                return [90, 'master'];
            }

            return [30, 'master'];
        }

        if ($category === ConsumptionReminder::CAT_SUPPLEMENT) {
            return [30, 'master'];
        }

        // Food weight rule
        $grams = $item->pack_weight_grams ?: $this->parseWeightGramsFromName((string) $item->name);
        if ($grams !== null && $grams > 0) {
            return [$this->daysForFoodWeight($grams), 'weight_rule'];
        }

        return [14, 'master'];
    }

    public function daysForFoodWeight(int $grams): int
    {
        return match (true) {
            $grams <= 500 => 4,
            $grams <= 1500 => 7,
            $grams <= 4000 => 14,
            $grams <= 7500 => 24,
            default => 35,
        };
    }

    public function parseWeightGramsFromName(string $name): ?int
    {
        if (preg_match('/(\d+(?:\.\d+)?)\s*(kg|kgs|kilogram)\b/i', $name, $m)) {
            return (int) round(((float) $m[1]) * 1000);
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(gm|gms|gram|grams|g)\b/i', $name, $m)) {
            return (int) round((float) $m[1]);
        }

        return null;
    }

    /**
     * Suggest lifecycle classification fields for un-tagged items from name/category keywords (for Bulk Auto-Classify UI).
     *
     * @return array{
     *     consumption_category: ?string,
     *     pet_species: ?string,
     *     pack_weight_grams: ?int,
     *     default_cycle_days: ?int,
     *     multiply_cycle_by_qty: bool
     * }
     */
    public function inferClassificationFromItem(Item $item): array
    {
        $text = mb_strtolower(trim($item->name . ' ' . ($item->categoryValue?->name ?? '') . ' ' . ($item->departmentValue?->name ?? '')));
        $species = null;
        if (str_contains($text, 'cat') || str_contains($text, 'kitten') || str_contains($text, 'persian')) {
            $species = 'Cat';
        } elseif (str_contains($text, 'dog') || str_contains($text, 'puppy') || str_contains($text, 'canine')) {
            $species = 'Dog';
        }

        $grams = $item->pack_weight_grams ?: $this->parseWeightGramsFromName((string) $item->name);

        if (preg_match('/\b(bravecto|simparica|nexgard|frontline|spot[\s-]*on|fiprofort|tick|flea|deworm|drontal|kiwof|wormtek)\b/i', $text)) {
            $days = str_contains($text, 'bravecto') ? 90 : 30;

            return [
                'consumption_category' => ConsumptionReminder::CAT_PREVENTIVE_CARE,
                'pet_species' => $species,
                'pack_weight_grams' => $grams,
                'default_cycle_days' => $days,
                'multiply_cycle_by_qty' => true,
            ];
        }

        if (preg_match('/\b(antibiotic|clav|amox|azith|painkiller|meloxicam|carprofen|onsior|metronid|ondan|vomiting|diarrh|fever|infection|ear drop|eye drop)\b/i', $text)) {
            return [
                'consumption_category' => ConsumptionReminder::CAT_ACUTE_MEDICINE,
                'pet_species' => $species,
                'pack_weight_grams' => null,
                'default_cycle_days' => 9,
                'multiply_cycle_by_qty' => false,
            ];
        }

        if (preg_match('/\b(syrup|tonic|liver|liv\.?52|calcium|joint|glucosamine|omega|coat|freshcoat|skin oil|vitamin|supplement|probiotic|platelet)\b/i', $text)) {
            return [
                'consumption_category' => ConsumptionReminder::CAT_SUPPLEMENT,
                'pet_species' => $species,
                'pack_weight_grams' => null,
                'default_cycle_days' => 30,
                'multiply_cycle_by_qty' => true,
            ];
        }

        if (preg_match('/\b(food|kibble|starter|adult|puppy|kitten|royal canin|farmina|pedigree|drools|whiskas|acana|orijen|applaws|me-o|sheba|gravy|proplan|pro plan|himalaya|n and d|n&d|vet life|apro)\b/i', $text) && $grams !== null) {
            return [
                'consumption_category' => ConsumptionReminder::CAT_FOOD,
                'pet_species' => $species,
                'pack_weight_grams' => $grams,
                'default_cycle_days' => $this->daysForFoodWeight($grams),
                'multiply_cycle_by_qty' => true,
            ];
        }

        return [
            'consumption_category' => null,
            'pet_species' => $species,
            'pack_weight_grams' => $grams,
            'default_cycle_days' => null,
            'multiply_cycle_by_qty' => true,
        ];
    }
}
