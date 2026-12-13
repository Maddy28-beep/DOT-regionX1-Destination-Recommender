<?php

namespace Tests\Feature;

use App\Console\Commands\FillDemoListingGaps;
use App\Models\Destination;
use App\Support\OpeningHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FillDemoListingGapsTest extends TestCase
{
    use RefreshDatabase;

    private function row(): array
    {
        $rows = json_decode(file_get_contents(base_path(FillDemoListingGaps::FILE)), true)['updates'];

        return collect($rows)->first(fn ($r) => $r['kind'] === 'destination' && isset($r['fill']['hours'], $r['fill']['latitude'], $r['fill']['visit_duration']));
    }

    public function test_only_empty_fields_are_filled_and_undo_removes_only_those(): void
    {
        $row = $this->row();
        $place = Destination::create(['slug' => $row['slug'], 'name' => $row['name'], 'location' => 'X', 'type' => 'Nature & Adventure', 'is_accredited' => false, 'visit_duration' => '37 minutes']);

        $this->artisan('listings:fill-demo-gaps')->assertSuccessful();
        $this->assertNull($place->fresh()->hours, 'a dry run writes nothing');

        $this->artisan('listings:fill-demo-gaps', ['--apply' => true])->assertSuccessful();
        $this->assertSame($row['fill']['hours'], $place->fresh()->hours);
        $this->assertSame('37 minutes', $place->fresh()->visit_duration, 'a value on record wins');
        $this->assertEqualsWithDelta($row['fill']['latitude'], (float) $place->fresh()->latitude, 0.000001);

        $this->artisan('listings:fill-demo-gaps', ['--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame([null, null, '37 minutes'], [$place->fresh()->hours, $place->fresh()->latitude, $place->fresh()->visit_duration]);
    }

    public function test_every_filled_value_can_be_used_by_the_planner(): void
    {
        foreach (json_decode(file_get_contents(base_path(FillDemoListingGaps::FILE)), true)['updates'] as $row) {
            if (isset($row['fill']['hours'])) {
                $this->assertNotEmpty(OpeningHours::windowsOn($row['fill']['hours'], now()->next('Wednesday')), $row['name']);
            }
            if (isset($row['fill']['latitude'])) {
                $this->assertTrue($row['fill']['latitude'] > 5.2 && $row['fill']['latitude'] < 8.2 && $row['fill']['longitude'] > 125.0 && $row['fill']['longitude'] < 126.7, $row['name']);
            }
        }
    }
}
