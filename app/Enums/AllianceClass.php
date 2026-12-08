<?php

namespace OGame\Enums;

enum AllianceClass: int
{
    case WARRIOR = 1;
    case TRADER = 2;
    case RESEARCHER = 3;

    public function label(): string
    {
        return __(match ($this) {
            self::WARRIOR => 'Alliance Warrior',
            self::TRADER => 'Alliance Trader',
            self::RESEARCHER => 'Alliance Researcher',
        });
    }

    public function sprite(): string
    {
        return match ($this) {
            self::WARRIOR => 'warrior', self::TRADER => 'trader', self::RESEARCHER => 'explorer',
        };
    }

    public function icon(): string
    {
        return 'img/alliance/' . match ($this) {
            self::WARRIOR => 'f2435fcc1304b0d181323254d3d3ec.png',
            self::TRADER => '02614bfe12340c2d8f89ce58ad83c7.png',
            self::RESEARCHER => 'bb0ff2146d93887ff9bf2a14a25a45.png',
        };
    }
}
