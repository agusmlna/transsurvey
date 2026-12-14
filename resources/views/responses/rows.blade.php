@forelse($rows as $r)
    <tr>
        <td><strong>{{ $r->client->name }}</strong><small>{{ $r->client->project }}</small></td>
        <td>
            @php($agentName = trim((string) ($r->invitation?->agent_name ?: ($r->invitation?->agent_email ?: ($r->invitation?->agent_id ?: '')))))
            {{ $agentName !== '' ? $agentName : '—' }}
        </td>
        <td>{{ $r->survey->title }}</td>
        <td data-order="{{ $r->score ?? -1 }}"><span
                class="badge {{ $r->score !== null && $r->score < 3.5 ? 'amber' : 'green' }}">{{ $r->score === null ? '—' : number_format($r->score, 2) }}
                / 5</span></td>
        <td>
            @forelse ($r->category_scores as $cat => $val)
                <span class="badge {{ $val < 3.5 ? 'amber' : 'green' }} ts-cat-badge">
                    {{ $cat }}: {{ number_format($val, 2) }}
                </span>
            @empty
                —
            @endforelse
        </td>
        <td data-order="{{ $r->submitted_at->timestamp }}">{{ $r->submitted_at->format('d M Y H:i') }}</td>

        @if ($showAction)
            <td>@include('responses.low-rating', ['r' => $r])</td>
        @endif

        <td><a class="icon-link" aria-label="{{ __('Detail respons') }}" href="{{ route('responses.show', $r) }}">↗</a></td>
    </tr>
@empty
    <tr>
        <td colspan="{{ $showAction ? 7 : 6 }}" class="empty">{{ __('Belum ada respons untuk filter ini.') }}</td>
    </tr>
@endforelse
