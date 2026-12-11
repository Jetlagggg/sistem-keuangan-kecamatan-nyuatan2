<?php

namespace Tests\Feature;

use App\Models\BudgetStage;
use App\Models\Category;
use App\Models\Transaction;
use App\Support\ReportBalance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ReportBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_balance_counts_all_stages_and_approved_spending_up_to_end_date(): void
    {
        $category = Category::factory()->create();
        $stage = BudgetStage::factory()->create([
            'nominal' => 1_000_000,
            'tanggal_cair' => '2026-01-01',
        ]);

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => '2026-01-15',
            'nominal' => 100_000,
            'status' => Transaction::STATUS_DISETUJUI,
        ]);
        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => '2026-02-15',
            'nominal' => 200_000,
            'status' => Transaction::STATUS_DISETUJUI,
        ]);

        $balance = ReportBalance::for(new Request([
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-28',
        ]));

        $this->assertSame(1_000_000, $balance['totalMasuk']);
        $this->assertSame(300_000, $balance['totalKeluar']);
        $this->assertSame(700_000, $balance['saldoAkhir']);
        $this->assertSame('28/02/2026', $balance['periodeLabel']);
    }

    public function test_balance_ignores_keyword_and_start_date_filters(): void
    {
        $category = Category::factory()->create();
        $stage = BudgetStage::factory()->create(['nominal' => 1_000_000]);
        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 400_000,
            'keterangan' => 'Pembelian alat',
        ]);

        $balance = ReportBalance::for(new Request([
            'keyword' => 'tidak-ada',
            'start_date' => '2030-01-01',
            'end_date' => '2030-12-31',
        ]));

        $this->assertSame(1_000_000, $balance['totalMasuk']);
        $this->assertSame(400_000, $balance['totalKeluar']);
    }

    public function test_balance_ignores_stage_disbursed_after_end_date(): void
    {
        BudgetStage::factory()->create([
            'nominal' => 1_000_000,
            'tanggal_cair' => '2026-01-01',
        ]);
        BudgetStage::factory()->create([
            'nominal' => 500_000,
            'tanggal_cair' => '2026-03-01',
        ]);

        $balance = ReportBalance::for(new Request(['end_date' => '2026-02-28']));

        $this->assertSame(1_000_000, $balance['totalMasuk']);
    }

    public function test_balance_can_be_scoped_to_one_stage(): void
    {
        $first = BudgetStage::factory()->create(['nominal' => 1_000_000]);
        $second = BudgetStage::factory()->create(['nominal' => 2_000_000]);
        $category = Category::factory()->create();

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $first->id,
            'nominal' => 250_000,
        ]);
        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $second->id,
            'nominal' => 500_000,
        ]);

        $balance = ReportBalance::for(new Request(['budget_stage_id' => $first->id]));

        $this->assertSame(1_000_000, $balance['totalMasuk']);
        $this->assertSame(250_000, $balance['totalKeluar']);
        $this->assertSame(750_000, $balance['saldoAkhir']);
    }
}
