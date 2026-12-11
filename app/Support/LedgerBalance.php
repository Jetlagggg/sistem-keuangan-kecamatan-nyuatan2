<?php

namespace App\Support;

use App\Models\Transaction;
use Illuminate\Http\Request;

class LedgerBalance
{
    /**
     * @param  iterable<int, Transaction>  $transactions
     * @return array<int, int|null>
     */
    public static function forPage(iterable $transactions, Request $request): array
    {
        $rows = collect($transactions);

        if ($rows->isEmpty()) {
            return [];
        }

        $oldest = $rows->sortBy(
            fn (Transaction $transaction) => $transaction->tanggal->format('Y-m-d').'|'.str_pad((string) $transaction->id, 10, '0', STR_PAD_LEFT)
        )->first();

        $oldestDate = $oldest->tanggal->format('Y-m-d');

        $opening = (int) Transaction::query()
            ->approved()
            ->where('jenis', 'keluar')
            ->when($request->filled('budget_stage_id'), fn ($query) => $query->where('budget_stage_id', $request->input('budget_stage_id')))
            ->when($request->filled('start_date'), fn ($query) => $query->whereDate('tanggal', '>=', $request->input('start_date')))
            ->when($request->filled('end_date'), fn ($query) => $query->whereDate('tanggal', '<=', $request->input('end_date')))
            ->where(function ($query) use ($oldestDate, $oldest) {
                $query->whereDate('tanggal', '<', $oldestDate)
                    ->orWhere(function ($query) use ($oldestDate, $oldest) {
                        $query->whereDate('tanggal', $oldestDate)
                            ->where('id', '<', $oldest->id);
                    });
            })
            ->sum('nominal');

        $balances = [];
        $running = $opening;

        foreach ($rows->sortBy(fn (Transaction $transaction) => $transaction->tanggal->format('Y-m-d').'|'.str_pad((string) $transaction->id, 10, '0', STR_PAD_LEFT)) as $transaction) {
            if ($transaction->isApproved()) {
                $running += (int) $transaction->nominal;
                $balances[$transaction->id] = $running;
            } else {
                $balances[$transaction->id] = null;
            }
        }

        return $balances;
    }
}
