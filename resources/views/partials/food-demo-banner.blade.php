@if (config('food_restrictions.demo_mode') && ! \App\Support\DemoPresentation::hidesLabels())
    {{-- Inside the fixed topbar (like the advisory ribbon), so it is never covered and the spacer below counts its height. --}}
    <div class="food-demo-banner" role="status" style="background:#fff4d6;color:#5c3d00;border-bottom:1px solid #e6c36a;padding:6px 12px;font:600 .8rem/1.4 Poppins,sans-serif;text-align:center;">Demonstration mode: the extra destinations and restaurants and all dietary and allergy information are simulated records for academic demonstration and testing. They are not verified real-world travel or allergy recommendations.
        @if (auth('admin')->check())
            <a href="{{ route('admin.food-demo') }}">Manage</a>
        @endif
    </div>
@endif
