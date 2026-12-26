<?php

namespace Tests\Feature;

use App\Mail\ComplaintStatusUpdatedMail;
use App\Mail\ComplaintSubmittedMail;
use App\Mail\ComplaintSubmittedNotificationMail;
use App\Models\Complaint;
use App\Models\Setting;
use App\Models\User;
use App\Services\AntiFraudService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ComplaintTest extends TestCase
{
    use RefreshDatabase;

    protected AntiFraudService $antiFraud;

    protected function setUp(): void
    {
        parent::setUp();
        $this->antiFraud = new AntiFraudService();
    }

    public function test_can_generate_anti_fraud_captcha(): void
    {
        $response = $this->getJson('/captcha/generate');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonStructure([
                'success',
                'data' => [
                    'question',
                    'captcha_token',
                    'form_load_token',
                ],
            ]);
    }

    public function test_captcha_supports_all_basic_arithmetic_operators(): void
    {
        $operators = [];

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $captcha = $this->antiFraud->generateCaptcha();
            preg_match('/^(\d+) ([+\-×÷]) (\d+) = \?$/u', $captcha['question'], $matches);

            $this->assertCount(4, $matches);
            [, $left, $operator, $right] = $matches;
            $left = (int) $left;
            $right = (int) $right;
            $operators[$operator] = true;

            if ($operator === '÷') {
                $this->assertSame(0, $left % $right);
            }

            $answer = match ($operator) {
                '+' => $left + $right,
                '-' => $left - $right,
                '×' => $left * $right,
                '÷' => intdiv($left, $right),
            };

            $this->assertTrue($this->antiFraud->verifyCaptcha($captcha['token'], (string) $answer));
        }

        $this->assertEqualsCanonicalizing(['+', '-', '×', '÷'], array_keys($operators));
    }

    public function test_complaint_form_has_matching_refreshable_captcha(): void
    {
        $response = $this->get('/pengaduan');

        $response->assertOk()
            ->assertSee('<strong class="font-bold">Konfirmasi Keamanan.</strong>', false)
            ->assertSee('Mohon selesaikan hitungan sederhana di samping ini untuk melanjutkan.')
            ->assertSee('id="complaint-captcha-refresh"', false)
            ->assertSee('id="complaint-captcha-answer" name="captcha_answer" type="number" required', false)
            ->assertSee('id="complaint-captcha-token" type="hidden" name="captcha_token"', false)
            ->assertSee('id="complaint-form-load-token" type="hidden" name="form_load_token"', false)
            ->assertSee('captcha\/generate', false);
    }

    public function test_complaint_submission_fails_if_captcha_invalid(): void
    {
        $response = $this->postJson('/pengaduan', [
            'nama' => 'Nasabah Majalengka',
            'email' => 'nasabah@example.com',
            'telepon' => '081234567890',
            'kategori' => 'pelayanan',
            'judul' => 'Kendala Layanan Teller',
            'isi_pengaduan' => 'Uraian pengaduan lengkap nasabah mengenai transaksi perbankan.',
            'captcha_token' => 'invalid-token',
            'captcha_answer' => '999',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_complaint_submission_fails_if_anti_fraud_honeypot_triggered(): void
    {
        $captcha = $this->antiFraud->generateCaptcha();
        $token = $captcha['token'];
        $decrypted = json_decode(Crypt::decryptString($token), true);
        $answer = $decrypted['ans'];

        $response = $this->postJson('/pengaduan', [
            'nama' => 'Spam Bot',
            'email' => 'bot@spammer.com',
            'telepon' => '081234567890',
            'kategori' => 'pelayanan',
            'judul' => 'Spam Link',
            'isi_pengaduan' => 'This is automated bot spam submission.',
            'captcha_token' => $token,
            'captcha_answer' => $answer,
            'website_hp' => 'http://spam-link.com', // Honeypot filled!
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_successful_complaint_submission_generates_unique_code_and_dispatches_email(): void
    {
        Mail::fake();
        Setting::set('email_official', 'kontak@bankmajalengka.co.id');

        $captcha = $this->antiFraud->generateCaptcha();
        $token = $captcha['token'];
        $decrypted = json_decode(Crypt::decryptString($token), true);
        $answer = $decrypted['ans'];

        $response = $this->postJson('/pengaduan', [
            'nama' => 'Ahmad Fauzi',
            'email' => 'ahmad.fauzi@example.com',
            'telepon' => '081298765432',
            'nomor_rekening' => '1029384756',
            'kategori' => 'transaksi',
            'judul' => 'Keterlambatan Konfirmasi Setoran Tunai',
            'isi_pengaduan' => 'Setoran tunai pada kantor kas Kadipaten belum terupdate pada buku tabungan saya.',
            'captcha_token' => $token,
            'captcha_answer' => $answer,
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'ticket_code',
                    'nama',
                    'email',
                    'kategori',
                    'judul',
                    'status',
                    'status_label',
                    'tanggal',
                ],
            ]);

        $ticketCode = $response->json('data.ticket_code');
        $this->assertStringStartsWith('BM-ADU-', $ticketCode);

        // Verify Complaint created in Database
        $this->assertDatabaseHas('complaints', [
            'ticket_code' => $ticketCode,
            'nama' => 'Ahmad Fauzi',
            'email' => 'ahmad.fauzi@example.com',
            'status' => 'diproses',
        ]);

        // Verify Email dispatched
        Mail::assertSent(ComplaintSubmittedMail::class, function ($mail) use ($ticketCode) {
            return $mail->complaint->ticket_code === $ticketCode
                && $mail->complaint->status === 'diproses'
                && $mail->hasTo('ahmad.fauzi@example.com');
        });
        Mail::assertSent(ComplaintSubmittedNotificationMail::class, function ($mail) use ($ticketCode) {
            return $mail->complaint->ticket_code === $ticketCode
                && $mail->hasTo('kontak@bankmajalengka.co.id');
        });

        $this->assertDatabaseHas('email_logs', [
            'recipient' => 'ahmad.fauzi@example.com',
            'type' => 'complaint_confirmation',
            'reference' => $ticketCode,
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('email_logs', [
            'recipient' => 'kontak@bankmajalengka.co.id',
            'type' => 'complaint_notification',
            'reference' => $ticketCode,
            'status' => 'sent',
        ]);
    }

    public function test_can_check_complaint_status_with_valid_unique_code(): void
    {
        $complaint = Complaint::create([
            'ticket_code' => 'BM-ADU-20261104-9876',
            'nama' => 'Siti Nurhaliza',
            'email' => 'siti@example.com',
            'telepon' => '081234567890',
            'kategori' => 'kredit',
            'judul' => 'Pertanyaan Syarat Agunan',
            'isi_pengaduan' => 'Ingin menanyakan kejelasan dokumen agunan tanah.',
            'status' => 'ditindaklanjuti',
            'catatan_petugas' => 'Petugas analis kredit sedang memeriksa kelengkapan sertifikat di kantor kas.',
        ]);

        $response = $this->getJson("/pengaduan/status?code={$complaint->ticket_code}");

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'ticket_code' => 'BM-ADU-20261104-9876',
                    'nama' => 'Siti Nurhaliza',
                    'status' => 'ditindaklanjuti',
                    'status_label' => 'Ditindaklanjuti',
                    'catatan_petugas' => 'Petugas analis kredit sedang memeriksa kelengkapan sertifikat di kantor kas.',
                ],
            ]);
    }

    public function test_admin_single_administrator_restriction(): void
    {
        $singleAdmin = User::create([
            'name' => 'Administrator Utama Bank Majalengka',
            'email' => 'admin@bankmajalengka.co.id',
            'password' => Hash::make('password'),
            'role' => 'admin',
        ]);

        $unauthorizedUser = User::create([
            'name' => 'Nasabah Biasa',
            'email' => 'nasabah.umum@example.com',
            'password' => Hash::make('password'),
            'role' => 'nasabah',
        ]);

        // Unauthorized user cannot access complaints module
        $responseUnauthorized = $this->actingAs($unauthorizedUser)->get('/admin/complaints');
        $responseUnauthorized->assertStatus(403);

        // Authorized single administrator can access complaints module
        $responseAuthorized = $this->actingAs($singleAdmin)->get('/admin/complaints');
        $responseAuthorized->assertStatus(200);
    }

    public function test_admin_can_update_complaint_status_and_notify_user_via_email(): void
    {
        Mail::fake();

        $admin = User::create([
            'name' => 'Administrator Utama Bank Majalengka',
            'email' => 'admin@bankmajalengka.co.id',
            'password' => Hash::make('password'),
            'role' => 'admin',
        ]);

        $complaint = Complaint::create([
            'ticket_code' => 'BM-ADU-20261104-1122',
            'nama' => 'Budi Hendrawan',
            'email' => 'budi@example.com',
            'telepon' => '081234567890',
            'kategori' => 'pelayanan',
            'judul' => 'Komplain Pelayanan',
            'isi_pengaduan' => 'Uraian pengaduan komplain pelayanan.',
            'status' => 'diproses',
        ]);

        $response = $this->actingAs($admin)->put("/admin/complaints/{$complaint->id}/status", [
            'status' => 'selesai',
            'catatan_petugas' => 'Keluhan telah diselesaikan secara damai dan dana telah dikreditkan kembali ke rekening.',
            'send_email' => 1,
        ]);

        $response->assertRedirect(route('admin.complaints.show', $complaint));

        $complaint->refresh();
        $this->assertEquals('selesai', $complaint->status);
        $this->assertNotNull($complaint->tanggal_selesai);

        Mail::assertSent(ComplaintStatusUpdatedMail::class, function ($mail) {
            return $mail->complaint->status === 'selesai'
                && $mail->hasTo('budi@example.com');
        });
        $this->assertDatabaseHas('email_logs', [
            'recipient' => 'budi@example.com',
            'type' => 'complaint_status',
            'reference' => $complaint->ticket_code,
            'status' => 'sent',
        ]);
    }

    public function test_complaint_emails_render_valid_branded_html_and_tracking_links(): void
    {
        $complaint = Complaint::create([
            'ticket_code' => 'BM-ADU-20261111-9988',
            'nama' => 'Ratna Sari',
            'email' => 'ratna@example.com',
            'telepon' => '081399887766',
            'nomor_rekening' => '5544332211',
            'kategori' => 'pelayanan',
            'judul' => 'Antrean Teller Terlalu Panjang',
            'isi_pengaduan' => 'Mohon penambahan petugas teller pada saat jam istirahat siang.',
            'status' => 'diproses',
            'ip_address' => '127.0.0.1',
            'fraud_risk_level' => 'low',
        ]);

        // Customer Confirmation Email
        $customerHtml = (new ComplaintSubmittedMail($complaint))->render();
        $this->assertStringContainsString('BM-ADU-20261111-9988', $customerHtml);
        $this->assertStringContainsString('Ratna Sari', $customerHtml);
        $this->assertStringContainsString(route('pengaduan.page', ['code' => 'BM-ADU-20261111-9988']), $customerHtml);

        // Internal Bank Notification Email
        $internalHtml = (new ComplaintSubmittedNotificationMail($complaint))->render();
        $this->assertStringContainsString('Notifikasi Pengaduan Nasabah Baru', $internalHtml);
        $this->assertStringContainsString('BM-ADU-20261111-9988', $internalHtml);
        $this->assertStringContainsString('081399887766', $internalHtml);
        $this->assertStringContainsString(route('admin.complaints.show', $complaint), $internalHtml);
    }

    public function test_mail_test_artisan_command_executes_successfully(): void
    {
        Mail::fake();

        $this->artisan('mail:test', ['to' => 'test@bankmajalengka.co.id'])
            ->expectsOutputToContain('Menguji koneksi SMTP')
            ->expectsOutputToContain('BERHASIL!')
            ->assertExitCode(0);

        Mail::assertSent(\Illuminate\Mail\Mailable::class, 0); // Sent via Mail::raw
    }

    /**
     * White-Box Path 1 (1 -> 2 -> 3 -> 14): Rate Limiter rejects after 5 attempts within 15 minutes.
     */
    public function test_complaint_submission_rate_limiter_blocks_after_five_attempts(): void
    {
        $rateKey = 'complaint-submit:127.0.0.1';
        RateLimiter::clear($rateKey);

        for ($i = 0; $i < 5; $i++) {
            $response = $this->postJson('/pengaduan', [
                'captcha_token' => 'invalid-token',
                'captcha_answer' => '0',
            ]);
            $response->assertStatus(422);
        }

        $blockedResponse = $this->postJson('/pengaduan', [
            'captcha_token' => 'invalid-token',
            'captcha_answer' => '0',
        ]);

        $blockedResponse->assertStatus(429)
            ->assertJson([
                'success' => false,
            ]);

        RateLimiter::clear($rateKey);
    }

    /**
     * White-Box Path 4 (1 -> 2 -> 4 -> 6 -> 8 -> 9 -> 14): Validation rejects invalid fields after CAPTCHA passes.
     */
    public function test_complaint_submission_fails_validation_with_valid_captcha(): void
    {
        RateLimiter::clear('complaint-submit:127.0.0.1');
        $captcha = $this->solveCaptcha();

        $response = $this->postJson('/pengaduan', [
            'nama' => 'Dedi Kurniawan',
            'email' => 'dedi@example.com',
            'telepon' => '081234567890',
            'kategori' => 'layanan',
            'judul' => 'Uji Validasi',
            'isi_pengaduan' => 'Pendek', // < 10 chars fails validation
            'captcha_token' => $captcha['token'],
            'captcha_answer' => $captcha['answer'],
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
            ])
            ->assertJsonStructure([
                'errors' => ['isi_pengaduan'],
            ]);
    }

    /**
     * White-Box Path 5 (1 -> 2 -> 4 -> 6 -> 8 -> 10 -> 11 -> 12 -> 13 -> 14): Valid submission with attachment stored.
     */
    public function test_successful_complaint_submission_stores_attachment_file(): void
    {
        RateLimiter::clear('complaint-submit:127.0.0.1');
        Mail::fake();
        Storage::fake('public');
        Setting::set('email_official', 'kontak@bankmajalengka.co.id');

        $captcha = $this->solveCaptcha();
        $file = UploadedFile::fake()->create('bukti_transaksi.pdf', 120, 'application/pdf');

        $response = $this->post('/pengaduan', [
            'nama' => 'Rina Kartika',
            'email' => 'rina@example.com',
            'telepon' => '081223344556',
            'kategori' => 'transaksi',
            'judul' => 'Bukti Struk Transfer',
            'isi_pengaduan' => 'Melampirkan bukti struk transaksi untuk pemeriksaan lebih lanjut oleh petugas.',
            'lampiran' => $file,
            'captcha_token' => $captcha['token'],
            'captcha_answer' => $captcha['answer'],
        ], ['Accept' => 'application/json']);

        $response->assertStatus(201)
            ->assertJson(['success' => true]);

        $ticketCode = $response->json('data.ticket_code');
        $complaint = Complaint::where('ticket_code', $ticketCode)->firstOrFail();

        $this->assertNotNull($complaint->lampiran);
        $this->assertStringStartsWith('complaints/ADU_', $complaint->lampiran);
        Storage::disk('public')->assertExists($complaint->lampiran);
    }

    private function solveCaptcha(): array
    {
        $captcha = $this->antiFraud->generateCaptcha();
        $decrypted = json_decode(Crypt::decryptString($captcha['token']), true);

        return [
            'token' => $captcha['token'],
            'answer' => (string) $decrypted['ans'],
        ];
    }
}
