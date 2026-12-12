<?php
// Fills empty restaurants.opening_hours from database/data/restaurant-hours-osm-2026-12-12/hours.json. Dry run unless --apply.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$apply = in_array('--apply', $argv, true);
if ($apply && DB::connection()->getDriverName() !== 'sqlite') { fwrite(STDERR, "Local SQLite only.\n"); exit(1); }
$rows = json_decode(file_get_contents(__DIR__.'/../database/data/restaurant-hours-osm-2026-12-12/hours.json'), true);
$todo = []; $skip = [];
foreach ($rows as $r) {
    $cur = DB::table('restaurants')->where('id', $r['restaurant_id'])->first(['name', 'opening_hours']);
    if (! $cur || $cur->name !== $r['name']) { $skip[] = [$r['restaurant_id'], 'name differs or missing']; continue; }
    if (filled($cur->opening_hours)) { $skip[] = [$r['restaurant_id'], 'already has hours']; continue; }
    $todo[] = $r;
}
if ($apply && $todo) {
    $backup = 'restaurant-hours-before-'.date('Ymd-His').'.sqlite';
    DB::statement('VACUUM INTO ?', [storage_path('app/'.$backup)]);
    DB::transaction(fn () => array_map(fn ($r) => DB::table('restaurants')->where('id', $r['restaurant_id'])->where(fn ($q) => $q->whereNull('opening_hours')->orWhere('opening_hours', ''))->update(['opening_hours' => $r['opening_hours']]), $todo));
    echo json_encode(['backup' => $backup]), "\n";
}
echo json_encode(['apply' => $apply, 'fill' => count($todo), 'skipped' => $skip]), "\n";
