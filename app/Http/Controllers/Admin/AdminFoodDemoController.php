<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\FoodDemoSession;
use App\Models\RestaurantFoodPreference as Record;
use App\Support\DemoDietaryDataset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The switch (and the guide) for the food-restrictions demonstration mode. Only a signed-in DOT administrator reaches it; the audit log records each change. */
class AdminFoodDemoController extends Controller
{
    public function show(Request $request): View
    {
        // The dataset is computed whether or not the mode is on, so the page can show what it holds.
        DemoDietaryDataset::flush();

        return view('admin.food-demo', [
            'on' => $request->session()->get(FoodDemoSession::KEY) === true,
            'serverOn' => (bool) config('food_restrictions.demo_mode') && $request->session()->get(FoodDemoSession::KEY) !== true,
            'summary' => DemoDietaryDataset::summary(),
            'labels' => Record::attributes(),
            'scenarios' => \App\Support\FoodDemoScenarios::all(),
        ]);
    }

    public function toggle(Request $request): RedirectResponse
    {
        $on = $request->boolean('enable');
        $on ? $request->session()->put(FoodDemoSession::KEY, true) : $request->session()->forget(FoodDemoSession::KEY);

        return redirect()->route('admin.food-demo')->with('status', $on
            ? 'Demonstration mode is ON for your session only. Open the trip planner in this browser to use it.'
            : 'Demonstration mode is OFF.');
    }
}
