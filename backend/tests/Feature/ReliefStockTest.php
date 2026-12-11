<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\ReliefItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReliefStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_distribution_uses_earliest_expiry_and_leaves_expired_stock(): void
    {
        Sanctum::actingAs(new User(['role' => 'staff']));
        $this->travelTo(Carbon::parse('2026-12-10 16:30:00', 'UTC'));
        $item = ReliefItem::create(['name' => 'Canned goods', 'unit' => 'cans', 'quantity_in_stock' => 5]);
        $household = Household::create(['head_name' => 'Demo', 'purok' => 3, 'members' => 2]);

        $this->patchJson("/api/relief-items/{$item->id}/stock", ['quantity' => 7, 'expires_on' => '2026-12-15'])
            ->assertOk();
        $this->patchJson("/api/relief-items/{$item->id}/stock", ['quantity' => 3, 'expires_on' => '2026-12-11'])
            ->assertOk();
        $this->patchJson("/api/relief-items/{$item->id}/stock", ['quantity' => 50, 'expires_on' => '2026-12-10'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expires_on');

        $release = ['household_id' => $household->id, 'relief_item_id' => $item->id];
        $this->postJson('/api/relief-distributions', $release + ['quantity' => 2])
            ->assertCreated()
            ->assertJsonPath('relief_item.stock_batches.0.quantity_remaining', 1)
            ->assertJsonPath('relief_item.stock_batches.1.quantity_remaining', 7);

        $household->update(['purok' => 4]);
        $this->getJson('/api/relief-coverage?date=2026-12-11')->assertExactJson([3]);
        $this->getJson('/api/relief-coverage?date=2026-12-10')->assertExactJson([]);

        $this->travel(1)->day();
        $this->postJson('/api/relief-distributions', $release + ['quantity' => 13])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('relief_distributions', 1);
        $this->postJson('/api/relief-distributions', $release + ['quantity' => 12])
            ->assertCreated()
            ->assertJsonPath('relief_item.quantity_in_stock', 1)
            ->assertJsonCount(1, 'relief_item.stock_batches');

        $this->getJson('/api/relief-coverage?from=2026-12-11&to=2026-12-12')
            ->assertExactJson([3, 4]);
        $this->getJson('/api/relief-coverage?from=2026-12-11&to=2026-12-11')
            ->assertExactJson([3]);
        $this->getJson('/api/relief-coverage?from=2026-12-11&to=2026-12-12&summary=1')
            ->assertExactJson([
                'release_count' => 2,
                'puroks' => [
                    ['purok' => 3, 'release_count' => 1],
                    ['purok' => 4, 'release_count' => 1],
                ],
                'items' => [['id' => $item->id, 'name' => 'Canned goods', 'unit' => 'cans', 'quantity' => 14]],
            ]);
        $this->getJson('/api/relief-coverage?from=2026-12-10&to=2026-12-10&summary=1')
            ->assertExactJson(['release_count' => 0, 'puroks' => [], 'items' => []]);
        $this->getJson('/api/relief-coverage?from=2026-12-12&to=2026-12-11')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }
}
