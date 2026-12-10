# Handover Integrasi CSAT — Tim TransCXP

Dokumen ini adalah **sampukan resmi** untuk tim TransCXP berisi kontrak terbaru
TransSurvey, status UAT, dan daftar hal yang masih dibutuhkan dari TransCXP.
Silakan dibagikan apa adanya ke tim TransCXP.

| Item | Nilai |
| --- | --- |
| Versi dokumen | 1.0 — 30 November 2026 |
| Base URL UAT/staging | `http://10.0.24.118` |
| Base URL produksi | `https://transsurvey.trans-cosmos.id` (**tanpa** trailing slash) |
| Endpoint utama | `POST /api/cxp/csat-links` |
| Autentikasi | `Authorization: Bearer <CXP_LAUNCH_API_KEY>` atau `X-CXP-Key: <key>` |
| Status produksi | **Belum deploy**. Jangan arahkan TransCXP produksi ke URL produksi sebelum cutover. |

> Kredensial (API key, SSO secret, public key) **tidak ditulis di dokumen ini**.
> Tim TransSurvey mengirimnya lewat kanal aman terpisah.

---

## Ringkasan 1 halaman (bisa di-forward)

```text
Halo tim TransCXP,

Berikut update terbaru kontrak CSAT TransSurvey.

1. Tombol "Send" di conversation:
   - Klik Send → popup konfirmasi "Apakah ingin mengirimkan survey?"
   - Klik "Ya" → backend TransCXP panggil POST /api/cxp/csat-links
   - TransSurvey HANYA mengembalikan URL. TransCXP yang mengirim URL
     ke customer lewat kanalnya sendiri (WA/email).

2. Balasan csat-links sekarang punya field `status`:
   - status = "available" → kirim field `url` ke customer.
   - status = "completed" → customer sudah mengisi. `url` = null.
     Buka `result_url` untuk melihat hasil (link SSO sekali pakai,
     umur 120 detik; kalau expired, panggil ulang endpoint).
   - Kode lama `409 csat_completed` sudah tidak dipakai.
     `409` sekarang hanya `result_not_ready`.

3. Link langsung ke hasil survey (by ticket_id):
   cukup panggil csat-links dengan ticket.id yang sama.
   Kalau sudah diisi, balasannya memuat `result_url`.
   Penting: `ticket.id` harus berisi nomor tiket (`id_ticket`,
   contoh `001206`), bukan `id` internal database TransCXP
   (contoh `1377617`). Kalau tersedia, kirim juga `ticket.id_ticket`;
   TransSurvey memprioritaskannya di atas `ticket.id`.

4. Link SSO langsung ke halaman config auto send:
   GET /cxp/launch?token=<JWT>&redirect=csat.settings.edit
   atau (alur tanpa JWT):
   GET /cxp/launch?code=<kode>&redirect=csat.settings.edit

5. Untuk UAT, base URL: http://10.0.24.118
   API key dikirim lewat kanal aman, jangan lewat chat.

6. Field agent sudah kami dukung: kirim ticket.agent.id/name/email
   dan datanya tampil di Kirim CSAT serta detail hasil.

7. Masih kami butuhkan dari TransCXP:
   a. Endpoint list message template WhatsApp yang statusnya `approved`
      lengkap dengan: id, nama, status, project code, bahasa, daftar
      parameter, parameter tombol URL (jika ada), waktu update.
   b. Konfirmasi menu "customer satisfaction" sudah dihapus.

Detail lengkap ada di dokumen `cxp-handover-tim-transcxp.md`.
```

---

## 1. Alur tombol Send (sesuai catatan UAT #4 dan #5)

```text
Agent buka tiket di TransCXP
        │
        ▼
Klik tombol "Send" di conversation
        │
        ▼
Popup konfirmasi: "Apakah ingin mengirimkan survey?"
        │
        ├─ Klik "Batal" → tidak ada permintaan API
        │
        └─ Klik "Ya"
                │
                ▼
        Backend TransCXP: POST /api/cxp/csat-links
        (user + project + ticket + customer)
                │
                ▼
        TransSurvey balas: status = available | completed
                │
                ├─ available → TransCXP kirim `url` ke customer
                │
                └─ completed → agent buka `result_url` untuk lihat hasil
```

Aturan penting:

- TransSurvey **tidak mengirim email atau WhatsApp** di jalur ini.
- TransCXP yang mengirim tautan ke customer memakai kanal/template milik TransCXP.
- Nomor WhatsApp tujuan **wajib pakai prefiks `+`** sesuai format template TransCXP.
- Template produksi final untuk autosend TransSurvey: `csat_transcosmos_v1`,
  parameter `customer_name,survey_url`, **tanpa button URL**. Ini untuk jalur
  autosend TransSurvey, bukan untuk template manual TransCXP.
