<?php

namespace OGame\GameMessages;

use OGame\GameMessages\Abstracts\GameMessage;

class AllianceInviteReceived extends GameMessage
{
    protected function initialize(): void
    {
        $this->key = 'alliance_invite_received';
        $this->params = ['alliance_name', 'inviter_name'];
        $this->tab = 'communication';
        $this->subtab = 'information';
    }
}
