<?php

namespace App\Support;

use App\Models\BudgetStage;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Validation\ValidationException;

class BudgetGuard
{
    public static function ensure(int $nominal, int $categoryId, int $stageId, ?Transaction $existing = null): void
    {
        if ($nominal < 1) {
            throw ValidationException::withMessages(['nominal' => 'Nominal harus lebih dari 0.']);
        }

        $category = Category::whereKey($categoryId)->lockForUpdate()->firstOrFail();
        $stage = BudgetStage::whereKey($stageId)->lockForUpdate()->firstOrFail();

        $categoryUsed = Transaction::where('category_id', $categoryId)
            ->where('jenis', 'keluar')
            ->committed()
            ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
            ->sum('nominal');
        $sisaPos = $category->budget - $categoryUsed;

        $stageUsed = Transaction::where('budget_stage_id', $stageId)
            ->where('jenis', 'keluar')
            ->committed()
            ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
            ->sum('nominal');
        $sisaStage = $stage->nominal - $stageUsed;

        if ($nominal > $sisaPos) {
            throw ValidationException::withMessages([
                'nominal' => 'Melebihi sisa pagu Pos "'.$category->nama.'". Sisa: Rp '.number_format((float) $sisaPos, 0, ',', '.'),
            ]);
        }

        if ($nominal > $sisaStage) {
            throw ValidationException::withMessages([
                'nominal' => 'Melebihi sisa dana tahap "'.$stage->nama_tahap.'". Sisa: Rp '.number_format((float) $sisaStage, 0, ',', '.'),
            ]);
        }
    }
}