- Satu tiket = satu tautan. Klik "Ya" berulang tidak membuat tautan baru.

---

## 2. Endpoint `POST /api/cxp/csat-links`

### 2.1 Header

```http
Authorization: Bearer <CXP_LAUNCH_API_KEY>
Content-Type: application/json
Accept: application/json
```

API key **sama** dengan yang dipakai `POST /api/cxp/launch-sessions`. Jangan
membuat key baru. Gunakan `X-CXP-Key: <key>` kalau header Bearer tidak memungkinkan.

### 2.2 Body

Sama dengan payload launch session:

```json
{
  "user": {
    "id": "5",
    "name": "Agent A",
    "email": "agent@email.com"
  },
  "project": {
    "code": "5",
    "name": "Panasonic"
  },
  "ticket": {
    "id": "001161",
    "status": "Close",
    "channel": "whatsapp",
    "agent": {
      "id": "A-42",
      "name": "Agent Rina",
      "email": "rina@transcosmos.id"
    },
    "customer": {
      "id": "10",
      "name": "Customer A",
      "email": "customerA@email.com",
      "wa": "+6281234567890"
    }
  }
}
```

| Field | Wajib | Keterangan |
| --- | --- | --- |
| `user.id` | Ya | ID agent TransCXP, untuk audit log. |
| `user.email` | Ya | Email valid. |
| `project.code` | Ya | Harus sama dengan `workspaces.code` di TransSurvey. Tanpa fallback lintas project. |
| `ticket.id` | Ya | Satu tiket saja. Isi nomor tiket (`id_ticket`, contoh `001206`), bukan `id` internal. |
| `ticket.id_ticket` | Tidak | Nomor tiket eksplisit; diprioritaskan di atas `ticket.id`. |
| `ticket.status` | Tidak | Mis. `Close`. |
| `ticket.channel` | Tidak | Mis. `whatsapp`, `email`. |
| `ticket.agent.id` | Tidak | ID agent penangani di TransCXP. |
| `ticket.agent.name` | Tidak | Nama agent; tampil di halaman Kirim CSAT & detail hasil. |
| `ticket.agent.email` | Tidak | Email agent; harus valid bila diisi. |
| `ticket.customer.name` | Tidak | Dipakai sebagai identitas client. |
| `ticket.customer.email` | Tidak* | Email customer. |
| `ticket.customer.wa` | Tidak* | Dinormalkan ke `62...`. Pakai `+` di sisi TransCXP. |

\* Wajib salah satu: `email`, `wa`, atau `name`. Tiket WhatsApp boleh tanpa email.

> **Wajib: kirim nomor tiket, bukan ID internal.** Endpoint auto-send
> TransSurvey (`/api/v1/dataTicketByStatus`) tidak mengirim ID internal (`id`),
> dan tidak ada endpoint untuk mencari nomor tiket dari ID internal (diuji
> 10 Des 2026: filter `id` diabaikan, `/api/v2/tickets/{id}` = 404). Kalau
> `ticket.id` berisi ID internal, TransSurvey tidak bisa mencocokkannya dengan
> tiket yang diproses auto-send, sehingga tiket yang sama berisiko mendapat
> tautan kedua. Isi `ticket.id` (atau `ticket.id_ticket`) dengan nomor tiket
> seperti `001206`.

### 2.3 Balasan — form belum diisi (`201 Created` / `200 OK`)

```json
{
  "project": "5",
  "ticket_id": "001161",
  "survey_id": 2,
  "status": "available",
  "url": "http://10.0.24.118/s/9f2c1a7e...",
  "result_url": null,
  "expires_at": "2026-12-07T11:26:51+07:00",
  "created": true
}
```

`created: false` berarti undangan sudah ada dan `url` **tetap sama**.

### 2.4 Balasan — sudah diisi (`200 OK`)

```json
{
  "project": "5",
  "ticket_id": "001161",
  "survey_id": 2,
  "status": "completed",
  "url": null,
  "result_url": "http://10.0.24.118/cxp/launch?code=...&redirect=responses.show&response=42",
  "expires_in": 120,
  "created": false
}
```

| Field | Arti |
| --- | --- |
| `status` | `available` = form siap dikirim; `completed` = sudah diisi. |
| `url` | Tautan form CSAT. `null` kalau `completed`. Jangan dicatat di log. |
| `result_url` | Tautan SSO sekali pakai ke halaman hasil. `null` kalau belum `completed`. |
| `expires_in` | Umur `result_url` dalam detik (default 120). |
| `expires_at` | Masa berlaku tautan form; `null` = tanpa batas. |
| `created` | `true` kalau undangan baru dibuat. |

