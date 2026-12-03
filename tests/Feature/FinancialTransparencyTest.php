<?php

namespace Tests\Feature;

use App\Models\Donation;
use App\Models\DonorAccessSession;
use App\Services\DonorAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialTransparencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_donor_summary_only_counts_completed_donations(): void
    {
        Donation::factory()->completed()->create([
            'amount' => 100.00,
            'currency' => 'cad',
            'donor_name' => 'Public Donor',
            'donor_email' => 'private@example.test',
            'completed_at' => '2026-09-10 12:00:00',
        ]);
        Donation::factory()->completed()->create([
            'amount' => 50.00,
            'currency' => 'cad',
            'completed_at' => '2026-09-11 12:00:00',
        ]);
        Donation::factory()->create([
            'amount' => 999.00,
            'currency' => 'cad',
        ]);
        $this->authenticateDonor(
            Donation::query()->where('donor_email', 'private@example.test')->firstOrFail()
        );

        $response = $this->getJson('/api/financial-transparency');

        $response->assertOk()
            ->assertJsonPath('total_revenues', 150)
            ->assertJsonPath('total_expenses', 0)
            ->assertJsonPath('balance', 150)
            ->assertJsonPath('transaction_count', 2)
            ->assertJsonStructure(['chart_data' => [['period', 'revenues', 'expenses', 'balance']]])
            ->assertJsonMissingPath('donor_email')
            ->assertJsonMissingPath('stripe_session_id');
    }

    public function test_authenticated_donor_summary_does_not_add_different_currencies(): void
    {
        Donation::factory()->completed()->create(['amount' => 100.00, 'currency' => 'cad']);
        Donation::factory()->completed()->create(['amount' => 75.00, 'currency' => 'usd']);
        $this->authenticateDonor(Donation::query()->where('currency', 'cad')->firstOrFail());

        $response = $this->getJson('/api/financial-transparency');

        $response->assertOk()
            ->assertJsonPath('total_revenues', 0)
            ->assertJsonPath('balance', 0)
            ->assertJsonPath('total_revenues_by_currency.cad', 100)
            ->assertJsonPath('total_revenues_by_currency.usd', 75)
            ->assertJsonPath('transaction_count', 2);
    }

    public function test_authenticated_donor_transaction_journal_is_paginated_and_exposes_no_private_data(): void
    {
        $donations = Donation::factory()->completed()->count(3)->sequence(
            ['amount' => 10.00, 'completed_at' => '2026-09-10 12:00:00'],
            ['amount' => 20.00, 'completed_at' => '2026-09-11 12:00:00'],
            [
                'amount' => 30.00,
                'completed_at' => '2026-09-12 12:00:00',
                'donor_name' => 'Amara Nsimba',
                'stripe_session_id' => 'cs_test_private_session',
                'stripe_payment_intent_id' => 'pi_private_payment',
                'stripe_customer_id' => 'cus_private_customer',
                'stripe_event_id' => 'evt_private_event',
            ],
        )->create([
            'donor_email' => 'private@example.test',
            'donor_address' => '123 Example Street',
            'donor_city' => 'Example City',
            'donor_province' => 'Example Province',
            'donor_postal_code' => 'A1A 1A1',
            'donor_country' => 'Example Country',
        ]);
        $this->authenticateDonor($donations->first());

        $response = $this->getJson('/api/financial-transparency/transactions?filter=all&per_page=2');

        $response->assertOk()
            ->assertJsonPath('per_page', 2)
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => [['id', 'type', 'description', 'amount', 'currency', 'date']]])
            ->assertJsonPath('data.0.description', 'Don')
            ->assertJsonMissingPath('data.0.donor_email')
            ->assertJsonMissingPath('data.0.donor_address')
            ->assertJsonMissingPath('data.0.donor_city')
            ->assertJsonMissingPath('data.0.donor_province')
            ->assertJsonMissingPath('data.0.donor_postal_code')
            ->assertJsonMissingPath('data.0.donor_country')
            ->assertJsonMissingPath('data.0.stripe_session_id')
            ->assertJsonMissingPath('data.0.stripe_payment_intent_id')
            ->assertJsonMissingPath('data.0.stripe_customer_id')
            ->assertJsonMissingPath('data.0.stripe_event_id');

        $this->assertStringNotContainsString('Amara Nsimba', $response->getContent());
        $this->assertSame(
            ['id', 'type', 'description', 'amount', 'currency', 'date'],
            array_keys($response->json('data.0'))
        );
    }

    public function test_authenticated_donor_expense_filter_returns_no_expenses(): void
    {
        $donation = Donation::factory()->completed()->create(['amount' => 25.00]);
        $this->authenticateDonor($donation);

        $this->getJson('/api/financial-transparency/transactions?filter=expense')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/financial-transparency/transactions?filter=income')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_summary_is_refused_when_the_donor_loses_all_completed_donations(): void
    {
        $donation = Donation::factory()->completed()->create();
        $this->authenticateDonor($donation);
        $donation->update(['status' => 'refunded']);

        $this->getJson('/api/financial-transparency')
            ->assertUnauthorized();
    }

    private function authenticateDonor(Donation $donation): void
    {
        $token = str_repeat('a', 64);
        DonorAccessSession::query()->create([
            'donation_id' => $donation->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(DonorAccessService::SESSION_LIFETIME_DAYS),
        ]);

        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Origin', 'http://localhost:5173')
            ->withCredentials()
            ->withCookie(DonorAccessService::COOKIE_NAME, $token);
    }
}
