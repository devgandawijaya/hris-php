# Giggs Mobile Apps API v1 Specification (ESS)

Dokumentasi resmi REST API khusus aplikasi mobile **Giggs** (Android, iOS, Flutter, React Native).  
API ini **terpisah sepenuhnya** dari Enterprise Third-Party API (`/api/v1`) yang menggunakan Tenant API Key.

- **Base URL**: `https://<domain>/api/mobile/v1` (Lokal: `http://localhost:8080/api/mobile/v1`)
- **OpenAPI 3.1.0 JSON (Import Swagger / Postman)**: `GET /api/mobile/v1/openapi.json`
- **Developer Portal UI**: `/integrations/mobile-api`
- **Format**: `application/json` (dan `multipart/form-data` untuk upload foto selfie/struk)

---

## 1. Perbedaan Arsitektur dengan Third-Party API

| Aspek | Third-Party API (`/api/v1`) | Mobile Apps API (`/api/mobile/v1`) |
|---|---|---|
| **Target Pengguna** | ERP (SAP/Odoo), Mesin Fingerprint, ATS | Aplikasi Mobile Karyawan & Manager (ESS) |
| **Route File** | `routes/api.php` | `routes/mobile_api.php` |
| **Autentikasi** | `X-API-KEY` (level Perusahaan/Tenant) | `Authorization: Bearer giggs_mob_*` (level Karyawan/User) |
| **Cakupan Data** | Seluruh tenant sesuai API scope | Terisolasi hanya data milik karyawan login (+ approval tim jika atasan) |
| **OpenAPI JSON** | `GET /api/v1/openapi.json` | `GET /api/mobile/v1/openapi.json` |

---

## 2. Autentikasi & Profil

### `POST /auth/login`
Login menggunakan email & password akun karyawan. Mengembalikan Bearer token berlaku 30 hari.

**Request Body (`application/json`)**:
```json
{
  "email": "budi@solusidigital.id",
  "password": "Password123#",
  "device_name": "Samsung Galaxy S24",
  "device_platform": "android",
  "fcm_token": "optional_firebase_push_token",
  "tenant_slug": "optional_company_slug"
}
```

**Response (`200 OK`)**:
```json
{
  "success": true,
  "message": "Login berhasil.",
  "data": {
    "token_type": "Bearer",
    "access_token": "giggs_mob_xxxxxxxx...",
    "expires_at": "2027-01-22T11:30:00+07:00",
    "user": { "id": 4, "name": "Budi Santoso", "email": "budi@solusidigital.id", "has_management_access": false },
    "tenant": { "id": 1, "name": "PT Solusi Digital", "slug": "solusi-digital" },
    "employee": { "id": 1, "employee_number": "EMP-001", "full_name": "Budi Santoso", "status": "active" }
  }
}
```

- `POST /auth/logout` — Cabut token perangkat aktif *(Bearer Auth)*
- `POST /auth/device-token` — Perbarui `fcm_token` & `device_platform` *(Bearer Auth)*
- `POST /auth/forgot-password` — Kirim tautan reset sandi ke email terdaftar
- `GET /me` — Profil lengkap karyawan, presensi hari ini, & ringkasan saldo cuti *(Bearer Auth)*
- `PUT /me/profile` — Ubah `phone` atau ganti password (`current_password`, `new_password`, `new_password_confirmation`) *(Bearer Auth)*

---

## 3. Presensi (GPS Geofence + Selfie + QR Kiosk + Koreksi)

- `GET /attendance/today` — Status absensi hari ini
- `GET /attendance/history?month=12&year=2026` — Riwayat presensi bulanan
- `POST /attendance/clock` — Clock-in / Clock-out GPS Geofence + Selfie (`multipart/form-data` atau JSON):
  - `action`: `clock_in` | `clock_out`
  - `latitude`, `longitude`: koordinat GPS (divalidasi terhadap radius cabang/geofence)
  - `is_mock_location`: `true` otomatis ditolak (`422`) sebagai proteksi Anti-Fake GPS
  - `selfie`: file gambar opsional (max 4 MB, disimpan di storage privat)
- `POST /attendance/qr-scan` — Presensi touchless QR Kiosk (`qr_code`, `latitude`, `longitude`)
- `GET /attendance/corrections` & `POST /attendance/corrections` — Daftar & ajukan koreksi jam masuk/pulang (`date`, `corrected_clock_in`, `corrected_clock_out`, `reason`)

---

## 4. Cuti, Lembur, Reimbursement & Slip Gaji

- **Cuti**:
  - `GET /leave/balances?year=2026` — Sisa saldo cuti per tipe
  - `GET /leave/requests` — Riwayat pengajuan cuti
  - `POST /leave/requests` — Ajukan cuti (`leave_type_id`, `start_date`, `end_date`, `reason`) dengan validasi kuota & bentrok tanggal
- **Lembur**:
  - `GET /overtime` — Riwayat lembur
  - `POST /overtime` — Ajukan lembur (`date`, `hours`, `is_holiday`, `reason`; batas max 4 jam/hari kerja sesuai PP 35/2021)
- **Reimbursement**:
  - `GET /reimbursements` — Riwayat klaim
  - `POST /reimbursements` — Ajukan klaim + upload struk (`category`, `title`, `amount`, `expense_date`, `receipt`)
- **Slip Gaji Digital**:
  - `GET /payslips` — Daftar slip gaji yang sudah berstatus `paid`
  - `GET /payslips/{id}` — Rincian lengkap pendapatan, potongan, BPJS, PPh 21, dan THP

---

## 5. Pengumuman, Notifikasi & Persetujuan Atasan

- `GET /announcements` — Pengumuman perusahaan aktif
- `GET /notifications` — Notifikasi in-app + `unread_count`
- `POST /notifications/{id}/read` & `POST /notifications/read-all` — Tandai notifikasi telah dibaca
- **Khusus Atasan / Manajemen (`has_management_access = true`)**:
  - `GET /approvals/pending` — Daftar cuti & lembur pending
  - `POST /approvals/leave/{id}` — Body: `{ "decision": "approved" | "rejected" }`
  - `POST /approvals/overtime/{id}` — Body: `{ "decision": "approved" | "rejected" }`
