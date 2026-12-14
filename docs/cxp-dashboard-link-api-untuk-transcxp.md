# API Tautan Dashboard TransSurvey (untuk tim TransCXP)

Dipakai agar user TransCXP bisa langsung masuk (SSO) ke **dashboard TransSurvey**
untuk project tertentu, tanpa login ulang dan tanpa data tiket.

Alurnya sama dengan `POST /api/cxp/launch-sessions`, hanya tujuannya halaman
dashboard/reporting dan project dipilih dari **id_project** TransCXP.

## Alur

1. User klik tombol "Dashboard TransSurvey" di TransCXP.
2. Server TransCXP memanggil `POST /api/cxp/dashboard-links` (server-to-server).
3. TransSurvey membalas `url` berisi kode sekali pakai.
4. TransCXP membuka `url` itu di browser user (redirect / tab baru).
5. User otomatis login sebagai akun *operation*, workspace project itu aktif, dan
   mendarat di halaman yang diminta.

Kode berlaku singkat (default 120 detik) dan hanya bisa dipakai **sekali**.
Panggil API ini saat user menekan tombol, jangan disimpan atau di-cache.

## Request

```
POST {BASE_URL}/api/cxp/dashboard-links
Authorization: Bearer <CXP_LAUNCH_API_KEY>
Content-Type: application/json
Accept: application/json
```

API key sama dengan yang dipakai `launch-sessions` dan `csat-links`
(boleh juga lewat header `X-CXP-Key`).

```json
{
  "user": { "id": "5", "name": "Agent A", "email": "agent@trans-cosmos.co.id" },
  "project": { "id": "23", "name": "Transcosmos Indonesia" },
  "page": "dashboard"
}
```

| Field | Wajib | Keterangan |
|---|---|---|
| `user.id` | ya | ID user di TransCXP (dipakai mencocokkan akun, bukan email). |
| `user.email` | ya | Email user. |
| `user.name` | tidak | Nama tampilan. |
| `project.id` | ya* | **id_project** TransCXP. Sama dengan kode workspace di TransSurvey. |
| `project.name` | tidak | Nama project; dipakai kalau workspace baru dibuat. |
| `page` | tidak | `dashboard` (default), `reports`, atau `responses`. |

\* Id project juga diterima sebagai `project.code`, `project.id_project`, atau
field tingkat atas `id_project` / `project_id` / `project_code`. Pilih salah satu.

Data `ticket` / `customer` boleh ikut terkirim tetapi **diabaikan** pada API ini.

### Pilihan `page`

| `page` | Halaman tujuan |
|---|---|
| `dashboard` | Dashboard utama project |
| `reports` | Laporan (reporting) |
| `responses` | Daftar respons dan status pengisian CSAT |

Tujuan dikunci di server saat kode dibuat. Parameter `?redirect=` yang ditambahkan
di URL tidak bisa mengubahnya.

## Response sukses (201)

```json
{
  "code": "9f2c...e1",
  "url": "https://survey.example.com/cxp/launch?code=9f2c...e1",
  "expires_in": 120,
  "page": "dashboard",
  "project": "23"
}
```

Buka `url` di browser user. Jangan menambah atau mengubah parameter apa pun.

## Response gagal

| Status | `reason` | Arti |
|---|---|---|
| 401 | `bad_api_key` | API key salah atau tidak dikirim. |
| 422 | `missing_project` | Id project tidak dikirim. |
| 422 | `invalid_page` | `page` bukan `dashboard`, `reports`, atau `responses`. |
| 422 | `invalid_claim` | `user.id` / `user.email` kosong atau tidak valid. |
| 500 | `api_not_configured` | API key belum diisi di server TransSurvey. |

Jika `url` dibuka setelah kedaluwarsa atau untuk kedua kalinya, TransSurvey
menampilkan halaman error "Kode peluncuran tidak valid atau sudah kedaluwarsa".
Cukup panggil API ini lagi.

## Catatan

- Workspace dicocokkan dari id project. Kalau belum ada, dibuat otomatis (sama
  seperti `launch-sessions`).
- Akun dibuat/dicocokkan sebagai role *operation* dan hanya melihat workspace project itu.
- Akun TransSurvey yang sudah ada dengan role admin/superadmin tidak pernah ditautkan.
  Email yang sudah dipakai akun lain ditolak (`email_conflict`).
- Batas panggilan: 60 per menit per IP.

## Contoh curl

```bash
curl -s -X POST "https://<domain-transsurvey>/api/cxp/dashboard-links" \
  -H "Authorization: Bearer <CXP_LAUNCH_API_KEY>" \
  -H "Content-Type: application/json" \
  -d '{"user":{"id":"5","name":"Agent A","email":"agent@trans-cosmos.co.id"},
       "project":{"id":"23","name":"Transcosmos Indonesia"},
       "page":"dashboard"}'
```
