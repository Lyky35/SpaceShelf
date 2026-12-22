<?php

namespace OGame\GameMessages;

use OGame\GameMessages\Abstracts\ExpeditionGameMessage;

class ExpeditionGainItem extends ExpeditionGameMessage
{
    /**
     * The base key for the message.
     * @var string
     */
    protected static string $baseKey = 'expedition_gain_item';

    /**
     * This controls the number of possible message variations. These should be added to the language files.
     * E.g. if this is 2, then the following message keys should be added to the language files:
     * - t_messages.expedition_gain_item.body.1
     * - t_messages.expedition_gain_item.body.2
     *
     * When increasing this number, make sure to add the english translations for the new message keys.
     *
     * Variation ids are append-only and pinned per grant source:
     * - 1: peaceful items find (the items outcome)
     * - 2: battle trophy, granted for winning an expedition battle against aliens (gold item)
     * - 3: battle salvage, granted for losing an expedition battle but keeping the fleet (bronze item)
     * - 4: Best Picture contest prize, granted by the daily
     *      spaceshelf:scheduler:award-best-picture-winner draw for an
     *      expedition super-nova photo entry
     *
     * @var int
     */
    protected static int $numberOfVariations = 4;
}
