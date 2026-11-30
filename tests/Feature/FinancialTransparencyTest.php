<?php

namespace Tests\Feature;

use App\Models\Donation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialTransparencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_summary_only_counts_completed_donations(): void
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

    public function test_public_summary_does_not_add_different_currencies(): void
    {
        Donation::factory()->completed()->create(['amount' => 100.00, 'currency' => 'cad']);
        Donation::factory()->completed()->create(['amount' => 75.00, 'currency' => 'usd']);

        $response = $this->getJson('/api/financial-transparency');

        $response->assertOk()
            ->assertJsonPath('total_revenues', 0)
            ->assertJsonPath('balance', 0)
            ->assertJsonPath('total_revenues_by_currency.cad', 100)
            ->assertJsonPath('total_revenues_by_currency.usd', 75)
            ->assertJsonPath('transaction_count', 2);
    }

    public function test_public_transaction_journal_is_paginated_and_exposes_no_private_data(): void
    {
        Donation::factory()->completed()->count(3)->sequence(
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

    public function test_expense_filter_returns_no_public_expenses(): void
    {
        Donation::factory()->completed()->create(['amount' => 25.00]);

        $this->getJson('/api/financial-transparency/transactions?filter=expense')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/financial-transparency/transactions?filter=income')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_summary_is_empty_when_there_are_no_completed_donations(): void
    {
        $this->getJson('/api/financial-transparency')
            ->assertOk()
            ->assertJsonPath('total_revenues', 0)
            ->assertJsonPath('total_expenses', 0)
            ->assertJsonPath('balance', 0)
            ->assertJsonPath('transaction_count', 0)
            ->assertJsonPath('last_updated', null)
            ->assertJsonCount(0, 'chart_data')
            ->assertJsonCount(0, 'currencies')
            ->assertJsonCount(0, 'total_revenues_by_currency');
    }
}
