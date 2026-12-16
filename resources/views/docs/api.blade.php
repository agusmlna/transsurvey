@php
    $base = rtrim(url('/'), '/');
    $loggedIn = auth()->check();
    $logo = 'images/logo-transsurvey.png';
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Dokumentasi API · TransSurvey</title>
    <meta name="description" content="Panduan lengkap API TransSurvey untuk integrasi TransCXP: autentikasi, endpoint, contoh request/response, dan kode error.">
    <link rel="icon" href="{{ asset('favicon.svg') }}">
    <link rel="stylesheet" href="{{ asset('assets/api-docs.css') }}?v={{ filemtime(public_path('assets/api-docs.css')) }}">
    <script defer src="{{ asset('assets/api-docs.js') }}?v={{ filemtime(public_path('assets/api-docs.js')) }}"></script>
</head>
<body class="api-docs">
<header class="ad-topbar">
    <button class="ad-btn ad-toc-toggle" type="button" aria-controls="ad-toc" aria-expanded="false">☰ <span class="ad-hide-sm">Daftar isi</span></button>
    <a class="ad-brand" href="{{ route('docs.api') }}" aria-label="TransSurvey — Dokumentasi API">
        <img src="{{ asset($logo) }}?v={{ filemtime(public_path($logo)) }}" alt="TransSurvey" width="720" height="151">
        <span class="ad-brand-tag">API Docs</span>
    </a>
    <span class="ad-topbar-spacer"></span>
    @if ($loggedIn)
        <a class="ad-btn primary" href="{{ route('dashboard') }}">← <span class="ad-hide-sm">Kembali ke</span>&nbsp;Dashboard</a>
    @else
        <a class="ad-btn primary" href="{{ route('login') }}">Masuk <span class="ad-hide-sm">ke TransSurvey</span></a>
    @endif
</header>

<div class="ad-shell">
    <nav class="ad-toc" id="ad-toc" aria-label="Daftar isi dokumentasi">
        <div class="ad-toc-group">
            <p class="ad-toc-title">Mulai</p>
            <a href="#ikhtisar">Ikhtisar</a>
            <a href="#mulai-cepat">Mulai cepat</a>
            <a href="#autentikasi">Autentikasi</a>
            <a href="#konvensi">Format &amp; aturan umum</a>
            <a href="#payload">Payload user, project &amp; tiket</a>
        </div>
        <div class="ad-toc-group">
            <p class="ad-toc-title">Endpoint</p>
            <a href="#csat-links"><span class="ad-method post">POST</span> CSAT link</a>
            <a href="#csat-config"><span class="ad-method get">GET</span> CSAT config</a>
            <a href="#launch-sessions"><span class="ad-method post">POST</span> Launch session</a>
            <a href="#dashboard-links"><span class="ad-method post">POST</span> Dashboard link</a>
            <a href="#cxp-launch"><span class="ad-method get">GET</span> Buka SSO (browser)</a>
        </div>
        <div class="ad-toc-group">
            <p class="ad-toc-title">Referensi</p>
            <a href="#kanal">Kanal tiket &amp; EasyChat</a>
            <a href="#error">Kode error</a>
            <a href="#batas">Rate limit</a>
            <a href="#server">Base URL &amp; konfigurasi server</a>
            <a href="#faq">Tanya jawab</a>
            <a href="#riwayat">Riwayat perubahan</a>
        </div>
    </nav>

    <main class="ad-main" id="konten">
        <div class="ad-content">

            {{-- ================= HERO ================= --}}
            <section class="ad-hero" aria-labelledby="judul">
                <p class="ad-hero-eyebrow">Dokumentasi API · v1</p>
                <h1 id="judul">API TransSurvey</h1>
                <p>Panduan untuk tim yang mengintegrasikan sistemnya dengan TransSurvey, terutama TransCXP: membuat tautan CSAT per tiket, membaca pengaturan CSAT project, dan membuka TransSurvey lewat login otomatis (SSO).</p>
                <div class="ad-hero-facts">
                    <span class="ad-fact">Base URL server ini: <code>{{ $base }}</code></span>
                    <span class="ad-fact">Format: <strong>JSON</strong></span>
                    <span class="ad-fact">Autentikasi: <strong>API key</strong></span>
                </div>
            </section>

            {{-- ================= IKHTISAR ================= --}}
            <section class="ad-section" id="ikhtisar">
                <h2>Ikhtisar</h2>
                <p class="ad-lead">Semua endpoint API dipanggil <strong>server-ke-server</strong> dari backend TransCXP. API key tidak boleh dipakai dari browser atau aplikasi mobile.</p>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Endpoint</th><th>Kegunaan</th><th>Dipanggil oleh</th></tr></thead>
                        <tbody>
                            <tr><td><span class="ad-method post">POST</span> <a href="#csat-links"><code>/api/cxp/csat-links</code></a></td><td>Ambil (atau buat sekali) tautan survei CSAT untuk satu tiket. Kalau sudah diisi, memberi tautan ke halaman hasil.</td><td>Backend TransCXP</td></tr>
                            <tr><td><span class="ad-method get">GET</span> <a href="#csat-config"><code>/api/cxp/csat-config</code></a></td><td>Baca pengaturan CSAT satu project (mode manual/otomatis, status, kanal).</td><td>Backend TransCXP</td></tr>
                            <tr><td><span class="ad-method post">POST</span> <a href="#launch-sessions"><code>/api/cxp/launch-sessions</code></a></td><td>Buat kode login sekali pakai untuk membuka TransSurvey (opsional membawa data tiket).</td><td>Backend TransCXP</td></tr>
                            <tr><td><span class="ad-method post">POST</span> <a href="#dashboard-links"><code>/api/cxp/dashboard-links</code></a></td><td>Buat tautan login sekali pakai ke dashboard, laporan, atau respons satu project.</td><td>Backend TransCXP</td></tr>
                            <tr><td><span class="ad-method get">GET</span> <a href="#cxp-launch"><code>/cxp/launch</code></a></td><td>Halaman tujuan browser: memverifikasi kode, login otomatis, lalu mengarahkan ke halaman tujuan.</td><td>Browser user</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="ad-note info"><span class="ad-note-icon">i</span><div><p>Halaman ini hanya dokumentasi. Membuka halaman ini tidak memanggil API apa pun, dan halaman ini tidak memuat API key atau rahasia lain.</p></div></div>
            </section>

            {{-- ================= MULAI CEPAT ================= --}}
            <section class="ad-section" id="mulai-cepat">
                <h2>Mulai cepat</h2>
                <div class="ad-grid">
                    <div class="ad-step"><span class="ad-step-num">1</span><strong>Minta API key</strong><p>API key diberikan pengelola server TransSurvey lewat kanal internal yang aman. Simpan di konfigurasi backend, jangan di kode atau repository.</p></div>
                    <div class="ad-step"><span class="ad-step-num">2</span><strong>Pastikan project terdaftar</strong><p><code>project.code</code> harus sama dengan kode workspace di TransSurvey (id project TransCXP, mis. <code>6</code>). Endpoint CSAT tidak membuat workspace baru.</p></div>
                    <div class="ad-step"><span class="ad-step-num">3</span><strong>Panggil endpoint</strong><p>Kirim JSON dengan header <code>Authorization: Bearer</code>. Cek <code>status</code> balasan, lalu pakai <code>url</code> atau <code>message.text</code>.</p></div>
                </div>
                <div class="ad-code">
                    <div class="ad-code-head"><span class="ad-code-label">Contoh pertama: tautan CSAT untuk satu tiket</span><button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button></div>
