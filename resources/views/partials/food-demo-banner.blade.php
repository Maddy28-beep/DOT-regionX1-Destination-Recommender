@if (config('food_restrictions.demo_mode'))
    {{-- Inside the fixed topbar (like the advisory ribbon), so it is never covered and the spacer below counts its height. --}}
    <div class="food-demo-banner" role="status" style="background:#fff4d6;color:#5c3d00;border-bottom:1px solid #e6c36a;padding:6px 12px;font:600 .8rem/1.4 Poppins,sans-serif;text-align:center;">Demonstration mode: dietary information is made-up sample data, not real (simulated, not verified).
        @if (session(\App\Http\Middleware\FoodDemoSession::LINK_KEY) !== null && ! auth('admin')->check())
            <form method="POST" action="{{ route('food-demo.leave') }}" style="display:inline;">@csrf<button type="submit" style="background:none;border:0;padding:0;color:inherit;text-decoration:underline;font:inherit;cursor:pointer;">Exit demonstration</button></form>
        @else
            <a href="{{ route('admin.food-demo') }}">Turn off</a>
        @endif
    </div>
@endif
