# CSAT Link API — TransCXP → TransSurvey

Dokumen ini untuk tim TransCXP. Endpoint ini dipakai kalau **TransCXP ingin
mengirim sendiri tautan CSAT ke customer** (alur manual dari sisi TransCXP),
bukan meminta TransSurvey mengirim email.

| Item | Nilai |
| --- | --- |
| Method & endpoint | `POST /api/cxp/csat-links` |
| Base URL staging | `http://10.0.24.118` |
| Base URL production | `https://<transsurvey-production-host>` |
| Autentikasi | API key yang sama dengan launch session (`Authorization: Bearer` atau `X-CXP-Key`) |
| Content-Type | `application/json` |
| Rate limit | 60 permintaan/menit per IP, 300/menit global |
| Mengirim email? | **Tidak.** TransSurvey hanya membuat tautan. |

> Kalau TransCXP ingin TransSurvey yang mengirim email CSAT, jangan pakai
> endpoint ini. Pakai alur `POST /api/cxp/launch-sessions` + halaman Kirim CSAT,
> atau autosend tiap 30 menit yang sudah berjalan.

> **Status:** endpoint ini aktif di staging dan production sejak rilis
> `CXP_LAUNCH_API_KEY`. Kalau server baru selesai `git pull`, jalankan
> `php artisan optimize:clear` dulu supaya route baru terbaca.

---

## 1. Alur

```text
Operation membuka tiket di TransCXP
        │
        ▼
Server TransCXP memanggil POST /api/cxp/csat-links
(body: user + project + tiket + customer)
        │
        ▼
TransSurvey membuat/mengambil undangan CSAT untuk tiket itu
        │
        ▼
TransCXP menerima { status, url, result_url, expires_at, created, message }
        │
        ├─ status = available → url dikirim ke customer lewat kanal TransCXP
        │
        └─ status = completed → result_url dibuka agent (link SSO ke hasil)
```

Pemanggilan dilakukan di **backend TransCXP**, bukan di browser, karena API key
tidak boleh sampai ke client.

---

## 2. Header

```http
Authorization: Bearer <API_KEY>
Content-Type: application/json
Accept: application/json
```

`<API_KEY>` adalah nilai `CXP_LAUNCH_API_KEY` di server TransSurvey — **key yang
sama** dengan yang dipakai `POST /api/cxp/launch-sessions`. Jangan membuat key
baru. Kalau tim TransCXP belum punya, kirim lewat kanal aman (bukan chat/repo).

atau:

```http
X-CXP-Key: <API_KEY>
```

---

## 3. Body

Bentuk payload **sama dengan launch session** supaya TransCXP tidak perlu
membangun dua kontrak.

```json
{
  "user": {
    "id": "5",
    "name": "Agent A",
    "email": "agent@email.com"
  },
  "project": {
    "code": "6",
    "name": "DIPOOPL"
  },
  "ticket": {
    "id": "075750",
    "status": "Close",
    "channel": "whatsapp",
    "customer": {
      "id": "10",
      "name": "Customer A",
      "email": "customerA@email.com",
      "wa": "081234567890"
    }
  }
}
```

