<?php

namespace Tests\Feature;

use App\Models\BudgetStage;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_bendahara_can_store_transaction_within_budget(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 1_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);

        $this->actingAs($bendahara)->post(route('transactions.store'), [
            'tanggal' => now()->toDateString(),
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => '100.000',
            'penerima' => 'Vendor A',
            'keterangan' => 'Pembelian ATK',
        ])->assertRedirect(route('transactions.index'));

        $this->assertDatabaseHas('transactions', [
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 100000,
            'jenis' => 'keluar',
        ]);
    }

    public function test_transaction_exceeding_category_budget_is_rejected(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 50_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);

        $this->actingAs($bendahara)
            ->from(route('transactions.index'))
            ->post(route('transactions.store'), [
                'tanggal' => now()->toDateString(),
                'category_id' => $category->id,
                'budget_stage_id' => $stage->id,
                'nominal' => '100.000',
            ])
            ->assertSessionHasErrors('nominal');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transaction_form_preserves_input_and_shows_field_error(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 50_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);

        $this->actingAs($bendahara)
            ->from(route('transactions.index'))
            ->post(route('transactions.store'), [
                'tanggal' => now()->toDateString(),
                'category_id' => $category->id,
                'budget_stage_id' => $stage->id,
                'nominal' => '100.000',
                'penerima' => 'Vendor A',
                'keterangan' => 'Pembelian ATK',
            ])
            ->assertSessionHasErrors('nominal');

        $this->actingAs($bendahara)
            ->get(route('transactions.index'))
            ->assertOk()
            ->assertSee('value="100.000"', false)
            ->assertSee('value="Vendor A"', false)
            ->assertSee('Pembelian ATK')
            ->assertSee('id="nominal-error"', false)
            ->assertSee('Melebihi sisa pagu Pos', false);
    }

    public function test_running_balance_only_counts_approved_transactions(): void
    {
        $viewer = User::factory()->viewer()->create();
        $stage = BudgetStage::factory()->create(['nama_tahap' => 'GU 7']);
        $first = Transaction::factory()->create(['nominal' => 100_000, 'budget_stage_id' => $stage->id]);
        $second = Transaction::factory()->create(['nominal' => 200_000, 'budget_stage_id' => $stage->id]);
        $third = Transaction::factory()->create(['nominal' => 300_000, 'budget_stage_id' => $stage->id]);
        $draft = Transaction::factory()->draft()->create(['nominal' => 50_000]);

        $this->actingAs($viewer)
            ->get(route('transactions.index'))
            ->assertOk()
            ->assertViewHas('saldoMap', function (array $map) use ($first, $second, $third, $draft) {
                return $map[$first->id] === 100_000
                    && $map[$second->id] === 300_000
                    && $map[$third->id] === 600_000
                    && $map[$draft->id] === null;
            })
            ->assertSee('Sumber Dana')
            ->assertSee('Rp 600.000')
            ->assertSee('GU 7');
    }

    public function test_empty_filter_state_offers_reset(): void
    {
        $viewer = User::factory()->viewer()->create();

        $this->actingAs($viewer)
            ->get(route('transactions.index', ['keyword' => 'tidak-ada']))
            ->assertOk()
            ->assertSee('Reset filter');
    }

    public function test_transaction_form_shows_stage_remaining_budget(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);
        $category = Category::factory()->create(['budget' => 1_000_000]);
        Transaction::factory()->create([
            'budget_stage_id' => $stage->id,
            'category_id' => $category->id,
            'nominal' => 300_000,
            'jenis' => 'keluar',
        ]);

        $this->actingAs($bendahara)
            ->get(route('transactions.index'))
            ->assertOk()
            ->assertSee('data-sisa="4700000"', false)
            ->assertSee('Sisa Dana: Rp 4.700.000');
    }

    public function test_transaction_exceeding_stage_budget_is_rejected(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 5_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 50_000]);

        $this->actingAs($bendahara)
            ->from(route('transactions.index'))
            ->post(route('transactions.store'), [
                'tanggal' => now()->toDateString(),
                'category_id' => $category->id,
                'budget_stage_id' => $stage->id,
                'nominal' => '100.000',
            ])
            ->assertSessionHasErrors('nominal');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_viewer_cannot_store_transaction(): void
    {
        $viewer = User::factory()->viewer()->create();
        $category = Category::factory()->create();
        $stage = BudgetStage::factory()->create();

        $this->actingAs($viewer)->post(route('transactions.store'), [
            'tanggal' => now()->toDateString(),
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => '100.000',
        ])->assertForbidden();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_admin_can_destroy_transaction(): void
    {
        $admin = User::factory()->admin()->create();
        $transaction = Transaction::factory()->create();

        $this->actingAs($admin)
            ->delete(route('transactions.destroy', $transaction))
            ->assertRedirect(route('transactions.index'));

        $this->assertModelRemoved(Transaction::class, $transaction);
    }

    public function test_update_exceeding_budget_leaves_transaction_unchanged(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 200_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);
        $transaction = Transaction::factory()->draft()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 150_000,
            'jenis' => 'keluar',
        ]);

        $this->actingAs($bendahara)
            ->from(route('transactions.index'))
            ->put(route('transactions.update', $transaction), [
                'tanggal' => now()->toDateString(),
                'category_id' => $category->id,
                'budget_stage_id' => $stage->id,
                'nominal' => '500.000',
            ])
            ->assertSessionHasErrors('nominal');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'nominal' => 150000,
        ]);
    }

    public function test_bendahara_can_update_transaction_within_budget(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 1_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);
        $transaction = Transaction::factory()->draft()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 150_000,
            'jenis' => 'keluar',
        ]);

        $this->actingAs($bendahara)
            ->put(route('transactions.update', $transaction), [
                'tanggal' => now()->toDateString(),
                'category_id' => $category->id,
                'budget_stage_id' => $stage->id,
                'nominal' => '250.000',
            ])
            ->assertRedirect(route('transactions.index'));

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'nominal' => 250000,
        ]);
    }

    public function test_bendahara_cannot_update_approved_transaction(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 1_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);
        $transaction = Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 150_000,
            'status' => Transaction::STATUS_DISETUJUI,
        ]);

        $this->actingAs($bendahara)
            ->put(route('transactions.update', $transaction), [
                'tanggal' => now()->toDateString(),
                'category_id' => $category->id,
                'budget_stage_id' => $stage->id,
                'nominal' => '200.000',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'nominal' => 150000,
            'status' => Transaction::STATUS_DISETUJUI,
        ]);
    }

    public function test_admin_editing_approved_transaction_resets_it_to_draft(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['budget' => 1_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);
        $transaction = Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 150_000,
            'status' => Transaction::STATUS_DISETUJUI,
            'verified_by' => $admin->id,
            'verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->put(route('transactions.update', $transaction), [
                'tanggal' => now()->toDateString(),
                'category_id' => $category->id,
                'budget_stage_id' => $stage->id,
                'nominal' => '200.000',
            ])
            ->assertRedirect(route('transactions.index'));

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'nominal' => 200000,
            'status' => Transaction::STATUS_DRAFT,
            'verified_by' => null,
            'verified_at' => null,
        ]);
    }

    public function test_rejected_transaction_does_not_consume_budget(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 100_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 100_000]);

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 100_000,
            'status' => Transaction::STATUS_DITOLAK,
        ]);

        $this->actingAs($bendahara)->post(route('transactions.store'), [
            'tanggal' => now()->toDateString(),
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => '100.000',
        ])->assertRedirect(route('transactions.index'));

        $this->assertDatabaseCount('transactions', 2);
    }

    public function test_draft_transaction_still_consumes_budget(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 100_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 100_000]);

        Transaction::factory()->draft()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 100_000,
        ]);

        $this->actingAs($bendahara)
            ->from(route('transactions.index'))
            ->post(route('transactions.store'), [
                'tanggal' => now()->toDateString(),
                'category_id' => $category->id,
                'budget_stage_id' => $stage->id,
                'nominal' => '100.000',
            ])
            ->assertSessionHasErrors('nominal');
    }

    public function test_keyword_filter_treats_like_wildcards_as_literal(): void
    {
        $viewer = User::factory()->viewer()->create();
        $category = Category::factory()->create();
        $stage = BudgetStage::factory()->create();

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'keterangan' => 'Diskon 10% spesial',
        ]);
        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'keterangan' => 'Diskon 10 persen',
        ]);
        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'keterangan' => 'Kode A_B',
        ]);
        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'keterangan' => 'Kode A B',
        ]);

        $this->actingAs($viewer)
            ->get(route('transactions.index', ['keyword' => '10%']))
            ->assertOk()
            ->assertSee('Diskon 10% spesial')
            ->assertDontSee('Diskon 10 persen');

        $this->actingAs($viewer)
            ->get(route('transactions.index', ['keyword' => 'A_B']))
            ->assertOk()
            ->assertSee('Kode A_B')
            ->assertDontSee('Kode A B');
    }

    public function test_invalid_report_filters_are_rejected(): void
    {
        $viewer = User::factory()->viewer()->create();

        $this->actingAs($viewer)
            ->from(route('transactions.index'))
            ->get(route('transactions.index', [
                'start_date' => '2026-02-01',
                'end_date' => '2026-01-01',
            ]))
            ->assertSessionHasErrors('end_date');

        $this->actingAs($viewer)
            ->from(route('transactions.index'))
            ->get(route('transactions.index', ['status' => 'sembarang']))
            ->assertSessionHasErrors('status');

        $this->actingAs($viewer)
            ->from(route('transactions.index'))
            ->get(route('transactions.index', ['start_date' => 'bukan-tanggal']))
            ->assertSessionHasErrors('start_date');
    }

    public function test_transactions_can_be_filtered_by_date_range(): void
    {
        $viewer = User::factory()->viewer()->create();
        $category = Category::factory()->create();
        $stage = BudgetStage::factory()->create();

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => now()->subDays(10)->toDateString(),
            'keterangan' => 'Transaksi Lama',
            'jenis' => 'keluar',
        ]);

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => now()->toDateString(),
            'keterangan' => 'Transaksi Baru',
            'jenis' => 'keluar',
        ]);

        $response = $this->actingAs($viewer)->get(route('transactions.index', [
            'start_date' => now()->subDay()->toDateString(),
        ]));

        $response->assertOk();
        $response->assertSee('Transaksi Baru');
        $response->assertDontSee('Transaksi Lama');
    }
}
