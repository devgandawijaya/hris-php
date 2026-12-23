@extends('layouts.auth')

@section('title', 'Buat Kata Sandi Baru')

@section('content')
<div class="w-full max-w-md bg-white rounded-2xl shadow-xl border border-slate-200 p-8">
    <h1 class="text-2xl font-bold text-slate-900 mb-2">Kata Sandi Baru</h1>
    <p class="text-sm text-slate-500 mb-6">Masukkan kata sandi baru minimal 8 karakter untuk akun Anda.</p>

    @if($errors->any())
        <div class="mb-4 rounded-lg bg-red-50 border border-red-200 p-3 text-sm text-red-700">
            {{ $errors->first() }}
        </div>
    @endif

    <form method="POST" action="{{ route('password.update') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div>
            <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email', $email) }}" required
                class="w-full rounded-lg border border-slate-300 px-3.5 py-2.5 text-sm focus:border-red-600 focus:ring-red-600">
        </div>
        <div>
            <label for="password" class="block text-sm font-medium text-slate-700 mb-1">Kata Sandi Baru</label>
            <input id="password" type="password" name="password" required minlength="8"
                class="w-full rounded-lg border border-slate-300 px-3.5 py-2.5 text-sm focus:border-red-600 focus:ring-red-600">
        </div>
        <div>
            <label for="password_confirmation" class="block text-sm font-medium text-slate-700 mb-1">Konfirmasi Kata Sandi</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required minlength="8"
                class="w-full rounded-lg border border-slate-300 px-3.5 py-2.5 text-sm focus:border-red-600 focus:ring-red-600">
        </div>
        <button type="submit" class="w-full rounded-lg bg-red-600 hover:bg-red-700 text-white font-semibold py-2.5 text-sm transition">
            Simpan Kata Sandi Baru
        </button>
    </form>
</div>
@endsection
