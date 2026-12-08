@php
    $classState = app(\OGame\Services\AllianceClassService::class)->state($player->getUser());
@endphp
<link rel="stylesheet" href="{{ asset('css/alliance-classes.css') }}?v=1">
<div id="allianceclassselection">
    <div class="content">
        <h2>{{ __('t_ingame.alliance.select_class_title') }}</h2>
        <p id="alliance-class-status" role="status" aria-live="polite"></p>
        <div class="allianceclass boxes">
            @foreach (\OGame\Enums\AllianceClass::cases() as $class)
                @php
                    $prefix = match ($class->value) { 1 => 'warrior', 2 => 'trader', 3 => 'researcher' };
                    $bonusCount = match ($class->value) { 1 => 4, 2 => 5, 3 => 3 };
                @endphp
                <div class="allianceclass box" data-class-id="{{ $class->value }}" style="height:auto;min-height:380px;padding-bottom:12px;">
                    <div class="sprite allianceclass large {{ $class->sprite() }}"></div>
                    <div class="boxClassBoni">
                        <h2>{{ $class->label() }}</h2>
                        <ul>
                            @for ($i = 1; $i <= $bonusCount; $i++)
                                <li class="allianceclass bonus">{{ __('t_ingame.alliance.' . $prefix . '_bonus_' . $i) }}</li>
                            @endfor
                        </ul>
                    </div>
                    <div style="clear:both;padding:8px;display:flex;flex-direction:column;gap:6px;">
                        <strong class="current-class" hidden>{{ __('alliance_class.active') }}</strong>
                        <span class="class-stock"></span>
                        @foreach (['free', 'use', 'buy_use', 'buy'] as $action)
                            <button type="button" class="btn_blue class-action" data-action="{{ $action }}">{{ __('alliance_class.' . $action) }}@if (str_starts_with($action, 'buy')) · {{ number_format($classState['price']) }} {{ __('Dark Matter') }}@endif</button>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>
<script>
window.allianceClassConfig = {
    state: @json($classState),
    names: @json(collect(\OGame\Enums\AllianceClass::cases())->mapWithKeys(fn ($class) => [$class->value => $class->label()])),
    text: @json(trans('alliance_class')),
    stateUrl: @json(route('alliance-class.state')),
    actionUrl: @json(route('alliance-class.operate')),
    token: @json(csrf_token())
};
</script>
<script src="{{ asset('js/alliance-classes.js') }}?v=1"></script>
