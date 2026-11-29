<?php

namespace OGame\GameMessages;

use OGame\GameMessages\Abstracts\GameMessage;

class AllianceInviteResponded extends GameMessage
{
    protected function initialize(): void
    {
        $this->key = 'alliance_invite_responded';
        $this->params = ['player_name', 'response'];
        $this->tab = 'communication';
        $this->subtab = 'information';
    }
}
