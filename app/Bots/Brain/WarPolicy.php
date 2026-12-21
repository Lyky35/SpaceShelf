<?php

namespace OGame\Bots\Brain;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use OGame\Bots\BotRegistry;
use OGame\Bots\Personality;
use OGame\Factories\GameMissionFactory;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\GameMessages\FleetUnionInvite as FleetUnionInviteMessage;
use OGame\GameMissions\BattleEngine\Models\AttackerFleet;
use OGame\GameMissions\BattleEngine\Models\DefenderFleet;
use OGame\GameMissions\BattleEngine\PhpBattleEngine;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\AllianceMember;
use OGame\Models\AllianceRank;
use OGame\Models\Enums\PlanetType;
use OGame\Models\EspionageReport;
use OGame\Models\FleetMission;
use OGame\Models\FleetUnion;
use OGame\Models\FleetUnionInvite;
use OGame\Models\Highscore;
use OGame\Models\Planet;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Models\User;
use OGame\Services\DiplomacyService;
use OGame\Services\FleetMissionService;
use OGame\Services\FleetUnionService;
use OGame\Services\MessageService;
use OGame\Services\ObjectService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use OGame\Services\SettingsService;
use RuntimeException;
use Throwable;

/**
 * Phase 3 war policy (docs/BOT-AI-PLAN.md §5): fleet saving on incoming
 * attacks, an espionage scouting loop and personality-scaled loot raids.
 *
 * All war "memory" — attack cooldowns, avoid lists and intel freshness — is
 * derived from the game's own tables (fleet missions, espionage reports and
 * their messages), so the policy carries no bot-specific persistence.
 */
final class WarPolicy
{
    private const MISSION_TYPE_ATTACK = 1;
    private const MISSION_TYPE_ACS_ATTACK = 2;
    private const MISSION_TYPE_TRANSPORT = 3;
    private const MISSION_TYPE_ACS_DEFEND = 5;
    private const MISSION_TYPE_ESPIONAGE = 6;
    private const MISSION_TYPE_MISSILE = 10;
    private const MISSION_TYPE_EXPEDITION = 15;

    /**
     * Candidate scan memo for one brain visit: the spy loop and the raid
     * loop share a single scan; each still shuffles and ranks the queue
     * for itself.
     *
     * @var array<int, WarTarget>|null
     */
    private ?array $scanMemo = null;

    /**
     * Strike-capable military ships, strongest machine first. The raid and
     * evacuation fleets are assembled from the harbor counts of these.
     *
     * @var array<int, string>
     */
    private const STRIKE_SHIPS = [
        'battlecruiser',
        'battle_ship',
        'destroyer',
        'cruiser',
        'bomber',
        'reaper',
        'heavy_fighter',
        'light_fighter',
    ];

    public function __construct(
        private PlanetServiceFactory $planetServiceFactory,
        private PlayerServiceFactory $playerServiceFactory,
    ) {
    }

    /**
     * Run one pass of the war policy: save endangered fleets, garrison
     * attacked alliance mates, scout with probes, answer fleet union
     * invites, and raid when the roll of the dice and the battle
     * simulation agree. Returns the number of fleet missions dispatched.
     */
    public function conduct(BrainSnapshot $snapshot, Personality $personality): int
    {
        if (!config('bots.war.enabled', true)) {
            return 0;
        }

        $this->scanMemo = null;

        $actions = $this->saveFleets($snapshot);
        $actions += $this->garrisonAllies($snapshot);
        $actions += $this->spy($snapshot, $personality);
        $actions += $this->respondToUnionInvites($snapshot);
        $actions += $this->raid($snapshot, $personality);

        return $actions;
    }