| Field | Wajib | Keterangan |
| --- | --- | --- |
| `user.id` | Ya | ID user TransCXP; dipakai untuk audit log. |
| `user.email` | Ya | Email valid. |
| `project.code` | Ya | Harus sama dengan kode workspace di TransSurvey. |
| `ticket.id` | Ya | Nomor tiket (`id_ticket`, mis. `001206`). |
| `ticket.id_ticket` | Tidak | Alternatif paling eksplisit untuk nomor tiket; diprioritaskan di atas `ticket.id`. |
| `ticket.ticket_number` / `ticket.number` | Tidak | Alias lain yang juga diterima dan diprioritaskan di atas `ticket.id`. |
| `ticket.status` | Tidak | Status tiket, mis. `Close`. |
| `ticket.channel` | Tidak | Kanal tiket = isi kolom `source` tiket TransCXP, mis. `WhatsApp`, `Email`, `Livechat`. Huruf besar/kecil tidak berpengaruh. |
| `ticket.source` | Tidak | Cadangan untuk `ticket.channel` dengan nama kolom asli TransCXP. Hanya dibaca bila `ticket.channel` kosong atau tidak dikirim; nilai yang tidak valid diabaikan (tidak ditolak). |
| `ticket.agent.id` | Tidak | ID agent penangani; tampil di Kirim CSAT / detail hasil. |
| `ticket.agent.name` | Tidak | Nama agent penangani. |
| `ticket.agent.email` | Tidak | Email agent; harus valid bila diisi. |
| `ticket.customer.email` | Tidak* | Email customer; dipakai sebagai identitas client. |
| `ticket.customer.name` | Tidak | Kalau kosong dipakai email atau nomor WA. |
| `ticket.customer.wa` | Tidak* | Dinormalkan ke `62...`. Nilai tidak valid ditolak `422`. |

\* Wajib salah satu: `customer.email`, `customer.wa`, atau `customer.name`.
Banyak tiket TransCXP hanya punya nomor telepon, jadi email **tidak wajib**
untuk endpoint ini. Jalur email (autosend/halaman Kirim CSAT) tetap mewajibkan
email.

Aturan:

- Kirim **nomor tiket** (`id_ticket`, contoh `001206`) di `ticket.id`. Jangan
  kirim `id` internal database TransCXP (contoh `1377617`): auto-send memakai
  `id_ticket`, sehingga ID internal membuat undangan ganda untuk tiket yang
  sama. Ini bukan sekadar anjuran: endpoint auto-send tidak mengirim ID
  internal dan ID internal tidak bisa dicari lewat API tiket (diuji 10 Des
  2026), jadi server **tidak punya cara** mencocokkan undangan ber-ID internal
  dengan tiket yang diproses auto-send.
- Kalau tersedia, kirim juga `ticket.id_ticket`. TransSurvey memprioritaskan
  `ticket.id_ticket` → `ticket.ticket_number` → `ticket.number` →
  `ticket.id`. Jadi payload yang masih mengirim `ticket.id` internal tetap
  diterima, tetapi sebaiknya `id_ticket` ikut dikirim.
- Customer minimal punya salah satu identitas di atas.
- Kalau `customer.email` ada, email itu menjadi identitas client. Kalau tidak
  ada, nomor WA menjadi identitas. Kalau keduanya tidak ada, client baru dibuat
  dari nama (tidak bisa digabung antar tiket).
- Isi `ticket.channel` dengan nilai kolom `source` tiket apa adanya (contoh
  tiket livechat: `"channel": "Livechat"`). Kalau integrasi lebih mudah
  mengirim nama kolom aslinya, `ticket.source` juga diterima. Bila keduanya
  dikirim, `ticket.channel` yang dipakai. Tanpa keduanya tautan tetap dibuat,
  tetapi kanal dicatat sebagai `email`.
- `project.code` **tidak** membuat workspace baru. Kode yang belum terdaftar
  ditolak `404`.
- Workspace harus punya template CSAT aktif sebagai default.

---

## 4. Balasan sukses

Tautan baru (`201 Created`):

```json
{
  "project": "6",
  "ticket_id": "075750",
  "survey_id": 2,
  "status": "available",
  "url": "http://10.0.24.118/s/9f2c...",
  "result_url": null,
  "expires_at": "2026-11-19T11:26:51+07:00",
  "created": true,
  "channel": "whatsapp",
  "message": {
    "type": "chat",
    "subject": "Survei Kepuasan – Tiket 075750 / Satisfaction Survey – Ticket 075750",
    "text": "Dear Testing Agus,\n\nThank you for contacting us...\nSurvey link: http://10.0.24.118/s/9f2c...",
    "html": "<p>Dear Testing Agus,</p>...",
    "customer_name": "Testing Agus",
    "ticket_id": "075750",
    "survey_url": "http://10.0.24.118/s/9f2c..."
  }
}
```

