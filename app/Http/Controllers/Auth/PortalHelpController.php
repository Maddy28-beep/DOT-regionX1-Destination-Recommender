<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SupportRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** "Contact the system administrator": a short form that lands in the admin console, for people who cannot sign in. */
class PortalHelpController extends Controller
{
    public function show(Request $request): View
    {
        $topic = $request->query('topic');

        return view('auth.portal-help', [
            'topic' => array_key_exists($topic, SupportRequest::TOPICS) ? $topic : 'cannot_sign_in',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'business_name' => ['nullable', 'string', 'max:150'],
            'topic' => ['required', Rule::in(array_keys(SupportRequest::TOPICS))],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            // A field no person sees: a bot that fills every box fills this one too.
            'website' => ['nullable', 'max:0'],
        ]);

        unset($data['website']);
        SupportRequest::create($data + ['status' => 'open']);

        return redirect()->route('portal.help')->with('help_sent', true);
    }
}
