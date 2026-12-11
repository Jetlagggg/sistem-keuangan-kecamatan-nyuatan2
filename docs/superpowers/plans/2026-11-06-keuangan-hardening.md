# Hardening Keuangan Nyuatan Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menutup seluruh temuan audit fungsional, keamanan, laporan, UX, dan aksesibilitas pada aplikasi keuangan Kecamatan Nyuatan tanpa mengubah identitas visual Buku Kas.

**Architecture:** Perbaikan dipusatkan pada aturan domain (status transaksi, pagu, restore, verifikasi), lalu laporan/ekspor, lalu keamanan dan UX. Perilaku baru dijaga dengan feature test PHPUnit; tampilan tetap Blade + CSS yang ada.

**Tech Stack:** Laravel 12, PHP 8.3, PHPUnit 11, SQLite (test), PhpSpreadsheet 5, Blade, Bootstrap CDN, Laravel Pint, Larastan level 5.

**Spec:** `.impeccable/critique/2026-11-06T13-15-29Z__resources-views.md`, `PRODUCT.md`, `DESIGN.md`.

## Global Constraints

- Uang selalu integer rupiah penuh; parsing memakai helper yang ada (`parseNominal`/`parseAmount`).
- Zona waktu `Asia/Makassar`; locale `id`; label UI berbahasa Indonesia.
- Soft delete tetap dipakai untuk `Transaction`, `Category`, `BudgetStage`.
- Otorisasi lewat Policy; admin penuh, bendahara buat/ubah, viewer baca.
- Setiap perubahan data memanggil `ActivityLog::record(...)`.
- Tidak menambah komentar kode kecuali diminta.
- Sebelum selesai: `php vendor/bin/pint --test`, `php vendor/bin/phpstan analyse --memory-limit=1G --no-progress`, `php artisan test`.

## Review Focus

- Transaksi `ditolak` tidak boleh memakan pagu, tetapi draft harus tetap menahan pagu.
- Restore transaksi harus ditolak bila pagu/parent sudah tidak valid.
- Bendahara tidak boleh mengubah transaksi yang sudah disetujui/ditolak; admin yang mengubah harus memicu verifikasi ulang.
- Verifikasi/penolakan hanya sah dari status `draft` dan aman dari balapan.
- Filter tanggal terbalik, tanggal invalid, `%`/`_`/`\` literal, dan stage terhapus harus ditangani tanpa error 500 atau hasil menyesatkan.
- Laporan resmi harus konsisten: hanya `disetujui`; ekspor kerja harus mengikuti filter yang terlihat.
- Saldo PDF harus benar saat filter tanggal/kata kunci/stage aktif.
- User yang dihapus tidak boleh menghilangkan atribusi audit.
- `X-Forwarded-For` tidak boleh memalsukan IP saat tidak ada proxy tepercaya.
- Form yang gagal validasi harus mempertahankan isian dan menampilkan error di dekat field.

---

### Task 1: Pagu hanya dihitung dari draft + disetujui

**Files:**
- Modify: `app/Models/Transaction.php`
- Modify: `app/Http/Controllers/TransactionController.php:246-278`
- Modify: `app/Http/Controllers/CategoryController.php:164-201`
- Test: `tests/Feature/TransactionTest.php`, `tests/Feature/CategoryTest.php`

**Interfaces:**
- Produces: `Transaction::scopeCommitted(Builder $query): Builder` — status `draft` atau `disetujui`.
- Produces: `TransactionController::guardBudget(...)` memakai scope tersebut.

- [ ] **Step 1: Tulis tes gagal — transaksi ditolak tidak memakan pagu**

```php
public function test_rejected_transaction_does_not_consume_budget(): void
{
    $bendahara = User::factory()->bendahara()->create();
    $category = Category::factory()->create(['budget' => 100_000]);
    $stage = BudgetStage::factory()->create(['nominal' => 100_000]);

    Transaction::factory()->create([
        'category_id' => $category->id,
        'budget_stage_id' => $stage->id,
        'nominal' => 100_000,
        'status' => Transaction::STATUS_DITOLAK,
    ]);

    $this->actingAs($bendahara)->post(route('transactions.store'), [
        'tanggal' => now()->toDateString(),
        'category_id' => $category->id,
        'budget_stage_id' => $stage->id,
        'nominal' => '100.000',
    ])->assertRedirect(route('transactions.index'));

    $this->assertDatabaseCount('transactions', 2);
}
```

- [ ] **Step 2: Jalankan tes, pastikan gagal pada validasi `nominal`**

Run: `php artisan test --filter=test_rejected_transaction_does_not_consume_budget`
Expected: FAIL karena pagu dianggap habis.

- [ ] **Step 3: Tambah scope dan pakai di guard**

```php
public function scopeCommitted(Builder $query): Builder
{
    return $query->whereIn('status', [self::STATUS_DRAFT, self::STATUS_DISETUJUI]);
}
```

Di `guardBudget()`, ganti kedua query `sum('nominal')` menjadi `->committed()`.

- [ ] **Step 4: Tulis tes gagal — budget pos tidak boleh di bawah komitmen**

```php
public function test_category_budget_cannot_be_lowered_below_committed_spending(): void
{
    $bendahara = User::factory()->bendahara()->create();
    $category = Category::factory()->create(['budget' => 1_000_000]);
    Transaction::factory()->create([
        'category_id' => $category->id,
        'nominal' => 800_000,
        'status' => Transaction::STATUS_DISETUJUI,
    ]);

    $this->actingAs($bendahara)->put(route('categories.update', $category), [
        'nama' => $category->nama,
        'budget' => '100.000',
    ])->assertSessionHasErrors('budget');
}
```

- [ ] **Step 5: Implementasi validasi budget di `CategoryController::update`**

Hitung `$committed = $category->transactions()->committed()->sum('nominal')`; jika budget baru `< $committed`, lempar `ValidationException` dengan pesan `Pagu tidak boleh lebih kecil dari komitmen Rp ...`.

- [ ] **Step 6: Jalankan tes dan seluruh suite terkait**

Run: `php artisan test --filter="TransactionTest|CategoryTest"`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Models/Transaction.php app/Http/Controllers/TransactionController.php app/Http/Controllers/CategoryController.php tests/Feature/TransactionTest.php tests/Feature/CategoryTest.php
git commit -m "fix: hitung pagu dari transaksi draft dan disetujui"
```

