@if (empty($movements))
    <p>{{ __('alliance_class.no_movements') }}</p>
@else
    <table class="members zebra" style="width:100%;min-width:500px;">
        <thead><tr>
            @foreach (['remaining', 'mission', 'origin', 'destination', 'ships'] as $column)
                <th>{{ __('alliance_class.' . $column) }}</th>
            @endforeach
        </tr></thead>
        <tbody>
        @foreach ($movements as $movement)
            <tr data-arrival="{{ $movement['display_time'] }}">
                <td class="scan-countdown"></td>
                <td>{{ $movement['mission_type_name'] }}@if ($movement['is_return_trip']) · {{ __('alliance_class.returning') }}@endif</td>
                @foreach (['origin', 'destination'] as $side)
                    <td>
                        <a href="{{ route('galaxy.index', ['galaxy' => $movement[$side]['galaxy'], 'system' => $movement[$side]['system']]) }}">[{{ $movement[$side]['galaxy'] }}:{{ $movement[$side]['system'] }}:{{ $movement[$side]['position'] }}]</a>
                        {{ $movement[$side]['planet_name'] }}
                    </td>
                @endforeach
                <td>{{ number_format($movement['ship_count']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif
