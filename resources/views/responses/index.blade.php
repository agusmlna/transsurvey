@extends('layouts.app')
@section('title', __('Respons'))
@section('heading', __('Suara dari klien Anda'))
@section('subtitle', __('Baca masukan dan pahami pengalaman mereka, termasuk status pengisian CSAT.'))
@section('actions')<a class="btn" href="{{ route('reports.csv', request()->query()) }}">{{ __('↓ Ekspor CSV / Excel') }}</a>@endsection
@section('content')@include('layouts.filters')
    @php($tabQuery = request()->except(['type', 'page', 'csat_page', 'csat_status', 'survey_id']))
    <nav class="ts-tabs" aria-label="{{ __('Jenis survei') }}">
        <a href="{{ route('responses.index', $tabQuery + ['type' => 'csat']) }}" class="{{ $tab === 'csat' ? 'is-active' : '' }}" @if ($tab === 'csat') aria-current="page" @endif>{{ __('CSAT') }}</a>
        <a href="{{ route('responses.index', $tabQuery + ['type' => 'client']) }}" class="{{ $tab === 'client' ? 'is-active' : '' }}" @if ($tab === 'client') aria-current="page" @endif>{{ __('Survei client') }}</a>
    </nav>

    @if ($tab === 'client')
        <section class="panel">
            <div class="panel-heading">
                <h2>{{ __('Semua respons') }} <span class="count">{{ $responses->total() }}</span></h2>
            </div>@include('layouts.response-table', ['rows' => $responses, 'showAction' => true])
        </section><div data-table-fallback="responses-table">{{ $responses->links() }}</div>
    @else
        <section class="panel">
            <div class="panel-heading">
                <div>
                    <h2>{{ __('Status pengisian CSAT') }}</h2>
                    <p>{{ __('Admin dapat memantau tiket yang sudah dikirim, sudah diisi, dan hasil penilaiannya.') }}</p>
                </div>
                <span class="badge blue">{{ $csatInvitations->total() }} {{ __('undangan') }}</span>
            </div>
            @include('csat.status-table', [
                'csatInvitations' => $csatInvitations,
                'csatStatus' => $csatStatus,
                'interactiveTables' => true,
                'withScore' => true,
                'hideStatusFilter' => true,
            ])
        </section>
    @endif
@endsection