---

### Task 2: Restore transaksi harus melewati guard dan parent aktif

**Files:**
- Modify: `app/Http/Controllers/TrashController.php:28-38`
- Modify: `app/Http/Controllers/TransactionController.php` (ekstrak guard agar bisa dipakai ulang atau buat `app/Support/BudgetGuard.php`)
- Test: `tests/Feature/ArsipTest.php`

**Interfaces:**
- Produces: `App\Support\BudgetGuard::ensure(int $nominal, int $categoryId, int $stageId, ?Transaction $existing = null): void`.
- `guardBudget()` di controller memanggil service ini.

- [ ] **Step 1: Tulis tes gagal — restore melebihi pagu ditolak**

```php
public function test_restore_transaction_is_rejected_when_budget_no_longer_fits(): void
{
    $admin = User::factory()->admin()->create();
    $category = Category::factory()->create(['budget' => 1_000_000]);
    $stage = BudgetStage::factory()->create(['nominal' => 1_000_000]);
    $old = Transaction::factory()->create(['category_id' => $category->id, 'budget_stage_id' => $stage->id, 'nominal' => 600_000]);
    $old->delete();
    Transaction::factory()->create(['category_id' => $category->id, 'budget_stage_id' => $stage->id, 'nominal' => 1_000_000]);

    $this->actingAs($admin)
        ->post(route('arsip.transactions.restore', $old->id))
        ->assertSessionHas('error');

    $this->assertSoftDeleted($old);
}
```

- [ ] **Step 2: Tulis tes gagal — restore dengan parent terarsip ditolak**

Buat transaksi + kategori + tahap, hapus transaksi, hapus kategori, lalu POST restore; harapkan `error` dan transaksi tetap terarsip.

- [ ] **Step 3: Implementasi**

Di `restoreTransaction()`: buka `DB::transaction`, kunci transaksi `lockForUpdate()`, `withTrashed()` cek kategori/tahap aktif (`deleted_at === null`), panggil `BudgetGuard::ensure(...)`, baru `restore()`.

- [ ] **Step 4: Jalankan tes dan suite Arsip**

Run: `php artisan test --filter=ArsipTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/TrashController.php app/Support/BudgetGuard.php app/Http/Controllers/TransactionController.php tests/Feature/ArsipTest.php
git commit -m "fix: validasi pagu dan parent saat restore transaksi"
```