Tiket yang sudah punya tautan (`200 OK`): field sama, `created: false`, dan
`url` **tetap sama** dengan yang pernah dibuat.

Kalau customer **sudah mengisi** CSAT, endpoint tetap `200 OK` tetapi tidak
lagi memberi tautan form:

```json
{
  "project": "6",
  "ticket_id": "075750",
  "survey_id": 2,
  "status": "completed",
  "url": null,
  "result_url": "http://10.0.24.118/cxp/launch?code=...&redirect=responses.show&response=42",
  "expires_in": 120,
  "created": false,
  "channel": "whatsapp"
}
```

`result_url` adalah **link SSO sekali pakai** ke halaman hasil survey. Buka di
browser yang sama dengan sesi operator TransCXP; TransSurvey akan login otomatis
lalu mengarahkan ke `/responses/42`. Kode kedaluwarsa sesuai
`CXP_LAUNCH_CODE_TTL` (default 120 detik).

| Field | Arti |
| --- | --- |
| `status` | `available` = form siap dikirim; `completed` = sudah diisi, pakai `result_url`. |
| `url` | Tautan CSAT yang dikirim ke customer. `null` kalau `completed`. Jangan disimpan di log. |
| `result_url` | Tautan SSO ke halaman hasil. `null` kalau belum `completed`. |
| `expires_in` | Umur `result_url` dalam detik. Hanya ada kalau `completed`. |
| `expires_at` | Masa berlaku tautan form. `null` = tanpa batas (pengaturan workspace). |
| `created` | `true` kalau undangan baru dibuat, `false` kalau dipakai ulang. |
| `channel` | Kanal yang dicatat TransSurvey: `whatsapp`, `email`, atau `easychat`. Ada di balasan `available` maupun `completed`. Hanya informasi; tidak perlu dikirim balik. |
| `message` | Ada saat `available`. Berisi wording CSAT yang sudah dirender dari template CSAT default workspace: `type` (`chat`), `subject`, `text` (plain text, siap dipakai di chat TransCXP), `html` (versi HTML dari wording email), `customer_name`, `ticket_id`, `survey_url`. |

Klien sebaiknya **mengabaikan field yang tidak dikenal**. TransSurvey bisa
menambah field baru di balasan tanpa mengubah atau menghapus field yang sudah
ada, seperti `channel` pada balasan `completed`.

Wording `message.text` mengikuti source tiket, sama seperti autosend:

- `ticket.channel` WhatsApp (sesuai `CXP_CSAT_WA_SOURCES`) → memakai wording
  template WhatsApp yang dipilih di template CSAT. Placeholder seperti
  `{{1}}` atau `{{nama}}` sudah diisi.
- Source lain (`Email`, `Instagram`, `Facebook`, `chat`, dan sebagainya) →
  memakai wording template email, karena pengirimannya lewat email.
- Source **EasyChat / Livechat** (`ticket.channel` atau `ticket.source` =
  `Livechat` atau `EasyChat`, huruf besar/kecil tidak berpengaruh; TransCXP saat
  ini menyimpan `Livechat`) → dicatat sebagai kanal **EasyChat**,
  `message.text` memakai wording template email (teks biasa, siap ditempel di
  jendela chat). Customer tanpa email tetap mendapat tautan; TransCXP yang
  mengirimkannya ke chat. Pada autosend, tiket EasyChat hanya dikirim lewat
  email bila ada, selain itu dilewati.
- Kalau template WhatsApp belum punya wording yang bisa dirender, pesan
  kembali memakai wording email supaya `message.text` tetap terisi.

Aturan tautan:

- Satu tiket + satu workspace = satu undangan. Panggilan berulang tidak
  membuat tautan baru.
