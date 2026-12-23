@extends('layouts.app')

@section('title', 'Mobile Apps API (ESS) Developer Portal — Giggs')

@section('content')
<div class="space-y-6" x-data="{
    token: '',
    selectedKey: 'login',
    method: 'POST',
    path: '/auth/login',
    body: JSON.stringify({ email: 'budi@solusidigital.id', password: 'Password123#', device_name: 'Android Emulator', device_platform: 'android' }, null, 2),
    status: null,
    responseText: '',
    loading: false,
    endpoints: {
        login: { method: 'POST', path: '/auth/login', tag: 'Auth', desc: 'Login karyawan mobile dan dapatkan Bearer token (giggs_mob_*).', body: JSON.stringify({ email: 'budi@solusidigital.id', password: 'Password123#', device_name: 'Giggs Android', device_platform: 'android' }, null, 2) },
        me: { method: 'GET', path: '/me', tag: 'Profile', desc: 'Ambil profil karyawan, status presensi hari ini, dan saldo cuti.', body: '' },
        attendance_today: { method: 'GET', path: '/attendance/today', tag: 'Attendance', desc: 'Cek status clock-in/clock-out hari ini.', body: '' },
        attendance_clock: { method: 'POST', path: '/attendance/clock', tag: 'Attendance', desc: 'Clock-in / clock-out GPS Geofence anti-fake GPS.', body: JSON.stringify({ action: 'clock_in', latitude: -6.2088, longitude: 106.8456, is_mock_location: false, notes: 'Hadir di kantor' }, null, 2) },
        attendance_history: { method: 'GET', path: '/attendance/history?month={{ now()->format('n') }}&year={{ now()->format('Y') }}', tag: 'Attendance', desc: 'Riwayat presensi bulanan karyawan.', body: '' },
        leave_balances: { method: 'GET', path: '/leave/balances', tag: 'Leave', desc: 'Cek sisa kuota cuti tahunan dan tipe cuti.', body: '' },
        leave_store: { method: 'POST', path: '/leave/requests', tag: 'Leave', desc: 'Ajukan cuti baru dengan validasi kuota & tanggal.', body: JSON.stringify({ leave_type_id: 1, start_date: '{{ now()->addDays(5)->toDateString() }}', end_date: '{{ now()->addDays(6)->toDateString() }}', reason: 'Keperluan keluarga' }, null, 2) },
        overtime_store: { method: 'POST', path: '/overtime', tag: 'Overtime', desc: 'Ajukan lembur (validasi batas 4 jam/hari PP 35/2021).', body: JSON.stringify({ date: '{{ now()->toDateString() }}', hours: 2, is_holiday: false, reason: 'Deployment rilis malam' }, null, 2) },
        reimbursements: { method: 'GET', path: '/reimbursements', tag: 'Reimbursement', desc: 'Lihat riwayat klaim reimbursement.', body: '' },
        payslips: { method: 'GET', path: '/payslips', tag: 'Payslips', desc: 'Daftar slip gaji digital yang sudah dibayarkan (paid).', body: '' },
        announcements: { method: 'GET', path: '/announcements', tag: 'Comms', desc: 'Pengumuman resmi perusahaan.', body: '' },
        notifications: { method: 'GET', path: '/notifications', tag: 'Comms', desc: 'Notifikasi in-app dan jumlah belum dibaca.', body: '' },
        approvals: { method: 'GET', path: '/approvals/pending', tag: 'Manager', desc: 'Daftar pengajuan cuti & lembur menunggu persetujuan atasan.', body: '' },
        logout: { method: 'POST', path: '/auth/logout', tag: 'Auth', desc: 'Cabut token sesi mobile perangkat aktif.', body: '' }
    },
    selectEndpoint(key) {
        this.selectedKey = key;
        const ep = this.endpoints[key];
        this.method = ep.method;
        this.path = ep.path;
        this.body = ep.body;
    },
    async sendRequest() {
        this.loading = true;
        this.status = null;
        this.responseText = '';
        try {
            const headers = { 'Accept': 'application/json', 'Content-Type': 'application/json' };
            if (this.token) headers['Authorization'] = 'Bearer ' + this.token;
            const opts = { method: this.method, headers };
            if (this.method !== 'GET' && this.body.trim()) opts.body = this.body;
            const res = await fetch('{{ url('/api/mobile/v1') }}' + this.path, opts);
            this.status = res.status;
            const json = await res.json();
            this.responseText = JSON.stringify(json, null, 2);
            if (this.path === '/auth/login' && json?.data?.access_token) {
                this.token = json.data.access_token;
            }
        } catch (e) {
            this.responseText = String(e);
        } finally {
            this.loading = false;
        }
    }
}">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-black text-slate-900 tracking-tight flex items-center gap-2.5">
                <i data-lucide="smartphone" class="w-7 h-7 text-red-600"></i>
                Giggs Mobile Apps API v1 (ESS)
            </h1>
            <p class="text-sm text-slate-500 mt-1">
                Endpoint khusus aplikasi Android / iOS / Flutter karyawan. Terpisah dari Third-Party Enterprise API (<code class="text-xs bg-slate-100 px-1.5 py-0.5 rounded">/api/v1</code>).
            </p>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('api.mobile.v1.openapi.json') }}" target="_blank"
               class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-slate-900 text-white text-xs font-bold hover:bg-slate-800 transition">
                <i data-lucide="file-json" class="w-3.5 h-3.5 text-emerald-400"></i>
                OpenAPI 3.1 JSON
            </a>
            <a href="{{ route('company.integrations.openapi') }}"
               class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl border border-slate-200 bg-white text-slate-700 text-xs font-bold hover:bg-slate-50 transition">
                <i data-lucide="terminal" class="w-3.5 h-3.5 text-red-600"></i>
                Third-Party API Portal
            </a>
        </div>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div class="p-4 rounded-2xl bg-white border border-slate-200 shadow-xs">
            <div class="text-[11px] font-bold uppercase text-slate-400">Base URL Mobile API</div>
            <div class="mt-1 font-mono text-xs font-bold text-slate-900 break-all">{{ url('/api/mobile/v1') }}</div>
        </div>
        <div class="p-4 rounded-2xl bg-white border border-slate-200 shadow-xs">
            <div class="text-[11px] font-bold uppercase text-slate-400">Autentikasi</div>
            <div class="mt-1 text-xs font-semibold text-slate-800">Bearer Token Per-Karyawan (<code class="text-red-600">giggs_mob_*</code>)</div>
        </div>
        <div class="p-4 rounded-2xl bg-white border border-slate-200 shadow-xs">
            <div class="text-[11px] font-bold uppercase text-slate-400">Total Endpoint Mobile</div>
            <div class="mt-1 text-xs font-semibold text-slate-800">{{ count($mobileOpenApiSpec['paths'] ?? []) }} Paths (Auth, GPS, QR, Cuti, Lembur, Slip, Approval)</div>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        <!-- Endpoint Sidebar -->
        <div class="lg:col-span-4 bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-100 bg-slate-50 font-bold text-xs text-slate-700 uppercase tracking-wider">
                Daftar Endpoint Mobile ESS
            </div>
            <div class="divide-y divide-slate-100 max-h-[540px] overflow-y-auto">
                <template x-for="(ep, key) in endpoints" :key="key">
                    <button type="button" @click="selectEndpoint(key)"
                            :class="selectedKey === key ? 'bg-red-50/70 border-l-4 border-l-red-600' : 'hover:bg-slate-50'"
                            class="w-full px-4 py-2.5 text-left transition flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="px-1.5 py-0.5 rounded text-[10px] font-black"
                                      :class="ep.method === 'GET' ? 'bg-blue-100 text-blue-700' : 'bg-emerald-100 text-emerald-700'"
                                      x-text="ep.method"></span>
                                <span class="font-mono text-xs font-semibold text-slate-800 truncate" x-text="ep.path"></span>
                            </div>
                            <p class="text-[11px] text-slate-500 mt-0.5 truncate" x-text="ep.desc"></p>
                        </div>
                    </button>
                </template>
            </div>
        </div>

        <!-- Interactive Console -->
        <div class="lg:col-span-8 bg-white rounded-2xl border border-slate-200 shadow-xs p-5 space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <span class="px-2 py-0.5 rounded text-xs font-black"
                          :class="method === 'GET' ? 'bg-blue-100 text-blue-700' : 'bg-emerald-100 text-emerald-700'"
                          x-text="method"></span>
                    <span class="ml-2 font-mono text-sm font-bold text-slate-900" x-text="'/api/mobile/v1' + path"></span>
                </div>
                <button type="button" @click="sendRequest()" :disabled="loading"
                        class="px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white text-xs font-bold transition disabled:opacity-50">
                    <span x-show="!loading">Kirim Request</span>
                    <span x-show="loading">Memproses...</span>
                </button>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Bearer Access Token (otomatis terisi setelah POST /auth/login)</label>
                <input type="text" x-model="token" placeholder="giggs_mob_..."
                       class="w-full rounded-xl border border-slate-300 px-3 py-2 font-mono text-xs">
            </div>

            <div x-show="method !== 'GET'">
                <label class="block text-xs font-bold text-slate-700 mb-1">JSON Request Body</label>
                <textarea x-model="body" rows="6"
                          class="w-full rounded-xl border border-slate-300 px-3 py-2 font-mono text-xs bg-slate-50"></textarea>
            </div>

            <div>
                <div class="flex items-center justify-between mb-1">
                    <label class="text-xs font-bold text-slate-700">Response</label>
                    <span x-show="status !== null" class="text-xs font-mono font-bold px-2 py-0.5 rounded"
                          :class="status >= 200 && status < 300 ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'"
                          x-text="'HTTP ' + status"></span>
                </div>
                <pre class="rounded-xl bg-slate-900 text-slate-100 p-4 text-xs font-mono overflow-x-auto min-h-[180px]" x-text="responseText || '// Klik Kirim Request untuk menguji endpoint mobile secara langsung'"></pre>
            </div>
        </div>
    </div>
</div>
@endsection
