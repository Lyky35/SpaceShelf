<?php

namespace OGame\Http\Controllers;

use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use OGame\Services\Auction\AuctionRobots;

class ShopController extends OGameController
{
    public function index(): View
    {
        $this->setBodyId('shop');
        return view('ingame.shop.index', [
            'shopItems' => AuctionRobots::items(),
            'ownedItems' => DB::table('player_items')->where('user_id', auth()->id())
                ->selectRaw('item_key, SUM(quantity) AS quantity')->groupBy('item_key')->pluck('quantity', 'item_key'),
        ]);
    }
}
