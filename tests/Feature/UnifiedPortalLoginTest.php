<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\EstablishmentAccount;
use App\Models\SystemAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Admins and partners sign in at one form; the account decides where it leads. */
class UnifiedPortalLoginTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): AdminUser
    {
        return AdminUser::create(['email' => 'admin@dot.test', 'password_hash' => Hash::make('admin-pass-123'), 'full_name' => 'Admin', 'role' => 'super_admin']);
    }

    private function partner(string $status = 'approved'): EstablishmentAccount
    {
        return EstablishmentAccount::create([
            'business_name' => 'Unified Inn', 'listing_kind' => 'accommodation', 'portal_key' => (string) Str::uuid(),
            'email' => 'partner@test.example.com', 'password_hash' => Hash::make('partner-pass-123'), 'contact_person' => 'P',
            'contact_number' => '0917', 'status' => $status, 'submitted_at' => now(),
        ]);
    }

    public function test_the_form_has_no_account_type_choice(): void
    {
        $html = $this->get('/portal/login')->assertOk()->getContent();

        $this->assertStringNotContainsString('name="portal"', $html);
        $this->assertStringNotContainsString('DOT Admin</a>', $html);
        $this->assertStringContainsString('>Sign in</button>', $html);
    }

    public function test_an_admin_signs_in_without_saying_what_they_are(): void
    {
        $this->admin();

        $this->post('/portal/login', ['identifier' => 'admin@dot.test', 'password' => 'admin-pass-123'])->assertRedirect(route('admin.overview'));

        $this->assertAuthenticated('admin');
        $this->assertGuest('establishment');
    }

    public function test_an_approved_partner_signs_in_without_saying_what_they_are(): void
    {
        $this->admin();
        $this->partner();

        $this->post('/portal/login', ['identifier' => 'partner@test.example.com', 'password' => 'partner-pass-123'])->assertRedirect(route('establishment.overview'));

        $this->assertAuthenticated('establishment');
        $this->assertGuest('admin');
        $this->assertDatabaseCount('system_audit_logs', 0); // a partner signing in leaves nothing in the admin audit log
    }

    public function test_wrong_details_get_one_answer_whoever_they_belong_to(): void
    {
        $this->admin();
        $this->partner();

        foreach (['admin@dot.test', 'partner@test.example.com', 'nobody@test.example.com'] as $who) {
            $this->post('/portal/login', ['identifier' => $who, 'password' => 'wrong-guess-123'])
                ->assertSessionHasErrors(['identifier' => 'Those credentials do not match our records.']);
        }
        $this->assertGuest('admin');
        $this->assertGuest('establishment');
    }

    public function test_a_failed_attempt_on_a_real_admin_is_still_audited(): void
    {
        $admin = $this->admin();

        $this->post('/portal/login', ['identifier' => 'admin@dot.test', 'password' => 'wrong-guess-123']);

        $this->assertDatabaseHas('system_audit_logs', ['admin_id' => $admin->id, 'action' => 'login_failed']);
    }

    public function test_a_pending_partner_with_the_right_password_is_told_so_and_not_signed_in(): void
    {
        $this->partner('pending');

        $this->post('/portal/login', ['identifier' => 'partner@test.example.com', 'password' => 'partner-pass-123'])->assertSessionHasErrors('identifier');

        $this->assertGuest('establishment');
    }
}
