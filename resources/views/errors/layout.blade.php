<!DOCTYPE html>
<html lang="id" class="h-full bg-slate-50">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('code') — @yield('title') | RiHRIS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        body { font-family: 'Inter', sans-serif; }
    </style>
</head>
<body class="h-full antialiased flex items-center justify-center p-6 bg-slate-50 text-slate-800">
    <div class="max-w-lg w-full bg-white rounded-3xl border border-slate-200 shadow-xl shadow-slate-900/5 p-8 sm:p-10 text-center">
        <div class="inline-flex items-center justify-center w-16 h-16 rounded-2xl bg-red-50 text-[#DC2626] font-black text-2xl mb-5 border border-red-100">
            @yield('code')
        </div>

        <h1 class="text-xl sm:text-2xl font-black text-slate-900 tracking-tight">
            @yield('title')
        </h1>

        <p class="text-sm text-slate-600 mt-3 leading-relaxed">
            @yield('message')
        </p>

        <div class="mt-7 flex flex-col sm:flex-row items-center justify-center gap-3">
            <button type="button" onclick="window.history.length > 1 ? window.history.back() : window.location.href='{{ url('/') }}'"
                    class="w-full sm:w-auto px-5 py-2.5 rounded-xl border border-slate-200 text-xs font-bold text-slate-700 hover:bg-slate-50 transition">
                Kembali ke Halaman Sebelumnya
            </button>
            <a href="{{ auth()->check() ? (auth()->user()->is_super_admin ? route('super.admin.dashboard') : (auth()->user()->hasManagementAccess() ? route('company.dashboard') : route('ess.dashboard'))) : url('/') }}"
               class="w-full sm:w-auto px-5 py-2.5 rounded-xl bg-[#DC2626] text-white text-xs font-bold hover:bg-[#991B1B] transition shadow-sm">
                Ke Beranda Aplikasi
            </a>
        </div>

        <div class="mt-8 pt-5 border-t border-slate-100 text-[11px] text-slate-400">
            RiHRIS — Platform HRIS &amp; Kepatuhan Ketenagakerjaan Indonesia
        </div>
    </div>
</body>
</html>
