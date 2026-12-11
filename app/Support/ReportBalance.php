<?php

namespace App\Support;

use App\Models\BudgetStage;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ReportBalance
{
    /**
     * @return array{totalMasuk: int, totalKeluar: int, saldoAkhir: int, periodeLabel: string}
     */
    public static function for(Request $request): array
    {
        $stageId = $request->input('budget_stage_id');
        $endDate = $request->input('end_date');

        $stages = BudgetStage::query();
        $spending = Transaction::query()
            ->approved()
            ->where('jenis', 'keluar');

        if (filled($stageId)) {
            $stages->whereKey($stageId);
            $spending->where('budget_stage_id', $stageId);
        }

        if (filled($endDate)) {
            $stages->whereDate('tanggal_cair', '<=', $endDate);
            $spending->whereDate('tanggal', '<=', $endDate);
        }

        $totalMasuk = (int) $stages->sum('nominal');
        $totalKeluar = (int) $spending->sum('nominal');

        return [
            'totalMasuk' => $totalMasuk,
            'totalKeluar' => $totalKeluar,
            'saldoAkhir' => $totalMasuk - $totalKeluar,
            'periodeLabel' => filled($endDate)
                ? Carbon::parse($endDate)->format('d/m/Y')
                : 'hari ini',
        ];
    }
}
