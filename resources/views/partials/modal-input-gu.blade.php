@can('create', App\Models\BudgetStage::class)
<div class="modal fade" id="modalInputGU" tabindex="-1" aria-labelledby="modalInputGULabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form action="{{ route('budget.store') }}" method="POST" data-submit-once
            @if($errors->any() && old('_form') === 'budget') data-open-on-error @endif>
            @csrf
            <input type="hidden" name="_form" value="budget">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title" id="modalInputGULabel">Input Pencairan Dana</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="nama_tahap">Jenis Tahapan</label>
                        <input class="form-control @error('nama_tahap') is-invalid @enderror" list="listTahapan" id="nama_tahap" name="nama_tahap" placeholder="Contoh: GU 5" required autocomplete="off" value="{{ old('nama_tahap') }}"
                            @error('nama_tahap') aria-invalid="true" aria-describedby="nama_tahap-error" @enderror>
                        <datalist id="listTahapan">
                            <option value="UP">
                            <option value="GU 1">
                            <option value="GU 2">
                            <option value="GU 3">
                            <option value="GU 4">
                            <option value="LS">
                            <option value="TU">
                        </datalist>
                        <small class="form-hint">Pilih dari daftar atau ketik sendiri, misalnya GU 20.</small>
                        @include('partials.field-error', ['name' => 'nama_tahap', 'id' => 'nama_tahap-error'])
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="nominal_dana">Nominal (Rp)</label>
                        <div class="input-group">
                            <span class="input-group-text">Rp</span>
                            <input type="text" name="nominal" id="nominal_dana" class="form-control input-rupiah @error('nominal') is-invalid @enderror" placeholder="0" required value="{{ old('nominal') }}"
                                @error('nominal') aria-invalid="true" aria-describedby="nominal_dana-error" @enderror>
                        </div>
                        @include('partials.field-error', ['name' => 'nominal', 'id' => 'nominal_dana-error'])
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="tanggal_cair">Tanggal Cair</label>
                        <input type="date" name="tanggal_cair" id="tanggal_cair" class="form-control @error('tanggal_cair') is-invalid @enderror" value="{{ old('tanggal_cair', date('Y-m-d')) }}" required
                            @error('tanggal_cair') aria-invalid="true" aria-describedby="tanggal_cair-error" @enderror>
                        @include('partials.field-error', ['name' => 'tanggal_cair', 'id' => 'tanggal_cair-error'])
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="keterangan_dana">Keterangan</label>
                        <textarea name="keterangan" id="keterangan_dana" class="form-control @error('keterangan') is-invalid @enderror" rows="2" placeholder="Keperluan pencairan"
                            @error('keterangan') aria-invalid="true" aria-describedby="keterangan_dana-error" @enderror>{{ old('keterangan') }}</textarea>
                        @include('partials.field-error', ['name' => 'keterangan', 'id' => 'keterangan_dana-error'])
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan Dana</button>
                </div>
            </div>
        </form>
    </div>
</div>
@endcan