---

### Task 3: State machine verifikasi dan edit transaksi

**Files:**
- Modify: `app/Policies/TransactionPolicy.php`
- Modify: `app/Http/Controllers/TransactionController.php:86-160`
- Create: `database/migrations/2026_11_06_000001_add_rejection_reason_to_transactions_table.php`
- Modify: `app/Models/Transaction.php`
- Modify: `resources/views/transactions/index.blade.php`
- Test: `tests/Feature/VerificationTest.php`, `tests/Feature/TransactionTest.php`

**Interfaces:**
- Produces: `transactions.rejection_reason` nullable string.
- `TransactionPolicy::update` menjadi: admin selalu boleh; bendahara hanya bila `isDraft()`.
- `verify()`/`reject()` hanya untuk status `draft`, dibungkus transaksi + lock.

- [ ] **Step 1: Tulis tes gagal — bendahara tidak bisa mengubah transaksi disetujui**

```php
public function test_bendahara_cannot_update_approved_transaction(): void
{
    $bendahara = User::factory()->bendahara()->create();
    $category = Category::factory()->create(['budget' => 1_000_000]);
    $stage = BudgetStage::factory()->create(['nominal' => 1_000_000]);
    $transaction = Transaction::factory()->create([
        'category_id' => $category->id,
        'budget_stage_id' => $stage->id,
        'nominal' => 100_000,
        'status' => Transaction::STATUS_DISETUJUI,
    ]);

    $this->actingAs($bendahara)->put(route('transactions.update', $transaction), [
        'tanggal' => now()->toDateString(),
        'category_id' => $category->id,
        'budget_stage_id' => $stage->id,
        'nominal' => '200.000',
    ])->assertForbidden();
}
```

- [ ] **Step 2: Tulis tes gagal — edit admin pada transaksi disetujui mereset ke draft**

Assert status kembali `draft`, `verified_by`/`verified_at` null setelah PUT oleh admin.

- [ ] **Step 3: Tulis tes gagal — verify/reject hanya dari draft**

POST verify ke transaksi `disetujui` lalu assert session error dan status tidak berubah; POST reject ke transaksi `disetujui` juga ditolak. Tambah kolom `rejection_reason` dan validasi `reason` maks 500 karakter; simpan saat reject.

- [ ] **Step 4: Implementasi**

Policy update sesuai aturan. `update()`: setelah update, bila `$request->user()->isAdmin()` dan status bukan draft, set `status=draft`, `verified_by=null`, `verified_at=null`, `rejection_reason=null`. `verify()`/`reject()` memakai `DB::transaction` + `lockForUpdate`, cek `$transaction->isDraft()`, jika tidak lempar `ValidationException`/redirect error.

- [ ] **Step 5: Tampilkan alasan penolakan di tabel transaksi**

Di bawah tag status `Ditolak`, tampilkan `rejection_reason` bila ada.

- [ ] **Step 6: Jalankan tes**

Run: `php artisan test --filter="VerificationTest|TransactionTest"`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Policies/TransactionPolicy.php app/Http/Controllers/TransactionController.php app/Models/Transaction.php database/migrations tests/Feature/VerificationTest.php tests/Feature/TransactionTest.php resources/views/transactions/index.blade.php
git commit -m "fix: kunci edit dan transisi status verifikasi transaksi"
```

---

### Task 4: Amankan kredensial seeder

**Files:**
- Modify: `database/seeders/DatabaseSeeder.php`
- Modify: `README.md`
- Test: `tests/Feature/SeederTest.php`

**Interfaces:**
- Seeder membuat admin hanya bila `app()->environment(['local', 'testing'])` atau `SEED_ADMIN_EMAIL`/`SEED_ADMIN_PASSWORD` diisi.
- Bila memakai env, password diambil dari env; bila local tanpa env, password acak dicetak lewat `$this->command->warn()`.

- [ ] **Step 1: Tulis tes gagal — production tanpa env tidak membuat akun default**

```php
public function test_database_seeder_does_not_create_default_admin_in_production(): void
{
    $this->app['env'] = 'production';

    $this->seed(DatabaseSeeder::class);

    $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
}
```

- [ ] **Step 2: Implementasi seeder**

Ganti isi `run()` dengan pengecekan environment/env; gunakan `Str::password(16)` untuk password acak; tulis peringatan ke console.

- [ ] **Step 3: Perbarui README**

Ganti tabel akun default dengan instruksi membuat admin lewat `SEED_ADMIN_EMAIL`/`SEED_ADMIN_PASSWORD` atau perintah `php artisan tinker`.

- [ ] **Step 4: Jalankan tes**

Run: `php artisan test --filter=SeederTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add database/seeders/DatabaseSeeder.php README.md tests/Feature/SeederTest.php
git commit -m "fix: hentikan kredensial admin default di produksi"
```

---

### Task 5: Dua opsi ekspor dan tombol yang mengikuti form

**Files:**
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/TransactionController.php:162-232`
- Modify: `resources/views/transactions/index.blade.php:98-146`
- Test: `tests/Feature/ReportTest.php`, `tests/Feature/LaporanPosTest.php`