### 2.5 Error

| Status | `reason` | Arti |
| --- | --- | --- |
| `401` | `bad_api_key` | API key salah/tidak dikirim. |
| `422` | `invalid_claim` | Field wajib kurang atau data tidak valid. |
| `404` | `workspace_not_found` | `project.code` belum terdaftar di TransSurvey. |
| `409` | `template_not_ready` | Workspace belum punya template CSAT aktif. |
| `409` | `result_not_ready` | CSAT ditandai selesai, tapi data hasil belum tersedia. |
| `429` | — | Rate limit: 60/menit per IP, 300/menit global. |
| `500` | — | Konfigurasi server TransSurvey belum lengkap. |

> `409 csat_completed` **sudah dihapus**. Kondisi tersebut sekarang balas `200`
> dengan `status: completed`.

---

## 3. Direct link ke hasil survey (by ticket_id)

Tidak ada endpoint baru. Caranya:

1. Panggil `POST /api/cxp/csat-links` dengan `ticket.id` yang sama.
   Isi `ticket.id` dengan nomor tiket (`id_ticket`, contoh `001206`), bukan
   `id` internal database (contoh `1377617`). Kalau tersedia, sertakan juga
   `ticket.id_ticket`. Ini mencegah undangan ganda saat auto-send berjalan,
   karena auto-send mencocokkan tiket lewat `id_ticket`.
2. Kalau `status: completed`, buka `result_url` di browser.
3. TransSurvey login otomatis (SSO), lalu mengarahkan ke `/responses/{id}`.

`result_url` bersifat **sekali pakai** dan kedaluwarsa dalam `expires_in` detik.
Kalau kedaluwarsa atau sudah dipakai, panggil ulang `csat-links` untuk mendapat
kode baru. Tidak perlu menyimpan `response_id` di TransCXP.

### Pencegahan undangan ganda

Auto-send TransSurvey berjalan tiap 30 menit dan membaca tiket lewat
`id_ticket`. Supaya tiket yang sudah pernah dibuatkan tautan lewat `csat-links`
atau SSO tidak dikirimi undangan kedua:

- TransSurvey memprioritaskan `ticket.id_ticket` di atas `ticket.id`.
- Saat auto-send, TransSurvey juga mengecek undangan yang tersimpan dengan
  **ID internal** tiket (`id` dari API). Kalau tiket yang sama sudah punya
  undangan lewat ID internal, tiket dilewati.

Tetap disarankan TransCXP mengirim nomor tiket (`id_ticket`) agar semua laporan
dan riwayat memakai satu identitas yang konsisten.

---

## 4. Direct SSO ke halaman tertentu

`/cxp/launch` menerima parameter `?redirect=<nama route>`. Daftar yang diizinkan:

| `redirect` | Parameter tambahan | Halaman tujuan |
| --- | --- | --- |
| `dashboard` | — | Dashboard TransSurvey |
| `csat.send.index` | — | Kirim CSAT |
| `csat.templates.index` | — | Daftar template CSAT |
| `csat.settings.edit` | — | **Pengaturan CSAT / config auto send** |
| `responses.index` | — | Daftar jawaban |
| `responses.show` | `response=<id angka>` | Detail hasil survey |

Contoh direct link ke pengaturan auto send:

```text
http://10.0.24.118/cxp/launch?token=<JWT>&redirect=csat.settings.edit
```

Atau kalau memakai alur launch session tanpa JWT:

```text
http://10.0.24.118/cxp/launch?code=<kode>&redirect=csat.settings.edit
```

Catatan:

- Nama route di luar daftar diabaikan, alur kembali ke tujuan default.
- `response` wajib angka dan harus berada di workspace yang sama dengan
  `project.code` pada token/kode.
- Akun SSO dibuat dengan role `operation`, jadi bisa membuka halaman CSAT
  tanpa login manual.
- `token`/`code` dibuat di backend TransCXP, jangan di frontend.

---

## 5. Autosend TransSurvey (info saja)

- Autosend CSAT berjalan **tiap 30 menit** (perubahan sudah di-merge).
- Status pengiriman WhatsApp dicek tiap 15 menit.
- Endpoint `csat-links` **tidak** ikut mengantrekan email/WA.
- Untuk UAT staging: `CXP_CSAT_AUTOSEND=true`, `CXP_CSAT_WORKSPACE=5`.
- Untuk produksi awal: `CXP_CSAT_AUTOSEND=false`, `CXP_CSAT_WORKSPACE=` kosong,
  `CXP_WA_TEST_SURVEY_URL=` kosong. Autosend produksi menyusul setelah UAT.