<pre data-lang="sh"># Simpan di environment server, bukan di kode.
export TRANSSURVEY_URL="{{ $base }}"
export TRANSSURVEY_API_KEY="isi-dari-pengelola-server"

curl -sS -X POST "$TRANSSURVEY_URL/api/cxp/csat-links" \
  -H "Authorization: Bearer $TRANSSURVEY_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "user":    {"id": "5", "name": "Agent A", "email": "agent@email.com"},
    "project": {"code": "6", "name": "DIPOOPL"},
    "ticket":  {
      "id_ticket": "075750",
      "status": "Close",
      "channel": "WhatsApp",
      "customer": {"name": "Customer A", "email": "customerA@email.com", "wa": "081234567890"}
    }
  }'</pre>
                </div>
            </section>

            {{-- ================= AUTENTIKASI ================= --}}
            <section class="ad-section" id="autentikasi">
                <h2>Autentikasi</h2>
                <p>Keempat endpoint API memakai <strong>satu API key yang sama</strong>. Kirim di salah satu header berikut:</p>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Header</th><th>Contoh</th><th>Catatan</th></tr></thead>
                        <tbody>
                            <tr><td><code>Authorization</code></td><td><code>Bearer &lt;api-key&gt;</code></td><td>Disarankan. Dibaca lebih dulu.</td></tr>
                            <tr><td><code>X-CXP-Key</code></td><td><code>&lt;api-key&gt;</code></td><td>Hanya dibaca bila header <code>Authorization: Bearer</code> tidak dikirim.</td></tr>
                        </tbody>
                    </table>
                </div>
                <ul>
                    <li>Key yang salah atau tidak dikirim dibalas <span class="ad-status s4">401</span>.</li>
                    <li>Kalau server belum diberi API key, semua endpoint membalas <span class="ad-status s5">500</span> dengan pesan <em>“Konfigurasi API peluncuran belum lengkap.”</em> Hubungi pengelola server.</li>
                    <li>Kalau mengirim Bearer yang salah, header <code>X-CXP-Key</code> tidak lagi diperiksa. Kirim salah satu saja.</li>
                </ul>
                <div class="ad-note warn"><span class="ad-note-icon">!</span><div><p><strong>Jaga API key.</strong> Jangan menaruhnya di frontend, URL, log, tiket, atau chat. Kalau bocor, minta pengelola server menggantinya.</p></div></div>
            </section>

            {{-- ================= KONVENSI ================= --}}
            <section class="ad-section" id="konvensi">
                <h2>Format &amp; aturan umum</h2>
                <h3>Header request</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Header</th><th>Nilai</th></tr></thead>
                        <tbody>
                            <tr><td><code>Content-Type</code></td><td><code>application/json</code> (untuk POST)</td></tr>
                            <tr><td><code>Accept</code></td><td><code>application/json</code>, supaya error juga dibalas JSON</td></tr>
                            <tr><td><code>Authorization</code></td><td><code>Bearer &lt;api-key&gt;</code></td></tr>
                        </tbody>
                    </table>
                </div>
                <h3>Bentuk error</h3>
                <p>Error dibalas JSON berisi pesan untuk manusia (bahasa Indonesia) dan <code>reason</code> untuk program. Gunakan <code>reason</code> untuk logika, jangan teks <code>message</code>.</p>
                <div class="ad-code">
                    <div class="ad-code-head"><span class="ad-code-label">Contoh error</span><button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button></div>
