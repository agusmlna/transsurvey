@php($showAction = $showAction ?? false)
<div class="table-wrap">
    <table id="{{ $showAction ? 'responses-table' : 'recent-responses-table' }}" class="ts-data-table" data-ts-table
        @if ($showAction) data-server-table="responses" @endif aria-label="{{ __('Daftar respons') }}">
        <thead>
            <tr>
                <th>{{ __('Klien / proyek') }}</th>
                <th>{{ __('Agent') }}</th>
                <th>{{ __('Kuesioner') }}</th>
                <th>{{ __('Skor') }}</th>
                <th data-dt-order="disable">{{ __('Skor per kategori') }}</th>
                <th>{{ __('Tanggal') }}</th>
                @if ($showAction)
                    <th data-dt-order="disable">{{ __('Tindakan') }}</th>
                @endif
                <th data-dt-order="disable">Detail</th>
            </tr>
        </thead>
        <tbody>
            @include('responses.rows')
        </tbody>
    </table>
</div>

@if ($showAction)
    @include('responses.modal-script')
@endif
