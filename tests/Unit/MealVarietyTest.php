<?php
namespace Tests\Unit;

use App\Models\TouristPreference;
use App\Services\Recommendation\MealVariety;
use PHPUnit\Framework\TestCase;

class MealVarietyTest extends TestCase
{
    private function order(int $id,int $variation=0): array
    {
        $p=new TouristPreference();$p->id=$id;$p->variation=$variation;$seed=MealVariety::seed($p);
        $ids=range(1,8);usort($ids,fn($a,$b)=>MealVariety::tieBreak($a,$seed,1)<=>MealVariety::tieBreak($b,$seed,1));return $ids;
    }
    public function test_rebuilding_the_same_plan_keeps_the_same_meal_order(): void
    {
        $this->assertSame($this->order(10),$this->order(10));
    }
    public function test_a_new_trip_or_requested_variation_can_change_the_order(): void
    {
        $this->assertNotSame($this->order(10),$this->order(11));
        $this->assertNotSame($this->order(10),$this->order(10,1));
    }
    public function test_generating_another_visitors_plan_does_not_change_the_first_plan(): void
    {
        $first=$this->order(10);$this->order(11,4);$this->assertSame($first,$this->order(10));
    }
}
