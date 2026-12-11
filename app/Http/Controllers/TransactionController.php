<?php

namespace App\Http\Controllers;

use App\Http\Requests\TransactionFilterRequest;
use App\Models\ActivityLog;
use App\Models\BudgetStage;
use App\Models\Transaction;
use App\Support\BudgetGuard;
use App\Support\DashboardCache;
use App\Support\LaporanSpreadsheet;
use App\Support\LedgerBalance;
use App\Support\LikeFilter;
use App\Support\ReportBalance;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TransactionController extends Controller
{
    public function index(TransactionFilterRequest $request)
    {
        $transactions = $this->filteredQuery($request)
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $stats = DashboardCache::stats();

        $paguGlobal = $stats['pagu'];
        $totalKeluar = $stats['terserap'];
        $saldoAkhir = $paguGlobal - $totalKeluar;

        $totalPending = $stats['pending'];
        $jumlahPending = $stats['pending_count'];

        $categories = DashboardCache::pos(approvedOnly: false);
        $stages = BudgetStage::withSum(
            ['transactions as komitmen' => fn ($query) => $query->where('jenis', 'keluar')->committed()],
            'nominal'
        )->orderBy('id', 'desc')->get();

        $saldoMap = LedgerBalance::forPage($transactions->getCollection(), $request);

        return view('transactions.index', compact(
            'transactions', 'categories', 'stages',
            'paguGlobal', 'totalKeluar', 'saldoAkhir',
            'totalPending', 'jumlahPending', 'saldoMap'
        ));
    }

    public function store(Request $request)
    {
        $this->authorize('create', Transaction::class);

        $request->validate([
            'tanggal' => 'required|date',
            'category_id' => 'required|exists:categories,id',
            'budget_stage_id' => 'required|exists:budget_stages,id',
            'nominal' => ['required', 'regex:/^[0-9.]{1,30}$/'],
            'penerima' => 'nullable|string|max:255',
            'keterangan' => 'nullable|string|max:1000',
        ]);

        $nominal = $this->parseNominal($request->nominal);
        $approved = $request->user()->isAdmin();

        $transaction = DB::transaction(function () use ($request, $nominal, $approved) {
            $this->guardBudget($nominal, (int) $request->category_id, (int) $request->budget_stage_id);

            return Transaction::create([
                'tanggal' => $request->tanggal,
                'category_id' => $request->category_id,
                'budget_stage_id' => $request->budget_stage_id,
                'nominal' => $nominal,
                'penerima' => $request->penerima,
                'keterangan' => $request->keterangan,
                'jenis' => 'keluar',
                'status' => $approved ? Transaction::STATUS_DISETUJUI : Transaction::STATUS_DRAFT,
                'verified_by' => $approved ? $request->user()->id : null,
                'verified_by_name' => $approved ? $request->user()->name : null,
                'verified_at' => $approved ? now() : null,
            ]);
        });

        ActivityLog::record('create', 'transactions', $transaction->id, 'Menambahkan transaksi');

        $message = $approved
            ? 'Transaksi berhasil disimpan!'
            : 'Transaksi tersimpan dan menunggu verifikasi admin.';

        return redirect()->route('transactions.index')->with('success', $message);
    }

    public function update(Request $request, Transaction $transaction)
    {
        $this->authorize('update', $transaction);

        $request->validate([
            'tanggal' => 'required|date',
            'category_id' => 'required|exists:categories,id',
            'budget_stage_id' => 'required|exists:budget_stages,id',
            'nominal' => ['required', 'regex:/^[0-9.]{1,30}$/'],
            'penerima' => 'nullable|string|max:255',
            'keterangan' => 'nullable|string|max:1000',
        ]);

        $nominal = $this->parseNominal($request->nominal);

        DB::transaction(function () use ($request, $transaction, $nominal) {
            $locked = Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if (! $request->user()->can('update', $locked)) {
                abort(403);
            }

            $this->guardBudget($nominal, (int) $request->category_id, (int) $request->budget_stage_id, $locked);

            $attributes = [
                'tanggal' => $request->tanggal,
                'category_id' => $request->category_id,
                'budget_stage_id' => $request->budget_stage_id,
                'nominal' => $nominal,
                'penerima' => $request->penerima,
                'keterangan' => $request->keterangan,
            ];

            if ($request->user()->isAdmin() && ! $locked->isDraft()) {
                $attributes['status'] = Transaction::STATUS_DRAFT;
                $attributes['verified_by'] = null;
                $attributes['verified_by_name'] = null;
                $attributes['verified_at'] = null;
                $attributes['rejection_reason'] = null;
            }

            $locked->update($attributes);
        });

        ActivityLog::record('update', 'transactions', $transaction->id, 'Mengubah transaksi');

        return redirect()->route('transactions.index')
            ->with('success', 'Transaksi diperbarui!');
    }

    public function destroy(Transaction $transaction)
    {
        $this->authorize('delete', $transaction);

        ActivityLog::record('delete', 'transactions', $transaction->id, 'Menghapus transaksi');

        $transaction->delete();

        return redirect()->route('transactions.index')
            ->with('success', 'Transaksi dihapus!');
    }

    public function bulkVerify(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'exists:transactions,id'],
        ]);

        $approved = DB::transaction(function () use ($request, $data) {
            $transactions = Transaction::whereIn('id', $data['ids'])->lockForUpdate()->get();
            $count = 0;

            foreach ($transactions as $transaction) {
                if (! $transaction->isDraft()) {
                    continue;
                }

                $transaction->update([
                    'status' => Transaction::STATUS_DISETUJUI,
                    'verified_by' => $request->user()->id,
                    'verified_by_name' => $request->user()->name,
                    'verified_at' => now(),
                    'rejection_reason' => null,
                ]);

                ActivityLog::record('update', 'transactions', $transaction->id, 'Menyetujui transaksi (massal)');
                $count++;
            }

            return $count;
        });

        if ($approved === 0) {
            return back()->with('error', 'Tidak ada transaksi menunggu verifikasi pada pilihan tersebut.');
        }

        return back()->with('success', $approved.' transaksi disetujui.');
    }

    public function bulkReject(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'exists:transactions,id'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $rejected = DB::transaction(function () use ($request, $data) {
            $transactions = Transaction::whereIn('id', $data['ids'])->lockForUpdate()->get();
            $count = 0;

            foreach ($transactions as $transaction) {
                if (! $transaction->isDraft()) {
                    continue;
                }

                $transaction->update([
                    'status' => Transaction::STATUS_DITOLAK,
                    'verified_by' => $request->user()->id,
                    'verified_by_name' => $request->user()->name,
                    'verified_at' => now(),
                    'rejection_reason' => $data['reason'],
                ]);

                ActivityLog::record('update', 'transactions', $transaction->id, 'Menolak transaksi (massal)');
                $count++;
            }

            return $count;
        });

        if ($rejected === 0) {
            return back()->with('error', 'Tidak ada transaksi menunggu verifikasi pada pilihan tersebut.');
        }

        return back()->with('success', $rejected.' transaksi ditolak.');
    }

    public function verify(Request $request, Transaction $transaction)
    {
        $this->authorize('verify', $transaction);

        $verified = DB::transaction(function () use ($request, $transaction) {
            $locked = Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isDraft()) {
                return false;
            }

            $locked->update([
                'status' => Transaction::STATUS_DISETUJUI,
                'verified_by' => $request->user()->id,
                'verified_by_name' => $request->user()->name,
                'verified_at' => now(),
                'rejection_reason' => null,
            ]);

            return true;
        });

        if (! $verified) {
            return back()->with('error', 'Hanya transaksi menunggu verifikasi yang dapat disetujui.');
        }

        ActivityLog::record('update', 'transactions', $transaction->id, 'Menyetujui transaksi');

        return back()->with('success', 'Transaksi disetujui.');
    }

    public function reject(Request $request, Transaction $transaction)
    {
        $this->authorize('verify', $transaction);

        $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $rejected = DB::transaction(function () use ($request, $transaction) {
            $locked = Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isDraft()) {
                return false;
            }

            $locked->update([
                'status' => Transaction::STATUS_DITOLAK,
                'verified_by' => $request->user()->id,
                'verified_by_name' => $request->user()->name,
                'verified_at' => now(),
                'rejection_reason' => $request->reason,
            ]);

            return true;
        });

        if (! $rejected) {
            return back()->with('error', 'Hanya transaksi menunggu verifikasi yang dapat ditolak.');
        }

        ActivityLog::record('update', 'transactions', $transaction->id, 'Menolak transaksi');

        return back()->with('success', 'Transaksi ditolak.');
    }

    public function cetak(TransactionFilterRequest $request)
    {
        $transactions = $this->filteredQuery($request, approvedOnly: true)->oldest()->get();

        $balance = ReportBalance::for($request);

        if ($request->filled('budget_stage_id')) {
            $gu = BudgetStage::find($request->budget_stage_id);
            $judulLaporan = 'Laporan Transaksi - '.($gu ? $gu->nama_tahap : '');
        } else {
            $judulLaporan = 'Laporan Transaksi Keuangan (Semua Dana)';
        }

        $pdf = Pdf::loadView('transactions.cetak', compact(
            'transactions',
            'balance',
            'judulLaporan'
        ));

        $pdf->setPaper('a4', 'landscape');

        return $pdf->stream('laporan-transaksi.pdf');
    }

    public function export(TransactionFilterRequest $request)
    {
        $transactions = $this->filteredQuery($request)->oldest()->get();

        $spreadsheet = LaporanSpreadsheet::transaksi($transactions, withStatus: true);

        return LaporanSpreadsheet::download($spreadsheet, 'laporan-transaksi-'.now()->format('Ymd-His').'.xlsx');
    }

    public function exportOfficial(TransactionFilterRequest $request)
    {
        $transactions = $this->filteredQuery($request, approvedOnly: true)->oldest()->get();

        $spreadsheet = LaporanSpreadsheet::transaksi($transactions);

        return LaporanSpreadsheet::download($spreadsheet, 'laporan-transaksi-resmi-'.now()->format('Ymd-His').'.xlsx');
    }

    private function filteredQuery(Request $request, bool $approvedOnly = false)
    {
        $query = Transaction::query()->with(['category', 'budgetStage']);

        if ($approvedOnly) {
            $query->approved();
        } elseif ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('keyword')) {
            $pattern = LikeFilter::pattern((string) $request->input('keyword'));
            $query->where(function ($q) use ($pattern) {
                $q->whereRaw("keterangan LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("penerima LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        if ($request->filled('start_date')) {
            $query->where('tanggal', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->where('tanggal', '<=', $request->end_date);
        }

        if ($request->filled('budget_stage_id')) {
            $query->where('budget_stage_id', $request->budget_stage_id);
        }

        return $query;
    }

    private function parseNominal(string $value): int
    {
        return (int) preg_replace('/[^0-9]/', '', $value);
    }

    private function guardBudget(int $nominal, int $categoryId, int $stageId, ?Transaction $existing = null): void
    {
        BudgetGuard::ensure($nominal, $categoryId, $stageId, $existing);
    }
}
