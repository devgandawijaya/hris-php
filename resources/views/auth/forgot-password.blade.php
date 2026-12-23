@extends('layouts.auth')

@section('title', 'Lupa Kata Sandi')

@section('content')
<div class="w-full max-w-md bg-white rounded-2xl shadow-xl border border-slate-200 p-8">
    <h1 class="text-2xl font-bold text-slate-900 mb-2">Atur Ulang Kata Sandi</h1>
    <p class="text-sm text-slate-500 mb-6">Masukkan alamat email terdaftar Anda untuk menerima tautan reset kata sandi.</p>

    @if(session('success'))
        <div class="mb-4 rounded-lg bg-emerald-50 border border-emerald-200 p-3 text-sm text-emerald-700">
            {{ session('success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="mb-4 rounded-lg bg-red-50 border border-red-200 p-3 text-sm text-red-700">
            {{ $errors->first() }}
        </div>
    @endif

    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus
                class="w-full rounded-lg border border-slate-300 px-3.5 py-2.5 text-sm focus:border-red-600 focus:ring-red-600"
                placeholder="nama@perusahaan.co.id">
        </div>
        <button type="submit" class="w-full rounded-lg bg-red-600 hover:bg-red-700 text-white font-semibold py-2.5 text-sm transition">
            Kirim Tautan Reset Sandi
        </button>
    </form>

    <div class="mt-6 text-center">
        <a href="{{ route('login') }}" class="text-sm font-medium text-red-600 hover:text-red-700">Kembali ke halaman Login</a>
    </div>
</div>
@endsection