<pre data-lang="json">@verbatim{
  "message": "Project TransCXP belum terdaftar di TransSurvey.",
  "reason": "workspace_not_found"
}@endverbatim</pre>
                </div>
                <div class="ad-note info"><span class="ad-note-icon">i</span><div><p>Pengecualian: pada <code>/api/cxp/launch-sessions</code>, error <span class="ad-status s4">401</span> hanya berisi <code>message</code> (tanpa <code>reason</code>). Error <span class="ad-status s5">500</span> “belum dikonfigurasi” juga tanpa <code>reason</code>, kecuali di <code>/api/cxp/dashboard-links</code> (<code>api_not_configured</code>). Cek kode HTTP-nya.</p></div></div>
                <h3>Aturan lain</h3>
                <ul>
                    <li>Balasan sukses dan error API CSAT memakai <code>Cache-Control: no-store</code>. Jangan menyimpan (cache) tautan dari balasan.</li>
                    <li><strong>Abaikan field yang tidak dikenal.</strong> TransSurvey bisa menambah field baru di balasan tanpa mengubah atau menghapus field yang sudah ada.</li>
                    <li>Semua waktu memakai format ISO-8601 dengan zona waktu, mis. <code>2026-11-19T11:26:51+07:00</code>.</li>
                    <li>Tautan <code>url</code> dan <code>result_url</code> bersifat rahasia per customer/operator. Jangan menulisnya ke log.</li>
                </ul>
            </section>

            {{-- ================= PAYLOAD ================= --}}
            <section class="ad-section" id="payload">
                <h2>Payload user, project &amp; tiket</h2>
                <p>Endpoint <code>csat-links</code>, <code>launch-sessions</code>, dan <code>dashboard-links</code> memakai bentuk payload yang sama. Field yang tidak dipakai suatu endpoint diabaikan.</p>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Field</th><th>Wajib</th><th>Keterangan</th></tr></thead>
                        <tbody>
                            <tr><td><code>user.id</code><span class="ad-type">string · maks 191</span></td><td><span class="ad-req">Wajib</span></td><td>ID user TransCXP. Dipakai mencocokkan akun SSO dan audit log.</td></tr>
                            <tr><td><code>user.email</code><span class="ad-type">string · maks 255</span></td><td><span class="ad-req">Wajib</span></td><td>Email valid. Disimpan huruf kecil.</td></tr>
                            <tr><td><code>user.name</code><span class="ad-type">string · maks 255</span></td><td><span class="ad-opt">Opsional</span></td><td>Kosong = memakai email.</td></tr>
                            <tr><td><code>project.code</code><span class="ad-type">string · maks 100</span></td><td><span class="ad-req">Wajib</span></td><td>Kode project = kode workspace TransSurvey (id project TransCXP). Tidak peka huruf besar/kecil.</td></tr>
                            <tr><td><code>project.name</code><span class="ad-type">string · maks 255</span></td><td><span class="ad-opt">Opsional</span></td><td>Nama project untuk tampilan.</td></tr>
                            <tr><td><code>ticket.id_ticket</code><span class="ad-type">string · maks 100</span></td><td><span class="ad-opt">Lihat aturan</span></td><td><strong>Nomor tiket</strong> yang tampil di TransCXP (mis. <code>001206</code>). Diprioritaskan. Alias: <code>ticket.ticket_number</code>, <code>ticket.number</code>, lalu <code>ticket.id</code>.</td></tr>
                            <tr><td><code>ticket.status</code><span class="ad-type">string · maks 100</span></td><td><span class="ad-opt">Opsional</span></td><td>Status tiket, mis. <code>Close</code>.</td></tr>
                            <tr><td><code>ticket.channel</code><span class="ad-type">string · maks 100</span></td><td><span class="ad-opt">Opsional</span></td><td>Isi dengan kolom <code>source</code> tiket TransCXP apa adanya, mis. <code>WhatsApp</code>, <code>Email</code>, <code>Livechat</code>. Lihat <a href="#kanal">Kanal tiket</a>.</td></tr>
                            <tr><td><code>ticket.source</code><span class="ad-type">string · maks 100</span></td><td><span class="ad-opt">Opsional</span></td><td>Cadangan untuk <code>ticket.channel</code> dengan nama kolom asli TransCXP. Hanya dibaca bila <code>ticket.channel</code> kosong; nilai tidak valid diabaikan.</td></tr>
                            <tr><td><code>ticket.agent.id</code> / <code>.name</code> / <code>.email</code></td><td><span class="ad-opt">Opsional</span></td><td>Agent penangani tiket; tampil di halaman hasil. Alias: <code>ticket.agent_id</code>, <code>ticket.agent_name</code>, <code>ticket.agent_email</code>. Email harus valid bila diisi.</td></tr>
                            <tr><td><code>ticket.customer.email</code><span class="ad-type">string · maks 255</span></td><td><span class="ad-opt">Lihat aturan</span></td><td>Email customer, menjadi identitas client.</td></tr>
                            <tr><td><code>ticket.customer.wa</code><span class="ad-type">string · maks 30</span></td><td><span class="ad-opt">Lihat aturan</span></td><td>Nomor WhatsApp. Alias: <code>whatsapp</code>, <code>phone</code>, <code>mobile_phone</code>, <code>phone_no</code>. Dinormalkan ke format <code>62…</code>.</td></tr>
                            <tr><td><code>ticket.customer.name</code><span class="ad-type">string · maks 255</span></td><td><span class="ad-opt">Opsional</span></td><td>Nama customer.</td></tr>
                            <tr><td><code>ticket.customer.id</code><span class="ad-type">string · maks 191</span></td><td><span class="ad-opt">Opsional</span></td><td>ID customer TransCXP.</td></tr>
                        </tbody>
                    </table>
                </div>
                <h3>Aturan</h3>
                <ul>
                    <li>Semua nilai harus teks/angka biasa (bukan objek/array), tanpa karakter kontrol, dan tidak melebihi batas panjang. Pelanggaran dibalas <span class="ad-status s4">422</span> <code>invalid_claim</code>.</li>
                    <li><strong>Kirim nomor tiket, bukan id internal database.</strong> Id internal (mis. <code>1377617</code>) dicoba diterjemahkan ke nomor tiket bila server terhubung ke API TransCXP, tetapi <code>id_ticket</code> tetap cara paling aman agar satu tiket tidak mendapat dua undangan.</li>
                    <li><code>ticket</code> boleh berupa objek atau array berisi <strong>tepat satu</strong> objek. Lebih dari satu tiket dibalas <code>ambiguous_ticket</code>.</li>
                    <li><code>customer</code> boleh di dalam <code>ticket</code> (disarankan) atau di level atas. Bila keduanya dikirim, <code>customer</code> level atas yang dipakai.</li>
                    <li>Kalau data customer dikirim, nomor tiket juga wajib ada.</li>
                </ul>
                <h3>Normalisasi nomor WhatsApp</h3>
                <p>Semua karakter selain angka dibuang. Awalan <code>0</code> diganti <code>62</code>, awalan <code>8</code> diberi <code>62</code>. Hasil harus 8–15 digit; selain itu ditolak <span class="ad-status s4">422</span>. Contoh: <code>0812-3456-7890</code> → <code>6281234567890</code>.</p>
            </section>

            <hr class="ad-divider">

            {{-- ================= CSAT LINKS ================= --}}
            <section class="ad-section ad-endpoint" id="csat-links">
                <div class="ad-endpoint-head">
                    <h2>Ambil tautan CSAT untuk satu tiket</h2>
                    <div class="ad-route"><span class="ad-method post">POST</span><code>/api/cxp/csat-links</code><button class="ad-copy" type="button" data-copy-text="{{ $base }}/api/cxp/csat-links"><span>Salin URL</span></button></div>
                    <div class="ad-meta"><span class="ad-pill">Auth <b>API key</b></span><span class="ad-pill">Rate limit <b>60/menit per IP</b></span><span class="ad-pill">Mengirim email? <b>Tidak</b></span></div>
                </div>
                <p>TransCXP meminta tautan survei CSAT untuk satu tiket, lalu <strong>mengirimkannya sendiri</strong> ke customer (chat, WhatsApp, email, dsb). TransSurvey tidak mengirim pesan lewat endpoint ini. Untuk email berformat HTML, gunakan <code>message.subject</code> dan <code>message.html</code>; gunakan <code>message.text</code> sebagai versi teks biasa. <code>requested_at</code> adalah waktu link diminta, bukan konfirmasi pesan terkirim. Kalau customer sudah mengisi survei, balasan berisi tautan ke halaman hasil.</p>
                <div class="ad-flow" aria-label="Alur">
                    <div class="ad-flow-step"><small>1 · TransCXP</small>Agent menekan tombol CSAT pada tiket</div>
                    <div class="ad-flow-arrow">→</div>
                    <div class="ad-flow-step"><small>2 · API</small><code>POST /api/cxp/csat-links</code></div>
                    <div class="ad-flow-arrow">→</div>
                    <div class="ad-flow-step"><small>3a · available</small>Kirim <code>message.subject</code> + <code>message.html</code> (atau <code>message.text</code>) ke customer</div>
                    <div class="ad-flow-step"><small>3b · completed</small>Buka <code>result_url</code> untuk melihat hasil</div>
                </div>

                <h3>Body request</h3>
                <p>Bentuk payload sama dengan <a href="#payload">payload bersama</a>. Wajib: <code>user</code>, <code>project.code</code>, nomor tiket, dan <strong>minimal salah satu</strong> dari <code>customer.email</code>, nomor WA, atau <code>customer.name</code>. Email customer <strong>tidak wajib</strong> untuk endpoint ini.</p>
                <div class="ad-code">
                    <div class="ad-code-head">
                        <div class="ad-tabs" role="tablist" aria-label="Contoh request CSAT link">
                            <button class="ad-tab" type="button" role="tab" id="cl-t1" aria-controls="cl-p1" aria-selected="true">Lengkap</button>
                            <button class="ad-tab" type="button" role="tab" id="cl-t2" aria-controls="cl-p2" aria-selected="false" tabindex="-1">Tanpa email (WA)</button>
                            <button class="ad-tab" type="button" role="tab" id="cl-t3" aria-controls="cl-p3" aria-selected="false" tabindex="-1">Livechat / EasyChat</button>
                        </div>
                        <button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button>
                    </div>
                    <div role="tabpanel" id="cl-p1" aria-labelledby="cl-t1">
<pre data-lang="json">@verbatim{
  "user":    { "id": "5", "name": "Agent A", "email": "agent@email.com" },
  "project": { "code": "6", "name": "DIPOOPL" },
  "ticket": {
    "id_ticket": "075750",
    "status": "Close",
    "channel": "WhatsApp",
    "agent": { "id": "A-42", "name": "Rina", "email": "rina@email.com" },
    "customer": {
      "id": "10",
      "name": "Customer A",
      "email": "customerA@email.com",
      "wa": "081234567890"
    }
  }
}@endverbatim</pre>
                    </div>
                    <div role="tabpanel" id="cl-p2" aria-labelledby="cl-t2" hidden>
