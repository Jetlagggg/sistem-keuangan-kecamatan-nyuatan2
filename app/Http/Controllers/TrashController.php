<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\BudgetStage;
use App\Models\Category;
use App\Models\Transaction;
use App\Support\BudgetGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrashController extends Controller
{
    public function index()
    {
        abort_unless(auth()->user()->isAdmin(), 403);

        $transactions = Transaction::onlyTrashed()
            ->with(['category', 'budgetStage'])
            ->latest('deleted_at')
            ->paginate(25, ['*'], 'transactions_page')
            ->withQueryString();

        $categories = Category::onlyTrashed()
            ->latest('deleted_at')
            ->paginate(25, ['*'], 'categories_page')
            ->withQueryString();

        $stages = BudgetStage::onlyTrashed()
            ->latest('deleted_at')
            ->paginate(25, ['*'], 'stages_page')
            ->withQueryString();

        return view('arsip.index', compact('transactions', 'categories', 'stages'));
    }

    public function restoreTransaction(int $id)
    {
        $transaction = Transaction::onlyTrashed()->findOrFail($id);
        $this->authorize('restore', $transaction);

        try {
            DB::transaction(function () use ($transaction) {
                $locked = Transaction::onlyTrashed()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
                $category = Category::withTrashed()->whereKey($locked->category_id)->first();
                $stage = BudgetStage::withTrashed()->whereKey($locked->budget_stage_id)->first();

                if (! $category || $category->trashed() || ! $stage || $stage->trashed()) {
                    throw ValidationException::withMessages([
                        'restore' => 'Pos atau dana transaksi masih diarsipkan. Pulihkan induknya terlebih dahulu.',
                    ]);
                }

                if (! $locked->isRejected()) {
                    BudgetGuard::ensure((int) $locked->nominal, (int) $locked->category_id, (int) $locked->budget_stage_id);
                }

                $locked->restore();
            });
        } catch (ValidationException $e) {
            return back()->with('error', $e->validator->errors()->first());
        }

        ActivityLog::record('restore', 'transactions', $transaction->id, 'Memulihkan transaksi');

        return back()->with('success', 'Transaksi dipulihkan.');
    }

    public function restoreCategory(int $id)
    {
        $category = Category::onlyTrashed()->findOrFail($id);
        $this->authorize('restore', $category);

        $category->restore();

        ActivityLog::record('restore', 'categories', $category->id, 'Memulihkan pos '.$category->nama);

        return back()->with('success', 'Pos Kegiatan dipulihkan.');
    }

    public function restoreBudgetStage(int $id)
    {
        $stage = BudgetStage::onlyTrashed()->findOrFail($id);
        $this->authorize('restore', $stage);

        $stage->restore();

        ActivityLog::record('restore', 'budget_stages', $stage->id, 'Memulihkan dana '.$stage->nama_tahap);

        return back()->with('success', 'Dana dipulihkan.');
    }

    public function forceDeleteTransaction(int $id)
    {
        $transaction = Transaction::onlyTrashed()->findOrFail($id);
        $this->authorize('forceDelete', $transaction);

        ActivityLog::record('force-delete', 'transactions', $transaction->id, 'Menghapus permanen transaksi');

        $transaction->forceDelete();

        return back()->with('success', 'Transaksi dihapus permanen.');
    }

    public function forceDeleteCategory(int $id)
    {
        $category = Category::onlyTrashed()->findOrFail($id);
        $this->authorize('forceDelete', $category);

        if (Transaction::withTrashed()->where('category_id', $category->id)->exists()) {
            return back()->with('error', 'Pos masih memiliki transaksi (termasuk yang diarsipkan). Pulihkan dan hapus transaksinya dahulu.');
        }

        ActivityLog::record('force-delete', 'categories', $category->id, 'Menghapus permanen pos '.$category->nama);

        $category->forceDelete();

        return back()->with('success', 'Pos Kegiatan dihapus permanen.');
    }

    public function forceDeleteBudgetStage(int $id)
    {
        $stage = BudgetStage::onlyTrashed()->findOrFail($id);
        $this->authorize('forceDelete', $stage);

        if (Transaction::withTrashed()->where('budget_stage_id', $stage->id)->exists()) {
            return back()->with('error', 'Dana masih dipakai transaksi (termasuk yang diarsipkan). Pulihkan dan hapus transaksinya dahulu.');
        }

        ActivityLog::record('force-delete', 'budget_stages', $stage->id, 'Menghapus permanen dana '.$stage->nama_tahap);

        $stage->forceDelete();

        return back()->with('success', 'Dana dihapus permanen.');
    }
}
