<?php

namespace Tests\Feature;

use App\Models\BudgetStage;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerificationTest extends TestCase
{
    use RefreshDatabase;

    private function payload(Category $category, BudgetStage $stage, string $nominal = '100.000'): array
    {
        return [
            'tanggal' => now()->toDateString(),
            'category_id' => $category->id,
            'budget_stage_id' => $stage->id,
            'nominal' => $nominal,
            'keterangan' => 'Uji verifikasi',
        ];
    }

    public function test_bendahara_transaction_is_saved_as_draft(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 1_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);

        $this->actingAs($bendahara)
            ->post(route('transactions.store'), $this->payload($category, $stage))
            ->assertRedirect(route('transactions.index'));

        $this->assertDatabaseHas('transactions', [
            'nominal' => 100000,
            'status' => Transaction::STATUS_DRAFT,
            'verified_by' => null,
        ]);
    }

    public function test_admin_transaction_is_auto_approved(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['budget' => 1_000_000]);
        $stage = BudgetStage::factory()->create(['nominal' => 5_000_000]);

        $this->actingAs($admin)
            ->post(route('transactions.store'), $this->payload($category, $stage))
            ->assertRedirect(route('transactions.index'));

        $this->assertDatabaseHas('transactions', [
            'nominal' => 100000,
            'status' => Transaction::STATUS_DISETUJUI,
            'verified_by' => $admin->id,
        ]);
    }

    public function test_admin_can_verify_draft_transaction(): void
    {
        $admin = User::factory()->admin()->create();
        $transaction = Transaction::factory()->draft()->create();

        $this->actingAs($admin)
            ->post(route('transactions.verify', $transaction->id))
            ->assertRedirect();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => Transaction::STATUS_DISETUJUI,
            'verified_by' => $admin->id,
        ]);
    }

    public function test_admin_can_reject_draft_transaction(): void
    {
        $admin = User::factory()->admin()->create();
        $transaction = Transaction::factory()->draft()->create();

        $this->actingAs($admin)
            ->post(route('transactions.reject', $transaction->id))
            ->assertRedirect();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => Transaction::STATUS_DITOLAK,
            'verified_by' => $admin->id,
        ]);
    }

    public function test_admin_cannot_verify_non_draft_transaction(): void
    {
        $admin = User::factory()->admin()->create();
        $transaction = Transaction::factory()->create([
            'status' => Transaction::STATUS_DISETUJUI,
            'verified_by' => $admin->id,
            'verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->post(route('transactions.verify', $transaction->id))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => Transaction::STATUS_DISETUJUI,
        ]);
    }

    public function test_admin_cannot_reject_non_draft_transaction(): void
    {
        $admin = User::factory()->admin()->create();
        $transaction = Transaction::factory()->create([
            'status' => Transaction::STATUS_DISETUJUI,
            'verified_by' => $admin->id,
            'verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->post(route('transactions.reject', $transaction->id), ['reason' => 'Tidak valid'])
            ->assertSessionHas('error');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => Transaction::STATUS_DISETUJUI,
            'rejection_reason' => null,
        ]);
    }

    public function test_rejection_reason_is_saved_and_visible(): void
    {
        $admin = User::factory()->admin()->create();
        $transaction = Transaction::factory()->draft()->create();

        $this->actingAs($admin)
            ->post(route('transactions.reject', $transaction->id), ['reason' => 'Bukti pengeluaran kurang'])
            ->assertRedirect();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => Transaction::STATUS_DITOLAK,
            'rejection_reason' => 'Bukti pengeluaran kurang',
        ]);

        $this->actingAs($admin)
            ->get(route('transactions.index'))
            ->assertSee('Bukti pengeluaran kurang');
    }

    public function test_verify_clears_previous_rejection_reason(): void
    {
        $admin = User::factory()->admin()->create();
        $transaction = Transaction::factory()->draft()->create([
            'rejection_reason' => 'Perlu perbaikan',
        ]);

        $this->actingAs($admin)
            ->post(route('transactions.verify', $transaction->id))
            ->assertRedirect();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => Transaction::STATUS_DISETUJUI,
            'rejection_reason' => null,
        ]);
    }

    public function test_verifier_name_survives_user_deletion(): void
    {
        $verifier = User::factory()->admin()->create(['name' => 'Verifikator Tetap']);
        $otherAdmin = User::factory()->admin()->create();
        $transaction = Transaction::factory()->draft()->create();

        $this->actingAs($verifier)
            ->post(route('transactions.verify', $transaction->id))
            ->assertRedirect();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'verified_by_name' => 'Verifikator Tetap',
        ]);

        $this->actingAs($otherAdmin)
            ->delete(route('users.destroy', $verifier->id))
            ->assertRedirect(route('users.index'));

        $this->actingAs($otherAdmin)
            ->get(route('transactions.index'))
            ->assertOk()
            ->assertSee('Verifikator Tetap');
    }

    public function test_admin_can_bulk_verify_draft_transactions(): void
    {
        $admin = User::factory()->admin()->create();
        $drafts = Transaction::factory()->draft()->count(2)->create();
        $approved = Transaction::factory()->create(['status' => Transaction::STATUS_DISETUJUI]);

        $this->actingAs($admin)
            ->post(route('transactions.bulk-verify'), ['ids' => $drafts->pluck('id')->all()])
            ->assertRedirect();

        $this->assertSame(
            2,
            Transaction::whereIn('id', $drafts->pluck('id'))->where('status', Transaction::STATUS_DISETUJUI)->where('verified_by', $admin->id)->count()
        );
        $this->assertDatabaseHas('transactions', [
            'id' => $approved->id,
            'status' => Transaction::STATUS_DISETUJUI,
        ]);
    }

    public function test_bulk_reject_requires_a_reason(): void
    {
        $admin = User::factory()->admin()->create();
        $drafts = Transaction::factory()->draft()->count(2)->create();

        $this->actingAs($admin)
            ->post(route('transactions.bulk-reject'), ['ids' => $drafts->pluck('id')->all()])
            ->assertSessionHasErrors('reason');

        $this->assertSame(
            2,
            Transaction::whereIn('id', $drafts->pluck('id'))->where('status', Transaction::STATUS_DRAFT)->count()
        );
    }

    public function test_admin_can_bulk_reject_with_reason(): void
    {
        $admin = User::factory()->admin()->create();
        $drafts = Transaction::factory()->draft()->count(2)->create();

        $this->actingAs($admin)
            ->post(route('transactions.bulk-reject'), [
                'ids' => $drafts->pluck('id')->all(),
                'reason' => 'Berkas tidak lengkap',
            ])
            ->assertRedirect();

        $this->assertSame(
            2,
            Transaction::whereIn('id', $drafts->pluck('id'))
                ->where('status', Transaction::STATUS_DITOLAK)
                ->where('rejection_reason', 'Berkas tidak lengkap')
                ->count()
        );
    }

    public function test_bendahara_cannot_bulk_verify_transactions(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $draft = Transaction::factory()->draft()->create();

        $this->actingAs($bendahara)
            ->post(route('transactions.bulk-verify'), ['ids' => [$draft->id]])
            ->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $draft->id,
            'status' => Transaction::STATUS_DRAFT,
        ]);
    }

    public function test_bendahara_cannot_verify_transaction(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $transaction = Transaction::factory()->draft()->create();

        $this->actingAs($bendahara)
            ->post(route('transactions.verify', $transaction->id))
            ->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => Transaction::STATUS_DRAFT,
        ]);
    }

    public function test_viewer_cannot_verify_transaction(): void
    {
        $viewer = User::factory()->viewer()->create();
        $transaction = Transaction::factory()->draft()->create();

        $this->actingAs($viewer)
            ->post(route('transactions.verify', $transaction->id))
            ->assertForbidden();
    }

    public function test_approved_scope_excludes_drafts_and_rejected(): void
    {
        Transaction::factory()->create(['nominal' => 100_000, 'status' => Transaction::STATUS_DISETUJUI]);
        Transaction::factory()->create(['nominal' => 200_000, 'status' => Transaction::STATUS_DRAFT]);
        Transaction::factory()->create(['nominal' => 300_000, 'status' => Transaction::STATUS_DITOLAK]);

        $this->assertEquals(100_000, Transaction::approved()->sum('nominal'));
    }
}
