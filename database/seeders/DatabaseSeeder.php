<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $email = config('keuangan.admin.email');
        $password = config('keuangan.admin.password');
        $hasEnvCredentials = filled($email) && filled($password);

        if (! $hasEnvCredentials && ! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Seeder admin dilewati: isi SEED_ADMIN_EMAIL dan SEED_ADMIN_PASSWORD untuk membuat akun di lingkungan ini.');

            return;
        }

        $email = $email ?: 'admin@nyuatan.local';
        $generatedPassword = blank($password);
        $password = $password ?: Str::password(16);

        $user = User::firstOrCreate(
            ['email' => $email],
            [
                'name' => 'Administrator',
                'password' => $password,
                'role' => User::ROLE_ADMIN,
            ]
        );

        if (! $user->wasRecentlyCreated) {
            $this->command?->info('Akun admin '.$email.' sudah ada; kata sandi tidak diubah.');

            return;
        }

        $this->command?->warn('Akun admin dibuat: '.$email);

        if ($generatedPassword) {
            $this->command?->warn('Kata sandi sementara: '.$password);
            $this->command?->warn('Segera ganti kata sandi setelah login pertama.');
        }
    }
}
