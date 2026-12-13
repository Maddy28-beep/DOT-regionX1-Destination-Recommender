<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The messages people send from the portal sign-in page when they cannot get in. */
class AdminSupportRequestController extends Controller
{
    public function index(Request $request): View
    {
        $show = $request->query('show') === 'resolved' ? 'resolved' : 'open';

        return view('admin.support-requests', [
            'requests' => SupportRequest::where('status', $show)->latest('id')->paginate(20)->withQueryString(),
            'show' => $show,
            'openCount' => SupportRequest::where('status', 'open')->count(),
        ]);
    }

    public function resolve(SupportRequest $supportRequest): RedirectResponse
    {
        $supportRequest->update(['status' => 'resolved', 'resolved_at' => now()]);

        return back()->with(\App\Support\Toast::success('Marked as resolved'));
    }
}