<pre data-lang="json">@verbatim{
  "user":    { "id": "5", "name": "Agent A", "email": "agent@email.com" },
  "project": { "code": "6", "name": "DIPOOPL" },
  "ticket": {
    "id_ticket": "075751",
    "status": "Close",
    "channel": "WhatsApp",
    "customer": { "name": "Customer B", "wa": "0812-3456-7890" }
  }
}@endverbatim</pre>
                    </div>
                    <div role="tabpanel" id="cl-p3" aria-labelledby="cl-t3" hidden>
<pre data-lang="json">@verbatim{
  "user":    { "id": "5", "name": "Agent A", "email": "agent@email.com" },
  "project": { "code": "1", "name": "Project 1" },
  "ticket": {
    "id_ticket": "773355",
    "status": "Close",
    "channel": "Livechat",
    "customer": { "name": "Customer Livechat" }
  }
}@endverbatim</pre>
                    </div>
                </div>

                <h3>Balasan</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Kode</th><th>Arti</th></tr></thead>
                        <tbody>
                            <tr><td><span class="ad-status s2">201</span></td><td>Tautan baru dibuat (<code>status: available</code>, <code>created: true</code>).</td></tr>
                            <tr><td><span class="ad-status s2">200</span></td><td>Tiket sudah punya tautan (<code>created: false</code>), atau survei sudah diisi (<code>status: completed</code>).</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="ad-code">
                    <div class="ad-code-head">
                        <div class="ad-tabs" role="tablist" aria-label="Contoh balasan CSAT link">
                            <button class="ad-tab" type="button" role="tab" id="cr-t1" aria-controls="cr-p1" aria-selected="true">available</button>
                            <button class="ad-tab" type="button" role="tab" id="cr-t2" aria-controls="cr-p2" aria-selected="false" tabindex="-1">completed</button>
                        </div>
                        <button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button>
                    </div>
                    <div role="tabpanel" id="cr-p1" aria-labelledby="cr-t1">
<pre data-lang="json">@verbatim{
  "project": "6",
  "ticket_id": "075750",
  "survey_id": 2,
  "status": "available",
  "url": "http://10.0.24.118/s/9f2c…",
  "result_url": null,
  "expires_at": "2026-11-19T11:26:51+07:00",
  "created": true,
  "channel": "whatsapp",
  "message": {
    "type": "chat",
    "subject": "Survei Kepuasan – Tiket 075750 / Satisfaction Survey – Ticket 075750",
    "text": "Dear Customer A,\n\nThank you for contacting us…\nSurvey link: http://10.0.24.118/s/9f2c…",
    "html": "&lt;p&gt;Dear Customer A,&lt;/p&gt;…",
    "customer_name": "Customer A",
    "ticket_id": "075750",
    "survey_url": "http://10.0.24.118/s/9f2c…"
  }
}@endverbatim</pre>
                    </div>
                    <div role="tabpanel" id="cr-p2" aria-labelledby="cr-t2" hidden>
<pre data-lang="json">@verbatim{
  "project": "6",
  "ticket_id": "075750",
  "survey_id": 2,
  "status": "completed",
  "url": null,
  "result_url": "http://10.0.24.118/cxp/launch?code=84dc…&amp;redirect=responses.show&amp;response=42",
  "expires_in": 120,
  "created": false,
  "channel": "whatsapp"
}@endverbatim</pre>
                    </div>
                </div>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Field</th><th>Arti</th></tr></thead>
                        <tbody>
                            <tr><td><code>status</code></td><td><code>available</code> = form siap dikirim ke customer. <code>completed</code> = sudah diisi; pakai <code>result_url</code>.</td></tr>
                            <tr><td><code>url</code></td><td>Tautan form survei untuk customer. <code>null</code> bila <code>completed</code>.</td></tr>
                            <tr><td><code>result_url</code></td><td>Tautan login sekali pakai ke halaman hasil survei. Hanya ada bila <code>completed</code>; kedaluwarsa setelah <code>expires_in</code> detik (default 120). Buka di browser operator.</td></tr>
                            <tr><td><code>expires_at</code></td><td>Masa berlaku tautan form (hanya saat <code>available</code>). <code>null</code> = tanpa batas, sesuai pengaturan workspace.</td></tr>
                            <tr><td><code>created</code></td><td><code>true</code> bila undangan baru dibuat; <code>false</code> bila memakai yang sudah ada.</td></tr>
                            <tr><td><code>channel</code></td><td>Kanal yang dicatat TransSurvey: <code>whatsapp</code>, <code>email</code>, atau <code>easychat</code>. Hanya informasi.</td></tr>
                            <tr><td><code>message</code></td><td>Hanya saat <code>available</code>. Wording CSAT yang sudah dirender dari template CSAT default workspace: <code>text</code> (teks biasa, siap ditempel di chat), <code>html</code>, <code>subject</code>, <code>customer_name</code>, <code>ticket_id</code>, <code>survey_url</code>. <code>type</code> selalu <code>chat</code>.</td></tr>
                        </tbody>
                    </table>
                </div>
                <h3>Wording <code>message.text</code></h3>
                <ul>
                    <li>Kanal WhatsApp → wording template WhatsApp yang dipilih di template CSAT, dengan parameter sudah terisi.</li>
                    <li>Kanal lain (Email, Instagram, Facebook, <strong>Livechat/EasyChat</strong>, dsb.) → wording template email versi teks biasa.</li>
                    <li>Bila wording WhatsApp belum tersedia, otomatis memakai wording email agar <code>message.text</code> tetap terisi.</li>
                </ul>
                <h3>Aturan tautan</h3>
                <ul>
                    <li><strong>Satu tiket + satu project = satu undangan.</strong> Panggilan ulang tidak membuat tautan baru dan aman diulang (idempotent).</li>
                    <li>Bila tautan lama sudah kedaluwarsa, tautan diganti token baru: <code>url</code> berubah walaupun <code>created</code> tetap <code>false</code>. Tautan lama tidak berlaku lagi.</li>
                    <li>Endpoint ini tidak mengirim email, tidak mengirim WhatsApp, dan tidak memengaruhi autosend.</li>
                </ul>
                <h3>Error</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Kode</th><th><code>reason</code></th><th>Kapan terjadi</th></tr></thead>
                        <tbody>
                            <tr><td><span class="ad-status s4">401</span></td><td><code>bad_api_key</code></td><td>API key salah atau tidak dikirim.</td></tr>
                            <tr><td><span class="ad-status s4">403</span></td><td><code>csat_disabled</code></td><td>CSAT dimatikan untuk project ini (di Pengaturan CSAT atau oleh pengelola server).</td></tr>
                            <tr><td><span class="ad-status s4">404</span></td><td><code>workspace_not_found</code></td><td><code>project.code</code> belum terdaftar. Endpoint ini tidak membuat workspace baru.</td></tr>
                            <tr><td><span class="ad-status s4">409</span></td><td><code>template_not_ready</code></td><td>Project belum punya template CSAT aktif sebagai default.</td></tr>
                            <tr><td><span class="ad-status s4">409</span></td><td><code>result_not_ready</code></td><td>Survei sudah diisi, tetapi data hasil belum tersedia. Coba lagi sebentar.</td></tr>
                            <tr><td><span class="ad-status s4">422</span></td><td><code>invalid_claim</code></td><td>Data tidak lengkap/tidak valid: user, project, nomor tiket, identitas customer, email, atau nomor WA.</td></tr>
                            <tr><td><span class="ad-status s4">422</span></td><td><code>ambiguous_ticket</code></td><td><code>ticket</code> berisi lebih dari satu tiket.</td></tr>
                            <tr><td><span class="ad-status s4">429</span></td><td>—</td><td>Terlalu banyak permintaan. Lihat <a href="#batas">Rate limit</a>.</td></tr>
                            <tr><td><span class="ad-status s5">500</span></td><td>—</td><td>API key belum dikonfigurasi di server.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- ================= CSAT CONFIG ================= --}}
            <section class="ad-section ad-endpoint" id="csat-config">
                <div class="ad-endpoint-head">
                    <h2>Baca pengaturan CSAT project</h2>
                    <div class="ad-route"><span class="ad-method get">GET</span><code>/api/cxp/csat-config?project=&lt;kode&gt;</code><button class="ad-copy" type="button" data-copy-text="{{ $base }}/api/cxp/csat-config?project="><span>Salin URL</span></button></div>
                    <div class="ad-meta"><span class="ad-pill">Auth <b>API key</b></span><span class="ad-pill">Rate limit <b>60/menit per IP</b> (bersama CSAT link)</span><span class="ad-pill">Baca saja</span></div>
                </div>
                <p>Membaca pengaturan CSAT satu project agar TransCXP tahu apakah tombol kirim manual boleh ditampilkan, status tiket apa yang memicu autosend, dan kanal apa yang dipakai.</p>
                <h3>Parameter</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Parameter</th><th>Wajib</th><th>Keterangan</th></tr></thead>
                        <tbody>
                            <tr><td><code>project</code> <span class="ad-type">query</span></td><td><span class="ad-req">Wajib</span></td><td>Kode project (sama dengan <code>project.code</code>). Alias: <code>project_code</code>. Tidak peka huruf besar/kecil.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="ad-code">
                    <div class="ad-code-head"><span class="ad-code-label">Request</span><button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button></div>
