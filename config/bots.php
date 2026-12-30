<?php

/*
|--------------------------------------------------------------------------
| Autonomous bot players (NPCs)
|--------------------------------------------------------------------------
|
| Bots are full game accounts driven by a scheduled heartbeat that mimics a
| player logging in, queueing build/research/ship actions and dispatching
| fleets, then logging off again.
|
| See docs/BOT-AI-PLAN.md for the full design.
|
*/

return [
    // Master switch. When false, the tick command dispatches nothing.
    'enabled' => env('BOTS_ENABLED', true),

    // Maximum number of bot heartbeats to dispatch per scheduler tick.
    'tick_max_dispatch' => 25,

    // Spread dispatched heartbeats over this many seconds so bots do not all
    // wake up in the exact same second.
    'dispatch_spread_seconds' => 40,

    'heartbeat' => [
        // Delay before the very first heartbeat after bot creation (minutes).
        'first_delay_minutes' => [1, 30],

        // Gap between two heartbeats, i.e. how long the bot "stays logged off"
        // (minutes). Randomized per heartbeat to look organic.
        'next_delay_minutes' => [45, 90],

        // How far `bot:tick` pushes next_action_at forward when it dispatches
        // a heartbeat job. This reserves the appointment at dispatch time so
        // a lagging queue worker cannot make the next tick re-dispatch the
        // same bot; if a job is ever lost, the lease simply expires and the
        // bot runs again. Also the duplicate-window used by the heartbeat job
        // to discard stale queued jobs. Must stay well below
        // next_delay_minutes so legitimate heartbeats are never skipped.
        'dispatch_lease_minutes' => 10,
    ],

    /*
    | Population lifecycle (best-effort, NOT documented upstream): keeps a
    | standing pool of bot accounts with organic churn. Bots older than
    | `min_age_days` roll dice once per week (staggered per bot): they go on
    | a multi-day hiatus, hiatuses running 7+ days can turn permanent, and
    | permanently inactive accounts are deleted like lapsed players. Every
    | deletion is refilled with a fresh bot so the pool stays at
    | `target_size`. Hiatused bots keep no fleets moving and play nothing —
    | they just stop logging in.
    */
    'population' => [
        'enabled' => env('BOTS_POPULATION_ENABLED', true),

        // Pool size counted over all non-deleted bots (hiatused included).
        'target_size' => env('BOTS_TARGET_SIZE', 450),

        // Per-bot dice cadence and the minimum account age before a bot can
        // ever go on hiatus.
        'roll_interval_days' => 7,
        'min_age_days' => 7,

        // Combined per-roll odds: long hiatus (7-30 days) is checked first,
        // short hiatus (2-5 days) otherwise.
        'short' => ['chance' => 0.20, 'days' => [2, 5]],
        'long' => ['chance' => 0.05, 'days' => [7, 30]],

        // Bots inside the top `top_rank` of the public highscore only have
        // `chance` to go inactive at all (hidden bots have no rank and get
        // the normal odds). The chance is split proportionally between the
        // short and long hiatus tiers.
        'protected' => ['top_rank' => 25, 'chance' => 0.01],

        // Hard cap on simultaneous hiatused bots (permanent ones included):
        // while at the cap no NEW hiatuses start, but existing hiatuses end
        // and permanent ones still get deleted on schedule.
        'max_hiatus_bots' => 100,

        // A hiatus that reaches `permanent_after_days` rolls this chance to
        // become permanent; permanent accounts are deleted this many days
        // after their hiatus started.
        'permanent_after_days' => 7,
        'permanent_chance' => 0.25,
        'deletion_after_days' => 35,

        // Fresh bots created per population pass to close the gap to
        // target_size (keeps large backfills gentle).
        'top_up_per_pass' => 25,
    ],

    'colonisation' => [
        // Maximum system distance from the home planet a bot will colonize.
        'max_system_distance' => 12,

        // Chance per target search that a bot eyes another galaxy instead
        // of its home one (kept small so local growth stays dominant and
        // cross-galaxy bot presence stays rare/expeditionary).
        'cross_galaxy_chance' => 0.05,
    ],

    // Inter-planet logistics (docs/BOT-AI-PLAN.md §5): ships resources from
    // planets whose storage is nearly full to planets whose construction
    // backlog outgrows their own stock and production.
    'transport' => [
        // A planet only ships out resources when storage saturation of that
        // resource is at or above this fraction.
        'source_saturation' => 0.8,

        // The source keeps at least this fraction of its storage capacity of
        // the shipped resource after the mission leaves.
        'source_keep_fraction' => 0.4,

        // Demand horizon: a planet's stock plus this many hours of production
        // must cover its unfinished queue costs, otherwise the resource is
        // considered scarce on that planet.
        'demand_cover_hours' => 6,

        // Never launch a transport mission carrying less than this total.
        'min_amount' => 5000,

        // Queue at most this many large transports on a source planet per
        // visit when demand exists but no transports are in stock.
        'transporter_batch_size' => 20,

        // Standing transport bank: real players keep cargo idle on every
        // planet, so growth and raid loot never wait on a reactive batch.
        // Targets are harbor-stock based; the "transport_hoarder" habit
        // doubles them. Small cargos are the early-game workhorse: once a
        // planet can build large cargos (shipyard 4 + combustion 6) the
        // bank switches to them — ten times the hold per queue slot — and
        // small cargos stop being queued entirely.
        'small_cargo_target_per_planet' => 2,
        'large_cargo_target_home' => 5,
        'large_cargo_target_colony' => 2,
        'bank_batch_size' => 4,

        // Maximum transport missions dispatched per heartbeat.
        'actions_per_visit' => 1,
    ],

    // Debris harvesting: recyclers mow the fields at the bot's own
    // coordinates AND run salvage trips to battlefields its own reports
    // remember (free money that otherwise decays — or gets vulture-grabbed).
    'recycle' => [
        // Total debris (metal + crystal + deuterium) required before a bot
        // bothers to dispatch recyclers.
        'min_debris_value' => 10000,

        // When debris exists but no recyclers are in stock, queue up to this
        // many recyclers for the next visit.
        'recycler_batch_size' => 3,

        // Maximum recycle missions dispatched per heartbeat. Fleet slots
        // and resting recyclers bound this naturally — the engine refuses
        // a mission at the slot ceiling and every wave needs at least one
        // recycler — so the cap is a sanity rail, not the real limit.
        'actions_per_visit' => 5,

        // Standing salvage corps: keep up to this many recyclers resting in
        // the harbors (planets and moons) so the next battle is harvested
        // the same hour it happens, not one build cycle later. Plenty of
        // hulls — debris fields pay for the standby. The trickle fires at
        // the home planet on corps_build_chance of the visits that did not
        // already order an emergency batch.
        'corps_target' => 4,
        'corps_build_chance' => 0.6,

        // Chance a brain visit skips recycling entirely — humans forget to
        // send the salvage run; it is a habit, not a clock.
        'forget_chance' => 0.15,

        // Eyeballed field size: the compared value is misread by up to
        // +/- this fraction, so a fat field sometimes gets skipped and a
        // crumb field gets a "what the heck" run.
        'value_fuzz' => 0.4,

        // Battlefield cleanup runs: recyclers also harvest debris fields
        // the bot's OWN battle reports or spy reports still remember, as
        // far as this many systems from home (same galaxy). Debris on the
        // bot's own planets and moons is always cleared first; among
        // remembered fields bots chase the richest in reach and will fly
        // the extra distance for a better haul. Reports older than
        // salvage_ttl_hours are not trusted (decay and vultures eat the
        // wreck by then; position 16 is Pathfinders' business).
        'max_system_distance' => 170,
        'salvage_ttl_hours' => 6,

        // The rumor mill (fork-original, best-effort): on this chance a
        // visit "hears" where the galaxy's wreckage is richest and flies
        // recyclers to the biggest live debris field in range — the one
        // gated exception to the reports-only salvage rule above. Most
        // visits still go only where their own reports vouch for a field;
        // own coordinates and already-reported fields are never doubled
        // up. 0 disables the rumor mill entirely.
        'peek_chance' => 0.2,
    ],

    // Crawlers boost mine production (each crawler adds 0.02%, effective only
    // up to the engine's cap of 8 crawlers per total mine level).
    'harvest' => [
        // Usable crawlers per total mine level — must match the bonus cap in
        // the production calculation, do not raise above it.
        'crawlers_per_mine_level' => 8,

        // Crawler batch size queued per visit.
        'batch_size' => 10,

        // Chance an eligible visit even considers crawler orders. The
        // usable cap sits far above any starter stock (8 per mine level),
        // so an every-visit builder spends whole shipyard visits on the
        // same hull while mines and labs wait. The dice keep the trickle
        // going without the crawl queue dominating production; pending
        // orders already count toward the cap, so the yard never doubles
        // up past it. 1.0 restores the old every-visit build, 0 disables.
        'crawler_build_chance' => 0.35,
    ],

    // Auctioneer (fork-original, best-effort — NOT a documented upstream
    // mechanic): the universe's hourly item auctions. Bots are casual about
    // them — one interest roll per item decides whether an account shows up
    // at all, and a showing account always bids the smallest amount that
    // would take the lead, never more than a slice of its stockpile, and at
    // most `max_bids_per_day` times per calendar day.
    'auctioneer' => [
        // Master switch for the auction policy.
        'enabled' => true,

        // Chance a bot wants a given item. Rolled once per (bot, item) and
        // stable for the whole round, so this is the share of the population
        // that chases each auction — not a per-heartbeat roll.
        'participation_chance' => 0.10,

        // A bid never commits more than this fraction of the bot's combined
        // metal/crystal/deuterium (priced with the auction's own weights);
        // bids that would break the cap are skipped.
        'resource_cap' => 0.25,

        // At most this many bids per calendar day: a bot that already won
        // something today sits out the rest of the day's rounds.
        'max_bids_per_day' => 1,
    ],

    // Item usage (fork-original, best-effort — NOT a documented upstream
    // mechanic): auction winnings would otherwise pile up unused, so the
    // inventory policy spends them the way an active player would. Resource
    // boosters go on the bot's best production planet; queue robots (kraken,
    // detroid, newtron) are only spent when the matching queue is at least
    // as long as the robot's reduction, so a 6-hour robot is never burned on
    // a 30-minute job. A robot with no matching queue — nothing being built,
    // researched or produced there — simply waits in the inventory.
    'inventory' => [
        // Master switch for the inventory policy.
        'enabled' => true,
    ],

    //
    // War & espionage AI (phase 3, docs/BOT-AI-PLAN.md §5).
    //
    // Fleet saving, an espionage scouting loop and personality-scaled loot
    // raids. All war "memory" (cooldowns, avoid lists, intel freshness) is
    // derived from the game's own tables — outgoing fleet missions, battle
    // reports and espionage reports — so no bot-specific persistence is
    // needed.
    //
    'war' => [
        // Master switch for the war policy.
        'enabled' => true,

        // Personality profiles with aggression at or above this value scout;
        // only profiles at or above `min_aggression_attack` ever raid.
        'min_aggression_spy' => 0.2,
        'min_aggression_attack' => 0.4,

        // Chance per heartbeat to attempt a raid: personality aggression
        // times this scale, as a percentage. With 0.4 the general (0.9)
        // raids on roughly a third of visits, the discoverer (0.35) rarely
        // and the collector (0.3) never passes the attack gate above.
        'raid_probability_scale' => 0.4,

        // Salvage-first raiding (fork-original, best-effort, NOT documented
        // upstream): bots whose profile is listed here hold their raids
        // until they own at least one recycler resting in their harbors. A
        // raid without recyclers turns every kill into a debris field
        // nobody harvests — and a resting recycler rides the strike fleet
        // as the debris escort (attack.recycler_escort_max), so with hulls
        // in harbor the battlefield is looted the hour the fight ends. The
        // standing salvage corps (bots.recycle) is what builds the first
        // hull; until it exists, listed bots scout but do not raid. Resting
        // stock only: recyclers away on salvage runs do not count, which
        // briefly pauses raiding while the harvest is in progress.
        'salvage_first' => [
            'enabled' => true,
            'profiles' => ['general'],
        ],

        // Interplanetary missile strikes. When a scouted target is worth
        // raiding but the battle sim says the fleet would lose, aggressive
        // personalities drop an IGM salvo on its defense and try again
        // later — loot survives the missiles, the guns that blocked the
        // raid do not. UtilityBrain banks the missiles (see the military
        // block); only personalities at or above `min_aggression` fire.
        'missiles' => [
            'min_aggression' => 0.5,

            // Chance per raid visit (when the fleet found nothing it could
            // win) to fire one volley.
            'probability' => 0.35,

            // Maximum IGMs fired per volley, and the minimum bank worth
            // spending — a lone missile or two is not worth the launch.
            'volley_size' => 10,
            'volley_min' => 4,

            // How many raid-favored but undefendable targets to keep track
            // of per visit as missile candidates.
            'max_soft_targets' => 2,
        ],

        'spy' => [
            // Minimum effective espionage level to bother launching probes.
            'min_espionage_level' => 1,

            // Human probe sizing per mission, weighted lottery: a single
            // ping for a quick resources peek, the textbook 2 for the ship
            // list, 3 when the defense layout matters (engine tiers: 2+
            // probes reveal ships, 3+ reveal defense — minus counter-
            // espionage losses, so under-provisioning yields partial intel).
            // Leaned to the cheap end: lone pings and textbook 2s dominate,
            // deep 3-probe scans are the rare mood — every probe sent is a
            // probe counter-espionage can eat.
            'probe_choices' => [1 => 45, 2 => 40, 3 => 15],

            // Keep up to this many probes in stock across all planets; the
            // brain builds them on the home planet when below target.
            'probe_stock_target' => 3,

            // Chance an eligible visit queues another probe. The scouting
            // loop loses probes to counter-espionage, and refilling every
            // visit turns production into a crystal treadmill (1000 crystal
            // a probe, a dozen probes a day for an active loop). The dice
            // keep production a trickle below the loss rate, so the stock
            // settles into a thin, self-sustaining supply. 1.0 restores the
            // old every-visit build.
            'probe_build_chance' => 0.25,

            // Absolute ceiling on probe production (fork-original,
            // best-effort): once a bot's probe supply — probes in stock,
            // orders still pending in the shipyard, and probes in flight on
            // its own missions — reaches this number, no further probe is
            // ever queued, whatever the stock target above says. A safety
            // rail against probe hoarding.
            'probe_hard_cap' => 25,

            // Re-scan coordinates whose intel is older than this (hours);
            // each check jitters the deadline by +/- ttl_jitter so refresh
            // times never march on a metronome. A day, not half a day: the
            // loop refreshes each coordinate at most once a day.
            'intel_ttl_hours' => 24,
            'ttl_jitter' => 0.25,

            // Only consider planets within this many systems of any owned
            // planet.
            'max_system_distance' => 5,

            // Maximum spy missions dispatched per heartbeat.
            'actions_per_visit' => 1,

            // Chance a brain visit skips scouting entirely — the loop is
            // a habit, not a clock, and humans forget. A quarter of visits
            // skip: scouting is a sparing habit, not a daily routine.
            'forget_chance' => 0.25,

            // Scouting intensity per profile: the share of non-forgotten
            // visits that actually scout. Collectors turtle — rare pings,
            // mostly at sleeping neighbours (the scan ranks AFK targets
            // first anyway); generals scout every visit they do not forget;
            // discoverers keep a middle cadence. Profiles without an entry
            // scout every non-forgotten visit (1.0).
            'activity' => [
                'collector' => 0.3,
                'general' => 1.0,
                'discoverer' => 0.7,
            ],

            // Greedier scan order: rich neighbours get probed first
            // (war partners always ahead of that, score x fat random
            // factor inside the rest so it never becomes a deterministic
            // rich-list crawl).
            'scan_score_bias' => true,
        ],

        // Far-hunt layer (fork-original, best-effort, NOT documented
        // upstream): aggressive personalities widen the scan ring beyond
        // `spy.max_system_distance` to bully weak prey farther from home.
        // Beyond the normal ring only targets clearly weaker than ourselves
        // qualify — the loot score band's floor is waived there, small
        // fish are the whole point — and the usual intel gate plus battle
        // sim still decide whether the far sighting turns into a raid.
        'hunt' => [
            // Only personalities at or above this aggression hunt far.
            // The general (0.9) always qualifies; discoverers (0.35)
            // and collectors (0.3) never do, even at top jitter.
            'min_aggression' => 0.6,

            // Extra systems added to the scan ring for hunters.
            'extra_system_distance' => 10,

            // Far-ring targets must score at most this multiple of our own
            // general score — "good win potential" as the scan sees it;
            // the battle sim has the final say.
            'score_ceiling_factor' => 0.6,
        ],

        // Upward-scouting (fork-original, best-effort, NOT documented
        // upstream): bots also eye neighbours scoring ABOVE the loot score
        // band's ceiling — the rich neighbour gets probed, and whenever
        // the battle sim says the strike fleet can break through, it gets
        // raided and then worked like a loot pig on the fast farm clock.
        // The interest cap keeps obsession with unreachable whales down:
        // beyond it even scouting is daydreaming.
        'upward' => [
            'enabled' => true,

            // Scout and raid targets up to this multiple of our own
            // general score (0 disables the layer's extra reach).
            'max_score_multiple' => 25,
        ],

        // Farming AFK accounts (fork-original, best-effort, NOT documented
        // upstream): players who have not logged in for `inactive_days`
        // (the same 7-day signal the galaxy grid shows humans, read from
        // the public last-login column) are everyone's prey — even the
        // mild profiles take a swipe when the dice agree. Defended farms
        // get missile softening first, and the harvest repeats (through
        // the usual intel refresh + battle-sim gates) until the reports
        // stop showing loot worth a launch.
        'farm' => [
            'enabled' => true,

            // Days without login before an account counts as farmable.
            'inactive_days' => 7,

            // Personalities at or above this aggression may farm (the
            // mild profiles still never attack active targets).
            'min_aggression' => 0.2,

            // Extra dice per visit, rolled only when the normal raid dice
            // failed AND at least one AFK account is in the scan queue.
            'raid_chance' => 0.5,

            // AFK targets are exempt from the loot score band's FLOOR
            // (weak prey is the point); the ceiling still protects from
            // whale-poking.
            'waive_score_floor' => true,

            // Retarget cooldown against AFK accounts and upward-scouted
            // rich prey (peacetime default is 12 h) — loot pigs get
            // circled back the same day.
            'cooldown_hours' => 4,

            // AFK targets bypass the 48 h avoid list: a farmer facing a
            // defended base answers with missile softening, not fear.
            // The battle sim still gates every fleet launch.
            'ignore_avoid_list' => true,

            // Softening a defended AFK account or upward-scouted rich
            // target draws a missile salvo with this chance per visit
            // (vs the standard 35 % for active in-band targets) —
            // personalities at missiles.min_aggression only.
            'missile_chance' => 0.6,

            // Loot floor for AFK targets (vs loot.min_value): farm them
            // until the reports show nothing worth collecting.
            'min_loot' => 2000,

            // Cargo raids on confirmed empty bases (fork-original,
            // best-effort, NOT documented upstream): when the latest deep
            // report on an AFK farm shows no ships and no defenses, the
            // transport bank flies the loot run alone — no war fleet, no
            // battle to simulate, nothing to lose but the fuel. Shallow or
            // stale intel never qualifies: transports must never fly blind.
            'cargo_raid' => true,
        ],

        'loot' => [
            // Minimum resources + debris (from the latest own spy report)
            // worth launching an attack over.
            'min_value' => 20000,

            // Only raid players whose general score is within this relative
            // band of our own score (0.2..2.5 means targets scoring 20%..250%
            // of ours). Prevents whale-poking and infinite farming of one
            // helpless account.
            'score_band' => [0.2, 2.5],

            // Score ceiling for targets while we have no score yet (fresh
            // bots): only raid accounts that are clearly below mid game.
            'unranked_max_score' => 50000,
        ],

        'protect' => [
            // Humans inside this highscore rank AND at or above
            // `human_min_score` are never scouted or raided — protects the
            // leaderboard. Bots are always fair game. The score floor
            // matters on small worlds where every account technically
            // ranks top-N.
            'human_top_rank' => 10,
            'human_min_score' => 100000,
        ],

        'attack' => [
            // Intel-bound battle sims: the bot fights the picture its last
            // spy report drew, never the live base. Reports are misread by
            // this much at most once they sit for the full TTL (unit counts
            // fuzz up to +/- this fraction of the age ratio) — the wider
            // band is where bots walk into fights their intel "should"
            // have warned about, exactly like humans misreading old scans.
            'intel_drift' => 0.35,

            // When the best report never reached the ships/defense tier,
            // the bot eyeballs the target like a human attacking on feel:
            // no parked fleet assumed, guns estimated as
            // target general score x this factor (spread over cheap
            // rocket launchers and light lasers).
            'intel_defense_factor' => 0.3,

            // Chance to shrug off a losing simulation and send the strike
            // fleet anyway — overconfidence is human. Rolled once per
            // target per visit.
            'gamble_chance' => 0.08,

            // Minimum battle-simulation win probability before committing to
            // an attack (sample-averaged, see sim_samples).
            'success_chance' => 0.7,

            // PhpBattleEngine samples per sizing attempt; combat is RNG so a
            // single sim cannot be trusted. Five samples let the win chance
            // clear `success_chance` at 4/5, three could only ever pass by
            // sweeping all sims (0/33/67/100% granularity).
            'sim_samples' => 5,

            // Fractions of the strike planet's military stock to try, smallest
            // first; the smallest fraction meeting success_chance is sent, so
            // soft loot targets never draw the whole navy. The largest
            // fraction decides whether a target counts as undefendable
            // (missile volley candidates), so keep it last.
            'fleet_fractions' => [0.2, 0.4, 0.8],

            // Never raid the same coordinate again within this many hours
            // (derived from our own outgoing attack missions).
            'cooldown_hours' => 12,

            // After a raid that returned having lost at least this fraction
            // of the dispatched fleet, skip the coordinate for this many
            // hours (derived from our attack missions and their returns).
            'avoid_loss_ratio' => 0.3,
            'avoid_hours' => 48,

            // Minimum military unit count worth dispatching as a strike
            // fleet; planets without one are ignored as strike origins.
            'min_strike_size' => 10,

            // Battle-sim budget per heartbeat: stop evaluating targets
            // after this many have been simulated.
            'max_sim_targets' => 3,

            // Maximum attack missions dispatched per heartbeat.
            'actions_per_visit' => 1,
        ],

        'save_fleet' => [
            // Fly the military fleet away when our own fleet plus defense
            // sample a win chance below this ratio against the incoming
            // attack (plain attacks AND ACS attack fleets): to another
            // owned planet (transport), or to deep space as an expedition
            // when we only have one planet and have researched astrophysics.
            'min_win_chance' => 0.3,

            // Chance that an endangered planet actually attempts the save
            // when everything else lines up. Humans do not always notice
            // (or bother to) — a roll above this and the fleet sits put.
            // Endangered planets still count as unsafe havens either way.
            'attempt_chance' => 0.4,

            // Ignore incoming attack fleets smaller than this many units.
            'min_threat_size' => 10,

            // Do not bother evacuating fleets smaller than this many units.
            'min_fleet_size' => 5,

            // Maximum fleet-save missions dispatched per heartbeat.
            'actions_per_visit' => 1,
        ],

        // Ally garrisons (fork-original, best-effort — NOT a documented
        // vanilla mechanic, docs/DIPLOMACY-PLAN.md step D-10): when an
        // alliance mate's planet takes an incoming attack the bot parks
        // its military fleet on the victim via an ACS Defend (mission 5)
        // hold — but only when the fleet physically arrives before the
        // attackers do.
        'garrison' => [
            // Master switch for ally garrisoning.
            'enabled' => true,

            // Ignore incoming attack fleets smaller than this many units.
            'min_threat_size' => 10,

            // The garrison itself must be at least this many units strong.
            'min_fleet_size' => 5,

            // Hours the fleet holds at the ally planet before flying home.
            'hold_hours' => 12,

            // Maximum garrison missions dispatched per heartbeat.
            'actions_per_visit' => 1,
        ],

        // Joint ACS raids (fork-original, best-effort — NOT a documented
        // vanilla mechanic, docs/DIPLOMACY-PLAN.md step D-10): a raiding
        // alliance officer wraps a fresh attack into a fleet union and
        // invites alliance mates whose 100 %-speed arrival would still
        // fit the union delay window; invited bots answer on a later
        // heartbeat with their own attack if they can make the window.
        'acs' => [
            // Master switch for leading AND joining fleet unions.
            'enabled' => true,

            // Only personalities at or above this aggression lead unions;
            // quieter alliance mates only ever join unions (generals lead,
            // everybody else follows).
            'min_aggression_lead' => 0.7,

            // Maximum invites per union (vanilla caps unions at 5 players,
            // the leader takes one slot).
            'max_invites' => 4,

            // Joining allies dispatch at least this many strike units.
            'min_join_strike' => 10,

            // Maximum union-join missions dispatched per heartbeat.
            'actions_per_visit' => 1,
        ],

        // Fork-original diplomacy layer (best-effort, NOT documented
        // upstream): neutral/war states between account pairs, declared
        // after attacks and honoured by the war policy's targeting.
        'diplomacy' => [
            // Chance the attacked side declares war after the attacker WON
            // (their fleet came back as the clear victor).
            'declare_chance_win' => 0.8,

            // Chance the attacked side declares war after a FAILED attack.
            'declare_chance_loss' => 0.5,

            // Declared wars last this many days, then the scheduler resets
            // the pair to neutral. Wars are locked for the full duration.
            'war_days' => 7,

            // Recently-attacked retarget cooldown applied to war partners
            // instead of the regular `attack.cooldown_hours` window.
            'war_retarget_hours' => 4,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Bot alliances (fork-original, best-effort — NOT a documented vanilla
    | mechanic)
    |--------------------------------------------------------------------------
    |
    | The bot diplomacy pass groups alliance-less bots that share a war
    | enemy and founds a themed alliance around them. See
    | docs/DIPLOMACY-PLAN.md step D-7.
    |
    */

    'alliance' => [
        // Master switch for the founding pass (spaceshelf:bot:diplomacy).
        'enabled' => env('BOTS_ALLIANCE_ENABLED', true),

        // Minimum number of alliance-less bots at war with the same enemy
        // required before a founding is attempted.
        'min_group_size' => 2,

        // Combined general score the group must reach before an alliance
        // gets founded — stops two freshly spawned midgets from teaming up.
        'min_found_score' => 5000,

        // Hard ceiling on alliance membership for bot-founded alliances;
        // enforced on applications, invitation acceptance, and the invite
        // pass.
        'max_members' => 24,

        // Maximum pending invitations a bot alliance keeps out at any time.
        'max_invites' => 12,

        // Leaving rule: non-founder bots outside the top `leave_top_protected`
        // members by general score roll `leave_chance` every `leave_roll_days`
        // days to quit the alliance (the normal leave cooldown applies).
        'leave_chance' => 0.1,
        'leave_roll_days' => 7,
        'leave_top_protected' => 6,

        // Inactive-member sweep (fork-original, best-effort — NOT documented
        // upstream): bot alliances remove members that went quiet so they do
        // not carry dead weight — bots on a population hiatus (the
        // inactive_since flag) and humans past `player_days` without any
        // recorded activity (users.time; an unset clock counts as never
        // active). Humans in vacation mode are never swept. Runs in the bot
        // diplomacy pass; the founder anchors and is never removed.
        'inactive_sweep' => [
            'enabled' => true,

            // Days without recorded activity after which a human member is
            // removed; mirrors PlayerService::isInactive()'s 7-day rule.
            'player_days' => 7,
        ],

        // Word lists for the alliance name generator; names are built as
        // "Prefix Suffix" (e.g. "Void Nebula"). Keep the words short:
        // alliance names cap at 30 characters, and the rank family reuses
        // the suffix.
        'name_prefixes' => [
            'Astral', 'Astro', 'Comet', 'Crimson', 'Dark', 'Eclipse', 'Iron',
            'Lunar', 'Nova', 'Orbital', 'Pulsar', 'Quantum', 'Solar', 'Star',
            'Stellar', 'Void',
        ],
        'name_suffixes' => [
            'Accord', 'Armada', 'Ascend', 'Astra', 'Coalition', 'Command',
            'Dominion', 'Fleet', 'Legion', 'Nebula', 'Pact', 'Prime',
            'Syndicate', 'Trine', 'Vanguard',
        ],

        // Rank ladder titles, strongest first; each rank is named from the
        // alliance's suffix ("Nebula Command" / "Nebula Officers" /
        // "Nebula Recruits").
        'rank_titles' => ['Command', 'Officers', 'Recruits'],

        // Victimization founding path (fork-original, best-effort — NOT
        // documented upstream): a bot hit by a STRONGER attacker within the
        // window seeks a defensive pact with weaker, non-raiding peers.
        // Victims attacked by the same enemy may found jointly; a victim left
        // over founds alone. Coexists with the shared-war-enemy path above —
        // both run in one founding pass and share the claimed-bot set.
        'victimization' => [
            'enabled' => env('BOTS_ALLIANCE_VICTIMIZATION_ENABLED', true),

            // How far back an arrived attack/ACS mission counts as "was
            // attacked by a stronger bot/player".
            'attack_window_days' => 7,

            // The attacker must out-score the victim by at least this factor
            // (1.0 = any strictly stronger attacker qualifies).
            'attacker_stronger_factor' => 1.0,

            // A lone victim (no qualifying shared-attacker group) may found
            // its own alliance and then invite peers into it.
            'allow_solo' => true,

            // "Similar or lower score" invite band: an invitee must score at
            // least this fraction of the founder's and at most the founder's.
            'invitee_score_floor_factor' => 0.5,

            // Score-band candidates the invite pass considers per alliance
            // before the pending-invite and membership caps trim it further.
            'invite_candidate_limit' => 50,
        ],
    ],

    'economy' => [
        // Target share of total resource production per resource. The brain
        // mines whichever resource lags behind this ratio the most.
        'targets' => [
            'metal' => 2.4,
            'crystal' => 1.2,
            'deuterium' => 0.4,
        ],

        // When resource storage exceeds this fraction of its capacity, a
        // corresponding storage building gets priority.
        'storage_build_saturation' => 0.85,

        // Below this energy-satisfaction factor (0-100) power plants are built.
        'energy_floor_factor' => 100,

        // From this solar plant level on, energy-starved planets also
        // consider the fusion reactor as the parallel power candidate.
        'fusion_min_solar_level' => 8,

        // From this solar plant level on, the power grid is considered sorted
        // and the build order shifts to the infrastructure trio (robot
        // factory, shipyard, research lab) while they are below their pacing
        // targets — economy drops to second priority. 0 disables the shift.
        'infrastructure_solar_level' => 17,

        // Once robot factory, shipyard and research lab all reach this level
        // on a planet, the trio stops being prioritised: the fleet, defense
        // and research phases claim the stockpile first and the economy
        // structures follow, with further trio levels back at plain pacing
        // scores. 0 disables the hand-off.
        'infrastructure_maturity_level' => 9,

        // Maximum number of buildings/research/units a bot queues per visit.
        'build_actions_per_visit' => 3,

        // Never spend more than (1 - reserve_fraction) of stockpiled resources
        // in a single heartbeat.
        'reserve_fraction' => 0.1,

        // Rough OGame pacing rule: one robot factory per N mine levels.
        'robot_factory_ratio' => 10,
    ],

    // Persistent per-bot quirks, picked at creation and stored with the bot
    // (see PersonalityFactory). They give same-profile bots human-ish build
    // texture instead of pure number jitter. The brain applies them as small,
    // bounded modifiers — see UtilityBrain for what each one does.
    'habits' => [
        'pool' => ['solar_eager', 'hoarder', 'transport_hoarder', 'fodder_first'],

        // Chance a freshly created bot gets a second habit on top of its first.
        'double_chance_percent' => 30,
    ],

    'research' => [
        // Research order. The first affordable + researchable item wins, so
        // the vanilla expansion chain leads: impulse drive 3 plus espionage
        // 4 plus a level-3 lab gate astrophysics, which is what opens colony
        // slots (colonisation) and expedition gates. Items whose
        // prerequisites are unmet or which are too expensive just fall
        // through the list, so a fresh bot still self-paces on computer and
        // energy tech while it saves up for the chain. The last two entries
        // are the endgame lines (hyperspace drive and graviton gate the
        // battlestar and deathstar hulls) — they lead nowhere else in the
        // list, so without them a whole bot population sits at level 0.
        'priority' => [
            'impulse_drive',
            'espionage_technology',
            'astrophysics',
            'computer_technology',
            'energy_technology',
            'laser_technology',
            'combustion_drive',
            'hyperspace_technology',
            'weapon_technology',
            'shielding_technology',
            'armor_technology',
            'ion_technology',
            'plasma_technology',
            'intergalactic_research_network',
            'hyperspace_drive',
            'graviton_technology',
        ],

        // Hard caps per research, scaled by personality (see below).
        'caps' => [
            'energy_technology' => 17,
            'computer_technology' => 15,
            'astrophysics' => 20,
            'impulse_drive' => 10,
            'combustion_drive' => 10,
            'hyperspace_technology' => 10,
            'espionage_technology' => 8,
            'weapon_technology' => 15,
            'shielding_technology' => 15,
            'armor_technology' => 15,
            'laser_technology' => 12,
            'ion_technology' => 8,
            'plasma_technology' => 6,
            'intergalactic_research_network' => 6,
            // Endgame lines: fixed caps (no personality scaling) — just
            // enough depth to unlock the hulls behind them.
            'hyperspace_drive' => 6,
            'graviton_technology' => 1,
        ],

        // Which personality trait scales which research group's cap. Defense
        // tech (turret tiers, shields) follows defense_bias; weapons and the
        // drive technologies (which also gate fighters) follow aggression.
        // Espionage tracks research drive instead: astrophysics requires
        // espionage level 4, so an aggression-scaled cap would sink passive
        // profiles below the astrophysics gate for good.
        'cap_scaling' => [
            'economy' => [
                'group' => [
                    'energy_technology', 'computer_technology', 'astrophysics',
                    'intergalactic_research_network',
                ],
                'trait' => 'researchDrive',
            ],
            'defense' => [
                'group' => [
                    'laser_technology', 'shielding_technology', 'armor_technology',
                    'ion_technology',
                ],
                'trait' => 'defenseBias',
            ],
            'fleet' => [
                'group' => [
                    'weapon_technology', 'plasma_technology', 'impulse_drive',
                    'combustion_drive', 'hyperspace_technology',
                ],
                'trait' => 'aggression',
            ],
            'intel' => [
                'group' => [
                    'espionage_technology',
                ],
                'trait' => 'researchDrive',
            ],
        ],
    ],

    'military' => [
        // Standing fleet target: 200 * military_share * planet_count units.
        'unit_value_base' => 200,

        // Number of combat units to queue at once when below target.
        'batch_size' => 5,

        // Relative weights of which hull a standing-fleet batch draws,
        // per behavior profile. The draw is a weighted lottery without
        // replacement and the first hull that is unlocked and affordable
        // wins — a locked or unaffordable draw falls through to the next
        // candidate, so a young yard still fields whatever it can build.
        'fleet_mix' => [
            // Collector: the turtle fleet — cruisers and battleships
            // carry the weight and deathstars are the rare endgame
            // pick; the light hulls are token draws. Reapers are
            // General-class locked, so they never appear here.
            'collector' => [
                'cruiser' => 38,
                'battle_ship' => 30,
                'deathstar' => 14,
                'light_fighter' => 5,
                'heavy_fighter' => 4,
                'battlecruiser' => 4,
                'bomber' => 3,
                'destroyer' => 2,
            ],
            // General: the hunter fleet — whatever works while the yard
            // is young; once the big hulls unlock they take the bulk of
            // the batches and the light lines, reapers included, become
            // the occasional top-up.
            'general' => [
                'cruiser' => 20,
                'battle_ship' => 18,
                'battlecruiser' => 15,
                'bomber' => 14,
                'destroyer' => 13,
                'light_fighter' => 8,
                'heavy_fighter' => 7,
                'reaper' => 5,
            ],
            // Discoverer: the balanced fleet — cruisers, battleships and
            // battlecruisers lead, but the light lines stay in regular
            // rotation.
            'discoverer' => [
                'cruiser' => 22,
                'battle_ship' => 20,
                'battlecruiser' => 18,
                'light_fighter' => 14,
                'heavy_fighter' => 12,
                'bomber' => 8,
                'destroyer' => 6,
            ],
        ],

        // Per-planet defense target: defense_bias * defense_unit_base units.
        // This is the flat floor — the depth layer (domes, ABMs) unlocks at
        // it, and the growing bar below is built on top of it.
        'defense_unit_base' => 120,

        // Strength scaling: a bot's military ambition grows with its
        // general score. The score sets a multiplier — 1 + score /
        // strength_score_scale — applied to the combat defense bar and the
        // standing fleet target, so the stronger and higher-scoring a bot
        // gets, the more defenses and fleets it aims for. Every point of
        // score pushes the ambition curve up with it, so the yard never
        // truly finishes. Pin to 0 for the old flat behaviour (targets stay
        // at defense_unit_base * bias and unit_value_base * share).
        'strength_score_scale' => 100000,

        // Number of defense units to queue at once when below target.
        'defense_batch_size' => 10,

        // Personalities below this defense bias never build planetary defense.
        'defense_min_bias' => 0.2,

        // Minimum defense bias for the depth layer (shield domes, ABM stock)
        // on top of the combat tiers. Token-defense personalities (Generals,
        // jittered up to ~0.29) stay below it: their missile silo is saved
        // for the interplanetary bank the war policy spends, and domes are
        // turtle tech the fleet-first profiles do not buy. The floor sits
        // between the General and Discoverer jitter bands (~0.29 / ~0.34).
        'defense_depth_min_bias' => 0.3,

        // Defense depth, once the combat tier target holds: shield domes
        // (each dome shields the whole defense stack one extra regenerating
        // round in the original game) and an anti-ballistic missile stock.
        // The engine stores ABMs in the missile silo (10 slots per level)
        // and requires silo level 2 to build them, so the brain raises the
        // silo to abm_silo_level before ordering missiles.
        'shield_dome_target' => 2,
        'abm_target' => 20,
        'abm_silo_level' => 2,

        // Interplanetary missile bank for aggressive personalities: they
        // raise a missile silo to igm_silo_level (the engine only lets them
        // build IGMs from level 4) and keep up to igm_stock_target IGMs in
        // it, in igm_batch_size doses, after the ABM stock took its slots.
        // The war policy spends them on raid targets the fleet sim says
        // would lose — "can't win with the fleet, lob missiles anyway".
        'igm_stock_target' => 10,
        'igm_batch_size' => 5,
        'igm_silo_level' => 4,
    ],

    // Moon play: every owned moon gets this facility line built out, and
    // defensive personalities also garrison half their planetary combat
    // defense there. Moons produce nothing, so transportResources() ships
    // the plan's cost from storage-saturated planets.
    'moon' => [
        'lunar_base_target' => 3,
        'sensor_phalanx_target' => 1,
        'robot_factory_target' => 2,
        'shipyard_target' => 2,
    ],

    // Class ships: the engine builds the Reaper only for Generals and the
    // Pathfinder only for Discoverers (ObjectService::objectCharacterClassMet).
    // The brain keeps a small pack of them on the home planet: reapers raise
    // the war policy's raid ceiling, pathfinders feed the expedition policy's
    // salvage loop and double its Dark Matter finds.
    'classships' => [
        'reaper_stock_target' => 2,
        'pathfinder_stock_target' => 3,
    ],

    // Behavior classes. See docs/BOT-AI-PLAN.md:
    // - collector: bunker worlds, heavy defense, tiny mostly passive fleet
    // - general:   fleet building over everything, token planetary defense
    // - discoverer: balanced mix of some fleet and some defense
    'personalities' => [
        'collector' => [
            // Aggression here only paces fleet-group research: drives are
            // needed for colony ships (impulse 3) and fighters (combustion 1)
            // even for defensive empires. The tiny fleet is enforced by
            // military_share.
            'aggression' => 0.3,
            'colonisation_bias' => 0.4,
            'military_share' => 0.04,
            // Bunker identity: the flat defense floor and the score-scaled
            // bar ride this bias, doubled from the old 0.9 so collectors
            // fortify twice as hard. The dynamic strength factor keeps
            // scaling on top (1 + score / strength_score_scale).
            'defense_bias' => 1.8,
            'research_drive' => 1.0,
        ],
        'general' => [
            'aggression' => 0.9,
            'colonisation_bias' => 0.8,
            'military_share' => 0.55,
            // Modest but real planetary defense, doubled from the old token
            // 0.25: the fleet is still the primary shield (military_share
            // carries that), but worlds now hold a score-scaled turret floor
            // of their own. The base sits above defense_depth_min_bias even
            // after the creation jitter, so generals also stock the dome and
            // ABM layer (ABMs capped at abm_target) once the floor holds.
            'defense_bias' => 0.5,
            'research_drive' => 0.85,
        ],
        'discoverer' => [
            'aggression' => 0.35,
            'colonisation_bias' => 1.0,
            'military_share' => 0.3,
            // Doubled with the other profiles: explorers fortify the
            // colonies they leave behind, and the dynamic strength factor
            // keeps scaling the bar on top (1 + score / strength_score_scale).
            'defense_bias' => 0.8,
            'research_drive' => 1.0,
        ],
    ],

    // Deep space expeditions (docs/BOT-AI-PLAN.md §6). Every profile with
    // astrophysics explores, but Discoverers do it constantly: their class
    // bonus is +2 expedition slots and half the expedition combat risk.
    // This loop is also the bots' only Dark Matter income, which in turn
    // funds the officer hiring policy below.
    'expedition' => [
        'enabled' => true,

        // Chance per brain visit to send an expedition when a slot is
        // free, astrophysics allows it and the fuel is there.
        'probability' => [
            'collector' => 0.4,
            'general' => 0.7,
            'discoverer' => 1.0,
        ],

        // Share of the harbour's strike fleet sent along (15% is inside
        // the plan's 15-25% band; deep space fights can eat the fleet,
        // so keep this well below what a war would need).
        'fleet_share' => 0.15,
        'min_fleet_size' => 4,

        // The launch planet must still hold this much deuterium after
        // paying for the round trip — the war machine's fuel reserve.
        'deuterium_reserve' => 1000,

        // Do not redispatch within this many hours of a fleet coming
        // home; instant return-to-expedition re-rolls look machine-made.
        // The fleet sits in deep space for exactly its astrophysics level
        // in hours, so this only paces the gap between expeditions.
        'redispatch_cooldown_hours' => 4,

        // One Pathfinder rides along when the harbour holds more than
        // this many — it doubles expedition Dark Matter finds (original
        // OGame Pathfinder bonus), while the reserve stays home for the
        // position-16 salvage loop below.
        'pathfinder_reserve' => 1,

        // Debris from expedition battles settles at position 16 and only
        // Pathfinders can harvest it. Bots salvage whatever they happen
        // to have in harbour (expedition ship rewards, later Pathfinder
        // production once the class-ship item lands).
        'debris' => [
            'enabled' => true,
            'min_value' => 10000,
            'actions_per_visit' => 1,
        ],
    ],

    // Officer hiring (docs/BOT-AI-PLAN.md §7). Bots keep one key officer
    // hired via Dark Matter; no DM income yet beyond the initial signup bonus
    // and expedition rewards, so hiring naturally throttles itself.
    'officers' => [
        // Officer each behavior profile keeps hired. Commanding Staff
        // (buy-all) and Commander (pure UI perks) are never bought.
        'profile_mapping' => [
            'collector' => 'geologist',   // +10% mine production on the bunker worlds
            'general' => 'admiral',       // +2 fleet slots, better tactical retreat
            'discoverer' => 'technocrat', // -25% research time, +2 espionage levels
        ],

        // Renew the officer only once its period is down to this many days.
        'renew_within_days' => 2,

        // Never spend Dark Matter that would leave the bot below this reserve.
        'dm_reserve' => 1000,
    ],
];
