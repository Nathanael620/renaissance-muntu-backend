<?php

namespace Tests\Feature;

use App\Jobs\SendDonationReceiptEmail;
use App\Jobs\SendDonorAccessLink;
use App\Mail\DonationReceiptMail;
use App\Mail\DonorAccessMail;
use App\Models\Donation;
use App\Models\DonorAccessLink;
use App\Models\DonorAccessSession;
use App\Models\Receipt;
use App\Models\ReceiptEmailOutbox;
use App\Models\User;
use App\Services\DonationReceiptEmailDispatcher;
use App\Services\DonationReceiptService;
use App\Services\DonorAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Stripe\WebhookSignature;
use Tests\TestCase;

class DonorAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_anonymous_request_to_financial_summary_returns_401(): void
    {
        $this->getJson('/api/financial-transparency')->assertUnauthorized();
    }

    public function test_anonymous_request_to_financial_transactions_returns_401(): void
    {
        $this->getJson('/api/financial-transparency/transactions')->assertUnauthorized();
    }

    public function test_access_request_without_a_completed_donation_returns_generic_response(): void
    {
        Queue::fake([SendDonorAccessLink::class]);
        Donation::factory()->create([
            'donor_email' => 'pending@example.test',
            'status' => 'pending',
        ]);

        $response = $this->postJson('/api/donor-access/request', [
            'email' => 'pending@example.test',
        ]);

        $response->assertStatus(202)
            ->assertJsonPath(
                'message',
                'Si cette adresse correspond à un don éligible, un lien d’accès sera envoyé.'
            );
        Queue::assertNothingPushed();
    }

    public function test_access_request_for_a_completed_donor_queues_a_link_without_revealing_eligibility(): void
    {
        Queue::fake([SendDonorAccessLink::class]);
        $donation = $this->completedDonation();

        $response = $this->postJson('/api/donor-access/request', [
            'email' => mb_strtoupper($donation->donor_email),
        ]);

        $response->assertStatus(202)
            ->assertJsonPath(
                'message',
                'Si cette adresse correspond à un don éligible, un lien d’accès sera envoyé.'
            );
        Queue::assertPushed(
            SendDonorAccessLink::class,
            fn (SendDonorAccessLink $job): bool => $job->donationId === $donation->id
        );
    }

    public function test_repeated_access_requests_are_rate_limited_per_email(): void
    {
        Queue::fake([SendDonorAccessLink::class]);
        $donation = $this->completedDonation();
        RateLimiter::clear('donor-access-ip:127.0.0.1');
        RateLimiter::clear('donor-access-email:'.hash('sha256', $donation->donor_email));

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/donor-access/request', [
                'email' => $donation->donor_email,
            ])->assertStatus(202);
        }

        $this->postJson('/api/donor-access/request', [
            'email' => $donation->donor_email,
        ])->assertTooManyRequests();

        Queue::assertPushed(SendDonorAccessLink::class, 3);
    }

    public function test_link_job_sends_an_expiring_single_use_link_stored_only_as_a_hash(): void
    {
        Mail::fake();
        config(['donation.donor_access_frontend_url' => 'https://frontend.example.test']);
        $donation = $this->completedDonation();
        $this->freezeTime();

        (new SendDonorAccessLink($donation->id))->handle(app(DonorAccessService::class));

        $link = DonorAccessLink::query()->sole();
        $this->assertSame(now()->addHours(24)->toDateTimeString(), $link->expires_at->toDateTimeString());
        $this->assertNull($link->consumed_at);
        $this->assertNull($link->revoked_at);
        Mail::assertSent(DonorAccessMail::class, function (DonorAccessMail $mail) use ($donation, $link): bool {
            $fragment = (string) parse_url($mail->accessUrl, PHP_URL_FRAGMENT);
            $token = str_starts_with($fragment, 'donor-access-token=')
                ? substr($fragment, strlen('donor-access-token='))
                : '';

            return $mail->hasTo($donation->donor_email)
                && parse_url($mail->accessUrl, PHP_URL_QUERY) === null
                && strlen($token) === 64
                && hash('sha256', $token) === $link->token_hash
                && $token !== $link->token_hash;
        });
    }

    public function test_issuing_a_new_link_revokes_the_previous_unconsumed_link(): void
    {
        config(['donation.donor_access_frontend_url' => 'https://frontend.example.test']);
        $donation = $this->completedDonation();
        $firstLink = app(DonorAccessService::class)->issueLink($donation);
        $secondLink = app(DonorAccessService::class)->issueLink($donation);

        $this->postJson('/api/donor-access/consume', ['token' => $firstLink['token']])
            ->assertUnauthorized();
        $this->assertSame(1, DonorAccessLink::query()->whereNull('revoked_at')
            ->whereNull('consumed_at')->count());
        $this->assertNotSame($firstLink['token'], $secondLink['token']);
    }

    public function test_access_link_uses_the_explicit_url_instead_of_the_first_frontend_url(): void
    {
        config([
            'donation.frontend_url' => 'http://localhost:5173,https://public.example.test',
            'donation.donor_access_frontend_url' => 'https://donor.example.test',
        ]);
        $donation = $this->completedDonation();

        $link = app(DonorAccessService::class)->issueLink($donation);

        $this->assertSame('https', parse_url($link['url'], PHP_URL_SCHEME));
        $this->assertSame('donor.example.test', parse_url($link['url'], PHP_URL_HOST));
        $this->assertSame('/notre-equipe', parse_url($link['url'], PHP_URL_PATH));
    }

    public function test_access_link_accepts_localhost_when_explicitly_configured(): void
    {
        config(['donation.donor_access_frontend_url' => 'http://localhost:5173']);
        $donation = $this->completedDonation();

        $link = app(DonorAccessService::class)->issueLink($donation);

        $this->assertSame('http', parse_url($link['url'], PHP_URL_SCHEME));
        $this->assertSame('localhost', parse_url($link['url'], PHP_URL_HOST));
        $this->assertSame('/notre-equipe', parse_url($link['url'], PHP_URL_PATH));
    }

    public function test_access_link_fails_when_only_an_ambiguous_frontend_url_list_is_configured(): void
    {
        config([
            'donation.frontend_url' => 'http://localhost:5173,https://public.example.test',
            'donation.donor_access_frontend_url' => null,
        ]);
        $donation = $this->completedDonation();

        try {
            app(DonorAccessService::class)->issueLink($donation);
            $this->fail('A dedicated donor access URL must be configured.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('A single donor access frontend URL must be configured.', $exception->getMessage());
        }

        $this->assertDatabaseCount('donor_access_links', 0);
    }

    public function test_invalid_access_token_returns_401(): void
    {
        $this->postJson('/api/donor-access/consume', ['token' => str_repeat('f', 64)])
            ->assertUnauthorized();
    }

    public function test_expired_access_token_returns_401(): void
    {
        config(['donation.donor_access_frontend_url' => 'https://frontend.example.test']);
        $donation = $this->completedDonation();
        $link = app(DonorAccessService::class)->issueLink($donation);
        DonorAccessLink::query()->where('donation_id', $donation->id)->update([
            'expires_at' => now()->subSecond(),
        ]);

        $this->postJson('/api/donor-access/consume', ['token' => $link['token']])
            ->assertUnauthorized();
    }

    public function test_valid_access_token_is_consumed_once_and_sets_an_http_only_cookie(): void
    {
        config([
            'donation.donor_access_frontend_url' => 'https://frontend.example.test',
            'session.secure' => true,
        ]);
        $donation = $this->completedDonation();
        $link = app(DonorAccessService::class)->issueLink($donation);
        $this->freezeTime();

        $response = $this->postJson('/api/donor-access/consume', ['token' => $link['token']]);
        $cookie = $response->getCookie(DonorAccessService::COOKIE_NAME, false);

        $response->assertOk()
            ->assertJsonPath('authenticated', true)
            ->assertJsonPath('expires_at', now()->addDays(7)->toIso8601String())
            ->assertCookieNotExpired(DonorAccessService::COOKIE_NAME);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('none', $cookie->getSameSite());

        $session = DonorAccessSession::query()->sole();
        $this->assertSame($donation->id, $session->donation_id);
        $this->assertSame(hash('sha256', $cookie->getValue()), $session->token_hash);
        $this->assertNotSame($cookie->getValue(), $session->token_hash);
        $this->assertNotNull(DonorAccessLink::query()->firstOrFail()->consumed_at);

        $this->postJson('/api/donor-access/consume', ['token' => $link['token']])
            ->assertUnauthorized();
    }

    public function test_valid_donor_session_can_read_both_financial_endpoints(): void
    {
        $donation = $this->completedDonation();
        $sessionToken = $this->createSession($donation);
        $this->withDonorCookie($sessionToken);

        $this->getJson('/api/financial-transparency')->assertOk();
        $this->getJson('/api/financial-transparency/transactions')->assertOk();
        $this->getJson('/api/donor-access/status')
            ->assertOk()
            ->assertJsonPath('authenticated', true);
        $this->assertNotNull(DonorAccessSession::query()->sole()->last_used_at);
    }

    public function test_expired_donor_session_cannot_read_financial_data(): void
    {
        $donation = $this->completedDonation();
        $token = $this->createSession($donation, now()->subSecond());
        $this->withDonorCookie($token);

        $this->getJson('/api/financial-transparency')->assertUnauthorized();
    }

    public function test_revoked_donor_session_cannot_read_financial_data(): void
    {
        $donation = $this->completedDonation();
        $token = $this->createSession($donation);
        DonorAccessSession::query()->where('token_hash', hash('sha256', $token))
            ->update(['revoked_at' => now()]);
        $this->withDonorCookie($token);

        $this->getJson('/api/financial-transparency')->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_donor_session_and_preserves_admin_authentication(): void
    {
        $admin = User::factory()->create([
            'password' => 'SecurePass123!',
            'role' => 'super_admin',
            'is_active' => true,
        ]);
        $this->actingAs($admin, 'web');

        $donation = $this->completedDonation();
        $token = $this->createSession($donation);
        $this->withDonorCookie($token);

        $response = $this->postJson('/api/donor-access/logout');

        $response->assertNoContent()
            ->assertCookieExpired(DonorAccessService::COOKIE_NAME);
        $this->assertNotNull(DonorAccessSession::query()->firstOrFail()->revoked_at);
        $this->getJson('/api/admin/v1/me')->assertOk();
    }

    public function test_non_completed_donation_statuses_do_not_preserve_donor_access(): void
    {
        $donation = $this->completedDonation();
        $token = $this->createSession($donation);
        $this->withDonorCookie($token);

        foreach (['pending', 'failed', 'refunded'] as $status) {
            $donation->update(['status' => $status]);
            $this->getJson('/api/financial-transparency')->assertUnauthorized();
        }
    }

    public function test_replayed_stripe_webhook_and_receipt_delivery_create_only_one_active_access_link(): void
    {
        Queue::fake([SendDonationReceiptEmail::class]);
        Mail::fake();
        Storage::fake('local');
        config([
            'donation.donor_access_frontend_url' => 'https://frontend.example.test',
            'donation.currency' => 'cad',
            'services.stripe.webhook_secret' => 'whsec_donor_access_test',
        ]);
        $donation = $this->completedDonation([
            'stripe_session_id' => 'cs_test_donor_access_123',
        ]);
        $path = 'receipts/donor-access-test.pdf';
        Storage::disk('local')->put($path, 'fake PDF bytes');
        Receipt::query()->create([
            'donation_id' => $donation->id,
            'number' => 'TEST-DONOR-ACCESS-1',
            'file_path' => $path,
            'issued_at' => now(),
        ]);

        $this->postWebhook($donation)->assertOk();
        $this->postWebhook($donation)->assertOk();

        Queue::assertPushed(SendDonationReceiptEmail::class, 1);
        $job = Queue::pushed(SendDonationReceiptEmail::class)->first();
        $job->handle(
            app(DonationReceiptService::class),
            app(DonationReceiptEmailDispatcher::class),
            app(DonorAccessService::class)
        );
        $job->handle(
            app(DonationReceiptService::class),
            app(DonationReceiptEmailDispatcher::class),
            app(DonorAccessService::class)
        );

        $this->assertSame(ReceiptEmailOutbox::STATUS_SENT, ReceiptEmailOutbox::query()->sole()->status);
        $this->assertSame(1, DonorAccessLink::query()->count());
        $this->assertSame(1, DonorAccessLink::query()->whereNull('consumed_at')
            ->whereNull('revoked_at')->where('expires_at', '>', now())->count());
        Mail::assertSent(DonationReceiptMail::class, 1);
    }

    private function completedDonation(array $attributes = []): Donation
    {
        return Donation::factory()->completed()->create(array_merge([
            'donor_name' => 'Donateur test',
            'donor_email' => 'donor@example.test',
            'amount' => '25.00',
            'currency' => 'cad',
        ], $attributes));
    }

    private function createSession(Donation $donation, ?Carbon $expiresAt = null): string
    {
        $token = bin2hex(random_bytes(32));
        DonorAccessSession::query()->create([
            'donation_id' => $donation->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt ?? now()->addDays(7),
        ]);

        return $token;
    }

    private function withDonorCookie(string $token): void
    {
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173')
            ->withCredentials()
            ->withCookie(DonorAccessService::COOKIE_NAME, $token);
    }

    private function postWebhook(Donation $donation): TestResponse
    {
        $payload = [
            'id' => 'evt_donor_access_completed',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => $donation->stripe_session_id,
                    'object' => 'checkout.session',
                    'mode' => 'payment',
                    'status' => 'complete',
                    'payment_status' => 'paid',
                    'amount_total' => 2500,
                    'currency' => 'cad',
                    'client_reference_id' => $donation->internal_reference,
                    'metadata' => [
                        'donation_id' => (string) $donation->id,
                        'internal_reference' => $donation->internal_reference,
                    ],
                    'payment_intent' => 'pi_donor_access_test',
                    'customer' => 'cus_donor_access_test',
                ],
            ],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => WebhookSignature::generateSignatureHeader(
                $body,
                'whsec_donor_access_test'
            ),
        ], $body);
    }
}
