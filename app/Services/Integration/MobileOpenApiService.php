<?php

namespace App\Services\Integration;

class MobileOpenApiService
{
    /**
     * Generate complete OpenAPI 3.1.0 specification for Giggs Mobile Apps API v1.
     */
    public function getSpec(): array
    {
        $baseUrl = url('/api/mobile/v1');

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Giggs Mobile Apps API (ESS)',
                'version' => '1.0.0',
                'description' => 'Spesifikasi OpenAPI 3.1.0 khusus aplikasi Mobile Giggs (Android, iOS, Flutter, React Native). Terpisah sepenuhnya dari Enterprise Third-Party API (/api/v1) dan menggunakan autentikasi Bearer Token per karyawan.',
                'contact' => [
                    'name' => 'Giggs Mobile Engineering & API Support',
                    'email' => 'hallo@giggs.id',
                ],
            ],
            'servers' => [
                [
                    'url' => $baseUrl,
                    'description' => 'Giggs Mobile Apps API v1 Gateway',
                ],
            ],
            'components' => [
                'securitySchemes' => [
                    'MobileBearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'bearerFormat' => 'giggs_mob_*',
                        'description' => 'Token Bearer per-karyawan yang diperoleh dari POST /auth/login.',
                    ],
                ],
            ],
            'tags' => [
                ['name' => 'Auth & Profile', 'description' => 'Login perangkat mobile, logout, push token FCM/APNs, dan profil karyawan.'],
                ['name' => 'Attendance', 'description' => 'Presensi GPS Geofence + Selfie anti-fake GPS, scan QR Kiosk, riwayat, dan koreksi.'],
                ['name' => 'Leave', 'description' => 'Saldo cuti tahunan dan pengajuan cuti karyawan.'],
                ['name' => 'Overtime', 'description' => 'Pengajuan dan riwayat lembur (PP 35/2021).'],
                ['name' => 'Reimbursements', 'description' => 'Pengajuan klaim reimbursement dan upload struk.'],
                ['name' => 'Payslips', 'description' => 'Daftar dan rincian slip gaji digital terbit.'],
                ['name' => 'Communications', 'description' => 'Pengumuman perusahaan dan notifikasi in-app.'],
                ['name' => 'Manager Approvals', 'description' => 'Persetujuan cuti dan lembur tim bagi atasan/manajemen.'],
            ],
            'paths' => [
                '/health' => [
                    'get' => [
                        'tags' => ['Auth & Profile'],
                        'summary' => 'Health check Mobile API',
                        'responses' => ['200' => ['description' => 'Service OK']],
                    ],
                ],
                '/auth/login' => [
                    'post' => [
                        'tags' => ['Auth & Profile'],
                        'summary' => 'Login Karyawan Mobile & Dapatkan Bearer Token',
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['email', 'password'],
                                        'properties' => [
                                            'email' => ['type' => 'string', 'format' => 'email', 'example' => 'budi@solusidigital.id'],
                                            'password' => ['type' => 'string', 'example' => 'Password123#'],
                                            'device_name' => ['type' => 'string', 'example' => 'iPhone 15 Pro'],
                                            'device_platform' => ['type' => 'string', 'enum' => ['android', 'ios', 'web']],
                                            'fcm_token' => ['type' => 'string'],
                                            'tenant_slug' => ['type' => 'string'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Login berhasil, mengembalikan Bearer access_token + profil karyawan'],
                            '401' => ['description' => 'Kredensial tidak valid'],
                            '403' => ['description' => 'Akun dinonaktifkan atau karyawan telah resign/PHK'],
                        ],
                    ],
                ],
                '/auth/logout' => [
                    'post' => [
                        'tags' => ['Auth & Profile'],
                        'summary' => 'Logout & Cabut Token Perangkat Aktif',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Token berhasil dicabut']],
                    ],
                ],
                '/auth/device-token' => [
                    'post' => [
                        'tags' => ['Auth & Profile'],
                        'summary' => 'Perbarui FCM / APNs Push Notification Token',
                        'security' => [['MobileBearerAuth' => []]],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['fcm_token'],
                                        'properties' => [
                                            'fcm_token' => ['type' => 'string'],
                                            'device_platform' => ['type' => 'string', 'enum' => ['android', 'ios', 'web']],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'Device token diperbarui']],
                    ],
                ],
                '/auth/forgot-password' => [
                    'post' => [
                        'tags' => ['Auth & Profile'],
                        'summary' => 'Kirim Tautan Reset Kata Sandi',
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['email'],
                                        'properties' => ['email' => ['type' => 'string', 'format' => 'email']],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'Tautan reset dikirim jika email terdaftar']],
                    ],
                ],
                '/me' => [
                    'get' => [
                        'tags' => ['Auth & Profile'],
                        'summary' => 'Profil Karyawan, Presensi Hari Ini & Saldo Cuti',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Payload dashboard ESS mobile']],
                    ],
                ],
                '/me/profile' => [
                    'put' => [
                        'tags' => ['Auth & Profile'],
                        'summary' => 'Perbarui Nomor HP atau Kata Sandi',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Profil diperbarui']],
                    ],
                ],
                '/attendance/today' => [
                    'get' => [
                        'tags' => ['Attendance'],
                        'summary' => 'Status Presensi Hari Ini',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Data presensi hari ini']],
                    ],
                ],
                '/attendance/history' => [
                    'get' => [
                        'tags' => ['Attendance'],
                        'summary' => 'Riwayat Presensi Bulanan (?month=12&year=2026)',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar presensi bulanan']],
                    ],
                ],
                '/attendance/clock' => [
                    'post' => [
                        'tags' => ['Attendance'],
                        'summary' => 'Clock-In / Clock-Out GPS Geofence + Selfie (Anti-Fake GPS)',
                        'security' => [['MobileBearerAuth' => []]],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'multipart/form-data' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['action', 'latitude', 'longitude'],
                                        'properties' => [
                                            'action' => ['type' => 'string', 'enum' => ['clock_in', 'clock_out']],
                                            'latitude' => ['type' => 'number', 'example' => -6.2088],
                                            'longitude' => ['type' => 'number', 'example' => 106.8456],
                                            'is_mock_location' => ['type' => 'boolean', 'example' => false],
                                            'selfie' => ['type' => 'string', 'format' => 'binary'],
                                            'notes' => ['type' => 'string'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => ['description' => 'Presensi berhasil dicatat'],
                            '422' => ['description' => 'Di luar geofence, terdeteksi mock location, atau sudah absen'],
                        ],
                    ],
                ],
                '/attendance/qr-scan' => [
                    'post' => [
                        'tags' => ['Attendance'],
                        'summary' => 'Presensi Touchless via Scan QR Kiosk Kantor',
                        'security' => [['MobileBearerAuth' => []]],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['qr_code', 'latitude', 'longitude'],
                                        'properties' => [
                                            'qr_code' => ['type' => 'string', 'example' => 'GIGGS-KIOSK:1:token:1766460000'],
                                            'latitude' => ['type' => 'number'],
                                            'longitude' => ['type' => 'number'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'Presensi QR berhasil']],
                    ],
                ],
                '/attendance/corrections' => [
                    'get' => [
                        'tags' => ['Attendance'],
                        'summary' => 'Daftar Pengajuan Koreksi Presensi',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar koreksi']],
                    ],
                    'post' => [
                        'tags' => ['Attendance'],
                        'summary' => 'Ajukan Koreksi Jam Masuk/Pulang',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['201' => ['description' => 'Koreksi diajukan']],
                    ],
                ],
                '/leave/balances' => [
                    'get' => [
                        'tags' => ['Leave'],
                        'summary' => 'Saldo & Kuota Cuti Karyawan',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar saldo cuti']],
                    ],
                ],
                '/leave/requests' => [
                    'get' => [
                        'tags' => ['Leave'],
                        'summary' => 'Riwayat Pengajuan Cuti',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar pengajuan cuti']],
                    ],
                    'post' => [
                        'tags' => ['Leave'],
                        'summary' => 'Ajukan Permohonan Cuti Baru',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['201' => ['description' => 'Cuti diajukan'], '422' => ['description' => 'Saldo tidak cukup atau tanggal bertabrakan']],
                    ],
                ],
                '/overtime' => [
                    'get' => [
                        'tags' => ['Overtime'],
                        'summary' => 'Riwayat Pengajuan Lembur',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar lembur']],
                    ],
                    'post' => [
                        'tags' => ['Overtime'],
                        'summary' => 'Ajukan Lembur Baru (Validasi Batas 4 Jam/Hari PP 35/2021)',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['201' => ['description' => 'Lembur diajukan']],
                    ],
                ],
                '/reimbursements' => [
                    'get' => [
                        'tags' => ['Reimbursements'],
                        'summary' => 'Riwayat Klaim Reimbursement',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar reimbursement']],
                    ],
                    'post' => [
                        'tags' => ['Reimbursements'],
                        'summary' => 'Ajukan Reimbursement + Upload Struk (multipart/form-data)',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['201' => ['description' => 'Reimbursement diajukan']],
                    ],
                ],
                '/payslips' => [
                    'get' => [
                        'tags' => ['Payslips'],
                        'summary' => 'Daftar Slip Gaji Digital Terbit (Status Paid)',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar slip gaji']],
                    ],
                ],
                '/payslips/{id}' => [
                    'get' => [
                        'tags' => ['Payslips'],
                        'summary' => 'Detail Rincian Slip Gaji (Earnings, BPJS, PPh 21, THP)',
                        'security' => [['MobileBearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => ['200' => ['description' => 'Rincian slip gaji'], '404' => ['description' => 'Slip tidak ditemukan']],
                    ],
                ],
                '/announcements' => [
                    'get' => [
                        'tags' => ['Communications'],
                        'summary' => 'Daftar Pengumuman Perusahaan',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar pengumuman']],
                    ],
                ],
                '/notifications' => [
                    'get' => [
                        'tags' => ['Communications'],
                        'summary' => 'Daftar Notifikasi In-App + Unread Count',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar notifikasi']],
                    ],
                ],
                '/notifications/{id}/read' => [
                    'post' => [
                        'tags' => ['Communications'],
                        'summary' => 'Tandai 1 Notifikasi Telah Dibaca',
                        'security' => [['MobileBearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => ['200' => ['description' => 'Berhasil ditandai dibaca']],
                    ],
                ],
                '/notifications/read-all' => [
                    'post' => [
                        'tags' => ['Communications'],
                        'summary' => 'Tandai Seluruh Notifikasi Telah Dibaca',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Seluruh notifikasi dibaca']],
                    ],
                ],
                '/approvals/pending' => [
                    'get' => [
                        'tags' => ['Manager Approvals'],
                        'summary' => 'Daftar Persetujuan Menunggu (Khusus Atasan/HR)',
                        'security' => [['MobileBearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'Daftar cuti & lembur pending'], '403' => ['description' => 'Bukan akun manajemen']],
                    ],
                ],
                '/approvals/leave/{id}' => [
                    'post' => [
                        'tags' => ['Manager Approvals'],
                        'summary' => 'Setujui / Tolak Pengajuan Cuti Tim',
                        'security' => [['MobileBearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => ['200' => ['description' => 'Keputusan tersimpan']],
                    ],
                ],
                '/approvals/overtime/{id}' => [
                    'post' => [
                        'tags' => ['Manager Approvals'],
                        'summary' => 'Setujui / Tolak Pengajuan Lembur Tim',
                        'security' => [['MobileBearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => ['200' => ['description' => 'Keputusan tersimpan']],
                    ],
                ],
            ],
        ];
    }
}