**Interfaces:**
- Route `transactions.export` = ekspor kerja mengikuti filter (termasuk status).
- Route `transactions.export.official` = ekspor resmi hanya `disetujui`.
- Route `transactions.cetak` = PDF resmi hanya `disetujui`.
- Form filter memakai tombol `type="submit"` dengan `formaction`/`formtarget`, bukan link query lama.

- [ ] **Step 1: Tulis tes gagal — ekspor kerja memuat draft, ekspor resmi tidak**

Buat satu draft dan satu disetujui; GET `transactions.export` → assert draft dan disetujui ada; GET `transactions.export.official` → hanya disetujui.

- [ ] **Step 2: Tulis tes gagal — filter status dihormati pada ekspor kerja**

GET `transactions.export?status=ditolak` → hanya transaksi ditolak.

- [ ] **Step 3: Implementasi route/controller**

`export(Request $request)` memakai `filteredQuery($request)` tanpa `approvedOnly`. Tambah `exportOfficial()` memakai `approvedOnly: true`. `cetak()` tetap official.

- [ ] **Step 4: Ubah UI filter**

Ganti dua link Cetak/Excel menjadi:

```blade
<button type="submit" formaction="{{ route('transactions.cetak') }}" formtarget="_blank" class="btn btn-secondary">
    <i class="fa-solid fa-print me-1" aria-hidden="true"></i> Cetak Resmi
</button>
<button type="submit" formaction="{{ route('transactions.export.official') }}" class="btn btn-secondary">
    <i class="fa-solid fa-file-excel me-1" aria-hidden="true"></i> Ekspor Resmi
</button>
<button type="submit" formaction="{{ route('transactions.export') }}" class="btn btn-secondary">
    <i class="fa-solid fa-file-excel me-1" aria-hidden="true"></i> Ekspor Filter
</button>
```

Ubah sheet meta menjadi: `PDF & ekspor resmi hanya transaksi disetujui; ekspor filter mengikuti status di atas.`

- [ ] **Step 5: Jalankan tes**

