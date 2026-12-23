<?php

/*
|--------------------------------------------------------------------------
| Directives (quest system) translations
|--------------------------------------------------------------------------
|
| Mission titles, chapter titles, the "Welcome Cadet!" narrator dialogue and the
| sub-step/reward headers below are transcribed verbatim from vanilla OGame
| screenshots (upstream issue #843). Do not "polish" them: they must keep the
| original OGame wording.
|
| Entries marked "NOT verified" are UI strings or content that the available
| vanilla sources do not cover; they were worded to fit the verified layout.
| They must be replaced with the exact original text once more vanilla
| material (e.g. a live ipioverview dump) is available.
*/

return [
    'chapters' => [
        'directive_i' => [
            'title' => 'Directive I – A Sound Economy',
        ],
        'directive_ii' => [
            'title' => 'Directive II – The First Ship',
        ],
        // Best-effort chapter title; verify against original OGame Directive III
        // text when it can be sourced.
        'directive_iii' => [
            'title' => 'Directive III – The Pursuit of Knowledge',
        ],
        // Best-effort chapter title. NOTE: the vanilla Directive IV subtitle
        // IS sourced ("Deep Space", see docs/DIRECTIVES-PLAN.md §1 confirmed
        // chapter names) but the fork's Directive IV content is deliberately
        // defense-themed, so a fitting placeholder subtitle is used; restore
        // the vanilla subtitle together with the real quest data when an
        // ipioverview dump lands.
        'directive_iv' => [
            'title' => 'Directive IV – A Planet Defended',
        ],
        // Best-effort chapter titles; verify against original OGame text when
        // it can be sourced. NOTE: vanilla's Directive VI is the "Alien Life"
        // chapter (lifeforms, unimplemented here); this fork deliberately
        // repurposes the VI slot for a defense-themed chapter - a fork
        // divergence to record.
        'directive_v' => [
            'title' => 'Directive V – A Strong Fleet',
        ],
        'directive_vi' => [
            'title' => 'Directive VI – A World Fortified',
        ],
    ],

    'missions' => [
        'i_welcome_cadet' => [
            'title' => 'Welcome Cadet!',
            'description' => "Welcome Cadet! I'm First Officer Nova, and I'm here to teach you everything you need to know to become a competent intergalactic emperor. I'll guide you through the directives which will get you ahead of the game. Let's get to it!",
            'actions' => [
                'open_overview' => 'Open the mission overview',
            ],
        ],
        // Best-effort Directive I mission titles; verify against original OGame
        // Directive I quest text when it can be sourced. Titles use the exact
        // in-game building/unit names.
        'i_metal_mine' => [
            'title' => 'Metal Mine',
        ],
        'i_crystal_mine' => [
            'title' => 'Crystal Mine',
        ],
        'i_deuterium_synthesizer' => [
            'title' => 'Deuterium Synthesizer',
        ],
        'i_solar_plant' => [
            'title' => 'Solar Plant',
        ],
        'i_metal_storage' => [
            'title' => 'Metal Storage',
        ],
        'i_crystal_storage' => [
            'title' => 'Crystal Storage',
        ],
        'i_deuterium_tank' => [
            'title' => 'Deuterium Tank',
        ],
        'i_solar_satellites' => [
            'title' => 'Solar Satellites',
        ],
        'i_fusion_reactor' => [
            'title' => 'Fusion Reactor',
        ],
        'ii_civilian_ships' => [
            'title' => 'Civilian ships',
        ],
        'ii_research_lab' => [
            'title' => 'Research Lab',
        ],
        'ii_energy_technology' => [
            'title' => 'Energy Technology',
        ],
        'ii_combustion_drives' => [
            'title' => 'Combustion Drives',
        ],
        'ii_robotics_factory' => [
            'title' => 'Robotics Factory',
        ],
        'ii_shipyard' => [
            'title' => 'Shipyard',
        ],
        'ii_small_cargo_ships' => [
            'title' => 'Small Cargo ships',
        ],
        'ii_alliance' => [
            'title' => 'Become part of an alliance',
        ],
        'ii_rename_planet' => [
            'title' => 'Rename a planet',
        ],
        'ii_buddy_request' => [
            'title' => 'Send a buddy request',
        ],
        // Best-effort Directive III mission titles; the chapter itself is not
        // documented upstream. Titles reuse the exact in-game research names.
        'iii_computer_technology' => [
            'title' => 'Computer Technology',
        ],
        'iii_espionage_technology' => [
            'title' => 'Espionage Technology',
        ],
        'iii_weapon_technology' => [
            'title' => 'Weapon Technology',
        ],
        'iii_shielding_technology' => [
            'title' => 'Shield Technology',
        ],
        'iii_armor_technology' => [
            'title' => 'Armour Technology',
        ],
        'iii_laser_technology' => [
            'title' => 'Laser Technology',
        ],
        'iii_ion_technology' => [
            'title' => 'Ion Technology',
        ],
        'iii_hyperspace_technology' => [
            'title' => 'Hyperspace Technology',
        ],
        'iii_impulse_drive' => [
            'title' => 'Impulse Drive',
        ],
        'iii_hyperspace_drive' => [
            'title' => 'Hyperspace Drive',
        ],
        'iii_astrophysics' => [
            'title' => 'Astrophysics',
        ],
        'iii_plasma_technology' => [
            'title' => 'Plasma Technology',
        ],
        'iii_intergalactic_research_network' => [
            'title' => 'Intergalactic Research Network',
        ],
        'iii_graviton_technology' => [
            'title' => 'Graviton Technology',
        ],
        // Best-effort Directive IV mission titles; the chapter itself is not
        // documented upstream. Titles reuse the exact in-game defense
        // structure names.
        'iv_rocket_launcher' => [
            'title' => 'Rocket Launcher',
        ],
        'iv_light_laser' => [
            'title' => 'Light Laser',
        ],
        'iv_heavy_laser' => [
            'title' => 'Heavy Laser',
        ],
        'iv_gauss_cannon' => [
            'title' => 'Gauss Cannon',
        ],
        'iv_ion_cannon' => [
            'title' => 'Ion Cannon',
        ],
        'iv_plasma_turret' => [
            'title' => 'Plasma Turret',
        ],
        'iv_small_shield_dome' => [
            'title' => 'Small Shield Dome',
        ],
        'iv_large_shield_dome' => [
            'title' => 'Large Shield Dome',
        ],
        'iv_anti_ballistic_missile' => [
            'title' => 'Anti-Ballistic Missiles',
        ],
        // Best-effort Directive IV mission title added 2026-12-23 to complete
        // the defense screen list (Interplanetary Missiles were missing).
        'iv_interplanetary_missile' => [
            'title' => 'Interplanetary Missiles',
        ],
        // Best-effort Directive V mission titles; the chapter itself is not
        // documented upstream. "Build N <name>" at the 10/100/1000 held
        // milestones, reusing the exact in-game ship names.
        'v_light_fighter_10' => [
            'title' => 'Build 10 Light Fighters',
        ],
        'v_light_fighter_100' => [
            'title' => 'Build 100 Light Fighters',
        ],
        'v_light_fighter_1000' => [
            'title' => 'Build 1000 Light Fighters',
        ],
        'v_heavy_fighter_10' => [
            'title' => 'Build 10 Heavy Fighters',
        ],
        'v_heavy_fighter_100' => [
            'title' => 'Build 100 Heavy Fighters',
        ],
        'v_heavy_fighter_1000' => [
            'title' => 'Build 1000 Heavy Fighters',
        ],
        'v_cruiser_10' => [
            'title' => 'Build 10 Cruisers',
        ],
        'v_cruiser_100' => [
            'title' => 'Build 100 Cruisers',
        ],
        'v_cruiser_1000' => [
            'title' => 'Build 1000 Cruisers',
        ],
        'v_battle_ship_10' => [
            'title' => 'Build 10 Battleships',
        ],
        'v_battle_ship_100' => [
            'title' => 'Build 100 Battleships',
        ],
        'v_battle_ship_1000' => [
            'title' => 'Build 1000 Battleships',
        ],
        'v_battlecruiser_10' => [
            'title' => 'Build 10 Battlecruisers',
        ],
        'v_battlecruiser_100' => [
            'title' => 'Build 100 Battlecruisers',
        ],
        'v_battlecruiser_1000' => [
            'title' => 'Build 1000 Battlecruisers',
        ],
        'v_bomber_10' => [
            'title' => 'Build 10 Bombers',
        ],
        'v_bomber_100' => [
            'title' => 'Build 100 Bombers',
        ],
        'v_bomber_1000' => [
            'title' => 'Build 1000 Bombers',
        ],
        'v_destroyer_10' => [
            'title' => 'Build 10 Destroyers',
        ],
        'v_destroyer_100' => [
            'title' => 'Build 100 Destroyers',
        ],
        'v_destroyer_1000' => [
            'title' => 'Build 1000 Destroyers',
        ],
        'v_deathstar_10' => [
            'title' => 'Build 10 Deathstars',
        ],
        'v_deathstar_100' => [
            'title' => 'Build 100 Deathstars',
        ],
        'v_deathstar_1000' => [
            'title' => 'Build 1000 Deathstars',
        ],
        'v_reaper_10' => [
            'title' => 'Build 10 Reapers',
        ],
        'v_reaper_100' => [
            'title' => 'Build 100 Reapers',
        ],
        'v_reaper_1000' => [
            'title' => 'Build 1000 Reapers',
        ],
        'v_pathfinder_10' => [
            'title' => 'Build 10 Pathfinders',
        ],
        'v_pathfinder_100' => [
            'title' => 'Build 100 Pathfinders',
        ],
        'v_pathfinder_1000' => [
            'title' => 'Build 1000 Pathfinders',
        ],
        'v_small_cargo_10' => [
            'title' => 'Build 10 Small Cargo ships',
        ],
        'v_small_cargo_100' => [
            'title' => 'Build 100 Small Cargo ships',
        ],
        'v_small_cargo_1000' => [
            'title' => 'Build 1000 Small Cargo ships',
        ],
        'v_large_cargo_10' => [
            'title' => 'Build 10 Large Cargo ships',
        ],
        'v_large_cargo_100' => [
            'title' => 'Build 100 Large Cargo ships',
        ],
        'v_large_cargo_1000' => [
            'title' => 'Build 1000 Large Cargo ships',
        ],
        'v_colony_ship_10' => [
            'title' => 'Build 10 Colony Ships',
        ],
        'v_colony_ship_100' => [
            'title' => 'Build 100 Colony Ships',
        ],
        'v_colony_ship_1000' => [
            'title' => 'Build 1000 Colony Ships',
        ],
        'v_recycler_10' => [
            'title' => 'Build 10 Recyclers',
        ],
        'v_recycler_100' => [
            'title' => 'Build 100 Recyclers',
        ],
        'v_recycler_1000' => [
            'title' => 'Build 1000 Recyclers',
        ],
        'v_espionage_probe_10' => [
            'title' => 'Build 10 Espionage Probes',
        ],
        'v_espionage_probe_100' => [
            'title' => 'Build 100 Espionage Probes',
        ],
        'v_espionage_probe_1000' => [
            'title' => 'Build 1000 Espionage Probes',
        ],
        'v_solar_satellite_10' => [
            'title' => 'Build 10 Solar Satellites',
        ],
        'v_solar_satellite_100' => [
            'title' => 'Build 100 Solar Satellites',
        ],
        'v_solar_satellite_1000' => [
            'title' => 'Build 1000 Solar Satellites',
        ],
        'v_crawler_10' => [
            'title' => 'Build 10 Crawlers',
        ],
        'v_crawler_100' => [
            'title' => 'Build 100 Crawlers',
        ],
        'v_crawler_1000' => [
            'title' => 'Build 1000 Crawlers',
        ],
        // Best-effort Directive VI mission titles; the chapter itself is not
        // documented upstream (vanilla's Directive VI is the "Alien Life"
        // chapter, repurposed by this fork - see the chapter title note above).
        // "Build N <name>" at the 10/100/1000 held milestones, reusing the
        // exact in-game defense structure names.
        'vi_rocket_launcher_10' => [
            'title' => 'Build 10 Rocket Launchers',
        ],
        'vi_rocket_launcher_100' => [
            'title' => 'Build 100 Rocket Launchers',
        ],
        'vi_rocket_launcher_1000' => [
            'title' => 'Build 1000 Rocket Launchers',
        ],
        'vi_light_laser_10' => [
            'title' => 'Build 10 Light Lasers',
        ],
        'vi_light_laser_100' => [
            'title' => 'Build 100 Light Lasers',
        ],
        'vi_light_laser_1000' => [
            'title' => 'Build 1000 Light Lasers',
        ],
        'vi_heavy_laser_10' => [
            'title' => 'Build 10 Heavy Lasers',
        ],
        'vi_heavy_laser_100' => [
            'title' => 'Build 100 Heavy Lasers',
        ],
        'vi_heavy_laser_1000' => [
            'title' => 'Build 1000 Heavy Lasers',
        ],
        'vi_gauss_cannon_10' => [
            'title' => 'Build 10 Gauss Cannons',
        ],
        'vi_gauss_cannon_100' => [
            'title' => 'Build 100 Gauss Cannons',
        ],
        'vi_gauss_cannon_1000' => [
            'title' => 'Build 1000 Gauss Cannons',
        ],
        'vi_ion_cannon_10' => [
            'title' => 'Build 10 Ion Cannons',
        ],
        'vi_ion_cannon_100' => [
            'title' => 'Build 100 Ion Cannons',
        ],
        'vi_ion_cannon_1000' => [
            'title' => 'Build 1000 Ion Cannons',
        ],
        'vi_plasma_turret_10' => [
            'title' => 'Build 10 Plasma Turrets',
        ],
        'vi_plasma_turret_100' => [
            'title' => 'Build 100 Plasma Turrets',
        ],
        'vi_plasma_turret_1000' => [
            'title' => 'Build 1000 Plasma Turrets',
        ],
        'vi_small_shield_dome_10' => [
            'title' => 'Build 10 Small Shield Domes',
        ],
        'vi_small_shield_dome_100' => [
            'title' => 'Build 100 Small Shield Domes',
        ],
        'vi_small_shield_dome_1000' => [
            'title' => 'Build 1000 Small Shield Domes',
        ],
        'vi_large_shield_dome_10' => [
            'title' => 'Build 10 Large Shield Domes',
        ],
        'vi_large_shield_dome_100' => [
            'title' => 'Build 100 Large Shield Domes',
        ],
        'vi_large_shield_dome_1000' => [
            'title' => 'Build 1000 Large Shield Domes',
        ],
        'vi_anti_ballistic_missile_10' => [
            'title' => 'Build 10 Anti-Ballistic Missiles',
        ],
        'vi_anti_ballistic_missile_100' => [
            'title' => 'Build 100 Anti-Ballistic Missiles',
        ],
        'vi_anti_ballistic_missile_1000' => [
            'title' => 'Build 1000 Anti-Ballistic Missiles',
        ],
        'vi_interplanetary_missile_10' => [
            'title' => 'Build 10 Interplanetary Missiles',
        ],
        'vi_interplanetary_missile_100' => [
            'title' => 'Build 100 Interplanetary Missiles',
        ],
        'vi_interplanetary_missile_1000' => [
            'title' => 'Build 1000 Interplanetary Missiles',
        ],
    ],

    'ui' => [
        'complete_the_following_missions' => 'Complete the following missions:',
        'mission_reward_header' => 'For completing the mission you receive:',
        'chapter_reward_header' => 'When you complete this directive, you will receive:',
        'claim_all' => 'Claim All',
        // NOT verified: the state column wording for a claimable mission and the
        // claim button label. "Collected" (claimed state) is verified.
        'collect' => 'Collect',
        'collected' => 'Collected',
        // NOT verified: claim-result feedback strings shown via fadeBox.
        'not_found' => 'Directive not found',
        'already_collected' => 'Reward already collected',
        'not_completed' => 'Mission not completed yet',
    ],
];
