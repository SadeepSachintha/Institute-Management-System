<?php

namespace Tests\Feature;

use App\Models\Faculty;
use App\Models\Fee;
use App\Models\Grade;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\StripeWebhookEvent;
use App\Models\Student;
use App\Models\User;
use App\Services\OidcTokenValidator;
use Carbon\Carbon;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $facultyAUser;
    protected Faculty $facultyA;
    protected Faculty $facultyB;
    protected Student $studentA;
    protected Student $studentB;
    protected Invoice $invoiceA;
    protected Invoice $invoiceB;
    protected Payment $paymentB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'email' => 'admin.sec@test.com',
            'password' => Hash::make('password'),
            'role' => 'admin',
        ]);

        $this->facultyAUser = User::create([
            'name' => 'Faculty A',
            'email' => 'faca@test.com',
            'password' => Hash::make('password'),
            'role' => 'faculty',
        ]);
        $this->facultyA = Faculty::create([
            'user_id' => $this->facultyAUser->id,
            'qualifications' => 'Ph.D.',
            'department' => 'CS',
            'max_teaching_hours' => 20,
        ]);

        $facultyBUser = User::create([
            'name' => 'Faculty B',
            'email' => 'facb@test.com',
            'password' => Hash::make('password'),
            'role' => 'faculty',
        ]);
        $this->facultyB = Faculty::create([
            'user_id' => $facultyBUser->id,
            'qualifications' => 'Ph.D.',
            'department' => 'Math',
            'max_teaching_hours' => 20,
        ]);

        $studentAUser = User::create([
            'name' => 'Student A',
            'email' => 'studenta@test.com',
            'password' => Hash::make('password'),
            'role' => 'student',
        ]);
        $this->studentA = Student::create([
            'user_id' => $studentAUser->id,
            'student_id' => 'TEMP-2026-1001',
            'status' => 'applicant',
        ]);

        $studentBUser = User::create([
            'name' => 'Student B',
            'email' => 'studentb@test.com',
            'password' => Hash::make('password'),
            'role' => 'student',
        ]);
        $this->studentB = Student::create([
            'user_id' => $studentBUser->id,
            'student_id' => 'STU-2026-1002',
            'status' => 'enrolled',
        ]);

        Grade::create([
            'student_id' => $this->studentB->id,
            'subject_name' => 'Algorithms',
            'assessment_name' => 'Midterm',
            'marks_obtained' => 91,
            'max_marks' => 100,
            'weight' => 0.30,
        ]);

        $fee = Fee::create([
            'name' => 'Tuition Fee',
            'amount' => 1500.00,
            'due_date' => '2026-07-31',
        ]);

        $this->invoiceA = Invoice::create([
            'student_id' => $this->studentA->id,
            'fee_id' => $fee->id,
            'amount' => 1500.00,
            'discount' => 0.00,
            'status' => 'unpaid',
        ]);

        $this->invoiceB = Invoice::create([
            'student_id' => $this->studentB->id,
            'fee_id' => $fee->id,
            'amount' => 1500.00,
            'discount' => 0.00,
            'status' => 'paid',
        ]);

        $this->paymentB = Payment::create([
            'invoice_id' => $this->invoiceB->id,
            'amount_paid' => 1500.00,
            'payment_method' => 'Stripe Checkout',
            'transaction_reference' => 'pi_existing_student_b',
            'payment_date' => Carbon::now(),
        ]);
    }

    public function test_stripe_webhook_rejects_missing_or_invalid_signature(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_test_secret_key_1234567890');

        $payload = json_encode([
            'id' => 'evt_unverified_1',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_1',
                    'payment_status' => 'paid',
                    'amount_total' => 150000,
                    'currency' => 'usd',
                    'metadata' => ['invoice_id' => (string) $this->invoiceA->id],
                ],
            ],
        ]);

        $this->postJson('/stripe/webhook', json_decode($payload, true))
            ->assertStatus(400);

        $this->withHeaders(['Stripe-Signature' => 't=12345,v1=deadbeef'])
            ->postJson('/stripe/webhook', json_decode($payload, true))
            ->assertStatus(400);

        $this->assertEquals(1, Payment::count());
        $this->assertEquals('unpaid', $this->invoiceA->fresh()->status);
    }

    public function test_stripe_webhook_valid_signature_credits_once_and_blocks_replay(): void
    {
        $secret = 'whsec_test_secret_key_1234567890';
        config()->set('services.stripe.webhook_secret', $secret);
        config()->set('services.stripe.currency', 'usd');

        $payload = json_encode([
            'id' => 'evt_valid_1',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_valid_1',
                    'payment_status' => 'paid',
                    'payment_intent' => 'pi_valid_intent_1',
                    'amount_total' => 150000,
                    'currency' => 'usd',
                    'metadata' => ['invoice_id' => (string) $this->invoiceA->id],
                ],
            ],
        ]);

        $timestamp = time();
        $sig = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

        $response = $this->call(
            'POST',
            '/stripe/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$sig}",
            ],
            $payload
        );

        $response->assertStatus(200)->assertJsonPath('success', true);
        $this->assertEquals('paid', $this->invoiceA->fresh()->status);
        $this->assertEquals('enrolled', $this->studentA->fresh()->status);
        $this->assertEquals(1, StripeWebhookEvent::where('event_id', 'evt_valid_1')->count());
        $this->assertEquals(2, Payment::count());

        // Replay exact same event.id
        $replayResponse = $this->call(
            'POST',
            '/stripe/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$sig}",
            ],
            $payload
        );

        $replayResponse->assertStatus(200)->assertJsonPath('duplicate', true);
        $this->assertEquals(2, Payment::count());

        // Replay via payment_intent.succeeded with same payment_intent ID
        $piPayload = json_encode([
            'id' => 'evt_valid_pi_2',
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id' => 'pi_valid_intent_1',
                    'amount_received' => 150000,
                    'currency' => 'usd',
                    'metadata' => ['invoice_id' => (string) $this->invoiceA->id],
                ],
            ],
        ]);
        $piSig = hash_hmac('sha256', "{$timestamp}.{$piPayload}", $secret);

        $piResponse = $this->call(
            'POST',
            '/stripe/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$piSig}",
            ],
            $piPayload
        );

        $piResponse->assertStatus(200)->assertJsonPath('duplicate', true);
        $this->assertEquals(2, Payment::count());
    }

    public function test_mock_stripe_callback_removed_and_sandbox_tampering_rejected(): void
    {
        $this->get('/api/finance/pay/mock-stripe-callback?invoice_id=' . $this->invoiceA->id . '&amount=1')
            ->assertStatus(404);

        $this->actingAs($this->studentA->user);

        $this->postJson('/api/finance/pay', [
            'invoice_id' => $this->invoiceA->id,
            'amount_paid' => 1.00,
            'payment_method' => 'Sandbox Card',
            'card_number' => '4111222233334444',
        ])->assertStatus(422);

        $this->assertEquals('unpaid', $this->invoiceA->fresh()->status);
    }

    public function test_sso_mock_disabled_and_open_redirect_blocked(): void
    {
        config()->set('services.keycloak.allow_mock', false);
        config()->set('services.keycloak.allowed_post_login_redirects', ['/dashboard', '/profile']);

        $this->get('/auth/sso/mock')->assertStatus(403);
        $this->get('/auth/sso/redirect?redirect_uri=https://evil.example.com')->assertStatus(400);
        $this->get('/auth/sso/redirect?redirect_uri=//evil.example.com')->assertStatus(400);
    }

    public function test_oidc_token_validator_verifies_signature_alg_iss_aud_exp_and_nonce(): void
    {
        $res = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        openssl_pkey_export($res, $privateKey);
        $details = openssl_pkey_get_details($res);

        $n = rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '=');
        $e = rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '=');
        $jwks = [
            'keys' => [[
                'kty' => 'RSA',
                'kid' => 'test-key-1',
                'use' => 'sig',
                'alg' => 'RS256',
                'n' => $n,
                'e' => $e,
            ]],
        ];

        config()->set('services.keycloak.base_url', 'https://sso.ims.test');
        config()->set('services.keycloak.realms', 'ims');
        config()->set('services.keycloak.client_id', 'ims-web');

        $validator = new OidcTokenValidator();
        $nonce = 'expected-nonce-123';

        $validPayload = [
            'iss' => 'https://sso.ims.test/realms/ims',
            'aud' => 'ims-web',
            'sub' => 'user-123',
            'email' => 'studenta@test.com',
            'email_verified' => true,
            'nonce' => $nonce,
            'iat' => time(),
            'exp' => time() + 300,
        ];

        $validJwt = JWT::encode($validPayload, $privateKey, 'RS256', 'test-key-1');
        $claims = $validator->validate($validJwt, $nonce, $jwks);
        $this->assertEquals('user-123', $claims->sub);

        // Wrong nonce
        $this->expectException(\RuntimeException::class);
        $validator->validate($validJwt, 'wrong-nonce', $jwks);
    }

    public function test_oidc_token_validator_rejects_alg_none_wrong_iss_wrong_aud_and_expired(): void
    {
        $res = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        openssl_pkey_export($res, $privateKey);
        $details = openssl_pkey_get_details($res);

        $jwks = [
            'keys' => [[
                'kty' => 'RSA',
                'kid' => 'test-key-1',
                'use' => 'sig',
                'alg' => 'RS256',
                'n' => rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '='),
                'e' => rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '='),
            ]],
        ];

        config()->set('services.keycloak.base_url', 'https://sso.ims.test');
        config()->set('services.keycloak.realms', 'ims');
        config()->set('services.keycloak.client_id', 'ims-web');

        $validator = new OidcTokenValidator();
        $nonce = 'nonce-abc';

        $b64 = fn (array $d) => rtrim(strtr(base64_encode(json_encode($d)), '+/', '-_'), '=');
        $noneToken = $b64(['alg' => 'none', 'typ' => 'JWT']) . '.' . $b64([
            'iss' => 'https://sso.ims.test/realms/ims',
            'aud' => 'ims-web',
            'sub' => 'user-123',
            'nonce' => $nonce,
            'exp' => time() + 300,
        ]) . '.';

        foreach ([
            $noneToken,
            JWT::encode([
                'iss' => 'https://evil.test/realms/ims',
                'aud' => 'ims-web',
                'sub' => 'u1',
                'nonce' => $nonce,
                'exp' => time() + 300,
            ], $privateKey, 'RS256', 'test-key-1'),
            JWT::encode([
                'iss' => 'https://sso.ims.test/realms/ims',
                'aud' => 'other-client',
                'sub' => 'u1',
                'nonce' => $nonce,
                'exp' => time() + 300,
            ], $privateKey, 'RS256', 'test-key-1'),
            JWT::encode([
                'iss' => 'https://sso.ims.test/realms/ims',
                'aud' => 'ims-web',
                'sub' => 'u1',
                'nonce' => $nonce,
                'exp' => time() - 60,
            ], $privateKey, 'RS256', 'test-key-1'),
        ] as $badToken) {
            $threw = false;
            try {
                $validator->validate($badToken, $nonce, $jwks);
            } catch (\RuntimeException $e) {
                $threw = true;
            }
            $this->assertTrue($threw, 'Expected invalid JWT to be rejected.');
        }
    }

    public function test_student_cannot_access_admin_or_faculty_mutations_or_other_student_records(): void
    {
        $this->actingAs($this->studentA->user);

        $this->postJson('/api/grades', [
            'student_id' => $this->studentA->id,
            'subject_name' => 'Algorithms',
            'assessment_name' => 'Final',
            'marks_obtained' => 100,
            'max_marks' => 100,
            'weight' => 0.5,
        ])->assertStatus(403);

        $this->postJson('/api/grades/bulk-import', [
            'file' => UploadedFile::fake()->createWithContent('grades.csv', "Student ID,Subject Name,Assessment Name,Marks Obtained,Max Marks,Weight\n"),
        ])->assertStatus(403);

        $this->postJson('/api/attendance', [])->assertStatus(403);
        $this->postJson('/api/timetable', [])->assertStatus(403);
        $this->postJson('/api/students', [])->assertStatus(403);
        $this->postJson("/api/students/{$this->studentA->id}/verify-document", ['status' => 'approved'])->assertStatus(403);
        $this->postJson("/api/finance/invoices/{$this->invoiceA->id}/verify-slip", ['status' => 'approve'])->assertStatus(403);
        $this->postJson('/api/finance/bill-batch', [])->assertStatus(403);
        $this->postJson('/api/settings', [])->assertStatus(403);
        $this->getJson('/api/audit-logs')->assertStatus(403);
        $this->postJson('/api/analytics/train')->assertStatus(403);
        $this->postJson('/api/faculty/leave/1/status', ['status' => 'approved'])->assertStatus(403);

        // IDOR checks on Student B's records
        $this->getJson("/api/grades/{$this->studentB->id}")->assertStatus(403);
        $this->get("/api/students/{$this->studentB->id}/report-card")->assertStatus(403);
        $this->get("/api/finance/invoices/{$this->invoiceB->id}/pdf")->assertStatus(403);
        $this->get("/api/finance/payments/{$this->paymentB->id}/pdf")->assertStatus(403);

        Storage::fake('local');
        $this->postJson("/api/finance/invoices/{$this->invoiceB->id}/upload-slip", [
            'slip' => UploadedFile::fake()->image('slip.jpg'),
        ])->assertStatus(403);

        // Scoped list endpoints return only Student A's data
        $this->getJson('/api/grades')->assertStatus(200)->assertJsonCount(0);
        $studentsResp = $this->getJson('/api/students')->assertStatus(200);
        $this->assertCount(1, $studentsResp->json());
        $this->assertEquals($this->studentA->id, $studentsResp->json('0.id'));

        $financeResp = $this->getJson('/api/finance')->assertStatus(200);
        $this->assertCount(1, $financeResp->json('invoices'));
        $this->assertEquals($this->invoiceA->id, $financeResp->json('invoices.0.id'));
    }

    public function test_faculty_cannot_submit_leave_for_another_faculty(): void
    {
        $this->actingAs($this->facultyAUser);

        $this->postJson('/api/faculty/leave', [
            'faculty_id' => $this->facultyB->id,
            'start_date' => Carbon::tomorrow()->format('Y-m-d'),
            'end_date' => Carbon::tomorrow()->addDay()->format('Y-m-d'),
            'reason' => 'Unauthorized',
        ])->assertStatus(403);
    }
}