Run: `php artisan test --filter="ReportTest|LaporanPosTest"`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add routes/web.php app/Http/Controllers/TransactionController.php resources/views/transactions/index.blade.php tests/Feature/ReportTest.php tests/Feature/LaporanPosTest.php
git commit -m "feat: pisahkan ekspor resmi dan ekspor sesuai filter"
```

---

### Task 6: Saldo PDF benar saat filter aktif

**Files:**
- Modify: `app/Http/Controllers/TransactionController.php:162-190`
- Modify: `resources/views/transactions/cetak.blade.php`
- Test: `tests/Feature/ReportTest.php`

**Interfaces:**
- `totalMasuk` = jumlah `BudgetStage` yang relevan sampai `end_date` (atau semua).
- `totalKeluar` = jumlah transaksi `disetujui` sampai `end_date` dengan scope stage yang sama, tidak terpengaruh keyword/start_date.
- Label PDF `Saldo Kas s.d. <tanggal>`; jika tidak ada `end_date`, `s.d. hari ini`.

- [ ] **Step 1: Tulis tes gagal — PDF dengan filter tanggal menampilkan saldo yang masuk akal**

Buat stage 1.000.000, transaksi approved 100.000 di Januari dan 200.000 di Februari. Cetak dengan `start_date=2026-02-01&end_date=2026-02-28`; assert PDF memuat `Rp 700.000` (1.000.000 − 300.000), bukan 900.000.

- [ ] **Step 2: Implementasi perhitungan saldo**

Ekstrak helper `reportBalances(Request $request): array` yang mengembalikan `[totalMasuk, totalKeluar, saldoAkhir, periodeLabel]`.

- [ ] **Step 3: Jalankan tes**

Run: `php artisan test --filter=ReportTest`
Expected: PASS.

- [ ] **Step 4: Commit**

```bash
git add app/Http/Controllers/TransactionController.php resources/views/transactions/cetak.blade.php tests/Feature/ReportTest.php
git commit -m "fix: hitung saldo PDF dari seluruh transaksi sampai tanggal laporan"
```

---

### Task 7: Grafik tren hanya disetujui dan punya tabel data

**Files:**
- Modify: `app/Support/DashboardCache.php:69-86`
- Modify: `resources/views/categories/index.blade.php`
- Test: `tests/Feature/DashboardCacheTest.php`, `tests/Feature/CategoryTest.php`

- [ ] **Step 1: Tulis tes gagal — tren mengecualikan draft dan ditolak**

Buat approved 750.000, draft 500.000, rejected 250.000; assert `DashboardCache::tren()['data'][bulan-1] === 750000`.

- [ ] **Step 2: Implementasi**

Tambahkan `->approved()` dan ganti `get()->groupBy()` dengan query `selectRaw('MONTH(tanggal) as bulan, SUM(nominal) as total')->groupBy('bulan')` yang kompatibel SQLite/MySQL (gunakan `strftime` untuk SQLite bila perlu; jika tidak, tetap `get(['tanggal','nominal'])` tetapi dengan `approved()`).

- [ ] **Step 3: Tambah tabel data grafik**

Di bawah canvas, tambahkan `<details class="chart-data"><summary>Lihat data tren</summary><table>...` berisi bulan dan nominal. Ini memberi pembaca screen reader akses ke angka.

- [ ] **Step 4: Pindahkan grafik setelah daftar pos**

Susun ulang view: ringkasan → riwayat dana → daftar pos → grafik tren. Ini menaikkan pos actionable di atas fold.

- [ ] **Step 5: Jalankan tes**

Run: `php artisan test --filter="DashboardCacheTest|CategoryTest"`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Support/DashboardCache.php resources/views/categories/index.blade.php tests/Feature/DashboardCacheTest.php
git commit -m "fix: tren hanya realisasi disetujui dan tambah tabel data"
```

---

### Task 8: Keamanan sesi, proxy, audit, dan filter

**Files:**
- Modify: `bootstrap/app.php`
- Modify: `app/Http/Controllers/AuthController.php:33-68`
- Modify: `app/Http/Controllers/UserController.php:40-64`
- Modify: `app/Http/Controllers/ActivityLogController.php`
- Create: `app/Policies/ActivityLogPolicy.php`
- Modify: `app/Providers/AppServiceProvider.php` (registrasi policy bila perlu)
- Modify: `app/Http/Controllers/TransactionController.php:201-243`
- Create: `app/Http/Requests/TransactionFilterRequest.php`
- Test: `tests/Feature/AuthTest.php`, `tests/Feature/AccountSecurityTest.php`, `tests/Feature/ActivityLogTest.php`, `tests/Feature/SecurityHeadersTest.php`, `tests/Feature/TransactionTest.php`

- [ ] **Step 1: Tulis tes gagal — viewer/bendahara tidak boleh melihat riwayat audit**

```php
public function test_non_admin_cannot_view_activity_logs(): void
{
    $viewer = User::factory()->viewer()->create();
    $this->actingAs($viewer)->get(route('activity-logs.index'))->assertForbidden();
}
```

- [ ] **Step 2: Tulis tes gagal — X-Forwarded-For tidak mengubah IP tanpa proxy tepercaya**

POST login dengan header `X-Forwarded-For: 203.0.113.9`; assert activity log/`request()->ip()` tetap `127.0.0.1`.

- [ ] **Step 3: Tulis tes gagal — reset password admin membersihkan lockout**

Buat user terkunci, admin PUT password baru, assert `locked_until` null dan `failed_login_attempts` 0.

- [ ] **Step 4: Tulis tes gagal — pesan login terkunci tidak membocorkan keberadaan akun**

Login dengan email tidak terdaftar dan email terkunci; assert pesan keduanya sama (`Email atau kata sandi salah.`) sampai kredensial benar.

- [ ] **Step 5: Implementasi**