<pre data-lang="sh">@verbatim# Pakai variabel dari contoh "Mulai cepat".
curl -sS "$TRANSSURVEY_URL/api/cxp/csat-config?project=5" \
  -H "Authorization: Bearer $TRANSSURVEY_API_KEY" \
  -H "Accept: application/json"@endverbatim</pre>
                </div>
                <div class="ad-code">
                    <div class="ad-code-head"><span class="ad-code-label">Balasan 200</span><button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button></div>
<pre data-lang="json">@verbatim{
  "project": "5",
  "workspace_name": "Brand A",
  "send_mode": "both",
  "manual_enabled": true,
  "autosend_enabled": true,
  "auto_statuses": ["Close"],
  "auto_channels": ["email", "whatsapp"]
}@endverbatim</pre>
                </div>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Field</th><th>Arti</th></tr></thead>
                        <tbody>
                            <tr><td><code>send_mode</code></td><td><code>manual</code>, <code>auto</code>, atau <code>both</code>. Default <code>manual</code>.</td></tr>
                            <tr><td><code>manual_enabled</code></td><td><code>true</code> bila <code>send_mode</code> = <code>manual</code> atau <code>both</code>. Pakai untuk menampilkan tombol CSAT manual.</td></tr>
                            <tr><td><code>autosend_enabled</code></td><td>Izin autosend di level project. Autosend tetap butuh saklar server aktif.</td></tr>
                            <tr><td><code>auto_statuses</code></td><td>Status tiket yang memicu autosend, mis. <code>["Close"]</code>. Dicocokkan persis dengan status TransCXP.</td></tr>
                            <tr><td><code>auto_channels</code></td><td>Subset dari <code>["email","whatsapp"]</code>. Project email-only selalu <code>["email"]</code>.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="ad-note warn"><span class="ad-note-icon">!</span><div><p>Balasan ini <strong>tidak</strong> memuat status aktif/nonaktif CSAT. Project yang CSAT-nya dimatikan tetap bisa menampilkan <code>manual_enabled: true</code>, tetapi <code>POST /api/cxp/csat-links</code> akan dibalas <span class="ad-status s4">403</span> <code>csat_disabled</code>. Tangani error itu di sisi TransCXP.</p></div></div>
                <h3>Error</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Kode</th><th><code>reason</code></th><th>Kapan terjadi</th></tr></thead>
                        <tbody>
                            <tr><td><span class="ad-status s4">401</span></td><td><code>bad_api_key</code></td><td>API key salah atau tidak dikirim.</td></tr>
                            <tr><td><span class="ad-status s4">404</span></td><td><code>workspace_not_found</code></td><td>Kode project belum terdaftar.</td></tr>
                            <tr><td><span class="ad-status s4">422</span></td><td><code>missing_project</code></td><td>Parameter <code>project</code> tidak dikirim atau kosong.</td></tr>
                            <tr><td><span class="ad-status s4">429</span></td><td>—</td><td>Terlalu banyak permintaan.</td></tr>
                            <tr><td><span class="ad-status s5">500</span></td><td>—</td><td>API key belum dikonfigurasi di server.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- ================= LAUNCH SESSIONS ================= --}}
            <section class="ad-section ad-endpoint" id="launch-sessions">
                <div class="ad-endpoint-head">
                    <h2>Buat sesi login (launch session)</h2>
                    <div class="ad-route"><span class="ad-method post">POST</span><code>/api/cxp/launch-sessions</code><button class="ad-copy" type="button" data-copy-text="{{ $base }}/api/cxp/launch-sessions"><span>Salin URL</span></button></div>
                    <div class="ad-meta"><span class="ad-pill">Auth <b>API key</b></span><span class="ad-pill">Rate limit <b>60/menit per IP</b></span><span class="ad-pill">Kode berlaku <b>120 detik, sekali pakai</b></span></div>
                </div>
                <p>Login otomatis tanpa JWT. Backend TransCXP mengirim data user dan project (opsional satu tiket + customer), TransSurvey membalas <code>url</code> berisi kode sekali pakai. Arahkan browser operator ke <code>url</code> tersebut.</p>
                <div class="ad-flow" aria-label="Alur launch session">
                    <div class="ad-flow-step"><small>1 · Backend</small><code>POST /api/cxp/launch-sessions</code></div>
                    <div class="ad-flow-arrow">→</div>
                    <div class="ad-flow-step"><small>2 · Balasan</small><code>url</code> + <code>code</code></div>
                    <div class="ad-flow-arrow">→</div>
                    <div class="ad-flow-step"><small>3 · Browser</small>Buka <code>url</code> → login otomatis</div>
                </div>
                <h3>Body request</h3>
                <p>Memakai <a href="#payload">payload bersama</a>. Tanpa tiket = login saja, diarahkan ke dashboard. Dengan tiket, <strong><code>customer.email</code> wajib</strong>, dan operator diarahkan ke halaman Kirim CSAT dengan data tiket terisi.</p>
                <div class="ad-code">
                    <div class="ad-code-head">
                        <div class="ad-tabs" role="tablist" aria-label="Contoh request launch session">
                            <button class="ad-tab" type="button" role="tab" id="ls-t1" aria-controls="ls-p1" aria-selected="true">Login saja</button>
                            <button class="ad-tab" type="button" role="tab" id="ls-t2" aria-controls="ls-p2" aria-selected="false" tabindex="-1">Dengan tiket</button>
                        </div>
                        <button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button>
                    </div>
                    <div role="tabpanel" id="ls-p1" aria-labelledby="ls-t1">