    /**
     * Fleet save: when an incoming hostile fleet would beat our fleet plus
     * defense on a planet, fly the military ships to a safe haven instead of
     * feeding them to defense. ACS attack fleets count as threats too (they
     * arrive as separate mission rows and are simulated as one combined
     * battle), and the save itself only gets attempted `attempt_chance` of
     * the time — a human does not always notice or bother.
     */
    private function saveFleets(BrainSnapshot $snapshot): int
    {
        $minThreat = (int) config('bots.war.save_fleet.min_threat_size', 10);
        $minFleet = (int) config('bots.war.save_fleet.min_fleet_size', 5);
        $minWin = (float) config('bots.war.save_fleet.min_win_chance', 0.3);
        $maxMissions = (int) config('bots.war.save_fleet.actions_per_visit', 1);
        $attemptChance = (float) config('bots.war.save_fleet.attempt_chance', 0.4);
        $samples = (int) config('bots.war.attack.sim_samples', 3);
        $now = (int) Date::now()->timestamp;
        $player = $snapshot->player;
        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $player]);

        /** @var array<int, array<int, FleetMission>> $threats */
        $threats = [];
        foreach ($snapshot->planets as $planet) {
            $incoming = FleetMission::where('planet_id_to', $planet->getPlanetId())
                ->whereIn('mission_type', [self::MISSION_TYPE_ATTACK, self::MISSION_TYPE_ACS_ATTACK])
                ->where('processed', 0)
                ->where('canceled', 0)
                ->where('time_arrival', '>', $now)
                ->where('user_id', '!=', $player->getId())
                ->get();

            foreach ($incoming as $mission) {
                $threats[$planet->getPlanetId()][] = $mission;
            }
        }

        $missions = 0;
        foreach ($snapshot->planets as $planet) {
            if ($missions >= $maxMissions) {
                break;
            }

            $incoming = $threats[$planet->getPlanetId()] ?? [];
            if ($incoming === []) {
                continue;
            }

            // Not every endangered fleet gets saved — endangered planets
            // still contaminate the safe-haven map below either way.
            if (random_int(1, 100) > (int) round($attemptChance * 100)) {
                continue;
            }

            $fleet = $this->strikeFleet($planet, 1.0);
            if ($fleet->getAmount() < $minFleet) {
                continue;
            }

            // Salvage gear flies with the battle fleet: recyclers are far
            // too expensive to let sit in the harbor of a planet about to
            // get glassed (and useless in its harbor afterwards).
            $recyclers = $planet->getShipUnits()->getAmountByMachineName('recycler');
            if ($recyclers > 0) {
                $fleet->addUnit(ObjectService::getUnitObjectByMachineName('recycler'), $recyclers);
            }

            // Simulate all threats to this planet at once; they arrive at
            // roughly the same time and would fight us together.
            $attackers = [];
            foreach ($incoming as $mission) {
                if ($fleetMissionService->getFleetUnitCount($mission) < $minThreat) {
                    continue;
                }

                $attackers[] = AttackerFleet::fromFleetMission(
                    $mission,
                    $fleetMissionService,
                    $this->playerServiceFactory,
                    true,
                );
            }

            if ($attackers === []) {
                continue;
            }

            // battleWinChance is the attackers' perspective: hold ground if
            // we can win the remaining share of samples, flee otherwise.
            if ($this->battleWinChance($planet, $attackers, $samples) < 1.0 - $minWin) {
                continue;
            }

            if ($this->dispatchFleetAway($snapshot, $planet, $fleet, $threats)) {
                $missions++;
            }
        }

        return $missions;
    }

    /**
     * Fly a planet's military fleet to another owned planet without incoming
     * hostiles; when we have nowhere to shelter, use a deep space expedition
     * instead of sitting still and dying.
     *
     * @param array<int, array<int, FleetMission>> $threats Planet id to incoming missions.
     */
    private function dispatchFleetAway(
        BrainSnapshot $snapshot,
        PlanetService $from,
        UnitCollection $fleet,
        array $threats,
    ): bool {
        foreach ($snapshot->planets as $candidate) {
            if (
                $candidate->getPlanetId() === $from->getPlanetId() ||
                isset($threats[$candidate->getPlanetId()])
            ) {
                continue;
            }

            return $this->dispatchMission(
                $from,
                self::MISSION_TYPE_TRANSPORT,
                $candidate->getPlanetCoordinates(),
                PlanetType::Planet,
                $fleet,
            ) !== null;
        }

        $home = $from->getPlanetCoordinates();
        $player = $from->getPlayer();

        // Deep space shelter requires astrophysics, same as any expedition.
        if ($player === null || $player->getResearchLevel('astrophysics') < 1) {
            return false;
        }

        return $this->dispatchMission(
            $from,
            self::MISSION_TYPE_EXPEDITION,
            new Coordinate($home->galaxy, $home->system, 16),
            PlanetType::DeepSpace,
            $fleet,
        ) !== null;
    }

    /**
     * Ally garrison (fork-original, best-effort — NOT documented upstream,
     * docs/DIPLOMACY-PLAN.md step D-10): when an alliance mate's planet
     * takes an incoming attack, park our military fleet on the victim with
     * an ACS Defend hold — but only when the fleet physically arrives
     * before the attackers do, so it actually fights the battle instead of
     * saluting an empty crater.
     */
    private function garrisonAllies(BrainSnapshot $snapshot): int
    {
        if (!config('bots.war.garrison.enabled', true)) {
            return 0;
        }

        if (!resolve(SettingsService::class)->allianceCombatSystemOn()) {
            return 0;
        }

        $player = $snapshot->player;
        $member = AllianceMember::query()->where('user_id', $player->getId())->first();

        if ($member === null) {
            return 0;
        }

        $minThreat = (int) config('bots.war.garrison.min_threat_size', 10);
        $minFleet = (int) config('bots.war.garrison.min_fleet_size', 5);
        $holdHours = max(1, (int) config('bots.war.garrison.hold_hours', 12));
        $maxMissions = (int) config('bots.war.garrison.actions_per_visit', 1);
        $now = (int) Date::now()->timestamp;
        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $player]);

        /** @var array<int, array{coordinate: Coordinate, type: PlanetType, earliest: int}> $requests */
        $requests = [];

        $allyPlanets = Planet::query()
            ->where('user_id', '!=', $player->getId())
            ->where('destroyed', 0)
            ->whereIn('user_id', AllianceMember::query()->where('alliance_id', $member->alliance_id)->pluck('user_id'))
            ->get();

        foreach ($allyPlanets as $row) {
            $incoming = FleetMission::query()
                ->where('planet_id_to', $row->id)
                ->whereIn('mission_type', [self::MISSION_TYPE_ATTACK, self::MISSION_TYPE_ACS_ATTACK])
                ->where('processed', 0)
                ->where('canceled', 0)
                ->where('time_arrival', '>', $now)
                ->where('user_id', '!=', $player->getId())
                ->get();

            if ($incoming->isEmpty()) {
                continue;
            }

            $size = 0;
            $earliest = PHP_INT_MAX;

            foreach ($incoming as $mission) {
                $size += $fleetMissionService->getFleetUnitCount($mission);
                $earliest = min($earliest, (int) $mission->time_arrival);
            }

            if ($size < $minThreat) {
                continue;
            }

            $coordinate = new Coordinate((int) $row->galaxy, (int) $row->system, (int) $row->planet);
            $planetType = PlanetType::from((int) $row->planet_type);

            // One garrison per coordinate; a second fleet would only feed the
            // same battle one ship at a time.
            if ($this->hasActiveMission($player, $coordinate, self::MISSION_TYPE_ACS_DEFEND)) {
                continue;
            }

            $requests[] = ['coordinate' => $coordinate, 'type' => $planetType, 'earliest' => $earliest];
        }

        if ($requests === []) {
            return 0;
        }

        // Garrison from the planet with the biggest military stock.
        $from = null;
        $bestFleet = 0;

        foreach ($snapshot->planets as $planet) {
            $amount = $this->strikeFleet($planet, 1.0)->getAmount();
            if ($amount >= $minFleet && $amount > $bestFleet) {
                $from = $planet;
                $bestFleet = $amount;
            }
        }

        if ($from === null) {
            return 0;
        }

        $fleet = $this->strikeFleet($from, 1.0);

        // Pre-check with the mission's own (holding) speed class so the ETA
        // below matches what the dispatch will actually fly.
        $acsDefend = GameMissionFactory::getMissionById(self::MISSION_TYPE_ACS_DEFEND, []);

        // Closest battle first — the fleet cannot be in two sieges at once.
        usort($requests, static fn (array $a, array $b): int => $a['earliest'] <=> $b['earliest']);

        $missions = 0;

        foreach ($requests as $request) {
            if ($missions >= $maxMissions) {
                break;
            }

            $duration = $fleetMissionService->calculateFleetMissionDuration(
                $from,
                $request['coordinate'],
                $fleet,
                $acsDefend,
                10.0,
            );

            // The garrison must be on the ground when the attackers land.
            if ($now + $duration > $request['earliest']) {
                continue;
            }

            $consumption = $fleetMissionService->calculateConsumption(
                $from,
                $fleet,
                $request['coordinate'],
                $holdHours,
                10.0,
            );

            if ($from->getResources()->deuterium->get() < $consumption) {
                continue;
            }

            if (
                $this->dispatchMission(
                    $from,
                    self::MISSION_TYPE_ACS_DEFEND,
                    $request['coordinate'],
                    $request['type'],
                    $fleet,
                    10.0,
                    $holdHours,
                ) !== null
            ) {
                $missions++;
            }
        }

        return $missions;
    }

    /**
     * Espionage loop: keep probing neighbors we could raid whose intel is
     * stale or missing. Launches from the planet with the largest probe
     * stock.
     */
    private function spy(BrainSnapshot $snapshot, Personality $personality): int
    {
        if ($personality->aggression < (float) config('bots.war.min_aggression_spy', 0.2)) {
            return 0;
        }

        if (
            $snapshot->player->getEffectiveEspionageLevel() <
            (int) config('bots.war.spy.min_espionage_level', 1)
        ) {
            return 0;
        }

        // Humans forget the daily probe ping; the scouting loop is a habit,
        // not a metronome.
        if (random_int(1, 100) <= (int) round((float) config('bots.war.spy.forget_chance', 0.1) * 100)) {
            return 0;
        }

        // Scouting intensity per behavior profile: the share of visits that
        // did not forget which actually scout. Collectors turtle (rare
        // pings, mostly at sleeping neighbours), generals scout every
        // visit, discoverers keep a middle cadence.
        $activity = (float) config('bots.war.spy.activity.' . $personality->profile, 1.0);

        if (random_int(1, 100) > (int) round($activity * 100)) {
            return 0;
        }

        $maxMissions = (int) config('bots.war.spy.actions_per_visit', 1);
        $ttlSeconds = (int) config('bots.war.spy.intel_ttl_hours', 12) * 3600;
        $ttlJitter = max(0.0, (float) config('bots.war.spy.ttl_jitter', 0.25));
        $now = (int) Date::now()->timestamp;

        // Human probe sizing: not always the textbook two — a lone ping for
        // a resources peek, three when the guns matter, and when the stock
        // is thin the brain just ships whatever is in the hangar.
        $desiredProbes = $this->weightedChoice(
            (array) config('bots.war.spy.probe_choices', [1 => 15, 2 => 55, 3 => 30]),
            2,
        );

        $launch = null;
        $probeCount = 0;
        foreach ($snapshot->planets as $planet) {
            $probes = $planet->getShipUnits()->getAmountByMachineName('espionage_probe');
            if ($probes >= 1 && $probes > $probeCount) {
                $probeCount = $probes;
                $launch = $planet;
            }
        }

        if ($launch === null) {
            return 0;
        }

        $probePayload = min($desiredProbes, $probeCount);

        $probeObject = ObjectService::getUnitObjectByMachineName('espionage_probe');
        $missions = 0;

        $targets = $this->scanTargets($snapshot, $personality);
        if (config('bots.war.spy.scan_score_bias', true)) {
            $targets = $this->prioritizeRichTargets($targets);
        }

        foreach ($targets as $target) {
            if ($missions >= $maxMissions) {
                break;
            }

            if ($this->hasActiveMission($snapshot->player, $target->coordinate, self::MISSION_TYPE_ESPIONAGE)) {
                continue;
            }

            $intel = $this->latestIntel($snapshot->player, $target->coordinate);
            $intelDate = $intel?->created_at;
            $intelAge = $intelDate === null ? null : (int) $intelDate->getTimestamp();
            if ($intel !== null && $intelAge !== null) {
                // Refresh deadline itself is fuzzy (+/- ttl_jitter): different
                // coordinates get re-scanned on different moods.
                $jitter = mt_rand((int) round(100 - $ttlJitter * 100), (int) round(100 + $ttlJitter * 100));
                if ($now - $intelAge < (int) round($ttlSeconds * $jitter / 100)) {
                    continue;
                }
            }

            $units = new UnitCollection();
            $units->addUnit($probeObject, $probePayload);

            if (
                $this->dispatchMission($launch, self::MISSION_TYPE_ESPIONAGE, $target->coordinate, PlanetType::Planet, $units)
            ) {
                $missions++;
            }
        }

        return $missions;
    }

    /**
     * Fleet union invite duty (fork-original, best-effort — NOT documented
     * upstream, docs/DIPLOMACY-PLAN.md step D-10): an alliance mate who
     * leads a joint ACS raid invites the mates whose best-case (100 %
     * speed) arrival still fits the union delay window. Invited bots answer
     * on a heartbeat with their own attack on the union target, flying the
     * speed class that gets them in on time, and bind the mission into the
     * union. Too-slow allies (or allies without a strike fleet) let the
     * invite sit until the union is gone.
     */
    private function respondToUnionInvites(BrainSnapshot $snapshot): int
    {
        if (!config('bots.war.acs.enabled', true)) {
            return 0;
        }

        if (!resolve(SettingsService::class)->allianceCombatSystemOn()) {
            return 0;
        }

        $player = $snapshot->player;
        $invites = FleetUnionInvite::query()->where('user_id', $player->getId())->get();

        if ($invites->isEmpty()) {
            return 0;
        }

        $unionService = resolve(FleetUnionService::class);
        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $player]);
        $minStrike = (int) config('bots.war.acs.min_join_strike', 10);
        $maxMissions = (int) config('bots.war.acs.actions_per_visit', 1);
        $attackMission = GameMissionFactory::getMissionById(self::MISSION_TYPE_ATTACK, []);
        $now = (int) Date::now()->timestamp;

        $missions = 0;

        foreach ($invites as $invite) {
            if ($missions >= $maxMissions) {
                break;
            }

            $union = FleetUnion::query()->find($invite->fleet_union_id);

            // Expired or dissolved unions retire the invite.
            if ($union === null || (int) $union->time_arrival <= $now) {
                $invite->delete();
                continue;
            }

            if ($union->activeFleetMissions()->where('user_id', $player->getId())->exists()) {
                continue;
            }

            $target = $union->getTargetCoordinate();
            $targetType = PlanetType::from((int) $union->planet_type_to);

            // Attack from the planet with the biggest military stock.
            $from = null;
            $bestFleet = 0;

            foreach ($snapshot->planets as $planet) {
                $amount = $this->strikeFleet($planet, 1.0)->getAmount();
                if ($amount >= $minStrike && $amount > $bestFleet) {
                    $from = $planet;
                    $bestFleet = $amount;
                }
            }

            if ($from === null) {
                continue;
            }

            $fleet = $this->strikeFleet($from, 1.0);

            // Same debris escort as solo raids; attached before the
            // window math so the slow recycler is honestly accounted
            // for in the union deadline check and the fuel bill below.
            $this->attachRecycler($from, $fleet);

            $deadline = (int) $union->time_arrival + $unionService->getMaxDelayTime($union);

            // Fly the usual cruise speed when that still catches the union;
            // burn hard for the maximum speed only when it must.
            $speed = 10.0;
            $duration = $fleetMissionService->calculateFleetMissionDuration($from, $target, $fleet, $attackMission, $speed);

            if ($now + $duration > $deadline) {
                $speed = 100.0;
                $duration = $fleetMissionService->calculateFleetMissionDuration($from, $target, $fleet, $attackMission, $speed);

                // Even at full throttle the window has closed — leave the
                // invite for a later union; this one fights without us.
                if ($now + $duration > $deadline) {
                    continue;
                }
            }

            $consumption = $fleetMissionService->calculateConsumption($from, $fleet, $target, 0, $speed);

            if ($from->getResources()->deuterium->get() < $consumption) {
                continue;
            }

            $mission = $this->dispatchMission($from, self::MISSION_TYPE_ATTACK, $target, $targetType, $fleet, $speed);

            if ($mission === null) {
                continue;
            }

            try {
                $unionService->joinUnion($union, $mission);
                $missions++;
            } catch (Throwable) {
                // The window closed between the pre-check and the launch
                // (another ally synced the union to a later arrival). The
                // fleet flies on as a lone attack on the alliance target.
            }
        }

        return $missions;
    }

    /**
     * Raid decision: pick a scouted target whose loot is worth the trip, size
     * the strike fleet with the battle engine, and launch the smallest fleet
     * that can win with a good probability.
     */
    private function raid(BrainSnapshot $snapshot, Personality $personality): int
    {
        if ($this->holdsRaidsForSalvage($snapshot, $personality)) {
            return 0;
        }

        $attackGate = (float) config('bots.war.min_aggression_attack', 0.4);
        $farming = (bool) config('bots.war.farm.enabled', true)
            && $personality->aggression >= (float) config('bots.war.farm.min_aggression', 0.2);

        if ($personality->aggression < $attackGate && !$farming) {
            return 0;
        }

        $targets = $this->scanTargets($snapshot, $personality);

        $probability = $personality->aggression >= $attackGate
            ? min(100.0, $personality->aggression * 100 * (float) config('bots.war.raid_probability_scale', 0.4))
            : 0.0;
        if (random_int(1, 100) > $probability) {
            // The farm dice (fork-original): a visit that is not in a
            // raiding mood still takes a free swipe — but only if the
            // scan actually spotted AFK accounts, and only for them.
            $hasFarmTarget = $farming
                && (bool) array_filter($targets, static fn (WarTarget $t): bool => $t->inactive);

            if (
                !$hasFarmTarget
                || random_int(1, 100) > (int) round((float) config('bots.war.farm.raid_chance', 0.5) * 100)
            ) {
                return 0;
            }
        }

        $minValue = (float) config('bots.war.loot.min_value', 20000);
        $minWin = (float) config('bots.war.attack.success_chance', 0.7);
        $samples = (int) config('bots.war.attack.sim_samples', 3);
        $minStrike = (int) config('bots.war.attack.min_strike_size', 10);
        $maxMissions = (int) config('bots.war.attack.actions_per_visit', 1);
        $maxSimTargets = (int) config('bots.war.attack.max_sim_targets', 3);
        $cooldownSeconds = (int) config('bots.war.attack.cooldown_hours', 12) * 3600;
        $fractions = (array) config('bots.war.attack.fleet_fractions', [0.8, 0.4, 0.2]);
        $player = $snapshot->player;
        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $player]);
        $now = (int) Date::now()->timestamp;

        // Strike from the planet with the biggest military stock.
        $from = null;
        $bestFleet = 0;
        foreach ($snapshot->planets as $planet) {
            $amount = $this->strikeFleet($planet, 1.0)->getAmount();
            if ($amount >= $minStrike && $amount > $bestFleet) {
                $from = $planet;
                $bestFleet = $amount;
            }
        }

        // The cargo bank for empty-base loot runs: the planet whose
        // transporter hold (large cargos weighted by their bigger capacity)
        // is the biggest. A cargo raid needs no strike fleet at all.
        $cargoFrom = null;
        $bestHold = 0.0;
        foreach ($snapshot->planets as $planet) {
            $hold = $this->cargoHold($planet, $player);
            if ($hold > $bestHold) {
                $cargoFrom = $planet;
                $bestHold = $hold;
            }
        }

        $cargoRaids = $farming && (bool) config('bots.war.farm.cargo_raid', true);
        if ($from === null && !($cargoRaids && $cargoFrom !== null)) {
            return 0;
        }

        $missions = 0;
        $simulatedTargets = 0;

        /** @var array<int, WarTarget> $softTargets */
        $softTargets = [];

        foreach ($targets as $target) {
            if ($missions >= $maxMissions || $simulatedTargets >= $maxSimTargets) {
                break;
            }

            // The mild profiles farm; they never attack active accounts.
            if (!$target->inactive && $personality->aggression < $attackGate) {
                continue;
            }

            // Being at war shortens the retarget cooldown against that
            // specific enemy, and an AFK farm or an upward-scouted loot
            // pig gets the same fast circle back — wars and farms mean
            // hit them again, faster.
            $attackCooldown = $target->war
                ? (int) config('bots.war.diplomacy.war_retarget_hours', 4) * 3600
                : (($target->inactive || $target->upward) && $farming
                    ? (int) config('bots.war.farm.cooldown_hours', 4) * 3600
                    : $cooldownSeconds);

            if ($this->recentlyAttacked($player, $target->coordinate, $attackCooldown)) {
                continue;
            }

            // Never start a second parallel attack on a coordinate that
            // already has one of our fleets inbound (union joins included).
            if (
                $this->hasActiveMission($player, $target->coordinate, self::MISSION_TYPE_ATTACK) ||
                $this->hasActiveMission($player, $target->coordinate, self::MISSION_TYPE_ACS_ATTACK)
            ) {
                continue;
            }

            // A farmer facing a defended base answers with missile
            // softening, not with the 48 h fear response the avoid list
            // encodes; the battle sim still gates every fleet launch.
            if (
                $this->avoided($player, $target->coordinate, $now)
                && !($farming && $target->inactive && (bool) config('bots.war.farm.ignore_avoid_list', true))
            ) {
                continue;
            }

            $lootFloor = $minValue;
            if ($farming && $target->inactive) {
                // Farms are worked until the reports stop showing loot
                // worth a launch — well below the peacetime loot floor.
                $lootFloor = min($minValue, (float) config('bots.war.farm.min_loot', 2000));
            }

            $loot = $this->lootValue($player, $target->coordinate, $now);
            if ($loot === null || $loot < $lootFloor) {
                continue;
            }

            $targetPlanet = $this->planetServiceFactory->makeForCoordinate(
                $target->coordinate,
                false,
                PlanetType::Planet,
            );
            if ($targetPlanet === null || $targetPlanet->getPlayer() === null) {
                continue;
            }

            $simulatedTargets++;

            // Intel-bound combat picture: the sim fights what the latest
            // report showed (fuzzed by report age), not the live base.
            $intel = $this->latestIntel($player, $target->coordinate);
            if ($intel === null) {
                continue;
            }

            // Cargo raid (fork-original, best-effort, NOT documented
            // upstream): an AFK farm whose latest deep report saw an empty
            // base — no ships, no defenses — gets the transport bank alone.
            // Nothing fights back, so the war fleet stays home and the
            // cargo rides the attack mission; the loot cap is the hold
            // itself. Shallow intel never qualifies — transports must never
            // fly blind — and if the bank cannot pay the fuel the target
            // falls through to the war fleet below.
            if (
                $cargoRaids
                && $target->inactive
                && $cargoFrom !== null
                && $this->intelShowsEmptyBase($intel)
            ) {
                $cargoUnits = $this->cargoRaidFleet($cargoFrom, $player, $loot);
                if ($cargoUnits !== null) {
                    $consumption = $fleetMissionService->calculateConsumption(
                        $cargoFrom,
                        $cargoUnits,
                        $target->coordinate,
                        0,
                        10.0,
                    );
                    if ($cargoFrom->getResources()->deuterium->get() >= $consumption) {
                        $cargoMission = $this->dispatchMission(
                            $cargoFrom,
                            self::MISSION_TYPE_ATTACK,
                            $target->coordinate,
                            PlanetType::Planet,
                            $cargoUnits,
                        );
                        if ($cargoMission !== null) {
                            $missions++;
                            continue;
                        }
                    }
                }
            }

            $intelFleet = $this->intelDefenderFleet($targetPlanet, $intel, $now);

            // One overconfidence roll per target: when every sim says no,
            // the bot sometimes attacks anyway — humans miscalculate.
            $gamble = random_int(1, 100) <= (int) round((float) config('bots.war.attack.gamble_chance', 0.08) * 100);

            $launched = false;
            $undefendable = false;
            // fleet_fractions is ordered smallest first: the last entry is
            // the biggest fleet we would send, and only its simulation
            // decides whether a target is simply unbeatable for us.
            $largestFractionKey = array_key_last($fractions);

            // Without a strike fleet there is no military fraction to try —
            // the cargo raid above was the only option this visit, and it
            // either launched (continued out) or could not.
            if ($from === null) {
                continue;
            }

            foreach ($fractions as $fractionKey => $fraction) {
                $units = $this->strikeFleet($from, (float) $fraction);
                if ($units->getAmount() < $minStrike) {
                    // Fraction too small to count as a strike fleet at all;
                    // a bigger fraction may still qualify.
                    continue;
                }

                if (
                    $this->battleWinChance($targetPlanet, [$this->attackerFleet($player, $units)], $samples, $intelFleet) < $minWin
                ) {
                    if ($gamble) {
                        // Overconfidence dice fired: ignore the simulation
                        // and send this fraction anyway — the launch below
                        // proceeds as if the sims had agreed.
                        $gamble = false;
                    } else {
                        // Try a bigger fleet; only when even the biggest one
                        // loses is the target undefendable — remember it as a
                        // soft target for the missile volley.
                        if ($fractionKey === $largestFractionKey) {
                            $undefendable = true;
                        }

                        continue;
                    }
                }

                // Cargo ships ride along to load the loot the battle engine
                // hands to surviving transports (they barely fight, so the
                // win chance we just verified holds with them aboard).
                $this->attachCargo($from, $player, $units, $loot);

                // Debris escort (fork-original, best-effort, NOT
                // documented upstream): a recycler or two rides along so
                // the raiders scoop the battlefield the moment the fight
                // resolves. Like cargo, recyclers barely fight — the win
                // chance we just verified holds with them aboard — and
                // the fuel check below already bills them.
                $this->attachRecycler($from, $units);

                // The assembled fleet must be able to pay its own fuel from
                // the strike planet's deuterium stock. Every bigger fraction
                // burns more than this one that just won, so there is no
                // point trying further — leave the target for a later visit.
                $consumption = $fleetMissionService->calculateConsumption(
                    $from,
                    $units,
                    $target->coordinate,
                    0,
                    10.0,
                );
                if ($from->getResources()->deuterium->get() < $consumption) {
                    break;
                }

                $launchedMission = $this->dispatchMission(
                    $from,
                    self::MISSION_TYPE_ATTACK,
                    $target->coordinate,
                    PlanetType::Planet,
                    $units,
                );

                if ($launchedMission !== null) {
                    $missions++;
                    $launched = true;

                    // Joint raid duty (fork-original D-10): an alliance
                    // officer wraps the fresh attack into a fleet union and
                    // invites the mates who could still catch it.
                    $this->leadUnion($snapshot, $personality, $launchedMission);
                }

                break;
            }

            if (
                !$launched &&
                $undefendable &&
                count($softTargets) < (int) config('bots.war.missiles.max_soft_targets', 2)
            ) {
                $softTargets[] = $target;
            }
        }

        // Fleet could not crack anything worth raiding this visit — the
        // missile bank is what a human reaches for next.
        if ($missions === 0 && $softTargets !== []) {
            $missions += $this->missileVolley($snapshot, $personality, $softTargets, $cooldownSeconds);
        }

        return $missions;
    }

    /**
     * The salvage-first gate (bots.war.salvage_first): a listed profile does
     * not raid until it owns at least one recycler resting in its harbors.
     * A raid without recyclers turns every kill into a debris field nobody
     * harvests — recyclers only ride along as the escort
     * (attack.recycler_escort_max) once they rest in a harbor, and the
     * standing salvage corps (bots.recycle) is what builds the first one.
     * Resting stock only: recyclers away on salvage runs do not count, which
     * briefly pauses raiding while the harvest is in progress.
     */
    private function holdsRaidsForSalvage(BrainSnapshot $snapshot, Personality $personality): bool
    {
        if (!config('bots.war.salvage_first.enabled', true)) {
            return false;
        }

        $profiles = (array) config('bots.war.salvage_first.profiles', []);
        if (!in_array($personality->profile, $profiles, true)) {
            return false;
        }

        $resting = 0;
        foreach (array_merge($snapshot->planets, $snapshot->moons) as $body) {
            $resting += $body->getShipUnits()->getAmountByMachineName('recycler');
        }

        return $resting < 1;
    }

    /**
     * Missile volley: a scouted target was worth raiding but even our
     * biggest fleet fraction would lose the battle sim — a defended loot
     * pin. A human does not shrug and log off; they drop an interplanetary
     * missile salvo on the guns keeping them out and try the raid again
     * once the craters are in (loot survives an IGM hit). AFK farms and
     * upward-scouted rich targets get softening more eagerly than active
     * in-band ones (`farm.missile_chance`) and on the shorter farm
     * retarget clock. Fires one volley at the first qualifying soft
     * target, from the planet with the biggest interplanetary missile
     * bank.
     *
     * @param array<int, WarTarget> $softTargets
     */
    private function missileVolley(
        BrainSnapshot $snapshot,
        Personality $personality,
        array $softTargets,
        int $cooldownSeconds,
    ): int {
        if ($personality->aggression < (float) config('bots.war.missiles.min_aggression', 0.5)) {
            return 0;
        }

        /** @var WarTarget $softTarget */
        $softTarget = $softTargets[0];
        $coordinate = $softTarget->coordinate;

        $probability = (float) config('bots.war.missiles.probability', 0.35);
        $volleyCooldown = $cooldownSeconds;
        if (
            ($softTarget->inactive || $softTarget->upward) &&
            (bool) config('bots.war.farm.enabled', true)
        ) {
            $probability = max($probability, (float) config('bots.war.farm.missile_chance', 0.6));
            $volleyCooldown = (int) config('bots.war.farm.cooldown_hours', 4) * 3600;
        }

        if (random_int(1, 100) > (int) round($probability * 100)) {
            return 0;
        }

        $volleyMin = (int) config('bots.war.missiles.volley_min', 4);
        $volleySize = (int) config('bots.war.missiles.volley_size', 10);
        $player = $snapshot->player;

        if ($this->recentlyAttacked($player, $coordinate, $volleyCooldown, [self::MISSION_TYPE_MISSILE])) {
            return 0;
        }

        // Fire from the planet with the biggest IGM bank that meets the
        // volley minimum; the bank only exists where a silo does.
        $source = null;
        $best = 0;

        foreach ($snapshot->planets as $planet) {
            $stock = (int) $planet->getObjectAmount('interplanetary_missile');

            if ($stock >= $volleyMin && $stock > $best) {
                $source = $planet;
                $best = $stock;
            }
        }

        if ($source === null) {
            return 0;
        }

        $volley = min($volleySize, $best);

        // IGMs do not cross galaxies, and their reach is the impulse
        // drive's — the same pre-checks the game's launch screen does.
        $sourceCoords = $source->getPlanetCoordinates();

        if (
            $sourceCoords->galaxy !== $coordinate->galaxy ||
            abs($sourceCoords->system - $coordinate->system) > $player->getMissileRange()
        ) {
            return 0;
        }

        $targetPlanet = $this->planetServiceFactory->makeForCoordinate($coordinate, true, PlanetType::Planet);

        if ($targetPlanet === null) {
            return 0;
        }

        $targetPlayer = $targetPlanet->getPlayer();
        if ($targetPlayer === null || $targetPlayer->equals($player)) {
            return 0;
        }

        // Never launch missiles at administrators; they do not participate in the game.
        if ($targetPlayer->getUser()->hasRole('admin')) {
            return 0;
        }

        // Interplanetary missiles do not use the fleet mission service —
        // the game launches them as their own one-way mission row with a
        // dedicated missile count and flight-time formula, and the missile
        // processor reads exactly that. This mirrors that launch path.
        $distance = abs($sourceCoords->system - $coordinate->system);
        $now = (int) Date::now()->timestamp;

        $mission = new FleetMission();
        $mission->user_id = $player->getId();
        $mission->planet_id_from = $source->getPlanetId();
        $mission->galaxy_from = $sourceCoords->galaxy;
        $mission->system_from = $sourceCoords->system;
        $mission->position_from = $sourceCoords->position;
        $mission->type_from = $source->getPlanetType()->value;
        $mission->planet_id_to = $targetPlanet->getPlanetId();
        $mission->galaxy_to = $coordinate->galaxy;
        $mission->system_to = $coordinate->system;
        $mission->position_to = $coordinate->position;
        $mission->type_to = $targetPlanet->getPlanetType()->value;
        $mission->mission_type = self::MISSION_TYPE_MISSILE;
        $mission->time_departure = $now;
        $mission->time_arrival = $now + (int) (30 + 60 * $distance);
        $mission->canceled = 0;
        $mission->processed = 0;
        $mission->interplanetary_missile = $volley;
        $mission->target_priority = 0;
        $mission->save();

        $source->removeUnit('interplanetary_missile', $volley);
        $source->save();

        return 1;
    }

    /**
     * Build a military-only fleet from a planet's harbor stock at the given
     * fraction (always at least one of each ship type present).
     */
    private function strikeFleet(PlanetService $planet, float $fraction): UnitCollection
    {
        $units = new UnitCollection();
        $shipUnits = $planet->getShipUnits();

        foreach (self::STRIKE_SHIPS as $machineName) {
            $amount = $shipUnits->getAmountByMachineName($machineName);
            if ($amount <= 0) {
                continue;
            }

            $units->addUnit(
                ObjectService::getUnitObjectByMachineName($machineName),
                max(1, (int) floor($amount * $fraction)),
            );
        }

        return $units;
    }

    /**
     * Attach up to the number of large transports needed to carry the
     * expected loot home.
     */
    private function attachCargo(PlanetService $from, PlayerService $player, UnitCollection $units, float $loot): void
    {
        $cargoCount = $from->getShipUnits()->getAmountByMachineName('large_cargo');
        if ($cargoCount <= 0) {
            return;
        }

        $cargo = ObjectService::getUnitObjectByMachineName('large_cargo');
        $capacity = (int) $cargo->properties->capacity->calculate($player)->totalValue;
        if ($capacity <= 0) {
            return;
        }

        $units->addUnit($cargo, (int) min($cargoCount, max(1, (int) ceil($loot / $capacity))));
    }

    /**
     * Whether the report actually saw an empty base: both the ship list
     * and the defense list are present — a deep enough scan that saw
     * nothing — and show zero. Shallow reports leave those fields null
     * and never qualify: transports must never fly blind. Missiles count
     * as defenses — they do fire in a battle.
     */
    private function intelShowsEmptyBase(EspionageReport $intel): bool
    {
        $ships = $intel->ships;
        $defense = $intel->defense;

        if (!is_array($ships) || !is_array($defense)) {
            return false;
        }

        return array_sum($ships) === 0 && array_sum($defense) === 0;
    }

    /**
     * The cargo bank for an empty-base loot run: just enough transporters
     * to carry the expected loot home — the standing large-cargo bank
     * first, small cargos as the fallback. Null when the planet fields
     * neither.
     */
    private function cargoRaidFleet(PlanetService $from, PlayerService $player, float $loot): UnitCollection|null
    {
        foreach (['large_cargo', 'small_cargo'] as $machineName) {
            $count = $from->getShipUnits()->getAmountByMachineName($machineName);
            if ($count <= 0) {
                continue;
            }

            $cargo = ObjectService::getUnitObjectByMachineName($machineName);
            $capacity = (int) $cargo->properties->capacity->calculate($player)->totalValue;
            if ($capacity <= 0) {
                continue;
            }

            $units = new UnitCollection();
            $units->addUnit($cargo, min($count, max(1, (int) ceil($loot / $capacity))));

            return $units;
        }

        return null;
    }

    /**
     * Total loot a planet's transporters can carry home: every large and
     * small cargo multiplied by its hold.
     */
    private function cargoHold(PlanetService $planet, PlayerService $player): float
    {
        $shipUnits = $planet->getShipUnits();
        $hold = 0.0;
        foreach (['large_cargo', 'small_cargo'] as $machineName) {
            $amount = $shipUnits->getAmountByMachineName($machineName);
            if ($amount <= 0) {
                continue;
            }

            $capacity = ObjectService::getUnitObjectByMachineName($machineName)->properties->capacity->calculate($player)->totalValue;
            $hold += $amount * (float) $capacity;
        }

        return $hold;
    }

    /**
     * Battle win probability, sampled N times against the defender's current
     * fleet and defense (combat is RNG, so one sim cannot be trusted).
     *
     * @param array<int, AttackerFleet> $attackers
     */
    private function battleWinChance(PlanetService $defender, array $attackers, int $samples, DefenderFleet|null $intelFleet = null): float
    {
        $defenderPlayer = $defender->getPlayer();
        if ($defenderPlayer === null) {
            return 1.0;
        }

        // The simulation must never change the defender. Tactical retreat
        // deducts deuterium and strips fleeing defending ships, so suppress
        // it on the in-memory user only — nothing here may write the foreign
        // account to the database.
        $defenderUser = $defenderPlayer->getUser();
        $originalRatio = $defenderUser->tactical_retreat_ratio;
        $defenderUser->tactical_retreat_ratio = 0;

        $wins = 0;
        try {
            for ($i = 0; $i < $samples; $i++) {
                $engine = new PhpBattleEngine(
                    $attackers,
                    $defender,
                    [$intelFleet ?? DefenderFleet::fromPlanet($defender)],
                    resolve(SettingsService::class),
                );

                $result = $engine->simulateBattle();
                if ($result->defenderUnitsResult->getAmount() === 0) {
                    $wins++;
                }
            }
        } catch (Throwable) {
            // A pre-simulation failure means we cannot judge this fight, so
            // report "winnable": no raid is launched and no fleet is saved
            // on data we do not understand.
            return 1.0;
        } finally {
            $defenderUser->tactical_retreat_ratio = $originalRatio;
        }

        return $wins / max(1, $samples);
    }

    private function attackerFleet(PlayerService $player, UnitCollection $units): AttackerFleet
    {
        $attacker = new AttackerFleet();
        $attacker->units = $units;
        $attacker->player = $player;
        $attacker->fleetMissionId = 0;
        $attacker->ownerId = $player->getId();
        $attacker->cargoResources = new Resources(0, 0, 0, 0);
        $attacker->isInitiator = true;
        $attacker->fleetMission = null;

        return $attacker;
    }

    /**
     * Candidate foreign planets within range of our colonies, already
     * filtered by the protection rules: vacationers, top-ranked humans and
     * players far outside our score band are never even scouted. The raw
     * candidate set is scanned once per brain visit and memoized; each
     * caller still gets its own shuffled, war-first ordering.
     *
     * @return array<int, WarTarget>
     */
    private function scanTargets(BrainSnapshot $snapshot, Personality $personality): array
    {
        $targets = $this->scanMemo ?? $this->collectTargets($snapshot, $personality);
        $this->scanMemo = $targets;

        $targets = array_values($targets);
        shuffle($targets);

        // War partners always sort to the front of the scan/raid queue,
        // AFK farm prey next, upward-scouted rich targets behind them.
        // usort is stable since PHP 8, so the shuffle keeps a fair random
        // order inside the partitions.
        usort($targets, static function (WarTarget $a, WarTarget $b): int {
            return ((int) $b->war <=> (int) $a->war)
                ?: ((int) $b->inactive <=> (int) $a->inactive)
                ?: ((int) $b->upward <=> (int) $a->upward);
        });

        return $targets;
    }

    /**
     * Build the raw (unshuffled) candidate queue: every foreign planet in
     * range of any owned planet, minus the protection filters. Aggressive
     * personalities carry a wider hunt ring that only admits weak prey.
     *
     * @return array<int, WarTarget>
     */
    private function collectTargets(BrainSnapshot $snapshot, Personality $personality): array
    {
        $baseSystems = (int) config('bots.war.spy.max_system_distance', 3);

        // Far-hunt layer (fork-original, best-effort, NOT documented
        // upstream): generals project power beyond the normal scouting
        // ring, but only against targets they can clearly outclass.
        $huntExtra = max(0, (int) config('bots.war.hunt.extra_system_distance', 0));
        $hunting = $huntExtra > 0
            && $personality->aggression >= (float) config('bots.war.hunt.min_aggression', 0.6);
        $huntCeiling = max(0.0, (float) config('bots.war.hunt.score_ceiling_factor', 0.6));
        $maxSystems = $baseSystems + ($hunting ? $huntExtra : 0);

        // Farming layer (fork-original, best-effort, NOT documented
        // upstream): AFK owners (same public last-login signal the galaxy
        // grid shows) get tagged so the raid loop can prefer them and the
        // scan can waive the score band's floor for them.
        $farmEnabled = (bool) config('bots.war.farm.enabled', true);
        $farmWaiveFloor = $farmEnabled && (bool) config('bots.war.farm.waive_score_floor', true);
        $afkBefore = (int) Date::now()->timestamp
            - max(1, (int) config('bots.war.farm.inactive_days', 7)) * 86400;

        // Upward-scouting layer (fork-original, best-effort, NOT
        // documented upstream): neighbours above the loot band's ceiling
        // stay interesting up to the interest cap — probe them, raid
        // them when the sim says the wall is breakable.
        $upwardEnabled = (bool) config('bots.war.upward.enabled', true);
        $upwardMaxMultiple = (float) config('bots.war.upward.max_score_multiple', 25);
        $protectTopRank = (int) config('bots.war.protect.human_top_rank', 10);
        $humanMinScore = (float) config('bots.war.protect.human_min_score', 100000);
        [$bandMin, $bandMax] = config('bots.war.loot.score_band', [0.2, 2.5]);
        $unrankedMaxScore = (float) config('bots.war.loot.unranked_max_score', 50000);
        $botUserIds = resolve(BotRegistry::class)->botUserIds();

        // Fork-original diplomacy layer (best-effort, NOT documented
        // upstream): accounts we are currently at war with get targeted
        // first; alliance mates are never targeted at all.
        $warPartners = array_fill_keys(resolve(DiplomacyService::class)->warPartnerIds($snapshot->player->getId()), true);
        $myAllianceId = $snapshot->player->getUser()->alliance_id;

        $player = $snapshot->player;
        $userId = $player->getId();
        $ourScore = (int) Highscore::where('player_id', $userId)->value('general');

        /** @var array<string, array{row: Planet, distance: int}> $candidates */
        $candidates = [];

        foreach ($snapshot->planets as $planet) {
            $home = $planet->getPlanetCoordinates();
            $systems = range(max(1, $home->system - $maxSystems), $home->system + $maxSystems);

            $rows = Planet::where('galaxy', $home->galaxy)
                ->whereIn('system', $systems)
                ->where('user_id', '!=', $userId)
                ->where('destroyed', 0)
                ->get();

            foreach ($rows as $row) {
                $key = $row->galaxy . ':' . $row->system . ':' . $row->planet;
                $distance = abs((int) $row->system - $home->system);

                if (!isset($candidates[$key]) || $distance < $candidates[$key]['distance']) {
                    $candidates[$key] = ['row' => $row, 'distance' => $distance];
                }
            }
        }

        if ($candidates === []) {
            return [];
        }

        // Batched profiles: the hunt ring multiplies candidates, so one
        // users-and-roles lookup plus one leaderboard lookup replace two
        // queries per candidate.
        $candidateUserIds = array_values(array_unique(array_map(
            static fn (array $candidate): int => (int) $candidate['row']->user_id,
            $candidates,
        )));

        $users = User::whereIn('id', $candidateUserIds)
            ->with('roles')
            ->get()
            ->keyBy('id');

        $highscores = Highscore::whereIn('player_id', $candidateUserIds)
            ->get(['player_id', 'general', 'general_rank'])
            ->keyBy('player_id');

        /** @var array<int, WarTarget> $targets */
        $targets = [];

        foreach ($candidates as $candidate) {
            $row = $candidate['row'];
            $targetUserId = (int) $row->user_id;
            $targetUser = $users->get($targetUserId);

            // Never target administrators; they do not participate in the game.
            if ($targetUser === null || $targetUser->vacation_mode || $targetUser->hasRole('admin')) {
                continue;
            }

            // Never target alliance mates — attacks on allies are barred
            // outright (belt to the engine-side block added alongside).
            if ($myAllianceId !== null && $targetUser->alliance_id === $myAllianceId) {
                continue;
            }

            $isBot = in_array($targetUserId, $botUserIds, true);
            $highscore = $highscores->get($targetUserId);
            $score = $highscore === null ? 0 : (int) $highscore->general;
            $inactive = $farmEnabled && (int) $targetUser->time <= $afkBefore;

            // The leaderboard top end is off limits for humans; bots
            // keep fighting each other freely. The score floor keeps a
            // small world (where everyone ranks top-N) raidable.
            if (
                !$isBot &&
                $protectTopRank > 0 &&
                $score >= $humanMinScore
            ) {
                $rank = $highscore === null ? 0 : (int) $highscore->general_rank;
                if ($rank > 0 && $rank <= $protectTopRank) {
                    continue;
                }
            }

            $upward = false;

            if ($hunting && $candidate['distance'] > $baseSystems) {
                // The hunt ring beyond normal scouting: only weak prey —
                // this is the far-bully pass generals are proud of. The
                // score band's floor is waived out here (small fish are
                // the whole point); the intel gate plus the battle sim
                // keep the "good win potential" promise when the raid
                // actually launches.
                if ($ourScore <= 0 || (float) $score > $huntCeiling * $ourScore) {
                    continue;
                }
            } elseif ($ourScore > 0) {
                if ($score > (float) $bandMax * $ourScore) {
                    // Above the peacetime ceiling: the upward-scouting
                    // layer keeps richer neighbours under watch up to
                    // the interest cap — they are probed, and the raid
                    // loop only ever commits where the sim says the
                    // defense is breakable. Beyond the cap even
                    // scouting is daydreaming.
                    if (
                        !$upwardEnabled
                        || $upwardMaxMultiple <= 0
                        || (float) $score > $upwardMaxMultiple * $ourScore
                    ) {
                        continue;
                    }

                    $upward = true;
                }
                // AFK accounts are farmable regardless of how small they
                // score; active ones stay inside the score band.
                if ($score < (float) $bandMin * $ourScore && !($farmWaiveFloor && $inactive)) {
                    continue;
                }
            } elseif ($score > $unrankedMaxScore) {
                continue;
            }

            $targets[] = new WarTarget(
                coordinate: new Coordinate((int) $row->galaxy, (int) $row->system, (int) $row->planet),
                userId: $targetUserId,
                isBot: $isBot,
                generalScore: $score,
                war: isset($warPartners[$targetUserId]),
                inactive: $inactive,
                upward: $upward,
            );
        }

        return $targets;
    }

    /**
     * Weighted pick from a [value => weight] config map.
     */
    private function weightedChoice(array $choices, int $fallback): int
    {
        $total = array_sum($choices);
        if ($total <= 0) {
            return $fallback;
        }

        $roll = random_int(1, $total);
        foreach ($choices as $value => $weight) {
            $roll -= (int) $weight;
            if ($roll <= 0) {
                return (int) $value;
            }
        }

        return $fallback;
    }

    /**
     * Spy queue ordering: war partners stay at the front, AFK farm prey
     * right behind them, upward-scouted rich targets next, the rest gets
     * a greedy re-rank by target score times a fat random factor — bots
     * probe the rich neighbours first, but never as a deterministic
     * rich-list crawl.
     *
     * @param array<int, WarTarget> $targets
     * @return array<int, WarTarget>
     */
    private function prioritizeRichTargets(array $targets): array
    {
        $weights = [];
        foreach ($targets as $index => $target) {
            $weights[$index] = $target->generalScore * (mt_rand(50, 150) / 100);
        }

        $priority = static fn (WarTarget $target): int =>
            ($target->war ? 4 : 0) + ($target->inactive ? 2 : 0) + ($target->upward ? 1 : 0);

        $keys = array_keys($targets);
        usort($keys, static function (int $a, int $b) use ($targets, $weights, $priority): int {
            $rank = $priority($targets[$b]) <=> $priority($targets[$a]);

            return $rank !== 0 ? $rank : $weights[$b] <=> $weights[$a];
        });

        return array_map(static fn (int $index) => $targets[$index], $keys);
    }

    /**
     * Debris harvest escort (fork-original, best-effort, NOT documented
     * upstream): carry up to the configured number of recyclers from the
     * strike planet's stock so the attack fleet loots the debris field
     * the battle engine writes, instead of waiting to rediscover it from
     * the combat report on a later visit. The planet's actual stock caps
     * the escort; 0 disables it.
     */
    private function attachRecycler(PlanetService $from, UnitCollection $units): void
    {
        $maxEscort = (int) config('bots.war.attack.recycler_escort_max', 0);
        if ($maxEscort <= 0) {
            return;
        }

        $stock = $from->getShipUnits()->getAmountByMachineName('recycler');
        if ($stock <= 0) {
            return;
        }

        $units->addUnit(
            ObjectService::getUnitObjectByMachineName('recycler'),
            min($stock, $maxEscort),
        );
    }

    /**
     * The defender a raid simulation must see: our latest report of the
     * target, never the live base (a bot that queried the database would
     * react to defense the instant it was built — humans only know what
     * they spied). Report counts are misread by a factor that grows with
     * the intel's age up to the configured drift band, which is where a
     * bot walks into a fight its intel "should" have warned about. When
     * our best report never revealed ships/defense, fall back to the
     * crude eyeball a human uses when attacking on feel: assume no
     * parked fleet and estimate the battery from the target's general
     * score.
     */
    private function intelDefenderFleet(PlanetService $targetPlanet, EspionageReport $intel, int $now): DefenderFleet
    {
        $ttlSeconds = max(1, (int) config('bots.war.spy.intel_ttl_hours', 12) * 3600);
        $intelDate = $intel->created_at;
        $age = $intelDate === null ? $ttlSeconds : max(0, $now - (int) $intelDate->getTimestamp());
        $ageRatio = min(1.0, $age / $ttlSeconds);
        $drift = max(0.0, (float) config('bots.war.attack.intel_drift', 0.35));

        $defenderPlayer = $targetPlanet->getPlayer();
        if ($defenderPlayer === null) {
            throw new RuntimeException('Raid target lost its owner mid-decision.');
        }

        $units = new UnitCollection();
        $ships = $intel->ships;
        $defense = $intel->defense;

        if (is_array($ships) && is_array($defense)) {
            foreach (array_merge($ships, $defense) as $machineName => $amount) {
                $machineName = (string) $machineName;

                // Missiles never join a fleet battle — same rule the
                // engine applies when the defender actually fights.
                if ($machineName === 'interplanetary_missile' || $machineName === 'anti_ballistic_missile') {
                    continue;
                }

                $misread = (int) round((int) $amount * (1 + $ageRatio * $drift * (mt_rand(-60, 120) / 100)));
                if ($misread <= 0) {
                    continue;
                }

                try {
                    $units->addUnit(ObjectService::getUnitObjectByMachineName($machineName), $misread);
                } catch (Throwable) {
                    // Unknown or renamed machine in an old report: ignore.
                }
            }
        } else {
            $score = (int) Highscore::where('player_id', $defenderPlayer->getId())->value('general');
            $factor = max(0.0, (float) config('bots.war.attack.intel_defense_factor', 0.3));
            $estimatedValue = $score * $factor * (mt_rand(50, 150) / 100);

            $rockets = (int) floor($estimatedValue * 0.6 / 2000);
            $lasers = (int) floor($estimatedValue * 0.4 / 6000);
            if ($rockets > 0) {
                $units->addUnit(ObjectService::getUnitObjectByMachineName('rocket_launcher'), $rockets);
            }
            if ($lasers > 0) {
                $units->addUnit(ObjectService::getUnitObjectByMachineName('light_laser'), $lasers);
            }
        }

        $defenderFleet = new DefenderFleet();
        $defenderFleet->units = $units;
        $defenderFleet->player = $defenderPlayer;
        $defenderFleet->fleetMissionId = 0;
        $defenderFleet->ownerId = $defenderPlayer->getId();
        $defenderFleet->fleetMission = null;

        return $defenderFleet;
    }

    /**
     * Whether we already launched a mission of these types at this
     * coordinate within the cooldown window (our own fleet missions are our
     * attack history).
     *
     * @param array<int, int> $missionTypes
     */
    private function recentlyAttacked(
        PlayerService $player,
        Coordinate $coordinate,
        int $cooldownSeconds,
        array $missionTypes = [self::MISSION_TYPE_ATTACK],
    ): bool {
        return FleetMission::where('user_id', $player->getId())
            ->whereIn('mission_type', $missionTypes)
            ->where('galaxy_to', $coordinate->galaxy)
            ->where('system_to', $coordinate->system)
            ->where('position_to', $coordinate->position)
            ->where('canceled', 0)
            ->where('time_departure', '>=', (int) Date::now()->timestamp - $cooldownSeconds)
            ->exists();
    }

    /**
     * Whether a raid on this coordinate must be skipped because one of our
     * recent attacks there returned having lost (or never returned) more
     * than the configured fraction of the fleet — the target is defended
     * and would only cost us again.
     */
    private function avoided(PlayerService $player, Coordinate $coordinate, int $now): bool
    {
        $hours = (int) config('bots.war.attack.avoid_hours', 48);
        $lossRatio = (float) config('bots.war.attack.avoid_loss_ratio', 0.3);
        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $player]);

        $attacks = FleetMission::where('user_id', $player->getId())
            ->where('mission_type', self::MISSION_TYPE_ATTACK)
            ->where('galaxy_to', $coordinate->galaxy)
            ->where('system_to', $coordinate->system)
            ->where('position_to', $coordinate->position)
            ->where('canceled', 0)
            ->where('time_arrival', '>=', $now - $hours * 3600)
            ->get();

        foreach ($attacks as $attack) {
            $dispatched = $fleetMissionService->getFleetUnitCount($attack);
            if ($dispatched <= 0) {
                continue;
            }

            // Fleet wiped entirely: no return mission exists at all.
            $returns = FleetMission::where('parent_id', $attack->id)
                ->where('canceled', 0)
                ->get();

            $survived = 0;
            foreach ($returns as $return) {
                $survived += $fleetMissionService->getFleetUnitCount($return);
            }

            if ($dispatched - $survived >= $lossRatio * $dispatched) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether we have an undelivered mission of this type to the coordinate
     * (a probe still in transit makes the target freshly scouted already).
     */
    private function hasActiveMission(PlayerService $player, Coordinate $coordinate, int $missionType): bool
    {
        return FleetMission::where('user_id', $player->getId())
            ->where('mission_type', $missionType)
            ->where('galaxy_to', $coordinate->galaxy)
            ->where('system_to', $coordinate->system)
            ->where('position_to', $coordinate->position)
            ->where('processed', 0)
            ->where('canceled', 0)
            ->exists();
    }

    /**
     * Latest espionage report on the coordinate that belongs to the player.
     * Ownership lives only on the message the mission delivered, so the
     * reports table is joined through the messages table.
     */
    private function latestIntel(PlayerService $player, Coordinate $coordinate): EspionageReport|null
    {
        return EspionageReport::query()
            ->where('planet_galaxy', $coordinate->galaxy)
            ->where('planet_system', $coordinate->system)
            ->where('planet_position', $coordinate->position)
            ->where('planet_type', PlanetType::Planet->value)
            ->whereExists(function (Builder $query) use ($player): void {
                $query->select(DB::raw(1))
                    ->from('messages')
                    ->where('messages.user_id', $player->getId())
                    ->whereColumn('messages.espionage_report_id', 'espionage_reports.id');
            })
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Raidable value on the coordinate from our freshest report: resources
     * plus debris. Null when intel is missing or stale.
     */
    private function lootValue(PlayerService $player, Coordinate $coordinate, int $now): float|null
    {
        $intel = $this->latestIntel($player, $coordinate);
        if ($intel === null) {
            return null;
        }

        $ttlSeconds = (int) config('bots.war.spy.intel_ttl_hours', 12) * 3600;
        $intelDate = $intel->created_at;
        $createdAt = $intelDate === null ? null : (int) $intelDate->getTimestamp();
        if ($createdAt === null || $now - $createdAt > $ttlSeconds) {
            return null;
        }

        $value = 0.0;
        $resources = $intel->resources ?? [];
        $debris = $intel->debris ?? [];
        foreach (['metal', 'crystal', 'deuterium'] as $resource) {
            $value += (float) ($resources[$resource] ?? 0);
            $value += (float) ($debris[$resource] ?? 0);
        }

        return $value;
    }

    /**
     * Dispatch one fleet mission with empty cargo. Returns the created
     * mission (or null instead of throwing when the engine rejects the
     * order), so one rejected war mission never interrupts the whole
     * brain visit.
     */
    private function dispatchMission(
        PlanetService $from,
        int $missionType,
        Coordinate $destination,
        PlanetType $destinationType,
        UnitCollection $units,
        float $speedPercent = 10.0,
        int $holdingHours = 0,
    ): FleetMission|null {
        $player = $from->getPlayer();
        if ($player === null) {
            return null;
        }

        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $player]);

        try {
            return $fleetMissionService->createNewFromPlanet(
                $from,
                $destination,
                $destinationType,
                $missionType,
                $units,
                new Resources(0, 0, 0, 0),
                $speedPercent,
                $holdingHours,
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Union leadership (fork-original, best-effort — NOT documented
     * upstream, docs/DIPLOMACY-PLAN.md step D-10): a raiding alliance
     * officer (founder or rank with `manage_ally`) converts the attack it
     * just launched into a fleet union and invites the alliance mates
     * whose best-case (100 % speed) arrival would still fit the union
     * delay window. Quieter personalities never lead — they only ever
     * join unions their betters started.
     */
    private function leadUnion(BrainSnapshot $snapshot, Personality $personality, FleetMission $mission): void
    {
        if (!config('bots.war.acs.enabled', true)) {
            return;
        }

        if ($personality->aggression < (float) config('bots.war.acs.min_aggression_lead', 0.7)) {
            return;
        }

        if (!resolve(SettingsService::class)->allianceCombatSystemOn()) {
            return;
        }

        $player = $snapshot->player;
        $member = AllianceMember::query()->where('user_id', $player->getId())->first();

        // Only alliance officers lead joint raids.
        if ($member === null || !$member->hasPermission(AllianceRank::PERMISSION_MANAGE_ALLY)) {
            return;
        }

        $unionService = resolve(FleetUnionService::class);

        try {
            $union = $unionService->createUnion($mission);
        } catch (Throwable) {
            return;
        }

        $maxInvites = max(0, (int) config('bots.war.acs.max_invites', 4));
        $targetCoordinate = new Coordinate((int) $mission->galaxy_to, (int) $mission->system_to, (int) $mission->position_to);
        $targetPlayerName = '';
        $targetPlanet = $this->planetServiceFactory->makeForCoordinate(
            $targetCoordinate,
            true,
            PlanetType::from((int) $mission->type_to),
        );

        if ($targetPlanet !== null && $targetPlanet->getPlayer() !== null) {
            $targetPlayerName = $targetPlanet->getPlayer()->getUsername(false);
        }

        $senderName = $player->getUsername(false);
        $targetCoords = $mission->galaxy_to . ':' . $mission->system_to . ':' . $mission->position_to;
        $arrivalTime = date('d.m.Y H:i:s', (int) $union->time_arrival);
        $messageService = resolve(MessageService::class);
        $invited = 0;

        $mates = AllianceMember::query()
            ->where('alliance_id', $member->alliance_id)
            ->where('user_id', '!=', $player->getId())
            ->get();

        foreach ($mates as $mate) {
            if ($invited >= $maxInvites) {
                break;
            }

            if (!$this->allyCanReachUnion($mate->user_id, $union, $unionService)) {
                continue;
            }

            FleetUnionInvite::firstOrCreate([
                'fleet_union_id' => $union->id,
                'user_id' => (int) $mate->user_id,
            ]);

            $matePlayer = $this->playerServiceFactory->make((int) $mate->user_id, false);
            $messageService->sendSystemMessageToPlayer($matePlayer, FleetUnionInviteMessage::class, [
                'sender_name' => $senderName,
                'union_name' => 'KV' . $union->id,
                'target_player' => $targetPlayerName,
                'target_coords' => $targetCoords,
                'arrival_time' => $arrivalTime,
            ]);

            $invited++;
        }
    }

    /**
     * Whether one alliance mate could still catch a fleet union: at least
     * one of their planets must hold a strike fleet that reaches the union
     * target at 100 % speed before the union's delay window closes.
     */
    private function allyCanReachUnion(int $userId, FleetUnion $union, FleetUnionService $unionService): bool
    {
        $minStrike = (int) config('bots.war.acs.min_join_strike', 10);
        $attackMission = GameMissionFactory::getMissionById(self::MISSION_TYPE_ATTACK, []);
        $now = (int) Date::now()->timestamp;
        $deadline = (int) $union->time_arrival + $unionService->getMaxDelayTime($union);

        $planets = Planet::query()->where('user_id', $userId)->where('destroyed', 0)->get();

        foreach ($planets as $row) {
            $planet = $this->planetServiceFactory->make((int) $row->id, false);

            if ($planet === null) {
                continue;
            }

            $planetPlayer = $planet->getPlayer();

            if ($planetPlayer === null) {
                continue;
            }

            $fleet = $this->strikeFleet($planet, 1.0);

            if ($fleet->getAmount() < $minStrike) {
                continue;
            }

            $fleetMissionService = resolve(FleetMissionService::class, ['player' => $planetPlayer]);

            $duration = $fleetMissionService->calculateFleetMissionDuration(
                $planet,
                $union->getTargetCoordinate(),
                $fleet,
                $attackMission,
                100.0,
            );

            if ($now + $duration <= $deadline) {
                return true;
            }
        }

        return false;
    }
}