- `trustProxies(at: env('TRUSTED_PROXIES'))` dengan default `null`; dokumentasikan di `.env.example`.
- Auth: validasi kredensial dulu (`Auth::validate`), baru cek lockout; pesan gagal seragam.
- UserController update: bila password diisi, set `failed_login_attempts=0`, `locked_until=null`.
- ActivityLog: `$this->authorize('viewAny', ActivityLog::class)` dan policy admin-only.
- Filter: `TransactionFilterRequest` dengan `start_date`/`end_date` `date_format:Y-m-d`, `end_date >= start_date`, `status` in draft/disetujui/ditolak, `budget_stage_id` exists where deleted_at null.
- LIKE: gunakan `whereRaw("keterangan LIKE ? ESCAPE '\\'", ['%'.$keyword.'%'])`; sama untuk `penerima` dan activity log.

- [ ] **Step 6: Jalankan tes**

Run: `php artisan test --filter="AuthTest|AccountSecurityTest|ActivityLogTest|SecurityHeadersTest|TransactionTest"`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add bootstrap/app.php .env.example app/Http/Controllers app/Http/Requests app/Policies app/Providers tests/Feature
git commit -m "fix: perketat proxy, lockout, audit, dan validasi filter"
```

---

### Task 9: Atribusi audit tetap ada setelah user dihapus

**Files:**
- Create: `database/migrations/2026_11_06_000002_add_actor_snapshot_to_activity_logs_table.php`
- Modify: `app/Models/ActivityLog.php:26-37`
- Modify: `resources/views/activity-logs/index.blade.php:101-107`
- Create: `database/migrations/2026_11_06_000003_add_verifier_snapshot_to_transactions_table.php`
- Modify: `app/Http/Controllers/TransactionController.php` (store/verify/reject)
- Test: `tests/Feature/ActivityLogTest.php`, `tests/Feature/UserTest.php`

- [ ] **Step 1: Tulis tes gagal — log tetap menampilkan nama setelah user dihapus**

Buat user, catat log, hapus user, GET activity logs; assert nama user masih tampil, bukan `Sistem`.

- [ ] **Step 2: Implementasi snapshot**

Tambah kolom `actor_name`, `actor_role` pada `activity_logs`; isi di `record()` dari `auth()->user()`. Tampilkan `$log->actor_name ?? $log->user->name ?? 'Sistem'`.

Tambah kolom `verified_by_name` pada `transactions`; isi saat store admin/verify; tampilkan di tabel transaksi dan PDF.

- [ ] **Step 3: Jalankan tes**

Run: `php artisan test --filter="ActivityLogTest|UserTest"`
Expected: PASS.

- [ ] **Step 4: Commit**

```bash
git add database/migrations app/Models/ActivityLog.php app/Http/Controllers/TransactionController.php resources/views/activity-logs/index.blade.php resources/views/transactions tests/Feature
git commit -m "fix: simpan snapshot pelaku audit dan verifikator"
```

---

### Task 10: Arsip terpaginasi dan audit terindeks

**Files:**
- Modify: `app/Http/Controllers/TrashController.php:12-26`
- Modify: `resources/views/arsip/index.blade.php`
- Create: `database/migrations/2026_11_06_000004_add_indexes_to_activity_logs_table.php`
- Test: `tests/Feature/ArsipTest.php`

- [ ] **Step 1: Tulis tes gagal — arsip dibatasi per halaman**

Buat 30 transaksi terarsip; GET arsip; assert view hanya memuat 25 baris dan ada link pagination.

- [ ] **Step 2: Implementasi**

`index()` memakai `paginate(25)->withQueryString()` untuk transaksi, kategori, dan tahap. View menampilkan `$transactions->links()` dll.

- [ ] **Step 3: Tambah index**

Migrasi index pada `activity_logs.action`, `activity_logs.table_name`, `activity_logs.created_at`.

- [ ] **Step 4: Jalankan tes**

Run: `php artisan test --filter=ArsipTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/TrashController.php resources/views/arsip/index.blade.php database/migrations tests/Feature/ArsipTest.php
git commit -m "perf: paginasi arsip dan indeks filter audit"
```

---

### Task 11: Form mempertahankan isian dan menampilkan error di field

**Files:**
- Modify: `resources/views/transactions/index.blade.php`
- Modify: `resources/views/partials/modal-input-gu.blade.php`
- Modify: `resources/views/categories/index.blade.php`
- Modify: `resources/views/users/index.blade.php`
- Create: `resources/views/partials/field-error.blade.php`
- Test: `tests/Feature/TransactionTest.php`, `tests/Feature/CategoryTest.php`, `tests/Feature/UserTest.php`

- [ ] **Step 1: Tulis tes gagal — isian nominal dipertahankan setelah validasi gagal**

POST transaksi dengan nominal melebihi pagu; follow redirect; assert response memuat `value="100.000"` pada input nominal dan pesan error di dekat field.

- [ ] **Step 2: Implementasi**

- Semua input memakai `old('field', $default)`.
- Tambah partial `field-error` yang merender `@error($name)` dengan `id` unik.
- Tambah `aria-invalid="true"` dan `aria-describedby` saat error.
- Modal yang error otomatis dibuka lewat script kecil berdasarkan daftar field error.
- Tombol submit menonaktifkan diri saat submit untuk mencegah dobel.
- Tampilkan sisa dana tahap di form transaksi: tambahkan `data-sisa` pada option stage dan JS yang menampilkan `Sisa Dana: Rp ...` saat stage dipilih.

- [ ] **Step 3: Jalankan tes**

Run: `php artisan test --filter="TransactionTest|CategoryTest|UserTest"`
Expected: PASS.

- [ ] **Step 4: Commit**

```bash
git add resources/views tests/Feature
git commit -m "fix: pertahankan isian form dan tampilkan error per field"
```

---

### Task 12: Aksesibilitas, bahasa, dan semantik warna

**Files:**
- Modify: `resources/views/layouts/app.blade.php`
- Modify: `resources/views/activity-logs/index.blade.php`
- Modify: `resources/views/users/index.blade.php`
- Modify: `resources/views/transactions/index.blade.php`
- Modify: `resources/views/transactions/cetak.blade.php`
- Modify: `public/css/buku-kas.css`
- Modify: `DESIGN.md`
- Test: `tests/Feature/ThemeTest.php`, `tests/Feature/CategoryTest.php`, `tests/Feature/ReportTest.php`

- [ ] **Step 1: Navigasi aktif diberi `aria-current="page"`**

Ubah setiap link nav: `{{ request()->routeIs(...) ? 'active' : '' }}` menjadi juga menambahkan `aria-current="{{ request()->routeIs(...) ? 'page' : 'false' }}"`.

- [ ] **Step 2: Label audit dan istilah bahasa**

Terjemahkan aksi/table name di view (mis. `transactions` → `Transaksi`, `create` → `Tambah`); ubah `Role` → `Peran`, `Password` → `Kata Sandi`, `Viewer` → `Pemantau` di UI.

- [ ] **Step 3: Ukuran dan target sentuh**

Naikkan label mono minimum menjadi 10.5px; tombol ikon (tema, logout) minimal 44×44px di layar sentuh; pertahankan focus ring.

- [ ] **Step 4: Semantik warna**

Ubah nominal pengeluaran di tabel menjadi tinta netral (`var(--ink)`), bukan merah. Merah hanya untuk status `Ditolak`, pagu penuh, aksi hapus, dan error. Ubah bar chart menjadi tinta/biru, bukan merah.

- [ ] **Step 5: Tanggal PDF Indonesia**

Di `transactions/cetak.blade.php`, ganti format `F Y`/`M` dengan nama bulan Indonesia (array `Januari`...`Desember`). Tambah tes assert PDF memuat `Januari`, bukan `January`.

- [ ] **Step 6: Empty state filter punya reset**

Di `transactions/index.blade.php` empty row, tambahkan link `Reset filter` ke route index.

- [ ] **Step 7: Selaraskan temuan detektor**

Ganti warna `#e8f5e9` di `categories/laporan.blade.php` dengan token yang ada atau tambahkan ke DESIGN.md. Catat ukuran font print 12px/18px/13px/15px/17px di DESIGN.md atau selaraskan ke ramp.

