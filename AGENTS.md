# AGENTS.md

Panduan singkat untuk agen/developer yang bekerja di repo ini.

## Ringkasan Proyek

Sistem Keuangan Kecamatan Nyuatan — aplikasi Laravel 12 (PHP ^8.3) berbasis Blade +
Bootstrap untuk monev anggaran dan pencatatan transaksi keuangan.

- Aset frontend dimuat via **CDN** (Bootstrap, Font Awesome, Google Fonts) dengan SRI,
  ditambah stylesheet lokal `public/css/buku-kas.css` untuk redesign Buku Kas.
  Tampilan **tidak** memakai `@vite`, jadi `npm install`/`npm run build` tidak wajib
  untuk menjalankan aplikasi.
- Sistem visual didokumentasikan di `DESIGN.md` (token, tipografi, komponen); sidecar
  mesin ada di `.impeccable/design.json`.
- Tema gelap/terang dikelola `public/js/theme.js`; preferensi disimpan di
  `localStorage` (`buku-kas-theme`) dan default mengikuti preferensi sistem.
- Zona waktu aplikasi: `Asia/Makassar` (lihat `config/app.php`).

## Perintah Penting

```bash
# Instalasi
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed

# Menjalankan aplikasi
php artisan serve

# Pengujian (wajib sebelum commit)
php artisan test
# atau
composer test

# Lint / format kode PHP (Laravel Pint, preset "laravel")
php vendor/bin/pint          # perbaiki otomatis
php vendor/bin/pint --test   # cek tanpa mengubah (dipakai CI)

# Analisis statis (Larastan, level 5)
php vendor/bin/phpstan analyse   # atau: composer analyse

# Cadangan database (SQLite: salin berkas, MySQL: mysqldump) + retensi otomatis
php artisan keuangan:backup --keep=14

# Data contoh (di luar produksi)
php artisan db:seed --class=DemoSeeder
```

Pengujian memakai SQLite in-memory (`phpunit.xml`), jadi tidak perlu database untuk `php artisan test`.

## Konvensi

- Ikuti gaya Laravel Pint; jalankan `pint` sebelum commit.
- Jangan tambahkan komentar kecuali diminta.
- Validasi input di controller dengan `$request->validate([...])`; parsing nominal memakai
  helper `parseNominal()`/`parseAmount()` (hapus non-digit).
- Uang disimpan sebagai integer rupiah penuh (tanpa desimal).

## Arsitektur & Aturan Penting

- **Role pengguna** (`users.role`): `admin` (penuh), `bendahara` (buat/ubah), `viewer` (read-only).
  Otorisasi lewat Policy di `app/Policies` (`create`/`update` = `canManage()`, `delete` = `isAdmin()`).
- **Soft delete** aktif pada `Transaction`, `Category`, `BudgetStage` (`deleted_at`).
  Hapus = arsip; query default mengabaikan baris terhapus. Pemulihan/hapus permanen
  (admin) lewat `TrashController` (`/arsip`).
- **Manajemen pengguna** khusus admin (`UserPolicy`, `UserController`); admin terakhir
  tidak bisa dihapus atau diturunkan role-nya.
- **Batas anggaran** dijaga di server oleh `TransactionController::guardBudget()` di dalam
  `DB::transaction` + `lockForUpdate` (aman dari input bersamaan): pengeluaran tidak boleh
  melebihi sisa pagu pos maupun sisa dana tahap.
- **Status & verifikasi transaksi** (`transactions.status`): `draft`, `disetujui`, `ditolak`.
  Input bendahara → `draft`; input admin → otomatis `disetujui`. Admin menyetujui/menolak lewat
  `transactions.verify` / `transactions.reject` atau massal lewat `transactions.bulk-verify` /
  `transactions.bulk-reject` (`TransactionPolicy::verify` = admin; bulk reject wajib `reason`).
  Hanya transaksi `disetujui` (scope `approved`) yang dihitung sebagai realisasi dan tampil di
  laporan PDF/XLSX resmi; `guardBudget` menghitung `draft` + `disetujui` via scope `committed`,
  sedangkan `ditolak` tidak memakai pagu.
- **Dua mode ekspor**: `transactions.export` mengikuti filter aktif dan menyertakan kolom status
  (transaksi kerja), sedangkan `transactions.export.official` + `transactions.cetak` hanya
  transaksi `disetujui`.
- **Saldo**: `LedgerBalance::forPage` menghitung saldo berjalan dari transaksi `disetujui`
  (opening sebelum baris pertama halaman); `ReportBalance::for` menghitung saldo PDF.
- **Bahasa**: locale `id` (`lang/id`), pesan validasi/auth/paginasi berbahasa Indonesia.
- **Audit trail**: setiap perubahan memanggil `ActivityLog::record(...)`; nama/peran pelaku
  (`actor_name`, `actor_role`) dan nama verifikator (`verified_by_name`) disimpan sebagai snapshot.
  Halaman riwayat hanya dapat diakses admin (`ActivityLogPolicy`).
- **Pencadangan**: `app/Console/Commands/BackupDatabase.php` (`keuangan:backup`) menyalin
  database ke `storage/app/backups` (konfigurasi `config/keuangan.php`); dijadwalkan harian
  di `routes/console.php`.
- **Keamanan**: middleware `App\Http\Middleware\SecurityHeaders` menambahkan CSP & header
  keamanan ke semua respons; login dibatasi rate limit dan dikunci sementara setelah
  beberapa kali gagal (`users.locked_until`, parameter di `config/keuangan.php`); kata sandi
  wajib minimal 8 karakter berisi huruf & angka. HTTPS dipaksa saat `APP_ENV=production`.
- **Cache dashboard**: `app/Support/DashboardCache.php` (TTL 2 menit) menyimpan agregat pagu,
  serapan, sisa alokasi, tren, dan daftar pos; otomatis dibersihkan oleh hook `booted()`
  pada model `Transaction`, `Category`, dan `BudgetStage`.
- Migrasi baru diberi prefix tanggal; hindari mengubah migrasi yang sudah dijalankan di produksi
  selain perbaikan format.

## CI

`.github/workflows/tests.yml` menjalankan `./vendor/bin/pint --test`,
`./vendor/bin/phpstan analyse`, dan `php artisan test` pada setiap push/PR.
