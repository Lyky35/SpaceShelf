@if ($alliance->alliance_class)
    @php($badgeClass = \OGame\Enums\AllianceClass::from($alliance->alliance_class))
    <img src="{{ asset($badgeClass->icon()) }}" alt="" width="20" height="20" style="vertical-align:middle;">
    {{ $badgeClass->label() }}
@else
    {{ __('alliance_class.unselected') }}
@endif
