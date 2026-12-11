<?php

namespace Tests\Feature;

use App\Models\BudgetStage;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class LaporanPosTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_view_laporan_pos(): void
    {
        $this->get(route('categories.laporan'))->assertRedirect(route('login'));
    }

    public function test_authenticated_user_can_view_laporan_pos_pdf(): void
    {
        $user = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['nama' => 'Belanja ATK', 'budget' => 5_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 250_000,
            'jenis' => 'keluar',
            'status' => Transaction::STATUS_DISETUJUI,
        ]);

        $response = $this->actingAs($user)->get(route('categories.laporan'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_authenticated_user_can_export_laporan_pos_as_xlsx(): void
    {
        $user = User::factory()->viewer()->create();
        $category = Category::factory()->create(['nama' => 'Belanja Makan', 'budget' => 3_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);

        Transaction::factory()->create([
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => 500_000,
            'jenis' => 'keluar',
            'status' => Transaction::STATUS_DISETUJUI,
        ]);

        $response = $this->actingAs($user)->get(route('categories.laporan.xlsx'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->assertHeader('content-disposition', 'attachment; filename=laporan-pos-'.now()->format('Ymd-His').'.xlsx');

        $sheet = $this->loadSpreadsheet($response->streamedContent());

        $this->assertSame('No', $sheet->getCell('A1')->getValue());
        $this->assertSame('Pos Kegiatan', $sheet->getCell('B1')->getValue());
        $this->assertSame('Belanja Makan', $sheet->getCell('B2')->getValue());
        $this->assertEquals(3_000_000, $sheet->getCell('C2')->getValue());
        $this->assertEquals(500_000, $sheet->getCell('D2')->getValue());
        $this->assertEquals(2_500_000, $sheet->getCell('E2')->getValue());
        $this->assertEqualsWithDelta(1 / 6, (float) $sheet->getCell('F2')->getValue(), 0.0001);
        $this->assertSame('TOTAL POS', $sheet->getCell('B3')->getValue());
        $this->assertEquals(3_000_000, $sheet->getCell('C3')->getValue());
        $this->assertEquals(500_000, $sheet->getCell('D3')->getValue());
        $this->assertEquals(2_500_000, $sheet->getCell('E3')->getValue());
        $this->assertSame('TOTAL PAGU KANTOR', $sheet->getCell('B4')->getValue());
        $this->assertEquals(5_000_000, $sheet->getCell('C4')->getValue());
        $this->assertSame('#,##0', $sheet->getStyle('C2')->getNumberFormat()->getFormatCode());
        $this->assertSame('0.00%', $sheet->getStyle('F2')->getNumberFormat()->getFormatCode());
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
