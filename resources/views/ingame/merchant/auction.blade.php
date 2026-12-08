@extends('ingame.layouts.main')
@section('page-viewport')
<meta name="viewport" content="width=device-width, initial-scale=1">
@endsection
@section('content')
<link rel="stylesheet" href="{{ asset('css/auctioneer.css') }}">
<div id="auctioneer-page" class="maincontent">
    <header class="auction-nav">
        <a href="{{ route('merchant.index') }}" aria-label="{{ __('t_merchant.back') }}">&#8592;</a>
        <h2>{{ __('t_merchant.auctioneer') }}</h2>
        <time id="au-clock"></time>
        <a href="#inventory">{{ __('auction.inventory') }}</a>
    </header>
    <p id="au-notice" role="status" aria-live="polite"></p>
    <button id="au-retry" hidden>{{ __('auction.sync') }}</button>
    <div id="au-market">
        <div class="auction-columns">
            <section class="auction-lot">
                <h3 id="au-phase"></h3>
                <figure id="au-figure" hidden><img id="au-image" width="140" height="140" alt=""><figcaption id="au-owned"></figcaption></figure>
                <h4 id="au-name"></h4><p id="au-effect"></p><p id="au-time"></p>
                <dl id="au-facts">
                    @foreach (['opening','highest','leader','count'] as $key)
                        <dt>{{ __('auction.'.$key) }}</dt><dd id="au-{{ $key }}"></dd>
                    @endforeach
                </dl>
                <a href="#inventory" id="au-won" hidden>{{ __('auction.won') }}</a>
            </section>
            <section id="au-payment">
                <h3>{{ __('auction.bid') }}</h3>
                <label for="au-source">{{ __('auction.source') }}</label><select id="au-source" class="dropdownInitialized"></select>
                @foreach (['metal' => '1', 'crystal' => '1.5', 'deuterium' => '3'] as $resource => $rate)
                    <div class="auction-resource" data-resource="{{ $resource }}">
                        <label for="au-input-{{ $resource }}">{{ __('t_merchant.'.$resource) }} ×{{ $rate }}</label>
                        <small>{{ __('auction.balance') }} <b data-balance></b></small>
                        <input type="range" min="0" step="1" value="0" data-range aria-label="{{ __('t_merchant.'.$resource) }}">
                        <input id="au-input-{{ $resource }}" inputmode="numeric" pattern="[0-9]*" data-amount value="0">
                        <button type="button" data-max>{{ __('auction.maximum') }}</button>
                        <button type="button" data-fill>{{ __('auction.fill') }}</button>
                    </div>
                @endforeach
                <ul id="au-draft-lines"></ul>
                <dl>
                    @foreach (['mine','minimum','needed','draft','after','missing'] as $key)
                        <dt>{{ __('auction.'.$key) }}</dt><dd id="au-{{ $key }}"></dd>
                    @endforeach
                </dl>
                <div class="auction-actions"><button id="au-clear">{{ __('auction.clear') }}</button>
                    <button id="au-bid" class="auction-primary" disabled>{{ __('auction.bid') }}</button></div>
            </section>
        </div>
        <section><h3>{{ __('auction.history') }}</h3><ul id="au-history"></ul><button id="au-more">{{ __('auction.more') }}</button></section>
    </div>
    <section id="au-inventory" hidden><h3>{{ __('auction.inventory') }}</h3><ul id="au-items"></ul>
        <a href="{{ request('from') === 'import-export' ? route('import-export.index') : '#market' }}">{{ __('t_merchant.back') }}</a></section>
    <dialog id="au-confirm"><form method="dialog">
        <h3 id="au-dialog-title"></h3><div id="au-review"></div>
        <div class="auction-actions"><button value="cancel" autofocus>{{ __('auction.back') }}</button>
            <button id="au-submit" value="submit" class="auction-primary">{{ __('auction.confirm') }}</button></div>
    </form></dialog>
</div>
@php
    $auctionConfig = [
        'state' => $initial, 'base' => route('auction.index'), 'csrf' => csrf_token(), 'locale' => app()->getLocale(),
        'user' => $player->getId(), 'current' => $player->getCurrentPlanetId(), 'text' => __('auction'),
        'resources' => collect(['metal','crystal','deuterium'])->mapWithKeys(fn ($r) => [$r => __('t_merchant.'.$r)]),
    ];
@endphp
<script>window.spaceShelfAuction = {{ Illuminate\Support\Js::from($auctionConfig) }};</script>
<script src="{{ asset('js/auctioneer.js') }}" defer></script>
@endsection
