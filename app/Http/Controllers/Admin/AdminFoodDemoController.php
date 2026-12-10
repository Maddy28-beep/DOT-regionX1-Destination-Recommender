<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\FoodDemoSession;
use App\Models\FoodDemoLink;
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
            'links' => $links = FoodDemoLink::orderByDesc('created_at')->limit(30)->get(),
            'qr' => $links->filter->isActive()->mapWithKeys(fn ($l) => [$l->id => $l->url() ? $this->qr($l->url()) : null]),
            'durations' => FoodDemoLink::DURATIONS,
            'defaultMinutes' => FoodDemoLink::DEFAULT_MINUTES,
            'newLinkId' => session('new_link'),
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

    /** Creates a temporary link a panel can open on any device; it carries the demonstration dataset and nothing else. */
    public function issueLink(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'minutes' => ['required', 'integer', 'in:'.implode(',', array_keys(FoodDemoLink::DURATIONS))],
            'label' => ['nullable', 'string', 'max:80'],
        ]);

        $link = FoodDemoLink::issue((int) $data['minutes'], $data['label'] ?? null, (string) $request->user('admin')->getKey());
        $request->attributes->set('audit_record_id', (string) $link->getKey());

        return redirect()->route('admin.food-demo')->with('status', 'Demonstration link created. Copy it below and share it.')->with('new_link', $link->id);
    }

    /** Ends a link at once: every device using it loses demonstration mode on its next page. */
    public function revokeLink(Request $request, FoodDemoLink $link): RedirectResponse
    {
        $link->revoke();
        $request->attributes->set('audit_record_id', (string) $link->getKey());

        return redirect()->route('admin.food-demo')->with('status', 'Demonstration link revoked. Anyone using it is back to the normal planner.');
    }

    /** A QR code of the link, so a panelist can open it from a phone by pointing the camera at the screen. */
    private function qr(string $url): string
    {
        return (new \Endroid\QrCode\Builder\Builder(writer: new \Endroid\QrCode\Writer\SvgWriter(), data: $url, size: 220, margin: 6))->build()->getDataUri();
    }
}
