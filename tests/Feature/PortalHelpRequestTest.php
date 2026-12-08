<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\SupportRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** "Contact the system administrator" opens a form whose messages are read in the admin console. */
class PortalHelpRequestTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $o = []): array
    {
        return $o + ['topic' => 'password', 'name' => 'Ana Reyes', 'email' => 'ana@inn.example', 'business_name' => 'Reyes Inn',
            'message' => 'I forgot the password for my partner account.'];
    }

    private function admin(): AdminUser
    {
        return AdminUser::create(['email' => 'admin@dot.test', 'password_hash' => Hash::make('admin-pass-123'), 'full_name' => 'Admin', 'role' => 'super_admin']);
    }

    public function test_the_sign_in_page_links_to_the_form_instead_of_an_email_app(): void
    {
        $html = $this->get('/portal/login')->assertOk()->getContent();

        $this->assertStringContainsString(route('portal.help'), $html);
        $this->assertStringContainsString(route('portal.help', ['topic' => 'password']), str_replace('&amp;', '&', $html));
        // The site footer keeps its own contact address; the sign-in page's two help links no longer open an email app.
        $this->assertStringNotContainsString('sign-in%20help', $html);
        $this->assertStringNotContainsString('password%20reset', $html);
    }

    public function test_the_form_opens_on_the_topic_from_the_link_and_ignores_an_unknown_one(): void
    {
        $this->get('/portal/help?topic=password')->assertOk()->assertSee('value="password" selected', false);
        $this->get('/portal/help?topic=nonsense')->assertOk()->assertSee('value="cannot_sign_in" selected', false);
    }

    public function test_a_message_is_saved_open_and_the_sender_sees_it_was_sent(): void
    {
        $this->post('/portal/help', $this->payload())->assertRedirect(route('portal.help'));

        $this->assertDatabaseHas('support_requests', ['email' => 'ana@inn.example', 'topic' => 'password', 'status' => 'open']);
        $this->get('/portal/help')->assertSee('Message sent');
    }

    public function test_bad_input_and_bots_are_refused(): void
    {
        $this->post('/portal/help', $this->payload(['message' => 'short']))->assertSessionHasErrors('message');
        $this->post('/portal/help', $this->payload(['email' => 'not-an-email']))->assertSessionHasErrors('email');
        $this->post('/portal/help', $this->payload(['topic' => 'bogus']))->assertSessionHasErrors('topic');
        $this->post('/portal/help', $this->payload(['website' => 'http://spam.example']))->assertSessionHasErrors('website');

        $this->assertDatabaseCount('support_requests', 0);
    }

    public function test_the_form_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/portal/help', $this->payload());
        }

        $this->post('/portal/help', $this->payload())->assertStatus(429);
        $this->assertDatabaseCount('support_requests', 5);
    }

    public function test_only_an_admin_reads_them_and_can_mark_one_resolved(): void
    {
        $r = SupportRequest::create($this->payload() + ['status' => 'open']);

        $this->get('/portal/admin/support-requests')->assertRedirect('/portal/login');
        $this->post("/portal/admin/support-requests/{$r->id}/resolve")->assertRedirect('/portal/login');

        $this->actingAs($this->admin(), 'admin');
        $this->get('/portal/admin/support-requests')->assertOk()->assertSee('Ana Reyes')->assertSee('ana@inn.example')->assertSee('I forgot the password');
        $this->post("/portal/admin/support-requests/{$r->id}/resolve")->assertRedirect();

        $this->assertSame('resolved', $r->fresh()->status);
        $this->assertNotNull($r->fresh()->resolved_at);
        $this->get('/portal/admin/support-requests')->assertSee('No open requests');
        $this->get('/portal/admin/support-requests?show=resolved')->assertSee('Ana Reyes');
    }
}
