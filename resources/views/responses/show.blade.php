@extends('layouts.app')
@section('title', __('Detail Respons'))
@section('heading', $response->client->name)
@section('subtitle', $response->survey->title)
@section('actions')<a class="btn" href="{{ route('responses.index') }}">
    {{ __('Kembali') }}</a>@endsection
@section('content')<div class="detail-score"><strong>{{ $response->score === null ? '—' : number_format($response->score, 2) }}
            <small>/ 5</small></strong>
        <div>{{ __('Skor kepuasan') }}<small>{{ __('Dikirim') }} {{ $response->submitted_at->format('d M Y H:i') }} WIB</small></div>
    </div>
    <section class="panel form-panel">
        @foreach ($response->answers as $a)
            <div class="answer-detail"><span class="eyebrow">{{ $a->category }}</span>
                <h3>{{ $loop->iteration }}. {{ $a->question_text }}</h3>
                <p>{{ $a->value !== null && $a->value !== '' ? $a->value : __('Tidak diisi') }}{{ $a->type === 'rating' && $a->value ? ' / 5' : '' }}
                </p>
                @if ($a->comment)
                    <blockquote>{{ $a->comment }}</blockquote>
                @endif
            </div>
        @endforeach
    </section>
    @if (! empty($agent))
        <section class="panel form-panel">
            <span class="eyebrow">{{ __('Tiket TransCXP') }}</span>
            <h3>{{ __('Agent penangani') }}</h3>
            <p><strong>{{ $agent['name'] !== '' ? $agent['name'] : ($agent['email'] !== '' ? $agent['email'] : $agent['id']) }}</strong></p>
            @if ($agent['email'] !== '')
                <p>{{ $agent['email'] }}</p>
            @endif
            @if ($agent['id'] !== '')
                <small class="csat-template-desc">{{ __('ID agent') }}: {{ $agent['id'] }}</small>
            @endif
        </section>
    @endif
    @if ($response->followUp)
        <div class="notice">{{ __('Respons ini memiliki tindak lanjut.') }} @if (auth()->user()->isAdmin())
                <a href="{{ route('followups.edit', $response->followUp) }}">{{ __('Kelola tindak lanjut →') }}</a>
            @endif
        </div>
    @endif @endsection