<pre data-lang="json">@verbatim{
  "user":    { "id": "cx-user-1", "name": "Operator CXP", "email": "operator@cxp.test" },
  "project": { "code": "6", "name": "DIPOOPL" }
}@endverbatim</pre>
                    </div>
                    <div role="tabpanel" id="ls-p2" aria-labelledby="ls-t2" hidden>
<pre data-lang="json">@verbatim{
  "user":    { "id": "cx-user-1", "name": "Operator CXP", "email": "operator@cxp.test" },
  "project": { "code": "6", "name": "DIPOOPL" },
  "ticket": {
    "id_ticket": "075750",
    "status": "Close",
    "channel": "Email",
    "customer": { "id": "CUST-9", "name": "Sari", "email": "sari@example.test", "wa": "0812-3456-7890" }
  }
}@endverbatim</pre>
                    </div>
                </div>
                <div class="ad-code">
                    <div class="ad-code-head"><span class="ad-code-label">Balasan 201</span><button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button></div>
<pre data-lang="json">@verbatim{
  "code": "84dcf119…e19e",
  "url": "http://10.0.24.118/cxp/launch?code=84dcf119…e19e",
  "expires_in": 120
}@endverbatim</pre>
                </div>
                <div class="ad-note info"><span class="ad-note-icon">i</span><div><p>Endpoint ini hanya memvalidasi data. Akun dan workspace baru dibuat saat <code>url</code> dibuka. Karena itu error seperti bentrok email baru muncul di browser, lihat <a href="#cxp-launch">Buka SSO</a>.</p></div></div>
                <h3>Error</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Kode</th><th><code>reason</code></th><th>Kapan terjadi</th></tr></thead>
                        <tbody>
                            <tr><td><span class="ad-status s4">401</span></td><td>— <span class="ad-opt">(hanya <code>message</code>)</span></td><td>API key salah atau tidak dikirim.</td></tr>
                            <tr><td><span class="ad-status s4">422</span></td><td><code>invalid_claim</code></td><td>User/project tidak lengkap, email tidak valid, tiket tanpa <code>customer.email</code>, customer tanpa tiket, nomor WA tidak valid.</td></tr>
                            <tr><td><span class="ad-status s4">422</span></td><td><code>ambiguous_ticket</code></td><td>Lebih dari satu tiket.</td></tr>
                            <tr><td><span class="ad-status s4">429</span></td><td>—</td><td>Terlalu banyak permintaan.</td></tr>
                            <tr><td><span class="ad-status s5">500</span></td><td>—</td><td>API key belum dikonfigurasi di server.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- ================= DASHBOARD LINKS ================= --}}
            <section class="ad-section ad-endpoint" id="dashboard-links">
                <div class="ad-endpoint-head">
                    <h2>Buat tautan ke dashboard project</h2>
                    <div class="ad-route"><span class="ad-method post">POST</span><code>/api/cxp/dashboard-links</code><button class="ad-copy" type="button" data-copy-text="{{ $base }}/api/cxp/dashboard-links"><span>Salin URL</span></button></div>
                    <div class="ad-meta"><span class="ad-pill">Auth <b>API key</b></span><span class="ad-pill">Rate limit <b>60/menit per IP</b></span><span class="ad-pill">Kode berlaku <b>120 detik, sekali pakai</b></span></div>
                </div>
                <p>Membuat tautan login sekali pakai yang langsung membuka dashboard, laporan, atau daftar respons satu project. Tidak memakai data tiket. Halaman tujuan dikunci di server, jadi parameter <code>redirect</code> yang ditambahkan ke URL diabaikan.</p>
                <h3>Body request</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Field</th><th>Wajib</th><th>Keterangan</th></tr></thead>
                        <tbody>
                            <tr><td><code>user.id</code>, <code>user.email</code></td><td><span class="ad-req">Wajib</span></td><td>Sama seperti <a href="#payload">payload bersama</a>. <code>user.name</code> opsional.</td></tr>
                            <tr><td><code>project.id</code><span class="ad-type">string/angka</span></td><td><span class="ad-req">Wajib</span></td><td>Id project TransCXP. Juga diterima: <code>project.code</code> (diprioritaskan), <code>project.id_project</code>, <code>"project": "23"</code>, atau <code>id_project</code> / <code>project_id</code> / <code>project_code</code> di level atas.</td></tr>
                            <tr><td><code>page</code></td><td><span class="ad-opt">Opsional</span></td><td>Halaman tujuan. Default <code>dashboard</code>.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Nilai <code>page</code></th><th>Halaman yang dibuka</th></tr></thead>
                        <tbody>
                            <tr><td><code>dashboard</code></td><td>Dashboard ringkasan kepuasan</td></tr>
                            <tr><td><code>reports</code></td><td>Laporan</td></tr>
                            <tr><td><code>responses</code></td><td>Daftar respons</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="ad-code">
                    <div class="ad-code-head"><span class="ad-code-label">Request</span><button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button></div>
<pre data-lang="json">@verbatim{
  "user":    { "id": "cx-user-1", "name": "Operator CXP", "email": "operator@cxp.test" },
  "project": { "id": 23, "name": "Brand A" },
  "page": "reports"
}@endverbatim</pre>
                </div>
                <div class="ad-code">
                    <div class="ad-code-head"><span class="ad-code-label">Balasan 201</span><button class="ad-copy" type="button" data-copy="pre"><span>Salin</span></button></div>