- [ ] **Step 8: Jalankan tes**

Run: `php artisan test --filter="ThemeTest|CategoryTest|ReportTest"`
Expected: PASS.

- [ ] **Step 9: Commit**

```bash
git add resources/views public/css/buku-kas.css DESIGN.md tests/Feature
git commit -m "fix: aksesibilitas, bahasa, dan semantik warna"
```

---

### Task 13: Verifikasi massal dan alasan penolakan

**Files:**
- Modify: `app/Http/Controllers/TransactionController.php`
- Modify: `routes/web.php`
- Modify: `resources/views/transactions/index.blade.php`
- Test: `tests/Feature/VerificationTest.php`

- [ ] **Step 1: Tulis tes gagal — admin bisa menyetujui beberapa draft sekaligus**

POST `transactions.bulk-verify` dengan `ids[]` dua draft; assert keduanya `disetujui`, `verified_by` admin.

- [ ] **Step 2: Tulis tes gagal — bulk reject membutuhkan alasan**

POST tanpa `reason` → session error, status tetap draft; dengan `reason` → semua `ditolak` dan alasan tersimpan.

- [ ] **Step 3: Implementasi route/controller**

Route `POST /transactions/bulk-verify` dan `POST /transactions/bulk-reject` (admin). Validasi `ids` array exists, `reason` required untuk reject. Loop dalam satu `DB::transaction`, kunci tiap transaksi, hanya proses yang masih draft.