- Tautan yang **sudah kedaluwarsa** diganti token baru. Tautan lama otomatis
  tidak berlaku.
- Tautan **tidak** mengirim email dan tidak membuat baris `email_deliveries`.
- Kalau `completed_at` ada tetapi baris hasil belum tersedia, balasan `409
  result_not_ready`.

---

## 5. Error

| Status | `reason` | Arti |
| --- | --- | --- |
| `401` | `bad_api_key` | API key salah atau tidak dikirim. |
| `422` | `invalid_claim` | Field wajib kurang, email/WA tidak valid, atau tiket/customer tidak lengkap. |
| `404` | `workspace_not_found` | `project.code` belum terdaftar sebagai workspace. |
| `409` | `template_not_ready` | Workspace belum punya template CSAT aktif sebagai default. |
| `409` | `result_not_ready` | CSAT ditandai selesai, tetapi data hasil belum tersedia. |
| `429` | — | Rate limit tercapai. |
| `500` | — | `CXP_LAUNCH_API_KEY` belum diisi di TransSurvey. |

Contoh:

```json
{
  "message": "Project TransCXP belum terdaftar di TransSurvey.",
  "reason": "workspace_not_found"
}
```

---

## 6. Contoh curl

```sh
curl -sS -X POST "http://10.0.24.118/api/cxp/csat-links" \
  -H "Authorization: Bearer $TRANSSURVEY_CXP_LAUNCH_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "user":    {"id":"5","name":"Agent A","email":"agent@email.com"},
    "project": {"code":"6","name":"DIPOOPL"},
    "ticket": {
      "id":"075750",
      "status":"Close",
      "channel":"whatsapp",
      "customer": {
        "name":"Customer A",
        "email":"customerA@email.com",
        "wa":"081234567890"
      }
    }
  }'
```

---

## 6b. Contoh tiket tanpa email (WhatsApp/Instagram/Facebook)

```sh
curl -sS -X POST "http://10.0.24.118/api/cxp/csat-links" \
  -H "Authorization: Bearer $TRANSSURVEY_CXP_LAUNCH_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "user":    {"id":"5","name":"Agent A","email":"agent@email.com"},
    "project": {"code":"6","name":"DIPOOPL"},
    "ticket": {
      "id":"075750",
      "status":"Close",
      "channel":"WhatsApp",
      "customer": {
        "name":"Customer A",
        "wa":"081234567890"
      }
    }
  }'
```

Balasannya sama (`201` + `url`). Yang berubah hanya identitas client: dipakai
nomor WA `6281234567890` karena email kosong. Kalau dua tiket berbeda memakai
nomor WA yang sama, keduanya memakai satu client yang sama di workspace itu.

Kalau `customer` hanya berisi nama (tanpa email dan WA), tautan tetap dibuat,
tetapi setiap tiket akan membuat client baru — tidak ada kunci untuk
menggabungkan customer yang sama.

## 6c. Contoh tiket livechat (EasyChat)

Contoh dari tiket livechat TransCXP (kolom `source` = `Livechat`). Customer
livechat sering tidak punya email; tautan tetap dibuat dan TransCXP yang
menempelkannya ke jendela chat.

```sh
curl -sS -X POST "http://10.0.24.118/api/cxp/csat-links" \
  -H "Authorization: Bearer $TRANSSURVEY_CXP_LAUNCH_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "user":    {"id":"5","name":"Agent A","email":"agent@email.com"},
    "project": {"code":"1","name":"Project 1"},
    "ticket": {
      "id":"773355",
      "status":"Close",
      "channel":"Livechat",
      "customer": {
        "name":"Customer A"
      }
    }
  }'
```

Balasan `201` dengan `"channel": "easychat"`, `url`, dan `message.text` berisi
wording template email (teks biasa). `"source":"Livechat"` di tempat
`"channel"` memberi hasil yang sama.

---

## 7. Hubungan dengan autosend

