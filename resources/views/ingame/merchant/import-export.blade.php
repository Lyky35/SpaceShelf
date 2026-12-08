@extends('ingame.layouts.main')
@section('page-viewport')
<meta name="viewport" content="width=device-width, initial-scale=1">
@endsection
@section('content')
<link rel="stylesheet" href="{{ asset('css/auctioneer.css') }}">
<link rel="stylesheet" href="{{ asset('css/import-export.css') }}">
<div id="auctioneer-page" class="maincontent import-export">
    <header class="auction-nav">
        <a href="{{ route('merchant.index') }}" aria-label="{{ __('t_merchant.back') }}">&#8592;</a>
        <h2>{{ __('t_merchant.import_export') }}</h2>
        <a class="ie-inventory" href="{{ route('auction.index', ['from' => 'import-export']) }}#inventory">{{ __('auction.inventory') }}</a>
    </header>
    <p id="ie-notice" role="status" aria-live="polite"></p>
    <button type="button" id="ie-retry" hidden>{{ __('auction.sync') }}</button>
    <div class="auction-columns">
        <section>
            <h3 id="ie-phase">{{ __('import_export.'.$initial['phase']) }}</h3>
            <figure id="ie-figure" hidden><span id="ie-box" aria-hidden="true"></span><img id="ie-image" alt="" hidden><figcaption id="ie-owned" hidden></figcaption></figure>
            <h4 id="ie-name"></h4><p id="ie-effect"></p>
            <p id="ie-price"></p><p>{{ __('import_export.next') }} <time id="ie-next"></time></p>
            <p id="ie-previous"></p>
        </section>
        <section id="ie-payment" hidden>
            <h3>{{ __('import_export.buy') }}</h3>
            <label for="ie-source">{{ __('auction.source') }}</label><select id="ie-source" class="dropdownInitialized"></select>
            @foreach (['metal' => '1', 'crystal' => '1.5', 'deuterium' => '3', 'honor' => '100'] as $key => $rate)
                <div class="ie-resource" data-kind="{{ $key }}">
                    <label for="ie-{{ $key }}">{{ $key === 'honor' ? __('import_export.honor') : __('t_merchant.'.$key) }} ×{{ $rate }}</label>
                    <small>{{ __('auction.balance') }} <b data-balance></b></small>
                    <input id="ie-{{ $key }}" inputmode="numeric" pattern="[0-9]*" maxlength="16" value="0">
                    <button type="button" data-fill>{{ __('auction.fill') }}</button>
                </div>
            @endforeach
            <ul id="ie-lines"></ul>
            <p id="ie-total"></p><p id="ie-difference"></p>
            <div class="auction-actions"><button type="button" id="ie-clear">{{ __('auction.clear') }}</button>
                <button type="button" class="auction-primary" id="ie-buy" disabled>{{ __('import_export.buy') }}</button></div>
        </section>
        <section id="ie-reveal" hidden>
            <h3 id="ie-result-title"></h3><p id="ie-remaining"></p><p id="ie-funds"></p>
            <div class="auction-actions"><button type="button" id="ie-reroll"></button>
                <button type="button" id="ie-claim" class="auction-primary">{{ __('import_export.claim') }}</button>
                <a id="ie-inventory" href="{{ route('auction.index', ['from' => 'import-export']) }}#inventory">{{ __('auction.inventory') }}</a></div>
        </section>
    </div>
    <dialog id="ie-dialog"><h3 id="ie-title"></h3><ul id="ie-review"></ul>
        <div class="auction-actions"><button type="button" id="ie-cancel" autofocus>{{ __('auction.back') }}</button>
            <button type="button" id="ie-submit" class="auction-primary">{{ __('auction.confirm') }}</button></div></dialog>
</div>
@php
    $config = [
        'state' => $initial, 'base' => route('import-export.index'), 'csrf' => csrf_token(), 'user' => $player->getId(),
        'current' => $player->getCurrentPlanetId(), 'locale' => app()->getLocale(), 'inventory' => __('auction.inventory'),
        'text' => __('import_export') + collect(['balance','owned','changed','network','vacation','source','quantity'])->mapWithKeys(fn ($k) => [$k => __('auction.'.$k)])->all(),
        'names' => collect(['metal','crystal','deuterium','dark_matter'])->mapWithKeys(fn ($k) => [$k => __('t_merchant.'.$k)])->all() + ['honor' => __('import_export.honor')],
    ];
@endphp
<script>window.spaceShelfImport = {{ Illuminate\Support\Js::from($config) }};</script>
<script defer src="{{ asset('js/import-export.js') }}"></script>
@endsection