<pre data-lang="json">@verbatim{
  "code": "9f2c…",
  "url": "http://10.0.24.118/cxp/launch?code=9f2c…",
  "expires_in": 120,
  "page": "reports",
  "project": "23"
}@endverbatim</pre>
                </div>
                <p><code>project</code> di balasan ditulis huruf kecil. Workspace dibuat otomatis saat <code>url</code> dibuka bila belum ada.</p>
                <h3>Error</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Kode</th><th><code>reason</code></th><th>Kapan terjadi</th></tr></thead>
                        <tbody>
                            <tr><td><span class="ad-status s4">401</span></td><td><code>bad_api_key</code></td><td>API key salah atau tidak dikirim.</td></tr>
                            <tr><td><span class="ad-status s4">422</span></td><td><code>invalid_page</code></td><td><code>page</code> bukan <code>dashboard</code>, <code>reports</code>, atau <code>responses</code>. Diperiksa paling awal.</td></tr>
                            <tr><td><span class="ad-status s4">422</span></td><td><code>missing_project</code></td><td>Id project tidak dikirim.</td></tr>
                            <tr><td><span class="ad-status s4">422</span></td><td><code>invalid_claim</code></td><td>Data user tidak lengkap/tidak valid.</td></tr>
                            <tr><td><span class="ad-status s4">429</span></td><td>—</td><td>Terlalu banyak permintaan.</td></tr>
                            <tr><td><span class="ad-status s5">500</span></td><td><code>api_not_configured</code></td><td>API key belum dikonfigurasi di server.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- ================= CXP LAUNCH (BROWSER) ================= --}}
            <section class="ad-section ad-endpoint" id="cxp-launch">
                <div class="ad-endpoint-head">
                    <h2>Buka SSO di browser</h2>
                    <div class="ad-route"><span class="ad-method get">GET</span><code>/cxp/launch?code=&lt;kode&gt;</code></div>
                    <div class="ad-meta"><span class="ad-pill">Dibuka oleh <b>browser</b></span><span class="ad-pill">Rate limit <b>30/menit per IP</b></span><span class="ad-pill">Tanpa API key</span></div>
                </div>
                <p>Ini halaman, bukan API JSON. Browser operator membuka <code>url</code> dari <a href="#launch-sessions">launch session</a>, <a href="#dashboard-links">dashboard link</a>, atau <code>result_url</code> dari <a href="#csat-links">CSAT link</a>. TransSurvey memverifikasi kode, membuat/mencocokkan akun operator dan workspace, login, lalu mengarahkan ke halaman tujuan.</p>
                <h3>Parameter</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Parameter</th><th>Keterangan</th></tr></thead>
                        <tbody>
                            <tr><td><code>code</code></td><td>Kode sekali pakai (64 karakter heksadesimal) dari balasan API. Berlaku 120 detik dan hanya bisa dipakai sekali.</td></tr>
                            <tr><td><code>redirect</code></td><td>Opsional. Halaman tujuan, harus salah satu dari daftar di bawah. Diabaikan untuk tautan dashboard-links.</td></tr>
                            <tr><td><code>response</code></td><td>Wajib bila <code>redirect=responses.show</code>: id respons (angka).</td></tr>
                            <tr><td><code>token</code> / <code>sso</code></td><td>Alternatif lama: JWT SSO yang ditandatangani TransCXP. Alur berbasis <code>code</code> lebih disarankan.</td></tr>
                        </tbody>
                    </table>
                </div>
                <h3>Nilai <code>redirect</code> yang diizinkan</h3>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Nilai</th><th>Halaman</th></tr></thead>
                        <tbody>
                            <tr><td><code>dashboard</code></td><td>Dashboard</td></tr>
                            <tr><td><code>csat.send.index</code></td><td>Kirim CSAT manual</td></tr>
                            <tr><td><code>csat.templates.index</code></td><td>Template CSAT</td></tr>
                            <tr><td><code>csat.settings.edit</code></td><td>Pengaturan CSAT</td></tr>
                            <tr><td><code>responses.index</code></td><td>Daftar respons</td></tr>
                            <tr><td><code>reports.index</code></td><td>Laporan</td></tr>
                            <tr><td><code>responses.show</code></td><td>Detail satu respons (butuh <code>response=&lt;id&gt;</code>)</td></tr>
                        </tbody>
                    </table>
                </div>
                <p>Tanpa <code>redirect</code>: diarahkan ke Kirim CSAT bila kode membawa tiket + email customer, selain itu ke dashboard. Nilai di luar daftar diabaikan.</p>
                <h3>Halaman error</h3>
                <p>Karena dibuka browser, error ditampilkan sebagai halaman, bukan JSON:</p>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Kode</th><th>Penyebab</th><th>Solusi</th></tr></thead>
                        <tbody>
                            <tr><td><span class="ad-status s4">401</span></td><td>Kode tidak dikenal, sudah dipakai, atau kedaluwarsa.</td><td>Minta kode baru dari API, lalu buka segera.</td></tr>
                            <tr><td><span class="ad-status s4">403</span></td><td>Akun SSO yang ada bukan role operation.</td><td>Hubungi admin TransSurvey.</td></tr>
                            <tr><td><span class="ad-status s4">409</span></td><td>Email user sudah dipakai akun non-SSO, atau kode project bentrok dengan workspace lama.</td><td>Hubungi admin TransSurvey. Akun tidak pernah digabung otomatis lewat email.</td></tr>
                            <tr><td><span class="ad-status s4">429</span></td><td>Terlalu banyak percobaan.</td><td>Tunggu satu menit.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <hr class="ad-divider">

            {{-- ================= KANAL ================= --}}
            <section class="ad-section" id="kanal">
                <h2>Kanal tiket &amp; EasyChat</h2>
                <p>Kanal tiket dibaca dari <code>ticket.channel</code> (atau <code>ticket.source</code>), yaitu kolom <code>source</code> tiket TransCXP. Perbandingan tidak peka huruf besar/kecil; spasi, garis bawah, dan tanda hubung dianggap sama (<code>Google_business</code> = <code>Google Business</code>), tetapi <code>Livechat</code> berbeda dengan <code>Live Chat</code>.</p>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Source TransCXP</th><th><code>channel</code> di balasan</th><th>Wording <code>message.text</code></th></tr></thead>
                        <tbody>
                            <tr><td><code>WhatsApp</code></td><td><code>whatsapp</code></td><td>Template WhatsApp</td></tr>
                            <tr><td><code>Livechat</code>, <code>EasyChat</code></td><td><code>easychat</code></td><td>Template email (teks biasa)</td></tr>
                            <tr><td><code>Email</code>, <code>Instagram</code>, <code>Facebook</code>, lainnya</td><td><code>email</code></td><td>Template email (teks biasa)</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="ad-note ok"><span class="ad-note-icon">✓</span><div><p><strong>Livechat / EasyChat:</strong> customer livechat sering tidak punya email. Endpoint CSAT link tetap membuat tautan selama ada nama customer, dan TransCXP yang menempelkannya ke jendela chat. Autosend hanya mengirim tiket livechat lewat email bila email customer ada.</p></div></div>
            </section>

            {{-- ================= ERROR ================= --}}
            <section class="ad-section" id="error">
                <h2>Referensi kode error</h2>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th><code>reason</code></th><th>Kode</th><th>Endpoint</th><th>Arti &amp; tindakan</th></tr></thead>
                        <tbody>
                            <tr><td><code>bad_api_key</code></td><td><span class="ad-status s4">401</span></td><td>csat-links, csat-config, dashboard-links</td><td>API key salah/tidak dikirim. Periksa header.</td></tr>
                            <tr><td><code>invalid_claim</code></td><td><span class="ad-status s4">422</span></td><td>csat-links, launch-sessions, dashboard-links</td><td>Data payload tidak lengkap atau tidak valid. Baca <code>message</code>.</td></tr>
                            <tr><td><code>ambiguous_ticket</code></td><td><span class="ad-status s4">422</span></td><td>csat-links, launch-sessions</td><td>Kirim tepat satu tiket.</td></tr>
                            <tr><td><code>missing_project</code></td><td><span class="ad-status s4">422</span></td><td>csat-config, dashboard-links</td><td>Kode/id project wajib diisi.</td></tr>
                            <tr><td><code>invalid_page</code></td><td><span class="ad-status s4">422</span></td><td>dashboard-links</td><td>Pakai <code>dashboard</code>, <code>reports</code>, atau <code>responses</code>.</td></tr>
                            <tr><td><code>workspace_not_found</code></td><td><span class="ad-status s4">404</span></td><td>csat-links, csat-config</td><td>Project belum terdaftar di TransSurvey. Hubungi admin.</td></tr>
                            <tr><td><code>csat_disabled</code></td><td><span class="ad-status s4">403</span></td><td>csat-links</td><td>CSAT project dimatikan. Sembunyikan/nonaktifkan tombol CSAT.</td></tr>
                            <tr><td><code>template_not_ready</code></td><td><span class="ad-status s4">409</span></td><td>csat-links</td><td>Admin perlu mengaktifkan template CSAT default.</td></tr>
                            <tr><td><code>result_not_ready</code></td><td><span class="ad-status s4">409</span></td><td>csat-links</td><td>Hasil sedang diproses. Coba lagi beberapa detik.</td></tr>
                            <tr><td><code>api_not_configured</code></td><td><span class="ad-status s5">500</span></td><td>dashboard-links</td><td>API key belum diatur di server.</td></tr>
                            <tr><td>(tanpa <code>reason</code>)</td><td><span class="ad-status s4">429</span></td><td>Semua</td><td>Rate limit terlampaui. Tunggu sesuai header <code>Retry-After</code>.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- ================= RATE LIMIT ================= --}}
            <section class="ad-section" id="batas">
                <h2>Rate limit</h2>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Endpoint</th><th>Per IP</th><th>Total semua IP</th></tr></thead>
                        <tbody>
                            <tr><td><code>POST /api/cxp/csat-links</code> + <code>GET /api/cxp/csat-config</code></td><td>60/menit (gabungan)</td><td>300/menit</td></tr>
                            <tr><td><code>POST /api/cxp/launch-sessions</code> + <code>POST /api/cxp/dashboard-links</code></td><td>60/menit (gabungan)</td><td>300/menit</td></tr>
                            <tr><td><code>GET /cxp/launch</code></td><td>30/menit</td><td>120/menit</td></tr>
                        </tbody>
                    </table>
                </div>
                <p>Saat terlampaui, server membalas <span class="ad-status s4">429</span> dengan header <code>Retry-After</code> (detik). Jangan langsung mengulang; tunggu sesuai header tersebut.</p>
            </section>

            {{-- ================= SERVER ================= --}}
            <section class="ad-section" id="server">
                <h2>Base URL &amp; konfigurasi server</h2>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Lingkungan</th><th>Base URL</th></tr></thead>
                        <tbody>
                            <tr><td>Server ini</td><td><code>{{ $base }}</code></td></tr>
                            <tr><td>Staging / UAT</td><td><code>http://10.0.24.118</code></td></tr>
                            <tr><td>Production</td><td>Menyusul (HTTPS). Konfirmasi ke pengelola server sebelum dipakai.</td></tr>
                        </tbody>
                    </table>
                </div>
                <p>Host pada <code>url</code> dan <code>result_url</code> mengikuti alamat yang dipakai saat memanggil API. Panggil API lewat host yang bisa dibuka customer/operator, bukan alamat internal seperti <code>localhost</code>.</p>
                <h3>Untuk pengelola server TransSurvey</h3>
                <p>Variabel <code>.env</code> yang memengaruhi API (nilainya tidak ditampilkan di sini):</p>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Variabel</th><th>Default</th><th>Fungsi</th></tr></thead>
                        <tbody>
                            <tr><td><code>CXP_LAUNCH_API_KEY</code></td><td>—</td><td>API key untuk keempat endpoint API. Kosong = API membalas 500.</td></tr>
                            <tr><td><code>CXP_LAUNCH_CODE_TTL</code></td><td><code>120</code></td><td>Umur kode login sekali pakai (detik, minimal 30).</td></tr>
                            <tr><td><code>CXP_CSAT_WA_SOURCES</code></td><td><code>WhatsApp</code></td><td>Source yang memakai wording WhatsApp.</td></tr>
                            <tr><td><code>CXP_CSAT_EASYCHAT_SOURCES</code></td><td><code>Livechat,EasyChat</code></td><td>Source yang dicatat sebagai kanal EasyChat.</td></tr>
                            <tr><td><code>CXP_CSAT_DISABLED_PROJECTS</code></td><td><code>12,13,18,20,26</code></td><td>Project yang CSAT-nya dimatikan dari server (balasan 403).</td></tr>
                            <tr><td><code>CXP_CSAT_EMAIL_ONLY_PROJECTS</code></td><td><code>10</code></td><td>Project yang hanya memakai kanal email.</td></tr>
                            <tr><td><code>CXP_API_EMAIL</code> / <code>CXP_API_PASSWORD</code></td><td>—</td><td>Akses API TransCXP untuk menerjemahkan id internal tiket ke nomor tiket.</td></tr>
                        </tbody>
                    </table>
                </div>
                <p>Setelah mengubah <code>.env</code> atau menarik versi baru, jalankan <code>php artisan optimize:clear</code>.</p>
            </section>

            {{-- ================= FAQ ================= --}}
            <section class="ad-section" id="faq">
                <h2>Tanya jawab</h2>
                <h3>Apakah memanggil CSAT link dua kali membuat dua survei?</h3>
                <p>Tidak. Satu tiket di satu project selalu memakai undangan yang sama. Aman dipanggil ulang, misalnya saat agent menekan tombol dua kali.</p>
                <h3>Customer tidak punya email. Apakah tetap bisa?</h3>
                <p>Bisa untuk CSAT link: cukup nomor WA atau nama customer. Untuk launch session dengan tiket, email customer tetap wajib.</p>
                <h3>Kenapa <code>url</code> berubah padahal <code>created: false</code>?</h3>
                <p>Tautan lama sudah kedaluwarsa sehingga diganti token baru. Selalu pakai <code>url</code> terbaru dari balasan.</p>
                <h3>Kenapa saya mendapat 403 <code>csat_disabled</code> padahal <code>csat-config</code> bilang <code>manual_enabled: true</code>?</h3>
                <p><code>csat-config</code> tidak membaca saklar aktif/nonaktif CSAT. Anggap 403 sebagai “CSAT project ini sedang dimatikan”.</p>
                <h3><code>result_url</code> tidak bisa dibuka?</h3>
                <p>Tautan itu sekali pakai dan berlaku 120 detik. Panggil CSAT link lagi untuk mendapat <code>result_url</code> baru, lalu buka segera di browser operator.</p>
            </section>

            {{-- ================= RIWAYAT ================= --}}
            <section class="ad-section" id="riwayat">
                <h2>Riwayat perubahan</h2>
                <div class="ad-note ok"><span class="ad-note-icon">✓</span><div><p>Semua perubahan bersifat tambahan dan kompatibel dengan integrasi yang sudah berjalan: tidak ada field yang diganti nama, dihapus, atau berubah arti.</p></div></div>
                <div class="ad-table-wrap">
                    <table class="ad-table">
                        <thead><tr><th>Tanggal</th><th>Perubahan</th></tr></thead>
                        <tbody>
                            <tr><td>16 Des 2026</td><td><code>ticket.source</code> diterima sebagai cadangan <code>ticket.channel</code>. Balasan <code>completed</code> pada CSAT link juga memuat <code>channel</code>. Halaman dokumentasi API ini diterbitkan.</td></tr>
                            <tr><td>15 Des 2026</td><td>Kanal EasyChat (livechat): tiket <code>Livechat</code>/<code>EasyChat</code> dicatat sebagai <code>easychat</code>. Field <code>channel</code> ditambahkan pada balasan <code>available</code>.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <footer class="ad-footer">
                TransSurvey · Client Satisfaction Management · PT Transcosmos Indonesia<br>
                Ada pertanyaan tentang integrasi? Hubungi pengelola aplikasi TransSurvey.
            </footer>
        </div>
    </main>
</div>
</body>
</html>