- Undangan yang dibuat lewat endpoint ini **tidak** akan dikirimi email oleh
  autosend, karena aturan "satu tiket satu tautan" sudah terpenuhi.
- Endpoint ini juga **tidak** menandai email sudah terkirim. Kalau operation
  nanti membuka halaman Kirim CSAT untuk tiket yang sama dan tiket punya email,
  TransSurvey masih bisa mengirim email dengan tautan yang sama (bukan tautan
  baru). Tiket tanpa email tidak bisa memakai jalur email itu.
- Kalau nanti TransCXP berubah pikiran dan ingin email tetap dikirim
  TransSurvey, jangan pakai endpoint ini untuk tiket tersebut.
- Masa berlaku mengikuti pengaturan CSAT workspace (mis. 7 hari). Kalau
  workspace disetel tanpa batas, `expires_at` bernilai `null`.

---

## 8. Direct link SSO ke halaman tertentu

Selain `result_url` di atas, `/cxp/launch` juga menerima `?redirect=<nama route>`.
Nama yang diizinkan dibatasi di `config/cxp.php` → `cxp.sso_redirect_allowlist`:

| `redirect` | Parameter | Halaman tujuan |
| --- | --- | --- |
| `dashboard` | — | Dashboard TransSurvey |
| `csat.send.index` | — | Kirim CSAT |
| `csat.templates.index` | — | Daftar template CSAT |
| `csat.settings.edit` | — | **Pengaturan CSAT / config auto send** |
| `responses.index` | — | Daftar jawaban |
| `responses.show` | `response` | Detail hasil survey |

Contoh direct link ke pengaturan auto send:

```text
http://10.0.24.118/cxp/launch?token=<JWT>&redirect=csat.settings.edit
```

Nama route di luar daftar diabaikan dan kembali ke alur normal. Untuk
`responses.show`, `response` wajib berupa angka dan harus berada di workspace
yang sama dengan `project.code` pada token/kode. Akun SSO dibuat dengan role
`operation`, sehingga bisa membuka halaman CSAT tanpa login manual.

---

## 9. Checklist uji

1. Panggil endpoint dengan `ticket` + `customer.email` yang valid.
2. Pastikan balasan `201` dan ada `url` serta `message.text` (plain text, variabel sudah terisi).
3. Buka `url` di browser: halaman CSAT harus tampil.
4. Panggil ulang dengan tiket yang sama: `200`, `created: false`, `url` sama, `message` tetap ada.
5. Pastikan tidak ada email baru yang terkirim (tidak ada baris
   `email_deliveries` baru).
6. Isi CSAT, lalu panggil lagi: harus `200`, `status: completed`, `url: null`,
   dan `result_url` bisa dibuka sampai ke halaman hasil.
7. Ulangi langkah 1–2 dengan customer **tanpa email**, hanya `wa` (atau hanya
   `name`): harus tetap `201` dan `url` bisa dibuka.
8. Kirim tiket tanpa email, tanpa WA, dan tanpa nama: harus `422
   invalid_claim`.
9. Kirim tiket livechat (`"channel":"Livechat"`, lihat 6c): harus `201` dan
   `channel: easychat`. Ulangi dengan `"source":"Livechat"` menggantikan
   `"channel"`: hasilnya sama.

---

## Riwayat perubahan

Semua perubahan di bawah **kompatibel dengan integrasi yang sudah berjalan**:
tidak ada field yang diganti nama, dihapus, atau berubah arti.

| Tanggal | Perubahan |
| --- | --- |
| 15 Des 2026 | Kanal **EasyChat (livechat)**: tiket `Livechat`/`EasyChat` dicatat sebagai `easychat`. Balasan `available` mendapat field baru `channel`. |
| 16 Des 2026 | `ticket.source` diterima sebagai cadangan bila `ticket.channel` kosong (`ticket.channel` tetap diprioritaskan). Balasan `completed` juga mendapat field `channel`. Dokumentasi `message.html` dilengkapi. |
