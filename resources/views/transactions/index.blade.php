@extends('layouts.app')

@section('title', 'Transaksi Keuangan')

@section('content')
    <div class="page-head">
        <div>
            <h1 class="page-title">Transaksi Keuangan</h1>
            <p class="page-sub">Catat pengeluaran harian, telusuri riwayatnya, dan cetak laporan tanpa meninggalkan buku kas.</p>
        </div>
        <div class="page-actions">
            <span class="meta-line">{{ $transactions->total() }} transaksi tercatat</span>
        </div>
    </div>

    <div class="row g-4">
        @can('create', App\Models\Transaction::class)
        <div class="col-lg-4">
            <section class="sheet" aria-labelledby="input-title">
                <div class="sheet-head">
                    <h2 class="sheet-title" id="input-title">Input Transaksi Baru</h2>
                    <span class="sheet-meta">Pengeluaran</span>
                </div>
                <div class="sheet-body">
                    <form action="{{ route('transactions.store') }}" method="POST" data-submit-once>
                        @csrf
                        <input type="hidden" name="_form" value="transaction">
                        <div class="mb-3">
                            <label class="form-label" for="tanggal">Tanggal</label>
                            <input type="date" id="tanggal" name="tanggal" class="form-control @error('tanggal') is-invalid @enderror" value="{{ old('tanggal', date('Y-m-d')) }}" required
                                @error('tanggal') aria-invalid="true" aria-describedby="tanggal-error" @enderror>
                            @include('partials.field-error', ['name' => 'tanggal', 'id' => 'tanggal-error'])
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="budget_stage_id">Sumber Dana (GU)</label>
                            <select name="budget_stage_id" id="budget_stage_id" class="form-select @error('budget_stage_id') is-invalid @enderror" required
                                @error('budget_stage_id') aria-invalid="true" aria-describedby="budget_stage_id-error" @enderror>
                                <option value="">— Pilih Sumber Dana —</option>
                                @foreach($stages as $stage)
                                    @php $sisaStage = max(0, (float) $stage->nominal - (float) ($stage->komitmen ?? 0)); @endphp
                                    <option value="{{ $stage->id }}" data-sisa="{{ $sisaStage }}" {{ old('budget_stage_id') == $stage->id ? 'selected' : '' }}>
                                        {{ $stage->nama_tahap }} (Sisa Dana: Rp {{ number_format($sisaStage, 0, ',', '.') }})
                                    </option>
                                @endforeach
                            </select>
                            <small id="pesanSisaDana" class="form-hint" aria-live="polite"></small>
                            @include('partials.field-error', ['name' => 'budget_stage_id', 'id' => 'budget_stage_id-error'])
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="pilihKategori">Pos Anggaran</label>
                            <select name="category_id" id="pilihKategori" class="form-select @error('category_id') is-invalid @enderror" required
                                @error('category_id') aria-invalid="true" aria-describedby="category_id-error" @enderror>
                                <option value="" data-sisa="0">— Pilih Pos —</option>
                                @foreach($categories as $c)
                                    <option value="{{ $c->id }}" data-sisa="{{ $c->sisa_saat_ini }}" {{ old('category_id') == $c->id ? 'selected' : '' }}>{{ $c->nama }} (Sisa: {{ number_format($c->sisa_saat_ini, 0, ',', '.') }})</option>
                                @endforeach
                            </select>
                            @include('partials.field-error', ['name' => 'category_id', 'id' => 'category_id-error'])
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="inputNominal">Nominal (Rp)</label>
                            <input type="text" name="nominal" id="inputNominal" class="form-control input-rupiah @error('nominal') is-invalid @enderror" placeholder="0" value="{{ old('nominal') }}" required
                                @disabled(! old('category_id'))
                                @error('nominal') aria-invalid="true" aria-describedby="nominal-error" @enderror>
                            <small id="pesanSisa" class="form-hint" aria-live="polite"></small>
                            @include('partials.field-error', ['name' => 'nominal', 'id' => 'nominal-error'])
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="penerima">Penerima</label>
                            <input type="text" id="penerima" name="penerima" class="form-control @error('penerima') is-invalid @enderror" placeholder="Nama penerima" value="{{ old('penerima') }}"
                                @error('penerima') aria-invalid="true" aria-describedby="penerima-error" @enderror>
                            @include('partials.field-error', ['name' => 'penerima', 'id' => 'penerima-error'])
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="keterangan">Uraian</label>
                            <textarea id="keterangan" name="keterangan" class="form-control @error('keterangan') is-invalid @enderror" rows="3" placeholder="Keperluan pengeluaran"
                                @error('keterangan') aria-invalid="true" aria-describedby="keterangan-error" @enderror>{{ old('keterangan') }}</textarea>
                            @include('partials.field-error', ['name' => 'keterangan', 'id' => 'keterangan-error'])
                        </div>
                        <div class="form-actions">
                            <button type="submit" id="btnSimpan" class="btn btn-primary" disabled>Simpan Transaksi</button>
                        </div>
                        <small class="form-hint" style="margin-top: 12px;">Nominal ditahan terhadap sisa pagu pos dan sisa dana tahap di server.</small>
                    </form>
                </div>
            </section>
        </div>
        @endcan

        <div class="{{ auth()->user()->can('create', App\Models\Transaction::class) ? 'col-lg-8' : 'col-12' }}">
            <section class="ledger-summary compact" aria-label="Ringkasan kas">
                <div class="summary-cell">
                    <div class="summary-label">Total Pagu</div>
                    <div class="summary-value">Rp {{ number_format($paguGlobal, 0, ',', '.') }}</div>
                    <div class="summary-note">Dana masuk seluruh tahap</div>
                </div>
                <div class="summary-cell">
                    <div class="summary-label">Total Realisasi</div>
                    <div class="summary-value">Rp {{ number_format($totalKeluar, 0, ',', '.') }}</div>
                    <div class="summary-note">Pengeluaran tercatat</div>
                </div>
                <div class="summary-cell {{ $saldoAkhir < 0 ? 'is-negative' : '' }}">
                    <div class="summary-label">Sisa Kas</div>
                    <div class="summary-value">{{ $saldoAkhir < 0 ? '−' : '' }}Rp {{ number_format(abs($saldoAkhir), 0, ',', '.') }}</div>
                    <div class="summary-note">Pagu dikurangi realisasi</div>
                </div>
            </section>

            @if($jumlahPending > 0)
            <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2" role="status">
                <span><i class="fa-solid fa-hourglass-half me-2" aria-hidden="true"></i>{{ $jumlahPending }} transaksi menunggu verifikasi (Rp {{ number_format($totalPending, 0, ',', '.') }}).</span>
                <a href="{{ route('transactions.index', ['status' => 'draft']) }}" class="btn btn-sm btn-primary">Lihat</a>
            </div>
            @endif

            <section class="sheet" aria-labelledby="filter-title">
                <div class="sheet-head">
                    <h2 class="sheet-title" id="filter-title">Filter &amp; Cetak</h2>
                    <span class="sheet-meta">PDF &amp; ekspor resmi hanya transaksi disetujui</span>
                </div>
                <div class="sheet-body">
                    <form action="{{ route('transactions.index') }}" method="GET" id="searchForm">
                        <div class="filter-bar">
                            <div class="filter-field gu">
                                <label class="form-label" for="filter-gu">Filter GU</label>
                                <select name="budget_stage_id" id="filter-gu" class="form-select" onchange="this.form.submit()">
                                    <option value="">— Semua GU —</option>
                                    @foreach($stages as $stg)
                                        <option value="{{ $stg->id }}" {{ request('budget_stage_id') == $stg->id ? 'selected' : '' }}>
                                            {{ $stg->nama_tahap }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="filter-field keyword">
                                <label class="form-label" for="filter-keyword">Cari Uraian / Penerima</label>
                                <input type="text" name="keyword" id="filter-keyword" class="form-control" value="{{ request('keyword') }}" placeholder="Kata kunci">
                            </div>
                            <div class="filter-field date">
                                <label class="form-label" for="filter-start">Dari Tanggal</label>
                                <input type="date" name="start_date" id="filter-start" class="form-control" value="{{ request('start_date') }}">
                            </div>
                            <div class="filter-field date">
                                <label class="form-label" for="filter-end">Sampai Tanggal</label>
                                <input type="date" name="end_date" id="filter-end" class="form-control" value="{{ request('end_date') }}">
                            </div>
                            <div class="filter-field status">
                                <label class="form-label" for="filter-status">Status</label>
                                <select name="status" id="filter-status" class="form-select" onchange="this.form.submit()">
                                    <option value="">— Semua —</option>
                                    <option value="draft" {{ request('status') === 'draft' ? 'selected' : '' }}>Menunggu</option>
                                    <option value="disetujui" {{ request('status') === 'disetujui' ? 'selected' : '' }}>Disetujui</option>
                                    <option value="ditolak" {{ request('status') === 'ditolak' ? 'selected' : '' }}>Ditolak</option>
                                </select>
                            </div>
                            <div class="filter-field actions">
                                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-magnifying-glass me-1" aria-hidden="true"></i> Cari</button>
                                <button type="submit" formaction="{{ route('transactions.cetak') }}" formtarget="_blank" class="btn btn-secondary"><i class="fa-solid fa-print me-1" aria-hidden="true"></i> Cetak Resmi</button>
                                <button type="submit" formaction="{{ route('transactions.export.official') }}" class="btn btn-secondary"><i class="fa-solid fa-file-excel me-1" aria-hidden="true"></i> Ekspor Resmi</button>
                                <button type="submit" formaction="{{ route('transactions.export') }}" class="btn btn-secondary"><i class="fa-solid fa-file-excel me-1" aria-hidden="true"></i> Ekspor Filter</button>
                            </div>
                        </div>
                    </form>
                </div>
            </section>

            <section class="sheet" aria-labelledby="buku-title">
                <div class="sheet-head">
                    <h2 class="sheet-title" id="buku-title">Buku Transaksi</h2>
                    <span class="sheet-meta">{{ $transactions->count() }} baris di halaman ini</span>
                </div>
                @if(auth()->user()->isAdmin())
                <div class="sheet-body">
                    <form id="bulkForm" action="{{ route('transactions.bulk-verify') }}" method="POST" data-submit-once class="d-flex flex-wrap align-items-center gap-2">
                        @csrf
                        <input type="hidden" name="reason" id="bulkReason">
                        <button type="submit" id="bulkVerify" class="btn btn-sm btn-primary">Setujui terpilih</button>
                        <button type="button" id="bulkReject" class="btn btn-sm btn-outline-danger">Tolak terpilih</button>
                        <span class="form-hint">Centang transaksi berstatus Menunggu untuk verifikasi massal.</span>
                    </form>
                </div>
                @endif
                <div class="table-responsive">
                    <table class="table-ledger">
                        <thead>
                            <tr>
                                @if(auth()->user()->isAdmin())
                                <th scope="col" class="center">Pilih</th>
                                @endif
                                <th scope="col">Tanggal</th>
                                <th scope="col">Uraian</th>
                                <th scope="col">Sumber Dana</th>
                                <th scope="col" class="num">Nominal</th>
                                <th scope="col" class="balance">Saldo</th>
                                <th scope="col" class="center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($transactions as $t)
                            @php
                                $statusMeta = match ($t->status) {
                                    \App\Models\Transaction::STATUS_DISETUJUI => ['Disetujui', 'tag-green'],
                                    \App\Models\Transaction::STATUS_DITOLAK => ['Ditolak', 'tag-red'],
                                    default => ['Menunggu', 'tag-muted'],
                                };
                                $saldo = $saldoMap[$t->id] ?? null;
                            @endphp
                            <tr>
                                @if(auth()->user()->isAdmin())
                                <td class="center">
                                    @if($t->isDraft())
                                    <input type="checkbox" class="form-check-input" name="ids[]" value="{{ $t->id }}" form="bulkForm" aria-label="Pilih transaksi {{ $t->category->nama ?? 'Umum' }} tanggal {{ $t->tanggal->format('d/m/Y') }}">
                                    @endif
                                </td>
                                @endif
                                <td class="cell-date">
                                    {{ $t->tanggal->format('d/m/Y') }}
                                    <span class="cell-meta">{{ $t->budgetStage->nama_tahap ?? 'Non-GU' }}</span>
                                    <span class="tag {{ $statusMeta[1] }}">{{ $statusMeta[0] }}</span>
                                    @if($t->verified_by_name)
                                    <span class="cell-meta">{{ $t->isRejected() ? 'Ditolak oleh' : 'Verifikator' }}: {{ $t->verified_by_name }}</span>
                                    @endif
                                    @if($t->isRejected() && $t->rejection_reason)
                                    <span class="cell-sub">Alasan: {{ $t->rejection_reason }}</span>
                                    @endif
                                </td>
                                <td>
                                    <span class="cell-strong">{{ $t->category->nama ?? 'Umum' }}</span>
                                    @if($t->keterangan)
                                    <span class="cell-sub">{{ $t->keterangan }}</span>
                                    @endif
                                    @if($t->penerima)
                                    <span class="cell-meta"><i class="fa-regular fa-user me-1" aria-hidden="true"></i>{{ $t->penerima }}</span>
                                    @endif
                                </td>
                                <td class="cell-date">{{ $t->budgetStage->nama_tahap ?? '—' }}</td>
                                <td class="num">− Rp {{ number_format($t->nominal, 0, ',', '.') }}</td>
                                <td class="balance">{{ $saldo !== null ? 'Rp '.number_format($saldo, 0, ',', '.') : '—' }}</td>
                                <td class="center">
                                    <div class="d-flex gap-1 justify-content-center flex-wrap">
                                        @can('verify', $t)
                                        @if($t->isDraft())
                                        <form action="{{ route('transactions.verify', $t->id) }}" method="POST" onsubmit="return confirm('Setujui transaksi ini?')">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-success">Setujui</button>
                                        </form>
                                        <form action="{{ route('transactions.reject', $t->id) }}" method="POST" onsubmit="return confirm('Tolak transaksi ini?')">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-danger">Tolak</button>
                                        </form>
                                        @endif
                                        @endcan
                                        @can('delete', $t)
                                        <form action="{{ route('transactions.destroy', $t->id) }}" method="POST" onsubmit="return confirm('Hapus transaksi ini? Data dipindahkan ke arsip dan dapat dipulihkan admin.')">
                                            @csrf @method('DELETE')
                                            <button class="btn btn-sm btn-outline-danger">Hapus</button>
                                        </form>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                            @empty
                            <tr class="empty-row">
                                <td colspan="{{ auth()->user()->isAdmin() ? 7 : 6 }}">
                                    Belum ada transaksi pada filter ini.
                                    <div class="mt-2"><a href="{{ route('transactions.index') }}" class="btn btn-sm btn-secondary">Reset filter</a></div>
                                </td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <div>
                {{ $transactions->links() }}
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        const pilihKategori = document.getElementById('pilihKategori');
        const pilihStage = document.getElementById('budget_stage_id');
        const inputNominal = document.getElementById('inputNominal');
        const btnSimpan = document.getElementById('btnSimpan');
        const pesanSisa = document.getElementById('pesanSisa');
        const pesanSisaDana = document.getElementById('pesanSisaDana');
        const rupiah = (value) => new Intl.NumberFormat('id-ID').format(value);

        function sisaKategori() {
            return parseFloat(pilihKategori.options[pilihKategori.selectedIndex]?.getAttribute('data-sisa')) || 0;
        }

        function tampilkanSisaKategori() {
            if (!pilihKategori?.value) {
                pesanSisa.textContent = '';
                return;
            }
            pesanSisa.textContent = `Sisa Anggaran: Rp ${rupiah(sisaKategori())}`;
        }

        function tampilkanSisaDana() {
            if (!pilihStage?.value) {
                pesanSisaDana.textContent = '';
                return;
            }
            const sisa = parseFloat(pilihStage.options[pilihStage.selectedIndex]?.getAttribute('data-sisa')) || 0;
            pesanSisaDana.textContent = `Sisa Dana: Rp ${rupiah(sisa)}`;
        }

        if (pilihKategori && inputNominal) {
            pilihKategori.addEventListener('change', function () {
                inputNominal.disabled = false; inputNominal.value = '';
                btnSimpan.disabled = false;
                tampilkanSisaKategori();
            });
            inputNominal.addEventListener('keyup', function () {
                let val = this.value.replace(/\./g, '');
                this.value = val ? rupiah(val) : '';
                let nominal = parseFloat(val) || 0;
                let sisa = sisaKategori();

                if (nominal > sisa) {
                    this.classList.add('is-invalid'); btnSimpan.disabled = true;
                    pesanSisa.innerHTML = `<span class="text-danger fw-bold">Melebihi anggaran. Maksimal Rp ${rupiah(sisa)}</span>`;
                } else {
                    this.classList.remove('is-invalid'); btnSimpan.disabled = false;
                    tampilkanSisaKategori();
                }
            });

            if (pilihKategori.value) {
                inputNominal.disabled = false;
                btnSimpan.disabled = false;
                tampilkanSisaKategori();
            }
        }

        if (pilihStage && pesanSisaDana) {
            pilihStage.addEventListener('change', tampilkanSisaDana);
            tampilkanSisaDana();
        }

        const bulkForm = document.getElementById('bulkForm');
        const bulkReject = document.getElementById('bulkReject');
        const bulkVerify = document.getElementById('bulkVerify');

        if (bulkForm && bulkReject && bulkVerify) {
            bulkVerify.addEventListener('click', function () {
                bulkForm.action = '{{ route('transactions.bulk-verify') }}';
            });

            bulkReject.addEventListener('click', function () {
                if (!bulkForm.querySelectorAll('input[name="ids[]"]:checked').length) {
                    alert('Pilih minimal satu transaksi terlebih dahulu.');
                    return;
                }

                const reason = prompt('Alasan penolakan untuk transaksi terpilih:');
                if (reason === null) {
                    return;
                }
                if (!reason.trim()) {
                    alert('Alasan penolakan wajib diisi.');
                    return;
                }

                document.getElementById('bulkReason').value = reason.trim();
                bulkForm.action = '{{ route('transactions.bulk-reject') }}';
                bulkForm.requestSubmit();
            });
        }
    </script>
@endpush
