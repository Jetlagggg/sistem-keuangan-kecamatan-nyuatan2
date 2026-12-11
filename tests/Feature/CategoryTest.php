<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_view_monev_dashboard(): void
    {
        $bendahara = User::factory()->bendahara()->create();

        $this->actingAs($bendahara)->get(route('dashboard'))->assertOk();
    }

    public function test_budget_is_parsed_and_stored_when_creating_category(): void
    {
        $bendahara = User::factory()->bendahara()->create();

        $this->actingAs($bendahara)->post(route('categories.store'), [
            'nama' => 'Pos Besar',
            'budget' => '1.500.000',
        ])->assertRedirect(route('categories.index'));

        $category = Category::where('nama', 'Pos Besar')->first();

        $this->assertNotNull($category);
        $this->assertEquals(1500000, $category->budget);
        $this->assertDatabaseHas('categories', [
            'nama' => 'Pos Besar',
            'budget' => 1500000,
        ]);
    }

    public function test_category_budget_cannot_be_lowered_below_committed_spending(): void
    {
        $bendahara = User::factory()->bendahara()->create();
        $category = Category::factory()->create(['budget' => 1_000_000]);

        Transaction::factory()->create([
            'category_id' => $category->id,
            'nominal' => 800_000,
            'status' => Transaction::STATUS_DISETUJUI,
        ]);

        $this->actingAs($bendahara)
            ->from(route('categories.index'))
            ->put(route('categories.update', $category), [
                'nama' => $category->nama,
                'budget' => '100.000',
            ])
            ->assertSessionHasErrors('budget');

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'budget' => 1_000_000,
        ]);
    }

    public function test_non_numeric_budget_is_rejected(): void
    {
        $bendahara = User::factory()->bendahara()->create();

        $this->actingAs($bendahara)
            ->from(route('categories.index'))
            ->post(route('categories.store'), [
                'nama' => 'Pos Invalid',
                'budget' => 'abc',
            ])
            ->assertSessionHasErrors('budget');

        $this->assertDatabaseMissing('categories', ['nama' => 'Pos Invalid']);
    }
}
