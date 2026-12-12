<?php

namespace Tests\Feature;

use App\Models\BudgetStage;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_export_report(): void
    {
        $this->get(route('transactions.cetak'))->assertRedirect(route('login'));
    }

    public function test_admin_can_export_transactions_as_pdf(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['budget' => 5_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 250_000,
            'jenis' => 'keluar',
        ]);

        $response = $this->actingAs($admin)->get(route('transactions.cetak'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_report_can_be_filtered_by_budget_stage(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['budget' => 5_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000, 'nama_tahap' => 'GU 1']);

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 100_000,
            'jenis' => 'keluar',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('transactions.cetak', ['budget_stage_id' => $stage->id]));

        $response->assertOk();
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_guest_cannot_export_xlsx(): void
    {
        $this->get(route('transactions.export'))->assertRedirect(route('login'));
    }

    public function test_admin_can_export_transactions_as_xlsx(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['budget' => 5_000_000, 'nama' => 'Belanja ATK']);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000, 'nama_tahap' => 'GU 1']);

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => '2026-01-15',
            'nominal' => 250_000,
            'jenis' => 'keluar',
            'keterangan' => 'Pembelian kertas',
            'penerima' => 'Toko Sumber Rejeki',
            'status' => Transaction::STATUS_DISETUJUI,
        ]);

        $response = $this->actingAs($admin)->get(route('transactions.export'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->assertHeader('content-disposition', 'attachment; filename=laporan-transaksi-'.now()->format('Ymd-His').'.xlsx');

        $sheet = $this->loadSpreadsheet($response->streamedContent());

        $this->assertSame('No', $sheet->getCell('A1')->getValue());
        $this->assertSame('Tanggal', $sheet->getCell('B1')->getValue());
        $this->assertEquals(1, $sheet->getCell('A2')->getValue());
        $this->assertSame('15/01/2026', $sheet->getCell('B2')->getValue());
        $this->assertSame('GU 1', $sheet->getCell('C2')->getValue());
        $this->assertSame('Belanja ATK', $sheet->getCell('D2')->getValue());
        $this->assertSame('Pembelian kertas', $sheet->getCell('E2')->getValue());
        $this->assertSame('Toko Sumber Rejeki', $sheet->getCell('F2')->getValue());
        $this->assertEquals(250_000, $sheet->getCell('G2')->getValue());
        $this->assertSame('TOTAL', $sheet->getCell('F3')->getValue());
        $this->assertEquals(250_000, $sheet->getCell('G3')->getValue());
        $this->assertSame('#,##0', $sheet->getStyle('G2')->getNumberFormat()->getFormatCode());
    }

    public function test_working_export_includes_draft_and_rejected_transactions(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create();
        $stage = BudgetStage::factory()->create();

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => '2026-01-01',
            'nominal' => 100_000,
            'status' => Transaction::STATUS_DISETUJUI,
        ]);
        Transaction::factory()->draft()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => '2026-01-02',
            'nominal' => 200_000,
        ]);
        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => '2026-01-03',
            'nominal' => 300_000,
            'status' => Transaction::STATUS_DITOLAK,
        ]);

        $response = $this->actingAs($admin)->get(route('transactions.export'));

        $sheet = $this->loadSpreadsheet($response->streamedContent());

        $this->assertSame('Status', $sheet->getCell('H1')->getValue());
        $this->assertSame('Disetujui', $sheet->getCell('H2')->getValue());
        $this->assertSame('Menunggu', $sheet->getCell('H3')->getValue());
        $this->assertSame('Ditolak', $sheet->getCell('H4')->getValue());
        $this->assertEquals(600_000, $sheet->getCell('G5')->getValue());
    }

    public function test_official_export_only_includes_approved_transactions(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create();
        $stage = BudgetStage::factory()->create();

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => '2026-01-01',
            'nominal' => 100_000,
            'status' => Transaction::STATUS_DISETUJUI,
        ]);
        Transaction::factory()->draft()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'tanggal' => '2026-01-02',
            'nominal' => 200_000,
        ]);

        $response = $this->actingAs($admin)->get(route('transactions.export.official'));

        $response->assertOk();
        $sheet = $this->loadSpreadsheet($response->streamedContent());

        $this->assertSame(3, $sheet->getHighestDataRow());
        $this->assertEquals(100_000, $sheet->getCell('G2')->getValue());
        $this->assertSame('TOTAL', $sheet->getCell('F3')->getValue());
    }

    public function test_working_export_respects_status_filter(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create();
        $stage = BudgetStage::factory()->create();

        Transaction::factory()->draft()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 200_000,
        ]);
        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 300_000,
            'status' => Transaction::STATUS_DITOLAK,
        ]);

        $response = $this->actingAs($admin)
            ->get(route('transactions.export', ['status' => Transaction::STATUS_DITOLAK]));

        $sheet = $this->loadSpreadsheet($response->streamedContent());

        $this->assertSame(3, $sheet->getHighestDataRow());
        $this->assertEquals(300_000, $sheet->getCell('G2')->getValue());
        $this->assertSame('Ditolak', $sheet->getCell('H2')->getValue());
    }

    public function test_pdf_uses_indonesian_month_names(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 10:30:00'));

        $html = view('transactions.cetak', [
            'transactions' => collect(),
            'judulLaporan' => 'Laporan Keuangan',
            'balance' => [
                'totalMasuk' => 0,
                'totalKeluar' => 0,
                'saldoAkhir' => 0,
                'periodeLabel' => '15/01/2026',
            ],
        ])->render();

        $this->assertStringContainsString('Januari', $html);
        $this->assertStringNotContainsString('January', $html);

        $this->travelBack();
    }

    public function test_guest_cannot_export_official_report(): void
    {
        $this->get(route('transactions.export.official'))->assertRedirect(route('login'));
    }

    private function loadSpreadsheet(string $content): Worksheet
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $content);

        try {
            return IOFactory::load($path)->getActiveSheet();
        } finally {
            @unlink($path);
        }
    }
}
