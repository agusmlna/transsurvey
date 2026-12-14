    @php($low = $r->answers->filter(fn($a) => $a->type === 'rating' && $a->value !== null && $a->value !== '' && (int) $a->value <= 3)->values())
    <button type="button" class="btn" data-modal-open="low-{{ $r->id }}">
        {{ __('Lihat rating rendah (') }}{{ $low->count() }})
    </button>

    <div class="modal-overlay" id="low-{{ $r->id }}" hidden>
        <div class="modal-box" role="dialog" aria-modal="true">
            <div class="modal-head">
                <div>
                    <h2>{{ $r->client->name }}</h2>
                    <small>{{ $r->survey->title }} · {{ $r->submitted_at->format('d M Y H:i') }}</small>
                </div>
                <button type="button" class="icon-link" data-modal-close aria-label="{{ __('Tutup') }}">✕</button>
            </div>

            <div class="modal-respondent">
                <span class="eyebrow">{{ __('DIISI OLEH') }}</span>
                <strong>{{ $r->invitation?->recipient_name ?? '—' }}</strong>
                @if ($r->invitation?->recipient_email)
                    <small>{{ $r->invitation->recipient_email }}</small>
                @endif
            </div>

            <div class="modal-content">
                @forelse($low as $a)
                    <div class="answer-detail">
                        <span class="eyebrow">{{ $a->category }}</span>
                        <h3>{{ $a->question_text }}</h3>
                        <p>{{ $a->value }} / 5</p>
                        @if ($a->comment)
                            <blockquote>{{ $a->comment }}</blockquote>
                        @endif
                    </div>
                @empty
                    <div class="empty">{{ __('Tidak ada rating rendah pada respons ini.') }}</div>
                @endforelse
            </div>
        </div>
    </div>
