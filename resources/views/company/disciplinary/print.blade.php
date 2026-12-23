<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Surat Peringatan - {{ $warning->letter_number }}</title>
    <style>
        body { font-family: Arial, sans-serif; color: #1e293b; max-width: 780px; margin: 32px auto; padding: 0 24px; line-height: 1.6; }
        .header { border-bottom: 2px solid #0f172a; padding-bottom: 12px; margin-bottom: 24px; }
        .title { text-align: center; font-size: 18px; font-weight: bold; text-transform: uppercase; text-decoration: underline; }
        .subtitle { text-align: center; font-size: 13px; color: #475569; margin-bottom: 24px; }
        table { width: 100%; margin: 16px 0; border-collapse: collapse; }
        td { padding: 4px 6px; vertical-align: top; }
        .sig-grid { display: flex; justify-content: space-between; margin-top: 56px; }
        .sig-box { width: 42%; text-align: center; }
        .sig-space { height: 72px; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body>
    <div class="no-print" style="margin-bottom:16px;text-align:right;">
        <button onclick="window.print()" style="padding:8px 16px;background:#dc2626;color:#fff;border:none;border-radius:6px;cursor:pointer;">Cetak Surat Peringatan</button>
    </div>
    <div class="header">
        <strong>{{ $warning->employee?->company?->legal_name ?? $warning->employee?->company?->name ?? config('app.name', 'Giggs') }}</strong>
    </div>
    <div class="title">SURAT PERINGATAN {{ strtoupper($warning->warning_level) }}</div>
    <div class="subtitle">Nomor: {{ $warning->letter_number }}</div>
    <p>Surat Peringatan ini diterbitkan sesuai Pasal 161 UU Ketenagakerjaan kepada:</p>
    <table>
        <tr><td style="width:180px;">Nama Karyawan</td><td>: <strong>{{ $warning->employee?->full_name }}</strong></td></tr>
        <tr><td>NIK</td><td>: {{ $warning->employee?->employee_number }}</td></tr>
        <tr><td>Departemen / Jabatan</td><td>: {{ $warning->employee?->department?->name ?? '-' }} / {{ $warning->employee?->position?->title ?? '-' }}</td></tr>
        <tr><td>Tanggal Terbit</td><td>: {{ \Illuminate\Support\Carbon::parse($warning->issued_date)->translatedFormat('d F Y') }}</td></tr>
        <tr><td>Berlaku Hingga</td><td>: {{ \Illuminate\Support\Carbon::parse($warning->valid_until)->translatedFormat('d F Y') }} (6 Bulan)</td></tr>
        <tr><td>Status</td><td>: {{ strtoupper($warning->status) }}</td></tr>
    </table>
    <p><strong>Alasan / Pelanggaran:</strong><br>{{ $warning->reason }}</p>
    @if($warning->action_plan)
        <p><strong>Rencana Perbaikan:</strong><br>{{ $warning->action_plan }}</p>
    @endif
    <div class="sig-grid">
        <div class="sig-box">
            <div>Diterima Oleh,</div>
            <div class="sig-space"></div>
            <div><strong>{{ $warning->employee?->full_name }}</strong></div>
        </div>
        <div class="sig-box">
            <div>Diterbitkan Oleh,</div>
            <div class="sig-space"></div>
            <div><strong>{{ $warning->authorizedBy?->name ?? 'Human Resources' }}</strong></div>
        </div>
    </div>
</body>
</html>
