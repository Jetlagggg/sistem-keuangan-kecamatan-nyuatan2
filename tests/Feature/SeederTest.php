<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_does_not_create_default_admin_in_production(): void
    {
        $this->app['env'] = 'production';
        config([
            'keuangan.admin.email' => null,
            'keuangan.admin.password' => null,
        ]);

        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_database_seeder_creates_admin_in_local_environment(): void
    {
        $this->app['env'] = 'local';
        config([
            'keuangan.admin.email' => null,
            'keuangan.admin.password' => null,
        ]);

        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);

        $this->assertDatabaseHas('users', [
            'email' => 'admin@nyuatan.local',
            'role' => 'admin',
        ]);
    }
}
