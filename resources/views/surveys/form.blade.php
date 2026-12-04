@extends('layouts.app')

@php
    $isCsat = $csat ?? false;
@endphp

@section('title', $isCsat ? __('Template CSAT') : __('Editor Kuesioner'))
@section('heading', $isCsat
    ? ($survey->exists ? __('Edit template CSAT') : __('Buat template CSAT'))
    : ($survey->exists ? __('Edit kuesioner') : __('Buat kuesioner baru')))
@section('subtitle', $isCsat
    ? __('Susun pertanyaan yang akan diisi customer. Tanpa tanggal mulai/akhir.')
    : __('Tiga langkah singkat, tanpa pindah halaman.'))

@section('actions')
    @if (!$isCsat && $survey->exists && !$locked && $survey->status === 'draft')
        <a class="btn" href="{{ route('surveys.import.create', ['survey_id' => $survey->id]) }}">{{ __('question_import.title') }}</a>
    @endif
    @if ($survey->exists)
        <a class="btn" href="{{ $isCsat ? route('csat.templates.preview', $survey) : route('surveys.preview', $survey) }}" target="_blank" rel="noopener">
            {{ __('Pratinjau tersimpan ↗') }}
        </a>
    @endif
    <a class="btn" href="{{ $isCsat ? route('csat.templates.index') : route('surveys.index') }}">{{ __('← Kembali') }}</a>
@endsection

@push('styles')
    <link rel="stylesheet"
        href="{{ asset('assets/survey-form.css') }}?v={{ filemtime(public_path('assets/survey-form.css')) }}">
@endpush

