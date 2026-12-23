<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $settings['seo_title'] ?? 'Giggs — Software HRIS SaaS Multi-Company Patuh Regulasi Indonesia' }}</title>
    <meta name="description" content="{{ $settings['seo_description'] ?? 'Platform HRIS SaaS Indonesia: Absensi GPS, Cuti, Payroll, PPh 21 TER, BPJS.' }}">

    <!-- Google Fonts: Inter -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">

    <!-- Tailwind & Alpine Scripts -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#DC2626',
                        'primary-dark': '#991B1B',
                        slate: {
                            800: '#1E293B',
                            500: '#64748B',
                            50: '#F8FAFC',
                        }
                    },
                    maxWidth: {
                        'landing': '1200px',
                    }
                }
            }
        }
    </script>
    <!-- Alpine Plugins & Core -->
    <script defer src="https://cdn.jsdelivr.net/npm/@alpinejs/collapse@3.x.x/dist/cdn.min.js"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.13.5/dist/cdn.min.js"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        body { font-family: 'Inter', sans-serif; }
        [x-cloak] { display: none !important; }
    </style>
</head>
<body class="bg-white text-slate-800 antialiased flex flex-col min-h-screen">

    <!-- Top Announcement Bar: Live Demo Quick Access -->
    <div class="bg-gradient-to-r from-slate-950 via-red-950 to-slate-950 text-white text-xs py-2 px-4 border-b border-red-900/40 relative z-50">
        <div class="max-w-[1200px] mx-auto flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-red-600 text-white animate-pulse">
                    LIVE DEMO
                </span>
                <span class="text-slate-200 text-xs">
                    Coba langsung seluruh 20 modul tanpa registrasi: <strong>Super Admin</strong>, <strong>Company Owner</strong>, <strong>HR Manager</strong>, dan <strong>ESS Karyawan</strong>.
                </span>
            </div>
            <div class="flex items-center gap-3">
                <a href="#demo-access" class="text-xs font-semibold text-red-300 hover:text-white underline underline-offset-2 flex items-center gap-1 transition">
                    Lihat Akun Demo <i data-lucide="arrow-down" class="w-3.5 h-3.5"></i>
                </a>
                <span class="text-slate-600">|</span>
                <a href="{{ route('login', ['demo' => 'owner']) }}" class="text-xs font-bold text-amber-300 hover:text-amber-200 flex items-center gap-1 transition">
                    1-Click Login Owner <i data-lucide="arrow-right" class="w-3.5 h-3.5"></i>
                </a>
            </div>
        </div>
    </div>

    <!-- Top Navigation Bar -->
    <header class="sticky top-0 z-40 bg-white/95 backdrop-blur-md border-b border-slate-100 shadow-xs" x-data="{ mobileMenuOpen: false }">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between h-20">
                <!-- Brand Logo -->
                <a href="{{ route('landing') }}" class="flex items-center gap-3 group">
                    <div class="w-10 h-10 rounded-xl bg-gradient-to-tr from-[#991B1B] to-[#DC2626] flex items-center justify-center text-white shadow-md shadow-red-500/20 group-hover:scale-105 transition transform">
                        <i data-lucide="layers" class="w-6 h-6 stroke-[2.2]"></i>
                    </div>
                    <div>
                        <span class="text-2xl font-black tracking-tight text-slate-900">Gi<span class="text-[#DC2626]">ggs</span></span>
                        <span class="block text-[10px] font-semibold uppercase tracking-wider text-slate-400">SaaS Indonesia</span>
                    </div>
                </a>

                <!-- Desktop Menu -->
                <nav class="hidden lg:flex items-center gap-7">
                    <a href="#features" class="text-sm font-medium text-slate-600 hover:text-[#DC2626] transition">Fitur Utama</a>
                    <a href="#modules" class="text-sm font-medium text-slate-600 hover:text-[#DC2626] transition">20 Modul HRIS</a>
                    <a href="#tax-simulator" class="text-sm font-medium text-slate-600 hover:text-[#DC2626] transition flex items-center gap-1.5">
                        <span class="w-1.5 h-1.5 rounded-full bg-red-500 animate-ping"></span>
                        Simulasi PPh 21
                    </a>
                    <a href="#why-us" class="text-sm font-medium text-slate-600 hover:text-[#DC2626] transition">Kepatuhan Hukum</a>
                    <a href="#demo-access" class="text-sm font-medium text-slate-600 hover:text-[#DC2626] transition">Akun Demo</a>
                    <a href="#pricing" class="text-sm font-medium text-slate-600 hover:text-[#DC2626] transition">Harga</a>
                    <a href="#faq" class="text-sm font-medium text-slate-600 hover:text-[#DC2626] transition">FAQ</a>
                    <a href="#contact" class="text-sm font-medium text-slate-600 hover:text-[#DC2626] transition">Kontak</a>
                </nav>

                <!-- Auth Buttons -->
                <div class="hidden sm:flex items-center gap-3">
                    @auth
                        @if(auth()->user()->is_super_admin)
                            <a href="{{ route('super.admin.dashboard') }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium bg-slate-900 text-white hover:bg-slate-800 transition shadow-sm">
                                <i data-lucide="shield" class="w-4 h-4 text-red-400"></i>
                                Super Admin Panel
                            </a>
                        @else
                            <a href="{{ route('company.dashboard') }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium bg-[#DC2626] text-white hover:bg-[#991B1B] transition shadow-sm">
                                <i data-lucide="layout-dashboard" class="w-4 h-4"></i>
                                Buka Dashboard
                            </a>
                        @endif
                    @else
                        <a href="{{ route('login') }}" class="text-sm font-medium text-slate-700 hover:text-[#DC2626] px-3 py-2 transition">
                            Masuk
                        </a>
                        <a href="{{ route('login', ['demo' => 'owner']) }}" class="hidden md:inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-bold text-red-700 bg-red-50 hover:bg-red-100 border border-red-200 transition">
                            <i data-lucide="key" class="w-3.5 h-3.5 text-red-600"></i>
                            Coba Akun Demo
                        </a>
                        <a href="{{ route('register') }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-semibold text-white bg-[#DC2626] hover:bg-[#991B1B] shadow-sm shadow-red-600/30 transition">
                            Uji Coba 14 Hari
                            <i data-lucide="arrow-right" class="w-4 h-4"></i>
                        </a>
                    @endauth
                </div>

                <!-- Mobile Menu Button -->
                <button type="button" @click="mobileMenuOpen = !mobileMenuOpen" class="lg:hidden p-2 text-slate-600 hover:text-slate-900 focus:outline-none">
                    <i data-lucide="menu" class="w-6 h-6" x-show="!mobileMenuOpen"></i>
                    <i data-lucide="x" class="w-6 h-6" x-show="mobileMenuOpen" x-cloak></i>
                </button>
            </div>
        </div>

        <!-- Mobile Drawer Menu -->
        <div class="lg:hidden bg-white border-b border-slate-200 px-4 pt-3 pb-6 space-y-3" x-show="mobileMenuOpen" x-cloak x-transition>
            <a href="#features" @click="mobileMenuOpen = false" class="block py-2 text-base font-medium text-slate-700">Fitur Utama</a>
            <a href="#modules" @click="mobileMenuOpen = false" class="block py-2 text-base font-medium text-slate-700">20 Modul HRIS</a>
            <a href="#tax-simulator" @click="mobileMenuOpen = false" class="block py-2 text-base font-medium text-slate-700">Simulasi PPh 21 TER</a>
            <a href="#why-us" @click="mobileMenuOpen = false" class="block py-2 text-base font-medium text-slate-700">Kepatuhan Hukum</a>
            <a href="#demo-access" @click="mobileMenuOpen = false" class="block py-2 text-base font-medium text-slate-700">Akun Demo Instan</a>
            <a href="#pricing" @click="mobileMenuOpen = false" class="block py-2 text-base font-medium text-slate-700">Paket Harga</a>
            <a href="#faq" @click="mobileMenuOpen = false" class="block py-2 text-base font-medium text-slate-700">FAQ</a>
            <a href="#contact" @click="mobileMenuOpen = false" class="block py-2 text-base font-medium text-slate-700">Kontak</a>
            <div class="pt-4 border-t border-slate-100 flex flex-col gap-2">
                @auth
                    <a href="{{ route('company.dashboard') }}" class="w-full text-center py-2.5 rounded-lg text-sm font-medium bg-[#DC2626] text-white">Buka Dashboard</a>
                @else
                    <a href="{{ route('login', ['demo' => 'owner']) }}" class="w-full text-center py-2.5 rounded-lg text-xs font-bold bg-red-50 text-red-700 border border-red-200">👑 Masuk Akun Demo Instan</a>
                    <a href="{{ route('login') }}" class="w-full text-center py-2.5 rounded-lg text-sm font-medium border border-slate-300 text-slate-700">Masuk Akun</a>
                    <a href="{{ route('register') }}" class="w-full text-center py-2.5 rounded-lg text-sm font-semibold bg-[#DC2626] text-white shadow-sm">Uji Coba Gratis 14 Hari</a>
                @endauth
            </div>
        </div>
    </header>

    <!-- Main Content Yield -->
    <main class="flex-grow">
        @yield('content')
    </main>

    <!-- Footer -->
    <footer class="bg-slate-900 text-slate-300 pt-16 pb-12 border-t border-slate-800">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-4 gap-10 pb-12 border-b border-slate-800">
                <!-- Col 1: Brand & Bio -->
                <div class="space-y-4">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-xl bg-[#DC2626] flex items-center justify-center text-white">
                            <i data-lucide="layers" class="w-5 h-5"></i>
                        </div>
                        <span class="text-2xl font-black text-white">Gi<span class="text-[#DC2626]">ggs</span></span>
                    </div>
                    <p class="text-sm text-slate-400 leading-relaxed">
                        {{ $settings['site_tagline'] ?? 'Platform Human Resource Information System terintegrasi multi-perusahaan dengan kalkulasi PPh 21 TER, BPJS, dan kepatuhan hukum ketenagakerjaan Indonesia.' }}
                    </p>
                    <div class="flex flex-wrap items-center gap-2 text-slate-400 pt-2">
                        <span class="inline-flex items-center gap-1.5 text-xs bg-slate-800 px-3 py-1 rounded-full text-emerald-400 border border-slate-700">
                            <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                            100% Indonesian Compliance
                        </span>
                        <span class="inline-flex items-center gap-1.5 text-xs bg-slate-800 px-3 py-1 rounded-full text-blue-400 border border-slate-700">
                            <i data-lucide="shield-check" class="w-3.5 h-3.5"></i>
                            UU PDP No. 27/2022 Ready
                        </span>
                    </div>
                </div>

                <!-- Col 2: Solusi Produk -->
                <div>
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-200 mb-4">Solusi & Modul</h4>
                    <ul class="space-y-2.5 text-sm text-slate-400">
                        <li><a href="#modules" class="hover:text-white transition">Data Induk Karyawan & Arsip</a></li>
                        <li><a href="#modules" class="hover:text-white transition">Presensi GPS Geofence & Selfie</a></li>
                        <li><a href="#tax-simulator" class="hover:text-white transition">Kalkulator PPh 21 TER 2024</a></li>
                        <li><a href="#modules" class="hover:text-white transition">5 Program BPJS TK & BPJS Kes</a></li>
                        <li><a href="#modules" class="hover:text-white transition">Digital PKWT e-Seal SHA-256</a></li>
                        <li><a href="#modules" class="hover:text-white transition">Kompensasi PKWT PP 35/2021</a></li>
                        <li><a href="#modules" class="hover:text-white transition">K3 SMK3 & Satgas PPKS</a></li>
                    </ul>
                </div>

                <!-- Col 3: Navigasi Cepat -->
                <div>
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-200 mb-4">Tautan</h4>
                    <ul class="space-y-2.5 text-sm text-slate-400">
                        <li><a href="#demo-access" class="hover:text-white transition text-amber-400 font-semibold">⚡ Akses Akun Demo Instan</a></li>
                        <li><a href="#pricing" class="hover:text-white transition">Paket Berlangganan</a></li>
                        <li><a href="#why-us" class="hover:text-white transition">Keunggulan Multi-Tenant</a></li>
                        <li><a href="#faq" class="hover:text-white transition">Pertanyaan Umum (FAQ)</a></li>
                        <li><a href="{{ route('login') }}" class="hover:text-white transition">Masuk Akun Perusahaan</a></li>
                        <li><a href="{{ route('register') }}" class="hover:text-white transition">Registrasi Perusahaan Baru</a></li>
                    </ul>
                </div>

                <!-- Col 4: Informasi Kontak Legal -->
                <div>
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-200 mb-4">Kantor Pusat</h4>
                    <p class="text-sm text-slate-400 leading-relaxed mb-3">
                        {{ $settings['contact_address'] ?? 'One Pacific Place Suite 1500, SCBD Jl. Jenderal Sudirman Kav. 52-53, Jakarta Selatan 12190' }}
                    </p>
                    <div class="space-y-2 text-sm text-slate-400">
                        <p class="flex items-center gap-2">
                            <i data-lucide="mail" class="w-4 h-4 text-red-500"></i>
                            <a href="mailto:{{ $settings['contact_email'] ?? 'hallo@giggs.id' }}" class="hover:text-white transition">
                                {{ $settings['contact_email'] ?? 'hallo@giggs.id' }}
                            </a>
                        </p>
                        <p class="flex items-center gap-2">
                            <i data-lucide="phone" class="w-4 h-4 text-red-500"></i>
                            {{ $settings['contact_phone'] ?? '+62 21 8062 8900' }}
                        </p>
                        <p class="flex items-center gap-2">
                            <i data-lucide="message-square" class="w-4 h-4 text-emerald-500"></i>
                            <a href="https://wa.me/6282218866002?text=Halo%20Giggs%2C%20saya%20ingin%20konsultasi%20layanan%20HRIS" target="_blank" class="hover:text-emerald-400 transition font-semibold text-emerald-400 flex items-center gap-1">
                                <span>{{ $settings['contact_whatsapp'] ?? '082218866002' }}</span>
                                <i data-lucide="external-link" class="w-3 h-3"></i>
                            </a>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Bottom Copyright -->
            <div class="pt-8 flex flex-col sm:flex-row items-center justify-between text-xs text-slate-500 gap-4">
                <p>&copy; {{ date('Y') }} Giggs SaaS Indonesia. Seluruh hak cipta dilindungi undang-undang Republik Indonesia.</p>
                <div class="flex gap-6">
                    <a href="{{ route('landing') }}#why-us" class="hover:text-slate-400">Kebijakan Privasi UU PDP</a>
                    <a href="{{ route('landing') }}#faq" class="hover:text-slate-400">Syarat Layanan (SLA)</a>
                    <a href="{{ route('landing') }}#modules" class="hover:text-slate-400">Standar Keamanan ISO 27001</a>
                </div>
            </div>
        </div>
    </footer>

    {{-- Floating WhatsApp Bisnis Chat Widget --}}
    <a href="https://wa.me/6282218866002?text=Halo%20Giggs%2C%20saya%20ingin%20konsultasi%20layanan%20HRIS" target="_blank"
       class="fixed bottom-6 right-6 z-50 flex items-center gap-2.5 px-4 py-2.5 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white shadow-lg shadow-emerald-600/30 transition hover:scale-105 group text-xs font-bold">
        <span class="w-2.5 h-2.5 rounded-full bg-emerald-300 animate-pulse"></span>
        <i data-lucide="message-square" class="w-4 h-4"></i>
        <span>Chat WhatsApp Bisnis: 082218866002</span>
    </a>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (window.lucide) {
                window.lucide.createIcons();
            }
        });
    </script>
</body>
</html>
