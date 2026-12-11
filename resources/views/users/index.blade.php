@extends('layouts.app')

@section('title', 'Manajemen Pengguna')

@section('content')
    <div class="page-head">
        <div>
            <h1 class="page-title">Daftar Pengguna</h1>
            <p class="page-sub">Kelola akun dan hak akses: admin penuh, bendahara membuat dan mengubah, pemantau hanya membaca.</p>
        </div>
        <div class="page-actions">
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createUserModal">
                <i class="fa-solid fa-plus me-1" aria-hidden="true"></i> Tambah Pengguna
            </button>
        </div>
    </div>

    <section class="sheet" aria-labelledby="users-title">
        <div class="sheet-head">
            <h2 class="sheet-title" id="users-title">Akun Terdaftar</h2>
            <span class="sheet-meta">{{ $users->total() }} pengguna</span>
        </div>
        <div class="table-responsive">
            <table class="table-ledger">
                <thead>
                    <tr>
                        <th scope="col">Nama</th>
                        <th scope="col">Email</th>
                        <th scope="col">Peran</th>
                        <th scope="col" class="center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($users as $user)
                    @php
                        $roleClass = match ($user->role) {
                            \App\Models\User::ROLE_ADMIN => 'tag-solid',
                            \App\Models\User::ROLE_BENDAHARA => 'tag-green',
                            default => 'tag-muted',
                        };
                    @endphp
                    <tr>
                        <td>
                            <span class="cell-strong">{{ $user->name }}</span>
                            @if($user->is(auth()->user()))
                                <span class="tag tag-muted ms-1">Anda</span>
                            @endif
                        </td>
                        <td class="cell-date">{{ $user->email }}</td>
                        <td><span class="tag {{ $roleClass }}">{{ $user->roleLabel() }}</span></td>
                        <td class="center" style="white-space: nowrap;">
                            <button class="btn btn-sm btn-outline-warning" data-bs-toggle="modal" data-bs-target="#editUserModal{{ $user->id }}">
                                Edit
                            </button>
                            @if(! $user->is(auth()->user()))
                            <form action="{{ route('users.destroy', $user->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Hapus akun ini? Tindakan ini tidak dapat dibatalkan.')">
                                @csrf @method('DELETE')
                                <button class="btn btn-sm btn-outline-danger">Hapus</button>
                            </form>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr class="empty-row">
                        <td colspan="4">Belum ada pengguna.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div>
        {{ $users->links() }}
    </div>

    @foreach($users as $user)
    <div class="modal fade" id="editUserModal{{ $user->id }}" tabindex="-1" aria-labelledby="editUserLabel{{ $user->id }}" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form action="{{ route('users.update', $user->id) }}" method="POST" data-submit-once
                @if($errors->any() && old('_form') === 'user-edit-'.$user->id) data-open-on-error @endif>
                @csrf @method('PUT')
                <input type="hidden" name="_form" value="user-edit-{{ $user->id }}">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title" id="editUserLabel{{ $user->id }}">Edit Pengguna</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        @php $editingUser = old('_form') === 'user-edit-'.$user->id; @endphp
                        <div class="mb-3">
                            <label class="form-label" for="user-name-{{ $user->id }}">Nama</label>
                            <input type="text" id="user-name-{{ $user->id }}" name="name" class="form-control" value="{{ $editingUser ? old('name') : $user->name }}" required>
                            @if($editingUser)
                            @include('partials.field-error', ['name' => 'name', 'id' => 'user-name-'.$user->id.'-error'])
                            @endif
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="user-email-{{ $user->id }}">Email</label>
                            <input type="email" id="user-email-{{ $user->id }}" name="email" class="form-control" value="{{ $editingUser ? old('email') : $user->email }}" required>
                            @if($editingUser)
                            @include('partials.field-error', ['name' => 'email', 'id' => 'user-email-'.$user->id.'-error'])
                            @endif
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="user-role-{{ $user->id }}">Peran</label>
                            <select name="role" id="user-role-{{ $user->id }}" class="form-select" required>
                                <option value="admin" {{ ($editingUser ? old('role') : $user->role) === 'admin' ? 'selected' : '' }}>Admin</option>
                                <option value="bendahara" {{ ($editingUser ? old('role') : $user->role) === 'bendahara' ? 'selected' : '' }}>Bendahara</option>
                                <option value="viewer" {{ ($editingUser ? old('role') : $user->role) === 'viewer' ? 'selected' : '' }}>Pemantau</option>
                            </select>
                            @if($editingUser)
                            @include('partials.field-error', ['name' => 'role', 'id' => 'user-role-'.$user->id.'-error'])
                            @endif
                        </div>
                        <div class="mb-0">
                            <label class="form-label" for="user-password-{{ $user->id }}">Kata Sandi Baru</label>
                            <input type="password" id="user-password-{{ $user->id }}" name="password" class="form-control" autocomplete="new-password" placeholder="Kosongkan bila tidak diubah">
                            <small class="form-hint">Minimal 8 karakter.</small>
                            @if($editingUser)
                            @include('partials.field-error', ['name' => 'password', 'id' => 'user-password-'.$user->id.'-error'])
                            @endif
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary">Update</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    @endforeach

    <div class="modal fade" id="createUserModal" tabindex="-1" aria-labelledby="createUserLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form action="{{ route('users.store') }}" method="POST" data-submit-once
                @if($errors->any() && old('_form') === 'user-create') data-open-on-error @endif>
                @csrf
                <input type="hidden" name="_form" value="user-create">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title" id="createUserLabel">Tambah Pengguna Baru</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        @php $creatingUser = old('_form') === 'user-create'; @endphp
                        <div class="mb-3">
                            <label class="form-label" for="new-user-name">Nama</label>
                            <input type="text" id="new-user-name" name="name" class="form-control" value="{{ $creatingUser ? old('name') : '' }}" required>
                            @if($creatingUser)
                            @include('partials.field-error', ['name' => 'name', 'id' => 'new-user-name-error'])
                            @endif
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="new-user-email">Email</label>
                            <input type="email" id="new-user-email" name="email" class="form-control" value="{{ $creatingUser ? old('email') : '' }}" required>
                            @if($creatingUser)
                            @include('partials.field-error', ['name' => 'email', 'id' => 'new-user-email-error'])
                            @endif
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="new-user-role">Peran</label>
                            <select name="role" id="new-user-role" class="form-select" required>
                                <option value="bendahara" {{ $creatingUser && old('role') === 'bendahara' ? 'selected' : '' }}>Bendahara</option>
                                <option value="admin" {{ $creatingUser && old('role') === 'admin' ? 'selected' : '' }}>Admin</option>
                                <option value="viewer" {{ $creatingUser && old('role') === 'viewer' ? 'selected' : '' }}>Pemantau</option>
                            </select>
                            @if($creatingUser)
                            @include('partials.field-error', ['name' => 'role', 'id' => 'new-user-role-error'])
                            @endif
                        </div>
                        <div class="mb-0">
                            <label class="form-label" for="new-user-password">Kata Sandi</label>
                            <input type="password" id="new-user-password" name="password" class="form-control" autocomplete="new-password" required>
                            <small class="form-hint">Minimal 8 karakter.</small>
                            @if($creatingUser)
                            @include('partials.field-error', ['name' => 'password', 'id' => 'new-user-password-error'])
                            @endif
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary">Simpan Pengguna</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
@endsection
