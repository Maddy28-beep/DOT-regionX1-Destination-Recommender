<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Destination;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use App\Support\DemoDietaryDataset;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The Global Demonstration Mode switch (and the guide). Only a signed-in DOT administrator reaches it (the portal/admin route group);
 * the audit log records each change. The switch is a row in feature_flags, read by App\Http\Middleware\FoodDemoSession on every request.
 */
class AdminFoodDemoController extends Controller
{
    public function show(Request $request): View
    {
        // The dataset is computed whether or not the mode is on, so the page can show what it holds.
        DemoDietaryDataset::flush();

        $count = fn (string $model) => $model::withoutGlobalScope('demonstration')->publiclyVisible()
            ->selectRaw('is_demonstration, count(*) as n')->groupBy('is_demonstration')->pluck('n', 'is_demonstration');
        $split = fn ($c) => ['real' => (int) ($c[0] ?? $c['0'] ?? $c[''] ?? 0), 'demo' => (int) ($c[1] ?? $c['1'] ?? 0)];

        return view('admin.food-demo', [
            'on' => Features::on(Features::GLOBAL_DEMO_MODE),
            'serverOn' => (bool) app()->bound('food_demo.server') && app('food_demo.server'),
            'changedAt' => Features::changedAt(Features::GLOBAL_DEMO_MODE),
            'counts' => ['destinations' => $split($count(Destination::class)), 'restaurants' => $split($count(Restaurant::class))],
            'summary' => DemoDietaryDataset::summary(),
            'labels' => Record::attributes(),
            'scenarios' => \App\Support\FoodDemoScenarios::all(),
        ]);
    }

    public function toggle(Request $request): RedirectResponse
    {
        $on = $request->boolean('enable');
        Features::set(Features::GLOBAL_DEMO_MODE, $on);
        $request->attributes->set('audit_record_id', Features::GLOBAL_DEMO_MODE.'='.($on ? 'on' : 'off'));

        return redirect()->route('admin.food-demo')->with('status', $on
            ? 'Global demonstration mode is ON. Every visitor on every device now sees the demonstration catalogue, with the banner.'
            : 'Global demonstration mode is OFF. Everyone is back to the real records on their next page.');
    }
}
