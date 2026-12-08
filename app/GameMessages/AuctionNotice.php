<?php

namespace OGame\GameMessages;

use OGame\GameMessages\Abstracts\GameMessage;
use OGame\Services\Auction\AuctionCatalog;

class AuctionNotice extends GameMessage
{
    protected function initialize(): void
    {
        $this->key = 'auction_notice';
        $this->params = ['event', 'item', 'version'];
        $this->tab = 'economy';
        $this->subtab = 'economy';
    }

    public function getFrom(): string
    {
        return __('t_merchant.auctioneer');
    }

    public function getSubject(): string
    {
        return __('auction.'.($this->message->params['event'] ?? ''));
    }

    public function getBody(): string
    {
        $key = (string) ($this->message->params['item'] ?? '');
        $version = (int) ($this->message->params['version'] ?? 0);
        // Render the lot name only when it is still part of the catalog, so a
        // stale notice cannot break the message list.
        $lot = $version === 1 && isset(AuctionCatalog::items()[$key])
            ? ' · '.AuctionCatalog::display($key, $version)['name']
            : '';

        return e($this->getSubject().$lot).' <a href="'.e(route('auction.index').'#inventory').'">'.e(__('auction.inventory')).'</a>';
    }
}
