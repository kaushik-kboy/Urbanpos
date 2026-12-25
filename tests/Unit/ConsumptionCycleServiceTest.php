<?php

namespace Tests\Unit;

use App\Models\ConsumptionReminder;
use App\Models\Item;
use App\Services\Consumption\ConsumptionCycleService;
use Tests\TestCase;

class ConsumptionCycleServiceTest extends TestCase
{
    private ConsumptionCycleService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ConsumptionCycleService();
    }

    public function test_weight_rules_map_pack_sizes_to_expected_days(): void
    {
        $this->assertSame(4, $this->service->daysForFoodWeight(400));
        $this->assertSame(7, $this->service->daysForFoodWeight(1200));
        $this->assertSame(14, $this->service->daysForFoodWeight(3000));
        $this->assertSame(24, $this->service->daysForFoodWeight(5000));
        $this->assertSame(35, $this->service->daysForFoodWeight(10000));
    }

    public function test_parse_weight_grams_extracts_kg_and_grams_from_item_names(): void
    {
        $this->assertSame(1200, $this->service->parseWeightGramsFromName('Royal Canin Maxi Puppy 1.2 Kg'));
        $this->assertSame(3000, $this->service->parseWeightGramsFromName('Farmina N&D Chicken 3kg'));
        $this->assertSame(500, $this->service->parseWeightGramsFromName('Drools Starter 500gm'));
        $this->assertNull($this->service->parseWeightGramsFromName('Dog Chew Toy'));
    }

    public function test_resolve_cycle_skips_untagged_items(): void
    {
        $item = new Item([
            'name' => 'Squeaky Ball Toy',
            'consumption_category' => null,
        ]);

        $res = $this->service->resolveCycle($item, null, 2);
        $this->assertFalse($res['applicable']);
        $this->assertNull($res['cycle_days']);
    }

    public function test_level_2_and_3_apply_weight_and_qty_multiplier_for_food(): void
    {
        $item = new Item([
            'name' => 'Royal Canin Adult 3kg',
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'pack_weight_grams' => 3000,
            'default_cycle_days' => null,
            'multiply_cycle_by_qty' => true,
        ]);

        $oneBag = $this->service->resolveCycle($item, null, 1, null, null, '2026-12-01');
        $this->assertTrue($oneBag['applicable']);
        $this->assertSame(14, $oneBag['cycle_days']);
        $this->assertSame('weight_rule', $oneBag['source']);
        $this->assertSame('2026-12-15', $oneBag['due_date']);

        $twoBags = $this->service->resolveCycle($item, null, 2, null, null, '2026-12-01');
        $this->assertSame(28, $twoBags['cycle_days']);
        $this->assertSame('2026-12-29', $twoBags['due_date']);
    }

    public function test_acute_medicine_does_not_multiply_cycle_by_tablet_qty(): void
    {
        $item = new Item([
            'name' => 'Clavulanate Antibiotic Tab',
            'consumption_category' => ConsumptionReminder::CAT_ACUTE_MEDICINE,
            'default_cycle_days' => 9,
            'multiply_cycle_by_qty' => false,
        ]);

        $res = $this->service->resolveCycle($item, null, 10, null, null, '2026-12-01');
        $this->assertTrue($res['applicable']);
        $this->assertSame(9, $res['cycle_days']);
        $this->assertFalse($res['multiply_by_qty']);
    }

    public function test_staff_override_takes_strict_precedence(): void
    {
        $item = new Item([
            'name' => 'Royal Canin Adult 3kg',
            'consumption_category' => ConsumptionReminder::CAT_FOOD,
            'default_cycle_days' => 14,
            'multiply_cycle_by_qty' => true,
        ]);

        // Two dogs finishing 2 bags in 6 days -> staff enters 6 -> exact 6 days saved
        $res = $this->service->resolveCycle($item, null, 2, 6, null, '2026-12-01');
        $this->assertSame(6, $res['cycle_days']);
        $this->assertSame('staff_override', $res['source']);
        $this->assertSame('2026-12-07', $res['due_date']);
    }

    public function test_bulk_classifier_infers_pet_categories_accurately(): void
    {
        $food = new Item(['name' => 'Royal Canin Maxi Adult Dog Food 10kg']);
        $infFood = $this->service->inferClassificationFromItem($food);
        $this->assertSame(ConsumptionReminder::CAT_FOOD, $infFood['consumption_category']);
        $this->assertSame('Dog', $infFood['pet_species']);
        $this->assertSame(35, $infFood['default_cycle_days']);

        $bravecto = new Item(['name' => 'Bravecto Chewable Tablet Dog']);
        $infBravecto = $this->service->inferClassificationFromItem($bravecto);
        $this->assertSame(ConsumptionReminder::CAT_PREVENTIVE_CARE, $infBravecto['consumption_category']);
        $this->assertSame(90, $infBravecto['default_cycle_days']);

        $antibiotic = new Item(['name' => 'Clav Antibiotic Tablet Dog']);
        $infMed = $this->service->inferClassificationFromItem($antibiotic);
        $this->assertSame(ConsumptionReminder::CAT_ACUTE_MEDICINE, $infMed['consumption_category']);
        $this->assertFalse($infMed['multiply_cycle_by_qty']);

        $tonic = new Item(['name' => 'Liv.52 Pet Liver Tonic Syrup']);
        $infSup = $this->service->inferClassificationFromItem($tonic);
        $this->assertSame(ConsumptionReminder::CAT_SUPPLEMENT, $infSup['consumption_category']);
        $this->assertSame(30, $infSup['default_cycle_days']);
    }
}