- [ ] **Step 4: UI**

Tambah checkbox per baris draft, toolbar "Setujui terpilih"/"Tolak terpilih", dan prompt alasan untuk reject. Sertakan `aria-label` pada checkbox.

- [ ] **Step 5: Jalankan tes**

Run: `php artisan test --filter=VerificationTest`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/TransactionController.php routes/web.php resources/views/transactions/index.blade.php tests/Feature/VerificationTest.php
git commit -m "feat: verifikasi massal dan alasan penolakan"
```

---

### Task 14: Saldo berjalan dan kolom sumber dana di buku transaksi

**Files:**
- Create: `app/Support/LedgerBalance.php`
- Modify: `app/Http/Controllers/TransactionController.php:18-42`
- Modify: `resources/views/transactions/index.blade.php:148-218`
- Test: `tests/Feature/TransactionTest.php`

- [ ] **Step 1: Tulis tes gagal — saldo berjalan dihitung dari transaksi disetujui**

Buat tiga transaksi approved berturut-turut (100.000, 200.000, 300.000) dan satu draft 50.000. GET index; assert baris menampilkan saldo 100.000, 300.000, 600.000 dan draft tidak mengubah saldo.

- [ ] **Step 2: Implementasi**

`LedgerBalance::forPage($transactions, $filters)`:
- Hitung opening approved sebelum baris pertama halaman dengan filter tanggal/stage yang sama.
- Iterasi baris halaman dari terlama ke terbaru, tambahkan nominal hanya bila `isApproved()`.
- Kembalikan map `id => saldo`.

Controller mengirim `$saldoMap` ke view.

- [ ] **Step 3: View**

Tambah kolom `Sumber Dana` dan `Saldo` (kelas `balance`). Tampilkan `—` untuk draft/ditolak.

- [ ] **Step 4: Jalankan tes**

Run: `php artisan test --filter=TransactionTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Support/LedgerBalance.php app/Http/Controllers/TransactionController.php resources/views/transactions/index.blade.php tests/Feature/TransactionTest.php
git commit -m "feat: saldo berjalan dan sumber dana di buku transaksi"
```

---

### Task 15: Verifikasi akhir dan dokumentasi

**Files:**
- Modify: `README.md`
- Modify: `AGENTS.md`
- Modify: `DESIGN.md` (jika ada token baru)

- [ ] **Step 1: Jalankan seluruh verifikasi**

```bash
php vendor/bin/pint --test
php vendor/bin/phpstan analyse --memory-limit=1G --no-progress
php artisan test
```

Expected: semua PASS, 0 error.

- [ ] **Step 2: Perbarui dokumentasi**

Catat dua mode ekspor, aturan status pagu, snapshot audit, dan kebijakan akses riwayat di README/AGENTS.

- [ ] **Step 3: Commit**

```bash
git add README.md AGENTS.md DESIGN.md
git commit -m "docs: perbarui dokumentasi setelah hardening"
```

---

## Self-Review

- **Spec coverage:** Seluruh 10 temuan P1/P2/P3 dan minor observations dipetakan ke Task 1–14; temuan detektor ditangani Task 12.
- **Type consistency:** `scopeCommitted`, `BudgetGuard::ensure`, `LedgerBalance::forPage`, `rejection_reason`, `actor_name`, `verified_by_name` dipakai konsisten.
- **Review focus:** Setiap kondisi berisiko memiliki tes di task pemiliknya.
- **Proportion:** Rencana lebih ringkas dari kode yang akan diubah; detail test hanya pada kasus yang menentukan.