---

## 6. Yang masih dibutuhkan dari TransCXP

| No | Kebutuhan | Detail | Status |
| --- | --- | --- | --- |
| 1 | Hapus menu `customer satisfaction` | TransCXP menghapus menu lama | **TransCXP** |
| 2 | Endpoint daftar template WA `approved` | TransCXP menyediakan API; TransSurvey tinggal consume. Field minimal: `id`, `nama`, `status=approved`, `project_code`, `bahasa`, `daftar parameter`, `parameter tombol URL` (jika ada), `waktu update` | **Ditunggu spec** |
| 3 | Field agent di tiket | `ticket.agent.id`, `ticket.agent.name`, `ticket.agent.email`. TransSurvey membaca & menampilkan di Kirim CSAT / detail hasil | **Sudah didukung — tinggal kirim payload** |
| 4 | Popup tombol Send | Popup "Apakah ingin mengirimkan survey?" → "Ya" → panggil `csat-links` | **TransCXP** |
| 5 | Template email subject/body via UI | TransSurvey sudah menyiapkan; TransCXP tidak perlu melakukan apa-apa | **Suara** |
| 6 | Template WA dipilih dari daftar approved | UI seleksi di TransSurvey, sumber dari API TransCXP | **Suara, setelah spec #2** |

Contoh payload dengan field agent:

```json
{
  "ticket": {
    "id": "001161",
    "status": "Close",
    "channel": "whatsapp",
    "agent": {
      "id": "A-42",
      "name": "Agent Rina",
      "email": "rina@transcosmos.id"
    },
    "customer": {
      "name": "Customer A",
      "wa": "+6281234567890"
    }
  }
}
```

---

## 7. Checklist UAT staging

1. Pastikan TransCXP memakai base URL `http://10.0.24.118`, bukan URL produksi.
2. Pastikan API key staging sudah diterima tim TransCXP lewat kanal aman.
3. Klik **Send** → popup muncul → klik **Batal** → tidak ada request API.
4. Klik **Send** → klik **Ya** → balasan `201`, `status: available`, ada `url`.
5. Paste `url` ke browser → form CSAT tampil.
6. Klik **Ya** lagi untuk tiket yang sama → `200`, `created: false`, `url` sama.
7. Isi CSAT, lalu klik **Ya** lagi → `200`, `status: completed`, `url: null`,
   ada `result_url`.
8. Buka `result_url` → login otomatis → halaman hasil survey tampil.
9. Tunggu >120 detik, buka `result_url` lama → gagal; klik **Ya** lagi → dapat
   `result_url` baru.
10. Buka `/cxp/launch?token=<JWT>&redirect=csat.settings.edit` → langsung ke
    halaman Pengaturan CSAT / config auto send.
11. Uji tiket WhatsApp tanpa email (cukup `wa` dengan `+`) → tetap `201`.
12. Pastikan tidak ada email/WA yang dikirim oleh TransSurvey dari jalur
    `csat-links`.

---

## 8. Keamanan

- API key, SSO secret, dan public key hanya di `.env` / server. Jangan dikirim
  lewat chat, repo, screenshot, atau dokumen ini.
- Panggil endpoint dari **backend TransCXP**, bukan browser.
- Jangan mencatat `url`, `result_url`, token, atau API key di log aplikasi/proxy.
- Buat `jti`/kode baru setiap klik tombol.
- Selalu pakai HTTPS untuk produksi.
- Rotasi kredensial koordinasikan dengan tim TransSurvey.

---

## 9. Dokumen terkait

| Dokumen | Isi |
| --- | --- |
| `cxp-csat-link-api-untuk-transcxp.md` | Kontrak lengkap `csat-links`, contoh curl, error |
| `cxp-csat-link-api.postman_collection.json` | Koleksi Postman untuk uji endpoint |
| `cxp-integrasi-untuk-transcxp.md` | Panduan SSO launch session & JWT |
| `cxp-csat-otomatis.md` | Autosend CSAT 30 menit (internal) |

---

## 10. Status deploy

| Lingkungan | Status | Catatan |
| --- | --- | --- |
| Staging | Aktif untuk UAT | Pakai `http://10.0.24.118` |
| Produksi | **Belum deploy** | `https://transsurvey.trans-cosmos.id` setelah deploy & `optimize:clear` |
| Kredensial produksi | Belum diserahkan | Diberikan ke TransCXP saat cutover |

> UAT produksi hanya dilakukan **setelah** production deploy dan kredensial
> produksi diserahkan ke tim TransCXP pada saat cutover.