@section('content')
    @php
        $initial = old(
            'questions',
            $survey->questions
                ->map(
                    fn($q) => [
                        'text' => $q->text,
                        'category' => $q->category,
                        'type' => $q->type,
                        'required' => (bool) $q->required,
                        'options' => $q->options ?? [],
                        'allow_other' => (bool) $q->allow_other,
                    ],
                )
                ->values()
                ->all(),
        );

        $bankData = $bank
            ->map(
                fn($b) => [
                    'id' => $b->id,
                    'text' => $b->text,
                    'category' => $b->category,
                    'type' => $b->type,
                    'required' => (bool) $b->required,
                    'options' => $b->options ?? [],
                    'allow_other' => (bool) $b->allow_other,
                ],
            )
            ->values();

        $hasQuestionError = collect($errors->keys())->contains(fn($k) => str_starts_with($k, 'questions'));
        $startStep = $errors->any() ? ($hasQuestionError ? 2 : 1) : 1;

        $statuses = [
            'draft' => [__('Draf'), __('Bisa dipratinjau dulu')],
            'active' => [__('Aktif'), __('Langsung menerima respons')],
            'closed' => [__('Ditutup'), __('Tidak menerima respons')],
        ];

        $quickDays = [7 => __('+7 hari'), 14 => __('+14 hari'), 30 => __('+30 hari'), 90 => __('+3 bulan')];
    @endphp

    <div class="sw" id="sw" data-start="{{ $startStep }}" data-exists="{{ $survey->exists ? 1 : 0 }}"
        data-locked="{{ $locked ? 1 : 0 }}" data-csat="{{ $isCsat ? 1 : 0 }}">

        {{-- Tawaran memulihkan draf lokal --}}
        <div class="sw-draft notice" id="sw-draft-banner" hidden>
            <span>{{ __('Ada draf yang belum disimpan dari sesi sebelumnya.') }}</span>
            <span>
                <button type="button" class="btn primary" id="sw-draft-restore">{{ __('Lanjutkan draf') }}</button>
                <button type="button" class="btn" id="sw-draft-discard">{{ __('Buang') }}</button>
            </span>
        </div>

        {{-- Stepper --}}
        <nav class="sw-stepper" aria-label="{{ __('Langkah kuesioner') }}">
            <button type="button" class="sw-step" data-go="1">
                <i>1</i>
                <span>{{ __('Informasi') }}<small>{{ $isCsat ? __('Judul & pengantar') : __('Judul & periode') }}</small></span>
            </button>
            <button type="button" class="sw-step" data-go="2">
                <i>2</i>
                <span>{{ __('Pertanyaan') }}<small id="sw-count-label">{{ __('0 pertanyaan') }}</small></span>
            </button>
            <button type="button" class="sw-step" data-go="3">
                <i>3</i>
                <span>{{ __('Tinjau') }}<small>{{ __('Cek & simpan') }}</small></span>
            </button>
        </nav>

        <div id="sw-alert" class="sw-alert" role="alert" hidden></div>

        <form id="sw-form" method="post"
            action="{{ $survey->exists
                ? ($isCsat ? route('csat.templates.update', $survey) : route('surveys.update', $survey))
                : ($isCsat ? route('csat.templates.store') : route('surveys.store')) }}" novalidate>
            @csrf
            @if ($survey->exists)
                @method('put')
                <input type="hidden" name="version" value="{{ $survey->version }}">
            @endif

            <div class="sw-layout">
                <div>
                    {{-- LANGKAH 1: Informasi --}}
                    <section class="sw-panel" data-step="1">
                        <div class="sw-card">
                            <h2>{{ $isCsat ? __('Informasi template') : __('Informasi kuesioner') }}</h2>
                            <p class="sw-hint">{{ $isCsat ? __('Judul dan pengantar akan dilihat langsung oleh customer.') : __('Judul dan pengantar akan dilihat langsung oleh klien.') }}</p>

                            <div class="sw-grid">
                                <label class="full">
                                    {{ __('Judul') }}
                                    <input name="title" id="sw-title" maxlength="255" required
                                        placeholder="{{ __('cth. Survei Kepuasan Klien Q4 2026') }}"
                                        value="{{ old('title', $survey->title) }}">
                                </label>

                                <label class="full">
                                    {{ __('Pengantar') }} <small>{{ __('(opsional)') }}</small>
                                    <textarea name="description" id="sw-desc" rows="3" maxlength="5000"
                                        placeholder="{{ __('Ceritakan singkat tujuan survei ini…') }}">{{ old('description', $survey->description) }}</textarea>
                                </label>

                                @unless ($isCsat)
                                    <label>
                                        {{ __('Tanggal mulai') }}
                                        <input type="date" name="starts_at" id="sw-start" required
                                            value="{{ old('starts_at', $survey->starts_at?->format('Y-m-d')) }}">
                                    </label>

                                    <label>
                                        {{ __('Tanggal selesai') }}
                                        <input type="date" name="ends_at" id="sw-end" required
                                            value="{{ old('ends_at', $survey->ends_at?->format('Y-m-d')) }}">
                                    </label>
                                @endunless
                            </div>

                            @unless ($isCsat)
                                <div class="sw-chips" aria-label="{{ __('Durasi cepat') }}">
                                    <span class="sw-chips-label">{{ __('Durasi cepat:') }}</span>
                                    @foreach ($quickDays as $days => $label)
                                        <button type="button" class="sw-chip"
                                            data-days="{{ $days }}">{{ $label }}</button>
                                    @endforeach
                                </div>
                            @endunless

                            <p class="sw-label">{{ __('Status publikasi') }}</p>
                            <div class="sw-status">
                                @foreach ($statuses as $value => [$title, $note])
                                    <label>
                                        <input type="radio" name="status" value="{{ $value }}"
                                            @checked(old('status', $survey->status ?: 'draft') === $value)>
                                        <span><b>{{ $title }}</b><small>{{ $note }}</small></span>
                                    </label>
                                @endforeach
                            </div>

                            @unless ($isCsat)
                                <label class="sw-switch">
                                    <input type="hidden" name="is_template" value="0">
                                    <input type="checkbox" name="is_template" value="1" @checked(old('is_template', $survey->is_template))>
                                    {{ __('Simpan sebagai template') }}
                                </label>
                            @endunless
                        </div>

                        @if ($isCsat)
                            @php
                                $emailTemplate = $emailTemplate ?? app(\App\Services\Csat\CsatEmailTemplate::class);
                                $waTemplates = $waTemplates ?? [];
                                $waTemplateError = $waTemplateError ?? null;
                                $emailUseDefault = old('csat_email_use_default', blank($survey->csat_email_subject) && blank($survey->csat_email_body));
                                $emailSubjectValue = old('csat_email_subject', $survey->csat_email_subject);
                                $emailBodyValue = old('csat_email_body', $survey->csat_email_body);
                                $selectedWaId = old('csat_wa_template_id', $survey->csat_wa_template_id);
                                $selectedWaName = old('csat_wa_template_name', $survey->csat_wa_template_name);
                            @endphp
                            <div class="sw-card" id="csat-email-card">
                                <h2>{{ __('Template Email CSAT') }}</h2>
                                <p class="sw-hint">{{ __('Atur subject dan isi email CSAT untuk template ini. Kosongkan atau gunakan default untuk memakai email bawaan TransSurvey.') }}</p>

                                <label class="sw-switch" style="margin-bottom:16px">
                                    <input type="hidden" name="csat_email_use_default" value="0">
                                    <input type="checkbox" id="csat-email-default" name="csat_email_use_default" value="1" @checked($emailUseDefault)>
                                    {{ __('Gunakan email default TransSurvey') }}
                                </label>

                                <div id="csat-email-fields">
                                    <div class="sw-grid">
                                        <label class="full">
                                            {{ __('Subject email') }}
                                            <input type="text" name="csat_email_subject" id="csat-email-subject" maxlength="255"
                                                value="{{ $emailSubjectValue }}"
                                                placeholder="{{ $emailTemplate->defaultSubject() }}">
                                        </label>

                                        <label class="full">
                                            {{ __('Isi email') }}
                                            <textarea name="csat_email_body" id="csat-email-body" rows="14" maxlength="10000"
                                                placeholder="{{ __('Tulis isi email CSAT...') }}">{{ $emailBodyValue }}</textarea>
                                        </label>
                                    </div>

                                    <div class="sw-chips" style="margin-top:10px">
                                        <span class="sw-chips-label">{{ __('Isi cepat:') }}</span>
                                        <button type="button" class="sw-chip" id="csat-email-fill-default">{{ __('Isi wording default (bisa diedit)') }}</button>
                                        <button type="button" class="sw-chip" id="csat-email-clear">{{ __('Kosongkan') }}</button>
                                    </div>

                                    <div style="margin-top:14px;padding:14px;border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc">
                                        <p class="sw-label" style="margin-bottom:8px">{{ __('Variabel otomatis') }}</p>
                                        <p class="sw-hint" style="margin-bottom:10px">{{ __('Gunakan variabel ini di subject atau isi email. Nilainya akan diisi otomatis saat email dikirim.') }}</p>
                                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px">
                                            @foreach ($emailTemplate->variables() as $key => $meta)
                                                <div style="padding:8px 10px;border:1px solid #e5e7eb;border-radius:10px;background:#fff">
                                                    <code style="display:inline-block;font-size:12px;color:#b91c1c;background:#fff1f2;padding:2px 6px;border-radius:6px">{{ '{'.$key.'}' }}</code>
                                                    <div style="font-size:13px;font-weight:600;margin-top:4px">{{ $meta['label'] }}</div>
                                                    <div style="font-size:12px;color:#64748b">{{ $meta['description'] }}</div>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="sw-card" id="csat-wa-card">
                                <div class="sw-wa-head">
                                    <h2>{{ __('Template WhatsApp CSAT') }}</h2>
                                    <button type="button" class="sw-help-trigger" data-csat-wa-help-open
                                        aria-haspopup="dialog" aria-controls="csat-wa-help-dialog"
                                        aria-label="{{ __('Lihat panduan parameter template WhatsApp') }}"
                                        title="{{ __('Panduan parameter') }}">?</button>
                                </div>
                                <p class="sw-hint">{{ __('Pilih template WhatsApp yang sudah disetujui (approved) di TransCXP. Pilihan ini dipakai saat CSAT dikirim lewat WhatsApp.') }}</p>

                                @if ($waTemplateError)
                                    <div class="notice" style="margin-bottom:14px">{{ $waTemplateError }}</div>
                                @endif

                                <div class="sw-grid">
                                    <div class="full">
                                        <span class="sw-label">{{ __('Template WhatsApp approved') }}</span>
                                        <div class="sw-wa-picker" id="csat-wa-picker">
                                            <input type="hidden" name="csat_wa_template_id" id="csat-wa-template-id" value="{{ $selectedWaId }}">
                                            <button type="button" class="sw-wa-picker-trigger" id="csat-wa-picker-trigger" aria-haspopup="listbox" aria-expanded="false">
                                                <span class="sw-wa-picker-value" id="csat-wa-picker-value">{{ __('Gunakan konfigurasi server / default') }}</span>
                                                <span class="sw-wa-picker-caret" aria-hidden="true">▾</span>
                                            </button>
                                            <div class="sw-wa-picker-panel" id="csat-wa-picker-panel" hidden>
                                                <div class="sw-wa-picker-search-wrap">
                                                    <input type="text" class="sw-wa-picker-search" id="csat-wa-picker-search" placeholder="{{ __('Cari template...') }}" autocomplete="off">
                                                </div>
                                                <div class="sw-wa-picker-list" id="csat-wa-picker-list" role="listbox">
                                                    <button type="button" class="sw-wa-picker-option" role="option" data-value="" data-name="" data-meta="">
                                                        <span class="sw-wa-picker-option-name">{{ __('Gunakan konfigurasi server / default') }}</span>
                                                    </button>
                                                    @foreach ($waTemplates as $tpl)
                                                        @php
                                                            $tplId = (string) ($tpl['id'] ?? '');
                                                            $tplName = (string) ($tpl['name'] ?? '');
                                                            $tplMeta = collect([
                                                                $tpl['language'] ?? null,
                                                                $tpl['category'] ?? null,
                                                                $tpl['parameter_format'] ?? null,
                                                            ])->filter(fn ($v) => filled($v))->implode(' · ');
                                                            $tplJson = json_encode([
                                                                'id' => $tplId,
                                                                'name' => $tplName,
                                                                'language' => $tpl['language'] ?? null,
                                                                'category' => $tpl['category'] ?? null,
                                                                'parameter_format' => $tpl['parameter_format'] ?? null,
                                                                'components' => $tpl['components'] ?? [],
                                                            ], JSON_UNESCAPED_UNICODE);
                                                        @endphp
                                                        <button type="button" class="sw-wa-picker-option" role="option"
                                                            data-value="{{ $tplId }}"
                                                            data-name="{{ $tplName }}"
                                                            data-meta="{{ $tplJson }}">
                                                            <span class="sw-wa-picker-option-name">{{ $tplName }}</span>
                                                            @if ($tplMeta !== '')
                                                                <span class="sw-wa-picker-option-meta">{{ $tplMeta }}</span>
                                                            @endif
                                                        </button>
                                                    @endforeach
                                                    @if (filled($selectedWaId) && !collect($waTemplates)->contains(fn ($tpl) => (string) ($tpl['id'] ?? '') === (string) $selectedWaId))
                                                        @php
                                                            $savedMeta = is_array($survey->csat_wa_template_meta ?? null) ? json_encode($survey->csat_wa_template_meta, JSON_UNESCAPED_UNICODE) : '';
                                                        @endphp
                                                        <button type="button" class="sw-wa-picker-option" role="option"
                                                            data-value="{{ $selectedWaId }}"
                                                            data-name="{{ $selectedWaName }}"
                                                            data-meta="{{ $savedMeta }}">
                                                            <span class="sw-wa-picker-option-name">{{ $selectedWaName ?: $selectedWaId }}</span>
                                                            <span class="sw-wa-picker-option-meta">{{ __('tersimpan') }}</span>
                                                        </button>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <input type="hidden" name="csat_wa_template_name" id="csat-wa-template-name" value="{{ $selectedWaName }}">
                                    <input type="hidden" name="csat_wa_template_meta" id="csat-wa-template-meta" value="{{ is_array($survey->csat_wa_template_meta ?? null) ? json_encode($survey->csat_wa_template_meta, JSON_UNESCAPED_UNICODE) : '' }}">
                                </div>

                                <p class="sw-hint" style="margin-top:10px">{{ __('Jika tidak ada yang dipilih, sistem memakai CXP_WA_TEMPLATE_ID / CXP_WA_TEMPLATE_IDS dari konfigurasi server.') }}</p>

                                <div class="sw-wa-preview" id="csat-wa-preview" aria-live="polite">
                                    <p class="sw-wa-preview-label">{{ __('Pratinjau wording template (tidak dapat diedit)') }}</p>
                                    <div class="sw-wa-preview-body" data-wa-preview-body>
                                        <p class="sw-wa-preview-empty">{{ __('Wording akan tampil di sini setelah template dipilih.') }}</p>
                                    </div>
                                </div>
                            </div>

                            <dialog id="csat-wa-help-dialog" class="sw-help-dialog" aria-labelledby="csat-wa-help-title"
                                aria-describedby="csat-wa-help-intro">
                                @php
                                    $waHelpParams = [
                                        '{customer_name}' => __('Nama customer dari tiket. Bisa kosong bila tiket tidak punya nama.'),
                                        '{survey_url}' => __('Tautan unik survei CSAT untuk tiket ini.'),
                                        '{ticket_id}' => __('Nomor tiket dari TransCXP.'),
                                        '{project_name}' => __('Nama workspace/project TransSurvey.'),
                                        '{project_code}' => __('Kode project TransCXP (id_project).'),
                                    ];
                                    $waHelpAliases = [
                                        '{name}, {customername}, {nama}' => 'customer_name',
                                        '{link}, {url}, {surveyurl}' => 'survey_url',
                                        '{ticket}, {ticketid}' => 'ticket_id',
                                    ];
                                    $waHelpPositions = [
                                        '{{1}}' => 'customer_name',
                                        '{{2}}' => 'survey_url',
                                        '{{3}}' => 'ticket_id',
                                        '{{4}}' => 'project_name',
                                        '{{5}}' => 'project_code',
                                    ];
                                @endphp
                                <div class="sw-help-header">
                                    <div>
                                        <span class="sw-help-eyebrow">{{ __('TransSurvey') }}</span>
                                        <h2 id="csat-wa-help-title">{{ __('Panduan parameter template WhatsApp') }}</h2>
                                    </div>
                                    <button type="button" class="sw-help-close" data-csat-wa-help-close
                                        aria-label="{{ __('Tutup') }}" autofocus>×</button>
                                </div>
                                <div class="sw-help-body">
                                    <p id="csat-wa-help-intro">
                                        {{ __('Gunakan parameter di bawah saat membuat atau menyunting template WA di TransCXP. Nilainya diisi otomatis oleh TransSurvey saat CSAT dikirim.') }}
                                    </p>

                                    <div class="sw-help-grid">
                                        <section class="sw-help-section">
                                            <h3>{{ __('Parameter tersedia') }}</h3>
                                            <dl class="sw-help-list">
                                                @foreach ($waHelpParams as $param => $description)
                                                    <div>
                                                        <dt><code>{{ $param }}</code></dt>
                                                        <dd>{{ $description }}</dd>
                                                    </div>
                                                @endforeach
                                            </dl>
                                        </section>

                                        <section class="sw-help-section">
                                            <h3>{{ __('Alias yang dikenali') }}</h3>
                                            <dl class="sw-help-list">
                                                @foreach ($waHelpAliases as $alias => $target)
                                                    <div>
                                                        <dt><code>{{ $alias }}</code></dt>
                                                        <dd>{{ __('diisi sebagai') }} <code>{{ $target }}</code></dd>
                                                    </div>
                                                @endforeach
                                            </dl>

                                            <h3 style="margin-top:16px">{{ __('Parameter posisi') }}</h3>
                                            <dl class="sw-help-list">
                                                @foreach ($waHelpPositions as $param => $target)
                                                    <div>
                                                        <dt><code>{{ $param }}</code></dt>
                                                        <dd>{{ __('diisi sebagai') }} <code>{{ $target }}</code></dd>
                                                    </div>
                                                @endforeach
                                            </dl>
                                        </section>
                                    </div>

                                    <p class="sw-help-note">
                                        {{ __('Tanpa override CXP_WA_TEMPLATE_PARAMS, template dengan satu parameter body diisi survey_url. Parameter ke-5 baru terisi bila CXP_WA_TEMPLATE_PARAMS diatur.') }}
                                        {{ __('Parameter di luar daftar akan dikirim kosong. Template tanpa parameter body juga didukung.') }}
                                    </p>
                                    <p class="sw-help-note">
                                        {{ __('Template wajib APPROVED di TransCXP. Setelah memilih atau mengganti template, klik Simpan agar metadata parameter tersimpan dan pengiriman tidak gagal.') }}
                                    </p>
                                </div>
                                <div class="sw-help-footer">
                                    <button type="button" class="btn primary" data-csat-wa-help-close>{{ __('Mengerti') }}</button>
                                </div>
                            </dialog>
                        @endif

                        <div class="sw-actions">
                            <span></span>
                            <button type="button" class="btn primary"
                                data-next>{{ __('Lanjut ke pertanyaan →') }}</button>
                        </div>
                    </section>

                    {{-- LANGKAH 2: Pertanyaan --}}
                    <section class="sw-panel" data-step="2">
                        <div class="sw-card">
                            @if ($locked)
                                <h2>{{ __('Pertanyaan') }}</h2>
                                <div class="notice">
                                    {{ __('Pertanyaan dikunci karena kuesioner sudah memiliki undangan. Gunakan Duplikat di daftar kuesioner untuk membuat versi baru.') }}
                                </div>

                                @foreach ($survey->questions as $q)
                                    <div class="sw-locked-q">
                                        <span class="eyebrow">{{ $q->category }} / {{ $q->type }}</span>
                                        <strong>{{ $loop->iteration }}. {{ $q->text }}</strong>
                                        <span class="sw-pill {{ $q->required ? 'req' : '' }}">
                                            {{ $q->required ? __('Wajib') : __('Opsional') }}
                                        </span>
                                    </div>
                                @endforeach
                            @else
                                <h2>{{ __('Susun pertanyaan') }}</h2>
                                <p class="sw-hint">
                                    {{ $isCsat
                                        ? __('Klik kartu untuk membuka/menutup. Komentar untuk skor rendah bersifat opsional pada CSAT.')
                                        : __('Klik kartu untuk membuka/menutup. Rating 1–3 otomatis wajib diberi komentar oleh responden.') }}
                                </p>

                                <div class="sw-empty" id="sw-empty">
                                    {{ __('Belum ada pertanyaan. Tambahkan yang pertama di bawah.') }}
                                </div>
                                <div id="sw-list"></div>

                                <div class="sw-add">
                                    <button type="button" class="btn primary"
                                        id="sw-add">{{ __('＋ Tambah pertanyaan') }}</button>

                                    <select id="sw-bank-select" aria-label="{{ __('Tambah dari bank pertanyaan') }}">
                                        <option value="">{{ __('Ambil dari bank pertanyaan…') }}</option>
                                        @foreach ($bank as $b)
                                            <option value="{{ $b->id }}">
                                                {{ \Illuminate\Support\Str::limit($b->text, 80) }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <datalist id="sw-cats">
                                    @foreach ($bank->pluck('category')->unique() as $category)
                                        <option value="{{ $category }}">
                                    @endforeach
                                </datalist>
                            @endif
                        </div>

                        <div class="sw-actions">
                            <button type="button" class="btn" data-prev>{{ __('← Kembali') }}</button>
                            <button type="button" class="btn primary" data-next>{{ __('Tinjau →') }}</button>
                        </div>
                    </section>

                    {{-- LANGKAH 3: Tinjau --}}
                    <section class="sw-panel" data-step="3">
                        <div class="sw-card sw-review">
                            <h2>{{ __('Tinjau & simpan') }}</h2>
                            <p class="sw-hint">
                                {{ $isCsat
                                    ? __('Periksa sekali lagi sebelum template disimpan.')
                                    : __('Periksa sekali lagi. Setelah undangan dibuat, pertanyaan akan dikunci.') }}</p>

                            <dl id="sw-review-info"></dl>

                            <h3 class="sw-review-title">{{ __('Pertanyaan') }}</h3>
                            <ol id="sw-review-list"></ol>
                        </div>

                        <div class="sw-actions">
                            <button type="button" class="btn" data-prev>{{ __('← Kembali') }}</button>
                            <button type="submit" class="btn primary" id="sw-submit">
                                {{ $isCsat
                                    ? ($survey->exists ? __('Simpan perubahan') : __('Simpan template'))
                                    : ($survey->exists ? __('Simpan perubahan') : __('Simpan kuesioner')) }}
                            </button>
                        </div>
                    </section>
                </div>

                {{-- Pratinjau langsung --}}
                <aside class="sw-aside" aria-label="{{ __('Pratinjau langsung') }}">
                    <div class="sw-card">
                        <h3>{{ __('Pratinjau langsung') }}</h3>
                        <div class="sw-pv" id="sw-preview"></div>
                    </div>
                </aside>
            </div>
        </form>

        <script type="application/json" id="sw-initial">@json($initial)</script>
        <script type="application/json" id="sw-bank">@json($bankData)</script>

        {{-- Template kartu pertanyaan --}}
        <template id="sw-q-tpl">
            <section class="sw-q">
                <div class="sw-q-head" data-act="toggle">
                    <span class="sw-q-no" data-no>1</span>

                    <div class="sw-q-title">
                        <span data-title></span>
                        <small data-meta></small>
                    </div>

                    <div class="sw-q-tools">
                        <button type="button" data-act="up" aria-label="{{ __('Pindah ke atas') }}"
                            title="{{ __('Naik') }}">↑</button>
                        <button type="button" data-act="down" aria-label="{{ __('Pindah ke bawah') }}"
                            title="{{ __('Turun') }}">↓</button>
                        <button type="button" data-act="dup" aria-label="{{ __('Duplikat') }}"
                            title="{{ __('Duplikat') }}">⧉</button>
                        <button type="button" data-act="del" aria-label="{{ __('Hapus') }}"
                            title="{{ __('Hapus') }}">✕</button>
                    </div>
                </div>

                <div class="sw-q-body">
                    <input type="hidden" data-f="type" value="rating">

                    <div class="sw-types" role="group" aria-label="{{ __('Jenis pertanyaan') }}">
                        <button type="button" data-type="rating">{{ $isCsat ? __('Skala 1–5') : '★ Rating 1–5' }}</button>
                        <button type="button" data-type="choice">{{ __('◉ Pilihan ganda') }}</button>
                        <button type="button" data-type="text">{{ __('¶ Teks terbuka') }}</button>
                        <button type="button" data-type="multiple">☑ Banyak pilihan</button>
                        @unless ($isCsat)
                            <button type="button" data-type="date">▦ {{ __('Tanggal (otomatis)') }}</button>
                            <button type="button" data-type="email">✉ {{ __('Email (otomatis)') }}</button>
                            <button type="button" data-type="name">👤 {{ __('Nama (otomatis)') }}</button>
                            <button type="button" data-type="company">🏢 {{ __('Perusahaan (otomatis)') }}</button>
                        @endunless
                    </div>

                    <label>
                        {{ __('Pertanyaan') }}
                        <textarea data-f="text" rows="2" maxlength="2000" placeholder="{{ __('Tulis pertanyaan…') }}"></textarea>
                    </label>

                    <div class="sw-grid">
                        <label>
                            {{ __('Kategori') }}
                            <input data-f="category" list="sw-cats" maxlength="100"
                                placeholder="{{ __('cth. Kualitas layanan') }}">
                        </label>

                        <label class="sw-switch sw-switch-inline">
                            <input type="hidden" data-h="required" value="0">
                            <input type="checkbox" data-f="required" value="1" checked>
                            {{ __('Wajib diisi') }}
                        </label>
                    </div>

                    <label data-wrap="options" hidden>
                        {{ __('Pilihan jawaban') }} <small>{{ __('(satu per baris, minimal 2)') }}</small>
                        <textarea data-f="options" rows="4" placeholder="{{ __('Email
                        Telepon') }}"></textarea>
                    </label>
                    <label class="sw-switch" data-wrap="other" hidden>
                        <input type="checkbox" data-f="allow_other" value="1">
                        {{ __('Sediakan opsi "Lainnya" (responden mengisi sendiri)') }}
                    </label>
                </div>
            </section>
        </template>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/survey-form.js') }}?v={{ filemtime(public_path('assets/survey-form.js')) }}"></script>
    @if ($isCsat)
        @php
            $emailTemplateJs = $emailTemplate ?? app(\App\Services\Csat\CsatEmailTemplate::class);
        @endphp
        <script>
            (() => {
                const useDefault = document.getElementById('csat-email-default');
                const fields = document.getElementById('csat-email-fields');
                const subject = document.getElementById('csat-email-subject');
                const body = document.getElementById('csat-email-body');
                const fill = document.getElementById('csat-email-fill-default');
                const clear = document.getElementById('csat-email-clear');
                const waId = document.getElementById('csat-wa-template-id');
                const waName = document.getElementById('csat-wa-template-name');
                const waMeta = document.getElementById('csat-wa-template-meta');
                const waPreviewBody = document.querySelector('[data-wa-preview-body]');
                const waPicker = document.getElementById('csat-wa-picker');
                const waTrigger = document.getElementById('csat-wa-picker-trigger');
                const waTriggerValue = document.getElementById('csat-wa-picker-value');
                const waPanel = document.getElementById('csat-wa-picker-panel');
                const waSearch = document.getElementById('csat-wa-picker-search');
                const waList = document.getElementById('csat-wa-picker-list');
                const defaultSubject = @json($emailTemplateJs->defaultSubject());
                const defaultBody = @json($emailTemplateJs->defaultBody());

                const syncEmailState = () => {
                    const on = !!(useDefault && useDefault.checked);
                    if (fields) fields.style.opacity = on ? '0.55' : '1';
                    [subject, body, fill, clear].forEach((el) => {
                        if (!el) return;
                        el.disabled = on;
                    });
                };

                if (useDefault) {
                    useDefault.addEventListener('change', syncEmailState);
                    syncEmailState();
                }

                if (fill) {
                    fill.addEventListener('click', () => {
                        if (subject) subject.value = defaultSubject;
                        if (body) body.value = defaultBody;
                        if (useDefault) useDefault.checked = false;
                        syncEmailState();
                    });
                }

                if (clear) {
                    clear.addEventListener('click', () => {
                        if (subject) subject.value = '';
                        if (body) body.value = '';
                    });
                }

                const waPreviewElement = (tag, className, text) => {
                    const el = document.createElement(tag);
                    if (className) el.className = className;
                    if (text !== undefined && text !== null) el.textContent = text;
                    return el;
                };

                const renderWaPreview = (meta) => {
                    if (!waPreviewBody) return;
                    waPreviewBody.replaceChildren();

                    const empty = (message) => {
                        waPreviewBody.appendChild(waPreviewElement('p', 'sw-wa-preview-empty', message));
                    };

                    if (!waId || waId.value === '') {
                        empty(@json(__('Pilih template WhatsApp untuk melihat wording-nya. Tanpa pilihan, sistem memakai konfigurasi server.')));
                        return;
                    }

                    const components = meta && Array.isArray(meta.components)
                        ? meta.components.filter((component) => component && typeof component === 'object')
                        : [];

                    if (components.length === 0) {
                        empty(@json(__('Wording template ini belum tersedia. Muat ulang daftar template approved lalu klik Simpan.')));
                        return;
                    }

                    const bubble = waPreviewElement('div', 'sw-wa-bubble');
                    let bodyText = '';
                    let hasContent = false;

                    const appendButtons = (target, component) => {
                        const buttons = Array.isArray(component.buttons) ? component.buttons : [];
                        const labels = buttons
                            .map((button) => (button && typeof button === 'object' && typeof button.text === 'string')
                                ? button.text.trim()
                                : '')
                            .filter((label) => label !== '');

                        if (labels.length > 0) {
                            const wrap = waPreviewElement('div', 'sw-wa-bubble-buttons');
                            labels.forEach((label) => wrap.appendChild(waPreviewElement('span', 'sw-wa-bubble-button', label)));
                            target.appendChild(wrap);
                            hasContent = true;
                        }
                    };

                    components.forEach((component) => {
                        const type = String(component.type || '').toUpperCase();

                        if (type === 'HEADER') {
                            const text = typeof component.text === 'string' ? component.text.trim() : '';
                            if (text !== '') {
                                bubble.appendChild(waPreviewElement('p', 'sw-wa-bubble-header', text));
                                hasContent = true;
                            } else if (component.format) {
                                const label = @json(__('Header media'));
                                bubble.appendChild(waPreviewElement('p', 'sw-wa-bubble-media', label + ': ' + String(component.format).toUpperCase()));
                                hasContent = true;
                            }
                            return;
                        }

                        if (type === 'BODY') {
                            const text = typeof component.text === 'string' ? component.text.trim() : '';
                            if (text !== '') {
                                bubble.appendChild(waPreviewElement('p', 'sw-wa-bubble-text', text));
                                bodyText = text;
                                hasContent = true;
                            }
                            return;
                        }

                        if (type === 'FOOTER') {
                            const text = typeof component.text === 'string' ? component.text.trim() : '';
                            if (text !== '') {
                                bubble.appendChild(waPreviewElement('p', 'sw-wa-bubble-footer', text));
                                hasContent = true;
                            }
                            return;
                        }

                        if (type === 'BUTTONS') {
                            appendButtons(bubble, component);
                            return;
                        }

                        if (type === 'CAROUSEL') {
                            const cards = Array.isArray(component.cards) ? component.cards : [];
                            cards.forEach((card, index) => {
                                const cardComponents = Array.isArray(card?.components)
                                    ? card.components.filter((item) => item && typeof item === 'object')
                                    : [];
                                if (cardComponents.length === 0) return;

                                const cardEl = waPreviewElement('div', 'sw-wa-carousel-card');
                                cardEl.appendChild(waPreviewElement('p', 'sw-wa-carousel-card-title', @json(__('Kartu')) + ' ' + (index + 1)));
                                let cardHasContent = false;

                                cardComponents.forEach((cardComponent) => {
                                    const cardType = String(cardComponent.type || '').toUpperCase();

                                    if (cardType === 'HEADER') {
                                        const text = typeof cardComponent.text === 'string' ? cardComponent.text.trim() : '';
                                        if (text !== '') {
                                            cardEl.appendChild(waPreviewElement('p', 'sw-wa-bubble-header', text));
                                            cardHasContent = true;
                                        } else if (cardComponent.format) {
                                            const label = @json(__('Header media'));
                                            cardEl.appendChild(waPreviewElement('p', 'sw-wa-bubble-media', label + ': ' + String(cardComponent.format).toUpperCase()));
                                            cardHasContent = true;
                                        }
                                        return;
                                    }

                                    if (cardType === 'BODY') {
                                        const text = typeof cardComponent.text === 'string' ? cardComponent.text.trim() : '';
                                        if (text !== '') {
                                            cardEl.appendChild(waPreviewElement('p', 'sw-wa-bubble-text', text));
                                            bodyText += (bodyText ? '\n' : '') + text;
                                            cardHasContent = true;
                                        }
                                        return;
                                    }

                                    if (cardType === 'BUTTONS') {
                                        const buttons = Array.isArray(cardComponent.buttons) ? cardComponent.buttons : [];
                                        const labels = buttons
                                            .map((button) => (button && typeof button === 'object' && typeof button.text === 'string')
                                                ? button.text.trim()
                                                : '')
                                            .filter((label) => label !== '');
                                        if (labels.length > 0) {
                                            const wrap = waPreviewElement('div', 'sw-wa-bubble-buttons');
                                            labels.forEach((label) => wrap.appendChild(waPreviewElement('span', 'sw-wa-bubble-button', label)));
                                            cardEl.appendChild(wrap);
                                            cardHasContent = true;
                                        }
                                    }
                                });

                                if (cardHasContent) {
                                    bubble.appendChild(cardEl);
                                    hasContent = true;
                                }
                            });
                        }
                    });

                    if (!hasContent) {
                        empty(@json(__('Template ini tidak memiliki isi pesan yang bisa ditampilkan.')));
                        return;
                    }

                    waPreviewBody.appendChild(bubble);

                    if (/\{\{\s*[a-zA-Z0-9_]+\s*\}\}/.test(bodyText)) {
                        waPreviewBody.appendChild(waPreviewElement('p', 'sw-wa-preview-note', @json(__('Parameter seperti {{1}} atau {{nama}} diisi otomatis oleh TransSurvey saat CSAT dikirim.'))));
                    }
                };

                const closeWaPicker = () => {
                    if (!waPanel || !waTrigger) return;
                    waPanel.hidden = true;
                    waTrigger.setAttribute('aria-expanded', 'false');
                };

                const openWaPicker = () => {
                    if (!waPanel || !waTrigger) return;
                    waPanel.hidden = false;
                    waTrigger.setAttribute('aria-expanded', 'true');
                    if (waSearch) {
                        waSearch.value = '';
                        waSearch.dispatchEvent(new Event('input'));
                        waSearch.focus();
                    }
                };

                const selectWaOption = (option) => {
                    if (!option || !waId) return;
                    waId.value = option.dataset.value || '';
                    if (waName) waName.value = option.dataset.name || '';
                    if (waMeta) waMeta.value = option.dataset.meta || '';

                    const label = option.querySelector('.sw-wa-picker-option-name')?.textContent?.trim()
                        || option.textContent.trim()
                        || @json(__('Gunakan konfigurasi server / default'));
                    if (waTriggerValue) waTriggerValue.textContent = label;

                    if (waList) {
                        waList.querySelectorAll('.sw-wa-picker-option').forEach((btn) => {
                            const active = btn === option;
                            btn.classList.toggle('is-active', active);
                            btn.setAttribute('aria-selected', active ? 'true' : 'false');
                        });
                    }

                    let parsedMeta = null;
                    try {
                        const parsed = JSON.parse(option.dataset.meta || 'null');
                        parsedMeta = parsed && typeof parsed === 'object' ? parsed : null;
                    } catch (error) {
                        parsedMeta = null;
                    }

                    renderWaPreview(parsedMeta);
                    closeWaPicker();
                    waTrigger?.focus();
                };

                if (waPicker && waTrigger && waPanel && waList) {
                    waTrigger.addEventListener('click', () => {
                        if (waPanel.hidden) openWaPicker();
                        else closeWaPicker();
                    });

                    waList.querySelectorAll('.sw-wa-picker-option').forEach((option) => {
                        option.addEventListener('click', () => selectWaOption(option));
                    });

                    if (waSearch) {
                        waSearch.addEventListener('input', () => {
                            const needle = waSearch.value.trim().toLowerCase();
                            waList.querySelectorAll('.sw-wa-picker-option').forEach((option) => {
                                const text = option.textContent.toLowerCase();
                                option.hidden = needle !== '' && !text.includes(needle);
                            });
                        });
                    }

                    document.addEventListener('click', (event) => {
                        if (!waPanel.hidden && !waPicker.contains(event.target)) closeWaPicker();
                    });

                    document.addEventListener('keydown', (event) => {
                        if (event.key === 'Escape' && !waPanel.hidden) {
                            closeWaPicker();
                            waTrigger.focus();
                        }
                    });

                    const current = waList.querySelector(`.sw-wa-picker-option[data-value="${CSS.escape(waId?.value || '')}"]`)
                        || waList.querySelector('.sw-wa-picker-option');
                    if (current) selectWaOption(current);
                } else {
                    renderWaPreview(null);
                }

                const waHelpDialog = document.getElementById('csat-wa-help-dialog');
                const waHelpOpen = document.querySelector('[data-csat-wa-help-open]');

                if (waHelpDialog && waHelpOpen) {
                    waHelpOpen.addEventListener('click', () => {
                        if (typeof waHelpDialog.showModal === 'function') {
                            if (!waHelpDialog.open) waHelpDialog.showModal();
                        } else {
                            waHelpDialog.setAttribute('open', 'open');
                        }
                    });

                    waHelpDialog.querySelectorAll('[data-csat-wa-help-close]').forEach((button) => {
                        button.addEventListener('click', () => {
                            if (typeof waHelpDialog.close === 'function') waHelpDialog.close();
                            else waHelpDialog.removeAttribute('open');
                        });
                    });

                    waHelpDialog.addEventListener('close', () => waHelpOpen.focus());
                }
            })();
        </script>
    @endif
@endpush
