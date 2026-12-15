<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Models\User;
use App\Rules\DeliverableEmail;
use App\Services\EmailDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Tests\TestCase;

class AdminEmailSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::where('email', 'admin@bankmajalengka.co.id')->firstOrFail();
    }

    public function test_admin_can_send_test_email_and_view_email_logs(): void
    {
        Mail::fake();

        $this->actingAs($this->admin)
            ->from(route('admin.settings.index'))
            ->post(route('admin.settings.testEmail'), ['email' => 'uji@example.com'])
            ->assertRedirect(route('admin.settings.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('email_logs', [
            'recipient' => 'uji@example.com',
            'type' => 'test',
            'status' => 'sent',
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('Pemeriksaan Email & Log Pengiriman', false)
            ->assertSee('uji@example.com')
            ->assertSee('Uji pengiriman');
    }

    public function test_email_delivery_failures_are_saved_in_the_log(): void
    {
        $sent = app(EmailDeliveryService::class)->send(
            'gagal@example.com',
            'test',
            fn () => throw new RuntimeException('SMTP connection failed')
        );

        $this->assertFalse($sent);
        $this->assertDatabaseHas('email_logs', [
            'recipient' => 'gagal@example.com',
            'type' => 'test',
            'status' => 'failed',
            'error' => 'SMTP connection failed',
        ]);
    }

    public function test_test_email_requires_a_valid_recipient(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.settings.testEmail'), ['email' => 'not-an-email'])
            ->assertSessionHasErrors('email');

        $this->assertSame(0, EmailLog::count());
    }

    public function test_deliverable_email_rule_blocks_reserved_domains_in_production(): void
    {
        $this->assertTrue(DeliverableEmail::isBlockedDomain('example.com'));
        $this->assertTrue(DeliverableEmail::isBlockedDomain('sub.example.com'));
        $this->assertTrue(DeliverableEmail::isBlockedDomain('test.com'));
        $this->assertFalse(DeliverableEmail::isBlockedDomain('gmail.com'));

        $this->app->detectEnvironment(fn () => 'production');

        $validator = Validator::make(
            ['email' => 'audit@example.com'],
            ['email' => ['required', 'email:rfc,filter', new DeliverableEmail()]]
        );

        $this->assertTrue($validator->fails());

        $called = false;
        $sent = app(EmailDeliveryService::class)->send(
            'audit@example.com',
            'complaint_confirmation',
            function () use (&$called): void {
                $called = true;
            },
            'BM-ADU-TEST'
        );

        $this->assertFalse($sent);
        $this->assertFalse($called);
        $this->assertDatabaseHas('email_logs', [
            'recipient' => 'audit@example.com',
            'status' => 'failed',
            'reference' => 'BM-ADU-TEST',
        ]);
    }

    public function test_smtp_mailer_has_explicit_timeout_configured(): void
    {
        $this->assertGreaterThan(0, (int) config('mail.mailers.smtp.timeout'));
    }
}
