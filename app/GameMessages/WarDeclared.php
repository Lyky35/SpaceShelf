<?php

namespace OGame\GameMessages;

use OGame\GameMessages\Abstracts\GameMessage;

/**
 * Fork-original: sent to both accounts when a neutral/war state flips to
 * war (manual galaxy declaration or automatic post-attack roll).
 */
class WarDeclared extends GameMessage
{
    protected function initialize(): void
    {
        $this->key = 'war_declared';
        $this->params = ['declarer_name', 'target_name', 'war_end'];
        $this->tab = 'communication';
        $this->subtab = 'information';
    }
}
