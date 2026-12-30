<?php

namespace OGame\Bots\Brain;

use Exception;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use OGame\Bots\Personality;
use OGame\Enums\Officer;
use OGame\Enums\StarterAidReward;
use OGame\GameObjects\Models\Enums\GameObjectType;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\BattleReport;
use OGame\Models\BuildingQueue;
use OGame\Models\DebrisField;
use OGame\Models\Enums\PlanetType;
use OGame\Models\EspionageReport;
use OGame\Models\FleetMission;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Models\UnitQueue;
use OGame\Services\BuildingQueueService;
use OGame\Services\CharacterClassService;
use OGame\Services\ColonisationTargetFinder;
use OGame\Services\DirectiveService;
use OGame\Services\FleetMissionService;
use OGame\Services\ObjectService;
use OGame\Services\OfficerService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use OGame\Services\ResearchQueueService;
use OGame\Services\StarterAidService;
use OGame\Services\UnitQueueService;
use Throwable;

/**
 * Utility-scored brain, phase 4: economy buildings, research pacing, colony
 * ships + colonisation, solar satellites, a personality-scaled standing fleet,
 * tiered planetary defense for bunker-leaning personalities, crawler-based
 * mine harvesting, inter-planet resource transports, debris recycling and —
 * through WarPolicy — fleet saving, espionage scouting and loot raids, plus
 * a deep space expedition loop with Pathfinder debris salvage through
 * ExpeditionPolicy, hourly auction-house participation through AuctionPolicy
 * and the spending of auction winnings through InventoryPolicy.
 *
 * Heuristics encode the classic OGame ratio rules (mine mix, power coverage,
 * 1:10 robot-factory pacing, storage vs. mine trade-off) and are tunable via
 * config/bots.php. Officer upkeep follows the per-profile policy in
 * config/bots.php; war policy tuning lives under bots.war and expedition
 * tuning under bots.expedition. See docs/BOT-AI-PLAN.md.
 *
 * Every action is attempted through the same services the HTTP controllers
 * use, and every attempt is guarded: a failed action is logged by the caller
 * and skipped, never fatal to the heartbeat.
 */
final class UtilityBrain implements BotBrain
{
    /**
     * Mission type id for colonisation (OGame\GameMissions\ColonisationMission).
     */
    private const MISSION_TYPE_COLONISATION = 7;

    /**
     * Mission type id for transport (OGame\GameMissions\TransportMission).
     */
    private const MISSION_TYPE_TRANSPORT = 3;

    /**
     * Mission type id for recycling (OGame\GameMissions\RecycleMission).
     */
    private const MISSION_TYPE_RECYCLE = 8;

    // Incoming-attack scan mirrors the war policy's own threat query.
    private const MISSION_TYPE_ATTACK = 1;
    private const MISSION_TYPE_ACS_ATTACK = 2;

    /**
     * Tradable resources, in dispatch cargo order.
     *
     * @var array<int, string>
     */
    private const RESOURCES = ['metal', 'crystal', 'deuterium'];

    /**
     * Machine names of the three mines and their produced resource.
     *
     * @var array<string, string>
     */
    private const MINE_MAP = [
        'metal_mine' => 'metal',
        'crystal_mine' => 'crystal',
        'deuterium_synthesizer' => 'deuterium',
    ];

    /**
     * Machine names of the resource storages keyed by resource.
     *
     * @var array<string, string>
     */
    private const STORAGE_MAP = [
        'metal' => 'metal_store',
        'crystal' => 'crystal_store',
        'deuterium' => 'deuterium_store',
    ];

    /**
     * Defense unit tiers ordered strongest-first; the brain builds the
     * strongest tier whose shipyard and research requirements the planet
     * actually meets. Shield domes and missiles are left out of phase 1.
     *
     * @var array<int, string>
     */
    private const DEFENSE_TIERS = [
        'plasma_turret',
        'gauss_cannon',
        'ion_cannon',
        'heavy_laser',
        'light_laser',
        'rocket_launcher',
    ];

    /**
     * Score floor for the "priority build" candidates: the research lab while
     * a lab-floor rule binds it (research discipline, salvage corps), and the
     * infrastructure trio — robot factory, shipyard, research lab — once the
     * power grid is sorted past `bots.economy.infrastructure_solar_level` and
     * before the trio reaches `bots.economy.infrastructure_maturity_level`.
     * Priced above every economy candidate — the mine targets are absolute
     * shares summing to 4.0, so a lone metal mine scores up to ~280 (wobble
     * included ~305) and storage peaks near 100 — but below the missile-silo
     * one-off detour (1000). Priority errands first, economy second, silo
     * whenever; at maturity the trio drops out and fleet, defense and
     * research take the planet's visit instead.
     */
    private const PRIORITY_BUILD_SCORE = 350.0;

    public function __construct(
        private BuildingQueueService $buildingQueueService,
        private ResearchQueueService $researchQueueService,
        private UnitQueueService $unitQueueService,
        private ColonisationTargetFinder $colonisationTargetFinder,
        private OfficerService $officerService,
        private StarterAidService $starterAidService,
        private DirectiveService $directiveService,
        private WarPolicy $warPolicy,
        private ExpeditionPolicy $expeditionPolicy,
        private AuctionPolicy $auctionPolicy,
        private InventoryPolicy $inventoryPolicy,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function play(BrainSnapshot $snapshot, Personality $personality): int
    {
        $player = $snapshot->player;
        $actions = 0;

        // Collect all pending rewards first, like an active player's first login
        // action, so their resources and Dark Matter are usable this heartbeat.
        $actions += $this->claimRewards($player);

        // The auction house comes before construction: bidding needs liquid
        // resources, and the build queues later in the visit would only lock
        // them away. The policy decides on its own whether the round is worth
        // a bid (one interest roll per item, minimum bid, capped budget, at
        // most one purchase per day).
        $actions += $this->auctionPolicy->conduct($snapshot, $personality);

        // Auction winnings are spent before construction too: a booster lifts
        // the production stats the rest of the visit computes with, and a
        // queue robot used now frees room for the orders queued below.
        $actions += $this->inventoryPolicy->conduct($snapshot, $personality);

        foreach ($snapshot->planets as $planet) {
            // Queued orders charge at queue time, so the phase order is the
            // priority order. A planet whose infrastructure trio — robot
            // factory, shipyard, research lab — has reached the maturity
            // level runs fleet, defense and research first and lets the
            // economy structures claim what is left: the infrastructure is
            // standing, the fleet is not. Growing planets keep building
            // infrastructure first, the way they always did.
            if ($this->infrastructureMature($planet)) {
                $actions += $this->buildResearch($player, $planet, $personality);
                $actions += $this->buildUnits($snapshot, $planet, $personality);
                $actions += $this->buildDefense($planet, $player, $personality);
                $actions += $this->buildIgmStock($planet, $personality);
                $actions += $this->buildStructures($planet, $personality);

                continue;
            }

            $actions += $this->buildStructures($planet, $personality);
            $actions += $this->buildResearch($player, $planet, $personality);
            $actions += $this->buildUnits($snapshot, $planet, $personality);
            $actions += $this->buildDefense($planet, $player, $personality);
            $actions += $this->buildIgmStock($planet, $personality);
        }

        $actions += $this->developMoons($snapshot, $personality);
        $actions += $this->colonise($snapshot, $personality);
        $actions += $this->transportResources($snapshot, $personality);
        $actions += $this->recycleDebris($snapshot);
        $actions += $this->warPolicy->conduct($snapshot, $personality);
        $actions += $this->expeditionPolicy->conduct($snapshot, $personality);
        $actions += $this->hireOfficer($player, $personality);

        return $actions;
    }

    /**
     * Claim every reward that is pending collection, the way an active player
     * does on login: unlocked Starter Aid dispatches (day 2 onwards, one per
     * day) and completed directive missions plus chapter bonuses. Both claim
     * paths are guarded against double grants on the service side.
     */
    private function claimRewards(PlayerService $player): int
    {
        $claimed = 0;

        foreach (StarterAidReward::ordered() as $reward) {
            if (
                $this->starterAidService->isRewardClaimable($player, $reward)
                && $this->starterAidService->claim($player, $reward)
            ) {
                $claimed++;
            }
        }

        // The vanilla "Claim All" button: collect every completed row per
        // chapter, then press it once more so a chapter bonus unlocked by the
        // last mission's claim is taken during the same visit.
        foreach (array_keys($this->directiveService->getChapters()) as $chapterId) {
            $granted = $this->directiveService->claimAll($player, $chapterId);
            if ($granted > 0) {
                $granted += $this->directiveService->claimAll($player, $chapterId);
            }

            $claimed += $granted;
        }

        return $claimed;
    }

    /**
     * Queue up to `build_actions_per_visit` construction items on one planet.
     */
    private function buildStructures(PlanetService $planet, Personality $personality): int
    {
        $maxActions = (int) config('bots.economy.build_actions_per_visit', 3);
        $actions = 0;

        // Stop the bleeding first: a red power bar means every queued mine
        // waiting to be built would deepen the deficit.
        if ($this->isPowerShortage($planet)) {
            $actions += $this->cancelQueuedMineBacklog($planet);
        }

        for ($i = 0; $i < $maxActions; $i++) {
            $added = false;

            foreach ($this->structureCandidateOrder($planet, $personality) as $machineName) {
                if (!$this->isAffordable($planet, $machineName, withReserve: false)) {
                    continue;
                }

                try {
                    $this->buildingQueueService->add($planet, ObjectService::getObjectByMachineName($machineName)->id);
                    $added = true;
                    break;
                } catch (Exception) {
                    // Queue full, requirements or planet fields exhausted for
                    // this candidate — fall through to the next one.
                    continue;
                }
            }

            if (!$added) {
                break;
            }

            $actions++;
        }

        return $actions;
    }

    /**
     * True when the planet's power production no longer covers its consumption,
     * i.e. the production factor is penalised below its 100% ceiling.
     */
    private function isPowerShortage(PlanetService $planet): bool
    {
        return $planet->getResourceProductionFactor()
            < (float) config('bots.economy.energy_floor_factor', 100);
    }

    /**
     * Drop every unprocessed construction order for energy-hungry mines while
     * the planet is short on power. Vanilla players stop the mine line the
     * moment the power bar goes red and buy power instead. Queued items cost
     * nothing until they start (the queue is charged at start time), so
     * cancelling only prevents the deficit from growing; an in-progress mine
     * refunds its cost, which pays for the power plant queued right after.
     */
    private function cancelQueuedMineBacklog(PlanetService $planet): int
    {
        $canceled = 0;

        foreach (array_keys(self::MINE_MAP) as $machineName) {
            $objectId = ObjectService::getObjectByMachineName($machineName)->id;

            foreach ($this->buildingQueueService->retrieveQueueItems($planet) as $queueItem) {
                if ((int) $queueItem->object_id !== $objectId) {
                    continue;
                }

                try {
                    $this->buildingQueueService->cancel($planet, (int) $queueItem->id, $objectId);
                    $canceled++;
                } catch (Exception) {
                    continue;
                }
            }
        }

        return $canceled;
    }

    /**
     * Score all structure candidates for one planet and return machine names
     * sorted by descending priority.
     *
     * @return array<int, string>
     */
    private function structureCandidateOrder(PlanetService $planet, Personality $personality): array
    {
        /** @var array<string, float> $score */
        $score = [];

        // Mines: chase the configured production mix. The resource furthest
        // below its target share gets the biggest bonus; unproduced resources
        // get a flat priority boost to bootstrap new planets.
        $production = [
            'metal' => $planet->getMetalProductionPerHour(),
            'crystal' => $planet->getCrystalProductionPerHour(),
            'deuterium' => $planet->getDeuteriumProductionPerHour(),
        ];
        $totalProduction = array_sum($production);
        /** @var array<string, float> $targets */
        $targets = config('bots.economy.targets', []);

        foreach (self::MINE_MAP as $machine => $resource) {
            $share = $totalProduction > 0 ? $production[$resource] / $totalProduction : 0.0;
            $target = $targets[$resource] ?? 0.0;
            $score[$machine] = ($target - $share) * 100 + ($production[$resource] <= 0 ? 40 : 0);
        }

        // Energy coverage: power plants first while the planet is not running
        // at full production factor.
        $energyFactor = $planet->getResourceProductionFactor();
        $energyFloor = (int) config('bots.economy.energy_floor_factor', 100);
        $powerShortage = $energyFactor < $energyFloor;

        if ($powerShortage) {
            $score['solar_plant'] = ($score['solar_plant'] ?? 0.0) + 100;

            // Players stop doubling up on solar plants once they get pricey
            // and start building fusion reactors — the one-off-cost power
            // source — as the alternative energy candidate in parallel.
            if ($planet->getObjectLevel('solar_plant') >= (int) config('bots.economy.fusion_min_solar_level', 8)) {
                $score['fusion_plant'] = ($score['fusion_plant'] ?? 0.0) + 75;
            }
        }

        // Energy-hoarding bots also build power when the lights are already
        // on: "better safe than sorry" solar and fusion capacity.
        if ($personality->hasHabit('solar_eager')) {
            $score['solar_plant'] = ($score['solar_plant'] ?? 0.0) + 25;
            $score['fusion_plant'] = ($score['fusion_plant'] ?? 0.0) + 20;
        }

        // Storage: overflow risk is worth a storage upgrade.
        $saturationThreshold = (float) config('bots.economy.storage_build_saturation', 0.85);

        // Hoarder personalities start clearing storage earlier than the
        // profile default.
        if ($personality->hasHabit('hoarder')) {
            $saturationThreshold = max(0.5, $saturationThreshold - 0.15);
        }

        foreach (self::STORAGE_MAP as $resource => $machine) {
            $saturation = $this->storageSaturation($planet, $resource);
            if ($saturation > $saturationThreshold) {
                $score[$machine] = ($score[$machine] ?? 0.0) + 50 + 50 * $saturation;
            }
        }

        // Infrastructure priority: once the power grid is sorted past the
        // configured solar level, the build order shifts from digging mines
        // to the factory trio that carries the fleet and the research — the
        // economy drops to second priority while those lines are still below
        // their pacing targets. Once the trio itself reaches the maturity
        // level the shift ends: the infrastructure stands, play() hands the
        // stockpile to fleet, defense and research, and further trio levels
        // drop back to plain pacing scores.
        $infraSolarLevel = (int) config('bots.economy.infrastructure_solar_level', 17);
        $infraPriority = $infraSolarLevel > 0
            && !$this->infrastructureMature($planet)
            && $planet->getObjectLevel('solar_plant') >= $infraSolarLevel;

        // Robot factory pacing: roughly one robot factory level per N mine
        // levels keeps construction speed growing with the economy.
        $sumMineLevels = array_sum(
            array_map(fn (string $mine): int => $planet->getObjectLevel($mine), array_keys(self::MINE_MAP))
        );
        $ratio = max(1, (int) config('bots.economy.robot_factory_ratio', 10));
        $neededRobotFactory = intdiv($sumMineLevels, $ratio);

        if ($neededRobotFactory > $planet->getObjectLevel('robot_factory')) {
            $score['robot_factory'] = $infraPriority
                ? max($score['robot_factory'] ?? 0.0, self::PRIORITY_BUILD_SCORE)
                : 55.0;
        }

        // Nano factory trails the robot factory by ~10 levels.
        $robotLevel = $planet->getObjectLevel('robot_factory');
        if ($robotLevel >= 10 && $planet->getObjectLevel('nano_factory') < $robotLevel - 9) {
            $score['nano_factory'] = 35.0;
        }

        // Shipyard keeps pace with the robot factory: without it the bot can
        // never build colony ships or a fleet.
        if ($planet->getObjectLevel('shipyard') < $planet->getObjectLevel('robot_factory')) {
            $score['shipyard'] = $infraPriority
                ? max($score['shipyard'] ?? 0.0, self::PRIORITY_BUILD_SCORE)
                : 45.0;
        }

        // Bunker-class personalities raise the shipyard to the ion-cannon tier
        // independent of robot factory pacing: defense units are built there.
        if (
            $personality->defenseBias >= $this->defenseMinBias()
            && $planet->getObjectLevel('shipyard') < 4
        ) {
            $score['shipyard'] = max($score['shipyard'] ?? 0.0, $infraPriority ? self::PRIORITY_BUILD_SCORE : 50.0);
        }

        // Defensive worlds want an ABM stock, and the missile silo is both
        // its prerequisite building and its storage. Riding the scored list
        // (instead of queuing the silo from the defense pass) lets it win a
        // slot against the economy instead of being starved by it forever.
        // Gated on the depth floor — token-defense personalities never stock
        // ABMs, so their silo belongs to the interplanetary bank below — and
        // on the combat tier target so early growth is not traded away for
        // depth. Priced far above every other candidate because it only needs
        // two levels — an unmissable one-off detour, not a permanent rival
        // for queue slots.
        if (
            $personality->defenseBias >= $this->defenseDepthMinBias()
            && (int) config('bots.military.abm_target', 20) > 0
            && $planet->getObjectLevel('missile_silo') < (int) config('bots.military.abm_silo_level', 2)
            && $this->combatDefenseAmount($planet) >= $this->defenseTarget($personality)
        ) {
            $score['missile_silo'] = 1000.0;
        }

        // Aggressive players want a silo for their interplanetary missiles
        // even without any defense agenda — but deliberately low-scored, so
        // the silo only goes up when the economy line has nothing urgent
        // queued, exactly like a player building "when there's room".
        if (
            $personality->aggression >= $this->missileMinAggression()
            && (int) config('bots.military.igm_stock_target', 10) > 0
            && $planet->getObjectLevel('missile_silo') < (int) config('bots.military.igm_silo_level', 4)
        ) {
            $score['missile_silo'] = max($score['missile_silo'] ?? 0.0, 55.0);
        }

        // Research lab must keep pace with the player's highest research so
        // research queue slots never stall the research line. Two floors bind
        // it harder: the research-discipline floor (any line at level 5 keeps
        // the lab at 6, any line at level 7 keeps it at 8 — see
        // researchLabFloor) and, for gated bots running the standing salvage
        // corps, the lab the recycler's research prereqs sit behind (shielding
        // technology: lab 6).
        $player = $planet->getPlayer();
        if ($player !== null) {
            $labLevel = $planet->getObjectLevel('research_lab');
            $neededLabLevel = 1 + intdiv($this->highestResearchLevel($player), 3);

            $labFloor = $this->researchLabFloor($player);

            if (
                (int) config('bots.recycle.corps_target', 0) > 0 &&
                $this->colonyGatesOpen($player)
            ) {
                $labFloor = max($labFloor, $this->corpsResearchLabTarget($player));
            }

            if ($labLevel < $labFloor) {
                // A player who wants to keep researching (or to field the
                // salvage corps) keeps the lab a step ahead of the tech they
                // actually need — and buildResearch() pauses new research
                // orders while the floor binds, so this errand has to win the
                // queue slot over the economy line.
                $score['research_lab'] = max($score['research_lab'] ?? 0.0, self::PRIORITY_BUILD_SCORE);
            } elseif ($labLevel < $neededLabLevel) {
                $score['research_lab'] = max(
                    $score['research_lab'] ?? 0.0,
                    $infraPriority ? self::PRIORITY_BUILD_SCORE : 60.0
                );
            }
        }

        if ($powerShortage) {
            // A power-starved planet only expands its power grid this visit:
            // mines, factories, shipyard and lab all add energy consumption, so
            // queuing any of them deepens the deficit. This mirrors the vanilla
            // player habit of fixing the red power bar before anything else;
            // the queued mine backlog itself is cancelled in buildStructures().
            $score = array_intersect_key($score, array_flip(['solar_plant', 'fusion_plant']));
        }

        // Human wobble: multiply all scores by a small random factor so that
        // near-tied candidates swap places between visits. Without this, two
        // bots of the same profile (and the same bot on consecutive visits)
        // build in a perfectly identical order, which reads as machine-made.
        foreach ($score as $machineName => $value) {
            $score[$machineName] = $value * (1.0 + mt_rand(-90, 90) / 1000);
        }

        arsort($score);

        return array_keys($score);
    }

    /**
     * Queue the first viable research item for the player — unless the
     * research-discipline lab floor binds first (see researchLabFloor).
     */
    private function buildResearch(PlayerService $player, PlanetService $planet, Personality $personality): int
    {
        // One research in the queue at a time: while a research is in
        // flight (on any of the player's planets), no second order stacks
        // behind it. The single slot paces the lab the way the shipyard cap
        // paces production — the next line queues on the visit after the
        // current one finishes. Human players keep the full queue.
        if ($this->researchQueueService->retrieveQueue($planet)->count() >= 1) {
            return 0;
        }

        // The salvage corps is only as good as the tech behind it: once the
        // colony gates are open and the standing-corps policy is active, the
        // recycler's research prerequisites come first — the way a human
        // salvage player researches the ships they actually want. The prereq
        // errand runs ahead of the research-discipline floor below: the floor
        // paces the normal list against lab growth, but a prerequisite whose
        // own lab requirement already stands (shielding: lab 6) is researchable
        // right now — objectRequirementsMetWithQueue() gates the order, not
        // the floor. Without the head start a bot can sit at shielding 0 for
        // as long as its lab takes to climb the armor-driven floor, which the
        // probe-spam crystal drain can stretch into an indefinite stall.
        // Prerequisites that are already met, not researchable yet (fresh
        // labs) or unaffordable fall through to the floor and the normal
        // priority list below.
        $prereqActions = $this->queueResearchPrereqs($player, $planet);
        if ($prereqActions > 0) {
            return $prereqActions;
        }

        // Research discipline: a line at level 5 keeps the lab at 6, a line at
        // level 7 keeps it at 8. While the lab lags the floor, no additional
        // research is scheduled — the player builds the lab the next level of
        // research needs first. The structures brain prices the lab above the
        // economy while the floor binds, so the pause is a short errand, never
        // a stall.
        $labFloor = $this->researchLabFloor($player);

        if ($labFloor > 0 && $planet->getObjectLevel('research_lab') < $labFloor) {
            return 0;
        }

        /** @var array<int, string> $priority */
        $priority = config('bots.research.priority', []);
        /** @var array<string, int> $caps */
        $caps = config('bots.research.caps', []);

        foreach ($priority as $machineName) {
            $cap = $this->effectiveResearchCap($machineName, $personality, $caps);
            if ($cap <= 0) {
                continue;
            }

            $currentLevel = $player->getResearchLevel($machineName);
            if ($currentLevel >= $cap) {
                continue;
            }

            if (!ObjectService::objectRequirementsMetWithQueue($machineName, $currentLevel + 1, $planet)) {
                continue;
            }

            if (!$this->isAffordable($planet, $machineName, withReserve: false)) {
                continue;
            }

            try {
                $this->researchQueueService->add(
                    $player,
                    $planet,
                    ObjectService::getObjectByMachineName($machineName)->id
                );

                return 1;
            } catch (Exception) {
                // Lab full or race on requirements — try the next research.
                continue;
            }
        }

        return 0;
    }

    /**
     * Queue one level of a recycler research prerequisite while the standing
     * salvage corps is configured (bots.recycle.corps_target > 0). Without
     * this the corps dice rolls forever against a ship nobody can build: the
     * priority list parks shielding technology behind ~100 research levels of
     * economy tech, so a whole bot population can sit at shielding 0 while
     * the recycle policy runs. The expansion chain still leads until its
     * colony gates (impulse 3, espionage 4, astrophysics 1) are open — a
     * bot without colonies has nowhere to send its salvage corps anyway.
     * Prerequisites that are already met, not researchable yet (fresh labs)
     * or unaffordable fall through to the normal priority list below.
     * Returns 1 when an order was queued, 0 otherwise.
     */
    private function queueResearchPrereqs(PlayerService $player, PlanetService $planet): int
    {
        if ((int) config('bots.recycle.corps_target', 0) <= 0) {
            return 0;
        }

        // Colony gates first: see BotResearchUnlockTest. Until the chain
        // that opens colony slots is researched, the normal list keeps lead.
        if (!$this->colonyGatesOpen($player)) {
            return 0;
        }

        foreach ($this->recyclerResearchPrereqs() as $machineName => $level) {
            $currentLevel = $player->getResearchLevel($machineName);
            if ($currentLevel >= $level) {
                continue;
            }

            if (!ObjectService::objectRequirementsMetWithQueue($machineName, $currentLevel + 1, $planet)) {
                continue;
            }

            if (!$this->isAffordable($planet, $machineName, withReserve: false)) {
                continue;
            }

            try {
                $this->researchQueueService->add(
                    $player,
                    $planet,
                    ObjectService::getObjectByMachineName($machineName)->id
                );

                return 1;
            } catch (Exception) {
                // Lab full or race on requirements — try the next prerequisite.
                continue;
            }
        }

        return 0;
    }

    /**
     * The recycler's research-type requirements as machine name => required
     * level, read from the unit definition so the nudge tracks vanilla
     * requirement changes. Building requirements (the shipyard) belong to the
     * structures brain, not to research.
     *
     * @return array<string, int>
     */
    private function recyclerResearchPrereqs(): array
    {
        $prereqs = [];

        foreach (ObjectService::getUnitObjectByMachineName('recycler')->requirements as $requirement) {
            $object = ObjectService::getObjectByMachineName($requirement->object_machine_name);

            if ($object->type === GameObjectType::Research) {
                $prereqs[$requirement->object_machine_name] = $requirement->level;
            }
        }

        return $prereqs;
    }

    /**
     * The colony gates — the research chain that opens colony slots
     * (impulse drive 3, espionage 4, astrophysics 1). The whole salvage
     * corps program waits for them: a bot without colonies has nowhere to
     * send its corps anyway, and the lab floor only lifts for gated bots.
     */
    private function colonyGatesOpen(PlayerService $player): bool
    {
        /** @var array<string, int> $gates */
        $gates = [
            'impulse_drive' => 3,
            'espionage_technology' => 4,
            'astrophysics' => 1,
        ];

        foreach ($gates as $machineName => $level) {
            if ($player->getResearchLevel($machineName) < $level) {
                return false;
            }
        }

        return true;
    }

    /**
     * The research lab level the standing salvage corps needs before the
     * recycler's research prerequisites can be researched at all: the
     * highest lab requirement among the prereqs still missing. Shielding
     * technology (lab 6) is the binding one; combustion drive (lab 1)
     * never is. Zero when every prereq is already met.
     */
    private function corpsResearchLabTarget(PlayerService $player): int
    {
        $target = 0;

        foreach ($this->recyclerResearchPrereqs() as $machineName => $level) {
            if ($player->getResearchLevel($machineName) >= $level) {
                continue;
            }

            foreach (ObjectService::getObjectByMachineName($machineName)->requirements as $requirement) {
                if ($requirement->object_machine_name === 'research_lab') {
                    $target = max($target, (int) $requirement->level);
                }
            }
        }

        return $target;
    }

    /**
     * True when the infrastructure trio — robot factory, shipyard and
     * research lab — has reached the configured maturity level on this
     * planet. Past that point the trio stops being a priority build:
     * structureCandidateOrder() drops it back to plain pacing scores, and
     * play() runs the fleet, defense and research phases before the economy
     * structures claim the stockpile. Zero or below disables the hand-off
     * entirely.
     */
    private function infrastructureMature(PlanetService $planet): bool
    {
        $level = (int) config('bots.economy.infrastructure_maturity_level', 9);

        return $level > 0
            && $planet->getObjectLevel('robot_factory') >= $level
            && $planet->getObjectLevel('shipyard') >= $level
            && $planet->getObjectLevel('research_lab') >= $level;
    }

    /**
     * The research-discipline lab floor: a research line at level 5 keeps the
     * lab at 6, a line at level 7 keeps it at 8 — the lab stays a step ahead
     * of the research that needs it, the way a player who wants to keep
     * researching never lets the lab lag behind. buildResearch() pauses new
     * research orders while the floor binds, and structureCandidateOrder()
     * prices the lab above the economy line until it is met. Zero below the
     * first threshold; the pacing formula and the salvage corps floor stack
     * on top of it.
     */
    private function researchLabFloor(PlayerService $player): int
    {
        $highest = $this->highestResearchLevel($player);

        if ($highest >= 7) {
            return 8;
        }

        if ($highest >= 5) {
            return 6;
        }

        return 0;
    }

    /**
     * Cap a research level by the personality trait that drives it (see the
     * 'cap_scaling' section in config/bots.php).
     *
     * @param array<string, int> $caps
     */
    private function effectiveResearchCap(string $machineName, Personality $personality, array $caps): int
    {
        $cap = $caps[$machineName] ?? 0;

        /** @var array<string, array{group: array<int, string>, trait: string}> $scaling */
        $scaling = config('bots.research.cap_scaling', []);

        foreach ($scaling as $policy) {
            if (in_array($machineName, $policy['group'], true)) {
                return $personality->scaledCap($cap, (float) $personality->{$policy['trait']});
            }
        }

        return $cap;
    }

    /**
     * Queue units on one planet: colony ships when there are free slots, solar
     * satellites while power-starved, class-locked hulls ahead of the cargo
     * banks and the standing fleet draw, then the personality-driven military
     * upkeep fleet.
     */
    private function buildUnits(BrainSnapshot $snapshot, PlanetService $planet, Personality $personality): int
    {
        $player = $snapshot->player;
        $actions = 0;

        // One colony ship whenever the bot has room to grow and none pending
        // in stock. (Dispatched ships leave stock, so this naturally avoids
        // queueing duplicates while a colony is in flight.)
        $hasFreeColonySlot = $player->planets->planetCount() < $player->getMaxPlanetAmount();
        $colonyShip = $snapshot->colonyShipsInStock;

        if ($hasFreeColonySlot && $colonyShip < 1 && $planet->getObjectLevel('shipyard') >= 4) {
            $actions += $this->queueUnits($planet, 'colony_ship', 1, withReserve: false);
        }

        // Cheap energy fix once robot factories allow satellites.
        if (
            $planet->getResourceProductionFactor() < (int) config('bots.economy.energy_floor_factor', 100) &&
            $planet->getObjectLevel('robot_factory') >= 4
        ) {
            $actions += $this->queueUnits($planet, 'solar_satellite', 1, withReserve: false);
        }

        // Class ships: Reapers (Generals) and Pathfinders (Discoverers) are
        // class-locked hulls in the engine, so only the matching bot can
        // build them. They queue before the cargo banks and the standing
        // fleet draw — queued orders charge at queue time, so the class pack
        // gets paid for first and the banks only claim what is left. The
        // expedition loop waits on Pathfinders: one rides along to double the
        // Dark Matter finds, and they are the only hulls that can harvest the
        // position-16 expedition debris, while the war policy raids with the
        // strongest hulls the class offers. Each hull checks its own
        // requirement set (the engine gates both by character class anyway).
        if ((int) $planet->getPlanetId() === $this->homePlanetId($snapshot)) {
            $characterClassService = app(CharacterClassService::class);
            $user = $player->getUser();

            if (
                $characterClassService->isGeneral($user) &&
                $planet->getShipUnits()->getAmountByMachineName('reaper') <
                (int) config('bots.classships.reaper_stock_target', 2) &&
                ObjectService::objectRequirementsMet('reaper', $planet)
            ) {
                $actions += $this->queueUnits($planet, 'reaper', 1, withReserve: true);
            }

            if (
                $characterClassService->isDiscoverer($user) &&
                $planet->getShipUnits()->getAmountByMachineName('pathfinder') <
                (int) config('bots.classships.pathfinder_stock_target', 3) &&
                ObjectService::objectRequirementsMet('pathfinder', $planet)
            ) {
                $actions += $this->queueUnits($planet, 'pathfinder', 1, withReserve: true);
            }
        }

        // Standing transport bank: players keep cargo on standby whether or
        // not a transport is due right now. Small cargos are the everyday
        // workhorse while the yard is young; once the planet can build large
        // cargos (shipyard 4 + combustion 6) the bank switches over to them
        // — ten times the hold per queue slot — and small cargos stop being
        // queued entirely. The reactive batch in transportResources() stays
        // as the fallback spike.
        $isHome = (int) $planet->getPlanetId() === $this->homePlanetId($snapshot);
        $bankMultiplier = $personality->hasHabit('transport_hoarder') ? 2 : 1;
        $largeCargoReady = ObjectService::objectRequirementsMet('large_cargo', $planet);

        $smallCargoTarget = (int) config('bots.transport.small_cargo_target_per_planet', 2) * $bankMultiplier;
        $largeCargoTarget = (int) ($isHome
            ? config('bots.transport.large_cargo_target_home', 5)
            : config('bots.transport.large_cargo_target_colony', 2)) * $bankMultiplier;
        $bankBatch = (int) config('bots.transport.bank_batch_size', 4);

        if (
            !$largeCargoReady &&
            $planet->getObjectLevel('shipyard') >= 2 &&
            $planet->getShipUnits()->getAmountByMachineName('small_cargo') < $smallCargoTarget
        ) {
            $actions += $this->queueUnits(
                $planet,
                'small_cargo',
                min($bankBatch, $smallCargoTarget - $planet->getShipUnits()->getAmountByMachineName('small_cargo')),
                withReserve: true
            );
        }

        if (
            $largeCargoReady &&
            $planet->getShipUnits()->getAmountByMachineName('large_cargo') < $largeCargoTarget
        ) {
            $actions += $this->queueUnits(
                $planet,
                'large_cargo',
                min($bankBatch, $largeCargoTarget - $planet->getShipUnits()->getAmountByMachineName('large_cargo')),
                withReserve: true
            );
        }

        // Standing fleet: grow the military stock toward the personality's
        // share, scaled by strength — the higher the bot's score, the
        // bigger the fleet it aims for. Each behavior profile draws from its
        // own hull mix — the collector turtles with cruisers and battleships,
        // the general hunts with everything that bites, the discoverer
        // balances the lines — and locked or unaffordable hulls fall through
        // the draw. (Combat-optimal unit planning remains phase 3; this is
        // deliberate "a bit of everything" texture.)
        $targetFleet = (int) round(
            (int) config('bots.military.unit_value_base', 200) * $personality->militaryShare * max(1, $player->planets->planetCount())
                * $this->strengthFactor($player)
        );

        if (
            $snapshot->militaryUnitCount < $targetFleet &&
            $planet->getObjectLevel('shipyard') >= 2
        ) {
            $actions += $this->queueFleetMix($planet, $personality);
        }

        // Crawlers raise mine output; the engine caps the bonus at 8 crawlers
        // per total mine level, so grow the stock toward that usable cap.
        // Only Collector accounts may build them (engine character-class
        // gate in ObjectService::objectCharacterClassMet). The build dice
        // pace production — the cap sits far above any starter stock, and
        // an every-visit builder would spend whole shipyard visits on the
        // same hull — and pending orders count toward the cap like stock:
        // crawlers past the cap earn energy debt and no output, so the
        // yard never doubles up past it. The power-headroom gate keeps the
        // yard off crawlers while the planet is short: every crawler adds
        // 50 energy debt, and stacking them onto a red power bar digs the
        // shortage deeper instead of paying for itself.
        $crawlerCap = $this->crawlerCap($planet);

        if (
            $crawlerCap > 0 &&
            $this->isCollectorClass($snapshot) &&
            $planet->energy()->get() >= (int) config('bots.harvest.crawler_min_energy', 100) &&
            $planet->getShipUnits()->getAmountByMachineName('crawler') + $this->pendingCrawlers($planet) < $crawlerCap &&
            random_int(1, 100) <= (int) round((float) config('bots.harvest.crawler_build_chance', 0.35) * 100)
        ) {
            $actions += $this->queueUnits($planet, 'crawler', (int) config('bots.harvest.batch_size', 10), withReserve: true);
        }

        // Espionage probes keep the war policy's scouting loop fed. Stock
        // them on the home planet only (smallest planet id) so probe
        // spending stays in one place. The build dice pace production:
        // counter-espionage eats probes faster than an every-visit refill
        // can pay for, and at 1000 crystal a probe that refill is an
        // economy-wide crystal drain. A trickle below the loss rate keeps
        // the supply thin and self-sustaining. The hard cap is the outer
        // rail: once probes in stock plus pending orders reach
        // probe_hard_cap, no further probe ever queues, whatever the
        // stock target says.
        if (
            (int) $planet->getPlanetId() === $this->homePlanetId($snapshot) &&
            $personality->aggression >= (float) config('bots.war.min_aggression_spy', 0.2) &&
            $snapshot->player->getEffectiveEspionageLevel() >= (int) config('bots.war.spy.min_espionage_level', 1) &&
            $this->probeStock($snapshot) < (int) config('bots.war.spy.probe_stock_target', 3) &&
            $this->probeCapHeadroom($snapshot, $planet) &&
            random_int(1, 100) <= (int) round((float) config('bots.war.spy.probe_build_chance', 1.0) * 100)
        ) {
            $actions += $this->queueUnits($planet, 'espionage_probe', 1, withReserve: true);
        }

        return $actions;
    }

    /**
     * The bot's home planet id. Registration always places the home colony
     * first, so the smallest planet id is the home.
     */
    private function homePlanetId(BrainSnapshot $snapshot): int
    {
        $ids = array_map(
            static fn (PlanetService $owned): int => $owned->getPlanetId(),
            $snapshot->planets,
        );

        return $ids === [] ? 0 : (int) min($ids);
    }

    /**
     * Total espionage probes across the bot's planets.
     */
    private function probeStock(BrainSnapshot $snapshot): int
    {
        $stock = 0;
        foreach ($snapshot->planets as $planet) {
            $stock += $planet->getShipUnits()->getAmountByMachineName('espionage_probe');
        }

        return $stock;
    }

    /**
     * Probe production headroom under the hard cap (fork-original,
     * best-effort): the bot's probe supply is everything it owns or has
     * ordered — probes in stock across all planets, orders still pending
     * in the home shipyard (probes are only ever built there), and probes
     * in flight on its own mission legs. Once that reaches the cap the
     * brain never queues another probe, whatever the stock target says —
     * a rail against probe hoarding. Each probe sits on exactly one
     * unprocessed mission row at a time, so the in-flight sum never
     * double-counts. A cap below one disables the rail.
     */
    private function probeCapHeadroom(BrainSnapshot $snapshot, PlanetService $planet): bool
    {
        $cap = (int) config('bots.war.spy.probe_hard_cap', 25);
        if ($cap < 1) {
            return true;
        }

        $pending = (int) UnitQueue::where('planet_id', $planet->getPlanetId())
            ->where('object_id', ObjectService::getObjectByMachineName('espionage_probe')->id)
            ->where('processed', 0)
            ->sum('object_amount');

        $inFlight = (int) FleetMission::where('user_id', $snapshot->player->getId())
            ->where('espionage_probe', '>', 0)
            ->where('processed', 0)
            ->where('canceled', 0)
            ->sum('espionage_probe');

        return $this->probeStock($snapshot) + $pending + $inFlight < $cap;
    }

    /**
     * Number of crawlers whose production bonus is still effective on this
     * planet (8 per total mine level, see the production engine). Zero means
     * the planet's mining is too small to pay off crawlers yet.
     */
    private function crawlerCap(PlanetService $planet): int
    {
        $mineLevels = array_sum(
            array_map(fn (string $mine): int => $planet->getObjectLevel($mine), array_keys(self::MINE_MAP))
        );

        return $mineLevels * (int) config('bots.harvest.crawlers_per_mine_level', 8);
    }

    /**
     * Crawler orders still pending in this planet's shipyard. They count
     * toward the usable cap just like delivered stock (fork-original rail,
     * best-effort): crawlers beyond the cap add energy debt and no output,
     * so a queued batch must stop the next visit from re-queuing.
     */
    private function pendingCrawlers(PlanetService $planet): int
    {
        return (int) UnitQueue::where('planet_id', $planet->getPlanetId())
            ->where('object_id', ObjectService::getObjectByMachineName('crawler')->id)
            ->where('processed', 0)
            ->sum('object_amount');
    }

    /**
     * Whether the bot plays the Collector character class — the only class
     * the engine lets build crawlers.
     */
    private function isCollectorClass(BrainSnapshot $snapshot): bool
    {
        return app(CharacterClassService::class)->isCollector($snapshot->player->getUser());
    }

    /**
     * Queue one standing-fleet batch using the hull-mix weights for the
     * personality's behavior profile. The candidate order is a weighted
     * draw without replacement over the whole mix, and the first hull that
     * is affordable and researchable wins — an unaffordable heavy pick
     * falls through to something buildable, like a player checking what
     * they can pay for today. Profiles without a configured mix (or the
     * fallback) field light fighters until research opens the real lines.
     */
    private function queueFleetMix(PlanetService $planet, Personality $personality): int
    {
        /** @var array<string, int> $mix */
        $mix = (array) config(
            'bots.military.fleet_mix.' . $personality->profile,
            ['light_fighter' => 100]
        );
        $batchSize = (int) config('bots.military.batch_size', 5);

        $pool = $mix;

        while ($pool !== []) {
            $roll = mt_rand(1, max(1, array_sum($pool)));
            $picked = null;

            foreach ($pool as $machineName => $weight) {
                $roll -= (int) $weight;

                if ($roll <= 0) {
                    $picked = $machineName;
                    break;
                }
            }

            /** @var string $picked */
            $picked ??= (string) array_key_last($pool);
            unset($pool[$picked]);

            // Class-locked hulls respect their stock caps: once the home
            // pack is complete the standing-fleet draw stops topping them
            // up and falls through to the next candidate, so the mix never
            // overruns reaper_stock_target / pathfinder_stock_target.
            if ($this->classShipStockMet($planet, $picked)) {
                continue;
            }

            $queued = $this->queueUnits($planet, $picked, $batchSize, withReserve: true);

            if ($queued > 0) {
                return $queued;
            }
        }

        return 0;
    }

    /**
     * Whether a class-locked hull has reached its configured stock target.
     * Only hulls with a classship stock target are capped; every other hull
     * returns false so the standing-fleet draw is unaffected.
     */
    private function classShipStockMet(PlanetService $planet, string $machineName): bool
    {
        $targetKey = match ($machineName) {
            'reaper' => 'bots.classships.reaper_stock_target',
            'pathfinder' => 'bots.classships.pathfinder_stock_target',
            default => null,
        };

        if ($targetKey === null) {
            return false;
        }

        return $planet->getShipUnits()->getAmountByMachineName($machineName)
            >= (int) config($targetKey, 0);
    }

    /**
     * Defense tier build order for one personality. Default is strongest
     * affordable first; "fodder_first" bots work the other way round like
     * players who start with a mountain of rocket launchers and light lasers
     * and only add big guns as the cheap lines disappoint.
     *
     * @return array<int, string>
     */
    private function defenseTierOrder(Personality $personality): array
    {
        $tiers = self::DEFENSE_TIERS;

        if ($personality->hasHabit('fodder_first')) {
            return array_reverse($tiers);
        }

        return $tiers;
    }

    /**
     * Planetary defense for bunker-leaning personalities: grow each planet's
     * combat defense stock toward the strength-scaled bar — the flat
     * `defense_unit_base * defense_bias` floor times the score multiplier —
     * using the strongest defense tier whose shipyard and research
     * requirements the planet currently meets. Depth (shield domes,
     * anti-ballistic missiles) takes its turn once the flat floor holds, so
     * the scaled bar never starves the one-off turtle layer. Personalities
     * below `defense_min_bias` never build defense at all (Generals spend
     * everything on the fleet).
     */
    private function buildDefense(PlanetService $planet, PlayerService $player, Personality $personality): int
    {
        if ($personality->defenseBias < $this->defenseMinBias()) {
            return 0;
        }

        if ($planet->getObjectLevel('shipyard') < 1) {
            return 0;
        }

        $holdings = $this->combatDefenseAmount($planet);
        $floor = $this->defenseTarget($personality);

        // Depth first once the flat floor holds: domes and the ABM stock
        // are a one-off turtle layer, and the growing bar below would
        // otherwise claim every visit forever and starve them out.
        // Token-defense personalities stay below the depth floor — their
        // silo is saved for the interplanetary missile bank the war policy
        // spends on defended loot, and domes are turtle tech.
        if ($holdings >= $floor && $personality->defenseBias >= $this->defenseDepthMinBias()) {
            $depth = $this->buildDefenseDepth($planet);

            if ($depth > 0) {
                return $depth;
            }
        }

        $target = $this->defenseStrengthTarget($personality, $player);

        if ($holdings < $target) {
            $batchSize = (int) config('bots.military.defense_batch_size', 10);

            // Strongest tier the purse can fund wins: the full batch when it
            // stretches that far, otherwise a partial order of however many
            // units it does stretch to — a heavy laser the wallet only partly
            // affords still beats dropping the whole visit to rocket
            // launchers. Only unmet research/shipyard gates, or a purse that
            // cannot fund even one unit, fall through to the next, cheaper
            // tier.
            foreach ($this->defenseTierOrder($personality) as $machineName) {
                if (!ObjectService::objectRequirementsMet($machineName, $planet)) {
                    continue;
                }

                $affordable = min(
                    $batchSize,
                    $this->maxAffordableUnits($planet, $machineName, withReserve: true),
                );

                if ($affordable > 0) {
                    $queued = $this->queueUnits($planet, $machineName, $affordable, withReserve: true);

                    if ($queued > 0) {
                        return $queued;
                    }
                }
            }
        }

        // Below the floor, a gated turret line (unmet requirements or an
        // empty purse) still falls through to depth, as it always did.
        if ($holdings < $floor && $personality->defenseBias >= $this->defenseDepthMinBias()) {
            return $this->buildDefenseDepth($planet);
        }

        return 0;
    }

    /**
     * Standing combat defense: the shooting tiers only. Shield domes and
     * missiles are excluded — they are depth, not the counted body, and
     * letting them count toward `defense_unit_base` would hollow out the
     * turret line once they start getting built.
     */
    private function combatDefenseAmount(PlanetService $planet): int
    {
        $defense = $planet->getDefenseUnits();

        $amount = 0;
        foreach (self::DEFENSE_TIERS as $machineName) {
            $amount += $defense->getAmountByMachineName($machineName);
        }

        return $amount;
    }

    /**
     * Defense depth, for worlds whose combat tier target already holds: a
     * couple of shield domes (in the original game each dome shields the
     * whole defense stack for one more regenerating round, so a pair of
     * layers covers the usual opening salvos) and an anti-ballistic missile
     * stock for missile interception.
     */
    private function buildDefenseDepth(PlanetService $planet): int
    {
        $domeTarget = (int) config('bots.military.shield_dome_target', 2);
        $defense = $planet->getDefenseUnits();

        // Each dome type is a once-per-planet build — the engine caps it,
        // the shipyard queue included — so the depth pair can only ever be
        // one small plus one large, never two of a kind. Counting delivered
        // and queued per type keeps the bot out of the queue race that once
        // delivered two small domes to one world.
        /** @var array<string, int> $domeHeld */
        $domeHeld = [
            'small_shield_dome' => $defense->getAmountByMachineName('small_shield_dome')
                + $this->queuedUnitAmount($planet, ['small_shield_dome']),
            'large_shield_dome' => $defense->getAmountByMachineName('large_shield_dome')
                + $this->queuedUnitAmount($planet, ['large_shield_dome']),
        ];

        if ($domeHeld['small_shield_dome'] + $domeHeld['large_shield_dome'] < $domeTarget) {
            // Prefer the strongest dome the planet has researched; small
            // domes are the early layer, large ones the late upgrade.
            foreach (['large_shield_dome', 'small_shield_dome'] as $machineName) {
                if ($domeHeld[$machineName] > 0 || !ObjectService::objectRequirementsMet($machineName, $planet)) {
                    continue;
                }

                $queued = $this->queueUnits($planet, $machineName, 1, withReserve: true);

                if ($queued > 0) {
                    return $queued;
                }
            }
        }

        return $this->buildAbmStock($planet);
    }

    /**
     * Anti-ballistic missile stock. The engine keeps ABMs in the missile
     * silo (10 slots per silo level) and makes silo level 2 the build
     * prerequisite, so the brain raises the silo toward `abm_silo_level`
     * before ordering missiles; the stock is capped by whichever of
     * `abm_target` and the silo capacity comes first.
     */
    private function buildAbmStock(PlanetService $planet): int
    {
        $abmTarget = (int) config('bots.military.abm_target', 20);

        if ($abmTarget <= 0) {
            return 0;
        }

        $siloTarget = (int) config('bots.military.abm_silo_level', 2);
        $siloLevel = (int) $planet->getObjectLevel('missile_silo');

        // Silo levels are raised by the building pass (structureCandidateOrder
        // scores the silo while depth is wanted), so the economy queue is
        // never fought over. Until the silo reaches the missile tier, there
        // is nothing to order.
        if ($siloLevel < $siloTarget) {
            return 0;
        }

        $siloCapacity = $siloLevel * 10;
        $held = $planet->getDefenseUnits()->getAmountByMachineName('anti_ballistic_missile');
        $target = min($abmTarget, $siloCapacity);

        if ($held + $this->queuedUnitAmount($planet, ['anti_ballistic_missile']) >= $target) {
            return 0;
        }

        $batchSize = (int) config('bots.military.defense_batch_size', 10);

        return $this->queueUnits(
            $planet,
            'anti_ballistic_missile',
            min($batchSize, $target - $held),
            withReserve: true,
        );
    }

    /**
     * Interplanetary missile bank for aggressive personalities: players
     * keep a few IGMs in the silo for the fight their fleet cannot win —
     * the war policy spends them on defended loot it cannot raid outright.
     * IGMs share the silo with ABMs, so the bank fits into the slots left
     * over after the defense stock. Silo levels come from the building
     * pass; until the silo exists there is nothing to order.
     */
    private function buildIgmStock(PlanetService $planet, Personality $personality): int
    {
        if ($personality->aggression < $this->missileMinAggression()) {
            return 0;
        }

        $stockTarget = (int) config('bots.military.igm_stock_target', 10);

        if ($stockTarget <= 0) {
            return 0;
        }

        $siloLevel = (int) $planet->getObjectLevel('missile_silo');

        if ($siloLevel < (int) config('bots.military.igm_silo_level', 4)) {
            return 0;
        }

        // ABMs share the silo, so the IGM bank never squeezes the defense
        // stock out of its slots.
        $abmHeld = $planet->getDefenseUnits()->getAmountByMachineName('anti_ballistic_missile');
        $abmQueued = $this->queuedUnitAmount($planet, ['anti_ballistic_missile']);
        $target = min($stockTarget, $siloLevel * 10 - $abmHeld - $abmQueued);

        $held = $planet->getDefenseUnits()->getAmountByMachineName('interplanetary_missile');

        if ($target <= 0 || $held + $this->queuedUnitAmount($planet, ['interplanetary_missile']) >= $target) {
            return 0;
        }

        $batchSize = (int) config('bots.military.igm_batch_size', 5);

        return $this->queueUnits(
            $planet,
            'interplanetary_missile',
            min($batchSize, $target - $held),
            withReserve: true,
        );
    }

    /**
     * Not-yet-finished unit builds of these machine names on one planet, so
     * single-item depth orders are not stacked while the first is queued.
     * Completed rows (processed = 1) are excluded and partially built
     * batches only count their remainder.
     *
     * @param array<int, string> $machineNames
     */
    private function queuedUnitAmount(PlanetService $planet, array $machineNames): int
    {
        $objectIds = array_map(
            static fn (string $machineName): int => ObjectService::getObjectByMachineName($machineName)->id,
            $machineNames,
        );

        return (int) UnitQueue::where('planet_id', $planet->getPlanetId())
            ->where('processed', 0)
            ->whereIn('object_id', $objectIds)
            ->sum(DB::raw('object_amount - object_amount_progress'));
    }

    /**
     * Combat defense unit target for one personality: the counted shooting
     * tiers only, `defense_unit_base` scaled by the personality's bias.
     * This is the flat floor — the gate the depth layer (domes, ABMs)
     * unlocks at, and the base of the growing bar below.
     */
    private function defenseTarget(Personality $personality): int
    {
        return (int) round(
            (int) config('bots.military.defense_unit_base', 120) * $personality->defenseBias
        );
    }

    /**
     * The strength-scaled combat defense bar for one player: the flat floor
     * times the score multiplier. The bar climbs with the score, and the
     * score climbs with everything the bot builds — so a developing bot's
     * yard never truly finishes: the stronger it gets, the more defenses it
     * aims for.
     */
    private function defenseStrengthTarget(Personality $personality, PlayerService $player): int
    {
        return (int) round($this->defenseTarget($personality) * $this->strengthFactor($player));
    }

    /**
     * Strength multiplier from the player's general score: one extra unit of
     * ambition per `strength_score_scale` score points. A fresh bot sits at
     * ~1x its flat targets, a 100k-score bot fields at double, a
     * million-score bot at eleven times — defenses and fleets alike. The
     * multiplier applies to the targets only; the flat floor still gates
     * the depth layer (domes, ABMs).
     */
    private function strengthFactor(PlayerService $player): float
    {
        $scale = (float) config('bots.military.strength_score_scale', 100000);

        if ($scale <= 0.0) {
            return 1.0;
        }

        return 1.0 + $player->getCachedGeneralScore() / $scale;
    }

    /**
     * Minimum defense_bias at which a personality builds any planetary defense.
     */
    private function defenseMinBias(): float
    {
        return (float) config('bots.military.defense_min_bias', 0.2);
    }

    /**
     * Minimum defense_bias at which a personality builds defense depth (the
     * dome and missile layer) on top of its combat tiers.
     */
    private function defenseDepthMinBias(): float
    {
        return (float) config('bots.military.defense_depth_min_bias', 0.3);
    }

    /**
     * Minimum aggression at which a personality keeps interplanetary
     * missiles: silo for them, a stock in it, and volleys from the war
     * policy against targets its fleet cannot crack.
     */
    private function missileMinAggression(): float
    {
        return (float) config('bots.war.missiles.min_aggression', 0.5);
    }

    /**
     * Dispatch one colonisation mission from the first planet that holds a
     * colony ship, targeting a nearby empty position.
     */
    private function colonise(BrainSnapshot $snapshot, Personality $personality): int
    {
        $player = $snapshot->player;

        if ($player->planets->planetCount() >= $player->getMaxPlanetAmount()) {
            return 0;
        }

        // Colonisation bias gates how eager the bot is about expansion.
        if (mt_rand(0, 100) > $personality->colonisationBias * 100) {
            return 0;
        }

        $colonyShipObject = ObjectService::getUnitObjectByMachineName('colony_ship');

        foreach ($snapshot->planets as $planet) {
            if ($planet->getShipUnits()->getAmountByMachineName('colony_ship') < 1) {
                continue;
            }

            $target = $this->colonisationTargetFinder->findFor(
                $player,
                (int) config('bots.colonisation.max_system_distance', 12)
            );

            if ($target === null) {
                return 0;
            }

            $units = new UnitCollection();
            $units->addUnit($colonyShipObject, 1);

            try {
                /** @var FleetMissionService $fleetMissionService */
                $fleetMissionService = resolve(FleetMissionService::class, ['player' => $player]);
                $fleetMissionService->createNewFromPlanet(
                    $planet,
                    $target,
                    PlanetType::Planet,
                    self::MISSION_TYPE_COLONISATION,
                    $units,
                    new Resources(0, 0, 0, 0),
                    10.0
                );

                return 1;
            } catch (Throwable) {
                // Target race (someone colonized first) or missing fuel —
                // simply try again on the next heartbeat.
                return 0;
            }
        }

        return 0;
    }

    /**
     * Inter-planet logistics (docs/BOT-AI-PLAN.md §5): ship resources from
     * planets whose storage of a resource is nearly full (and which have no
     * use for that resource themselves) to planets whose unfinished
     * construction backlog exceeds what their own stock plus a few hours of
     * production can cover. A planet with scarce resources never ships them
     * out, so transports never starve their own economy.
     */
    private function transportResources(BrainSnapshot $snapshot, Personality $personality): int
    {
        $maxMissions = (int) config('bots.transport.actions_per_visit', 1);
        $coverHours = (float) config('bots.transport.demand_cover_hours', 6);
        $sourceSaturation = (float) config('bots.transport.source_saturation', 0.8);
        $keepFraction = (float) config('bots.transport.source_keep_fraction', 0.4);
        $minAmount = (float) config('bots.transport.min_amount', 5000);

        /** @var array<int, array<string, float>> $demand Per planet or moon id: resource => needed amount. */
        $demand = [];
        /** @var array<int, array<string, float>> $supply Per planet id: resource => sendable amount. */
        $supply = [];

        foreach ($snapshot->planets as $planet) {
            $planetId = $planet->getPlanetId();
            $backlog = $snapshot->queuedBacklog[$planetId] ?? new Resources(0, 0, 0, 0);

            foreach (self::RESOURCES as $resource) {
                $stock = $planet->getResources()->$resource->get();
                $shortfall = $backlog->$resource->get()
                    - $stock
                    - $this->productionPerHour($planet, $resource) * $coverHours;

                if ($shortfall > 0) {
                    $demand[$planetId][$resource] = $shortfall;

                    continue;
                }

                if ($this->storageSaturation($planet, $resource) >= $sourceSaturation) {
                    $sendable = $stock - $this->storageCapacity($planet, $resource) * $keepFraction;

                    if ($sendable > 0) {
                        $supply[$planetId][$resource] = $sendable;
                    }
                }
            }
        }

        // Moons have no production of their own, so their demand comes from
        // the development plan rather than the queue backlog alone: a broke
        // moon could never afford the first build that would create backlog
        // to signal demand. Whatever is already queued counts as covered.
        foreach ($snapshot->moons as $moon) {
            $moonId = $moon->getPlanetId();
            $plan = $this->moonConstructionPlan($moon, $snapshot->player, $personality);
            $backlog = $snapshot->queuedBacklog[$moonId] ?? new Resources(0, 0, 0, 0);

            foreach (self::RESOURCES as $resource) {
                $shortfall = $plan->$resource->get()
                    + $backlog->$resource->get()
                    - $moon->getResources()->$resource->get();

                if ($shortfall > 0) {
                    $demand[$moonId][$resource] = $shortfall;
                }
            }
        }

        if ($demand === [] || $supply === []) {
            return 0;
        }

        $transporter = ObjectService::getUnitObjectByMachineName('large_cargo');
        $capacity = $transporter->properties->capacity->calculate($snapshot->player)->totalValue;

        if ($capacity <= 0) {
            return 0;
        }

        $missions = 0;
        $actions = 0;

        /** @var PlanetService $source */
        foreach ($snapshot->planets as $source) {
            if ($missions >= $maxMissions) {
                break;
            }

            $sourceId = $source->getPlanetId();

            if (!isset($supply[$sourceId])) {
                continue;
            }

            /** @var PlanetService $target */
            foreach (array_merge($snapshot->planets, $snapshot->moons) as $target) {
                if ($missions >= $maxMissions) {
                    break;
                }

                $targetId = $target->getPlanetId();

                if ($targetId === $sourceId) {
                    continue;
                }

                $targetDemand = $demand[$targetId] ?? [];

                if ($targetDemand === []) {
                    continue;
                }

                $cargo = [];
                $total = 0.0;

                foreach ($targetDemand as $resource => $needed) {
                    // Read the live supply counter: earlier missions on this
                    // visit already reduced it.
                    $available = $supply[$sourceId][$resource] ?? 0.0;

                    if ($available <= 0) {
                        continue;
                    }

                    $amount = min($needed, $available);
                    $cargo[$resource] = $amount;
                    $total += $amount;
                }

                if ($total < $minAmount) {
                    continue;
                }

                $shipsNeeded = (int) ceil($total / $capacity);

                $shipsAvailable = $source->getShipUnits()->getAmountByMachineName('large_cargo');

                if ($shipsAvailable < 1) {
                    // No ships to move the cargo: grow the transporter pool
                    // instead, the mission goes out on a later heartbeat.
                    $actions += $this->queueUnits(
                        $source,
                        'large_cargo',
                        min($shipsNeeded, (int) config('bots.transport.transporter_batch_size', 20)),
                        withReserve: true
                    );

                    continue;
                }

                $ships = min($shipsAvailable, $shipsNeeded);
                $shipCapacity = $ships * $capacity;

                // Cap the cargo to what the dispatched ships can carry.
                if ($total > $shipCapacity) {
                    $scale = $shipCapacity / $total;

                    foreach ($cargo as $resource => $amount) {
                        $cargo[$resource] = floor($amount * $scale);
                    }

                    $total = (float) array_sum($cargo);

                    if ($total < $minAmount) {
                        continue;
                    }
                }

                $units = new UnitCollection();
                $units->addUnit($transporter, $ships);

                try {
                    /** @var FleetMissionService $fleetMissionService */
                    $fleetMissionService = resolve(FleetMissionService::class, ['player' => $snapshot->player]);
                    $fleetMissionService->createNewFromPlanet(
                        $source,
                        $target->getPlanetCoordinates(),
                        $target->getPlanetType(),
                        self::MISSION_TYPE_TRANSPORT,
                        $units,
                        new Resources(
                            (int) ($cargo['metal'] ?? 0),
                            (int) ($cargo['crystal'] ?? 0),
                            (int) ($cargo['deuterium'] ?? 0),
                            0,
                        ),
                        10.0,
                    );

                    $missions++;

                    // Bookkeeping so a source is not drained twice within one
                    // visit and a target does not receive duplicate cargo.
                    foreach ($cargo as $resource => $amount) {
                        $supply[$sourceId][$resource] -= $amount;
                        $demand[$targetId][$resource] -= $amount;

                        if ($supply[$sourceId][$resource] <= 0) {
                            unset($supply[$sourceId][$resource]);
                        }

                        if (($demand[$targetId][$resource] ?? 0) <= 0) {
                            unset($demand[$targetId][$resource]);
                        }
                    }
                } catch (Throwable) {
                    // Not enough fuel or a race on the target planet; retry on
                    // the next heartbeat.
                }
            }
        }

        return $actions + $missions;
    }

    /**
     * Moon play: raise the facility line and a defense garrison on every
     * owned moon. This fork gates moon defense builds behind the same
     * shipyard and robot factory levels as on planets, so the bot raises
     * those too; jump gates stay a late-game human toy.
     */
    private function developMoons(BrainSnapshot $snapshot, Personality $personality): int
    {
        $actions = 0;

        foreach ($snapshot->moons as $moon) {
            $actions += $this->developMoon($moon, $snapshot->player, $personality);
        }

        return $actions;
    }

    /**
     * One moon visit: lunar base line first, then the moon defense garrison
     * at half the strength-scaled combat bar. Funding arrives via
     * transportResources() shipping `moonConstructionPlan` to the moon.
     */
    private function developMoon(PlanetService $moon, PlayerService $player, Personality $personality): int
    {
        $facilityLine = [
            'lunar_base' => (int) config('bots.moon.lunar_base_target', 3),
            'sensor_phalanx' => (int) config('bots.moon.sensor_phalanx_target', 1),
            'robot_factory' => (int) config('bots.moon.robot_factory_target', 2),
            'shipyard' => (int) config('bots.moon.shipyard_target', 2),
        ];

        foreach ($facilityLine as $machineName => $target) {
            if ($this->queueStructureUpToLevel($moon, $machineName, $target)) {
                return 1;
            }
        }

        if ($personality->defenseBias < $this->defenseMinBias()) {
            return 0;
        }

        $garrisonTarget = intdiv($this->defenseStrengthTarget($personality, $player), 2);

        if ($this->combatDefenseAmount($moon) >= $garrisonTarget) {
            return 0;
        }

        $batchSize = (int) config('bots.military.defense_batch_size', 10);

        // The same partial-order ladder as the planetary defense: a strong
        // garrison tier the purse only partly affords still beats dropping to
        // a weaker one; only a tier no unit of can reach falls through.
        foreach ($this->defenseTierOrder($personality) as $machineName) {
            if (!ObjectService::objectRequirementsMet($machineName, $moon)) {
                continue;
            }

            $affordable = min(
                $batchSize,
                $this->maxAffordableUnits($moon, $machineName, withReserve: false),
            );

            if ($affordable > 0) {
                $queued = $this->queueUnits($moon, $machineName, $affordable, withReserve: false);

                if ($queued > 0) {
                    return $queued;
                }
            }
        }

        return 0;
    }

    /**
     * Resource cost of the moon's unfinished development plan: the facility
     * levels still missing plus the defense garrison still missing (priced
     * at the cheapest tier). This is the moon's funding signal for
     * transportResources(); moons cannot signal through queue backlog alone
     * because that needs a first build they cannot afford.
     */
    private function moonConstructionPlan(PlanetService $moon, PlayerService $player, Personality $personality): Resources
    {
        $plan = new Resources(0, 0, 0, 0);

        $targets = [
            'lunar_base' => (int) config('bots.moon.lunar_base_target', 3),
            'sensor_phalanx' => (int) config('bots.moon.sensor_phalanx_target', 1),
            'robot_factory' => (int) config('bots.moon.robot_factory_target', 2),
            'shipyard' => (int) config('bots.moon.shipyard_target', 2),
        ];

        foreach ($targets as $machineName => $target) {
            $current = (int) $moon->getObjectLevel($machineName);

            if ($target <= $current) {
                continue;
            }

            $remaining = ObjectService::getObjectCumulativeCost($machineName, $target);
            $spent = ObjectService::getObjectCumulativeCost($machineName, $current);

            $plan->add(new Resources(
                $remaining->metal->get() - $spent->metal->get(),
                $remaining->crystal->get() - $spent->crystal->get(),
                $remaining->deuterium->get() - $spent->deuterium->get(),
                0,
            ));
        }

        if ($personality->defenseBias >= $this->defenseMinBias()) {
            // Same strength-scaled bar as the garrison pass, so the transport
            // funding signal keeps asking for the garrison the moon is owed.
            $garrisonTarget = intdiv($this->defenseStrengthTarget($personality, $player), 2);
            $missing = $garrisonTarget - $this->combatDefenseAmount($moon);

            if ($missing > 0) {
                // Rocket launcher is the cheapest tier; its unit price is the
                // garrison budget proxy for both facility funding math and
                // transport demand.
                $price = ObjectService::getObjectRawPrice('rocket_launcher');

                $plan->add(new Resources(
                    (int) ($price->metal->get() * $missing),
                    (int) ($price->crystal->get() * $missing),
                    0,
                    0,
                ));
            }
        }

        return $plan;
    }

    /**
     * Queue the next level of a structure unless the configured target — or
     * the level already in the queue — is reached. In-flight rows count so a
     * funded moon cannot stack one level past its target.
     */
    private function queueStructureUpToLevel(PlanetService $planet, string $machineName, int $target): bool
    {
        if ($target <= 0) {
            return false;
        }

        $objectId = ObjectService::getObjectByMachineName($machineName)->id;
        $level = (int) $planet->getObjectLevel($machineName);

        $queuedLevels = (int) BuildingQueue::where('planet_id', $planet->getPlanetId())
            ->where('object_id', $objectId)
            ->where('processed', 0)
            ->count();

        if ($level + $queuedLevels >= $target) {
            return false;
        }

        if (!$this->isAffordable($planet, $machineName, withReserve: false)) {
            return false;
        }

        try {
            $this->buildingQueueService->add($planet, $objectId);

            return true;
        } catch (Exception) {
            // Queue full, no fields or requirements unmet; retry next visit.
            return false;
        }
    }

    /**
     * Debris harvesting. Recyclers work two kinds of fields: the bot's own
     * coordinates (battle debris is free money that otherwise decays) and
     * battlefield cleanup runs at coordinates where the bot's OWN battle or
     * spy reports still remember a fat debris field — humans fly the
     * recyclers out to the wreck site they just made, and so should the
     * bots. A field the bot's own battle report vouches for is never
     * forgotten: recyclers always follow up on the wreckage a battle just
     * made, win or lose. Own-coordinate debris is cleared before any travel
     * run, then jobs run richest-field-first; values are misread like a
     * human eyeball would (value_fuzz), empty harbors get an emergency
     * batch, a small standing corps trickles along in peacetime, and
     * recyclers sit out while an attack fleet is inbound at their
     * destination.
     */
    private function recycleDebris(BrainSnapshot $snapshot): int
    {
        $now = (int) Date::now()->timestamp;

        // Humans forget the salvage run; recycling is a habit, not a clock.
        // The bot never forgets its own wreckage, though: a fresh battle
        // report vouches for debris its fleets made or witnessed, and the
        // harvest always goes. Only the rumor of a spy report is forgettable.
        if (
            !$this->remembersBattleWreckage($snapshot, $now) &&
            random_int(1, 100) <= (int) round((float) config('bots.recycle.forget_chance', 0.15) * 100)
        ) {
            return 0;
        }

        $maxMissions = (int) config('bots.recycle.actions_per_visit', 1);
        $minDebrisValue = (float) config('bots.recycle.min_debris_value', 10000);
        $fuzz = max(0.0, (float) config('bots.recycle.value_fuzz', 0.4));

        $recycler = ObjectService::getUnitObjectByMachineName('recycler');
        $capacity = $recycler->properties->capacity->calculate($snapshot->player)->totalValue;

        if ($capacity <= 0) {
            return 0;
        }

        $actions = 0;
        $missions = 0;

        // Emergency replacement batch: a field sits at a planet whose harbor
        // holds no recyclers at all.
        /** @var PlanetService $planet */
        foreach ($snapshot->planets as $planet) {
            $debris = $snapshot->debrisFields[$planet->getPlanetId()] ?? null;

            if (
                $debris !== null &&
                $debris->sum() >= $minDebrisValue &&
                $planet->getShipUnits()->getAmountByMachineName('recycler') < 1
            ) {
                // Only as many recyclers as the field actually needs — a
                // flat batch would idle hulls the field cannot pay for (a
                // single 20k hold carries a 12k field whole).
                $needed = max(1, (int) ceil($debris->sum() / $capacity));
                $actions += $this->queueUnits(
                    $planet,
                    'recycler',
                    min((int) config('bots.recycle.recycler_batch_size', 3), $needed),
                    withReserve: true,
                );
            }
        }

        // Standing salvage corps: top the harbor stock back up in peacetime
        // so the next battle gets harvested the same hour it happens, not one
        // build cycle later. Skipped when the emergency batch already fired
        // (the order book says "enough recyclers are on the way").
        $corpsTarget = max(0, (int) config('bots.recycle.corps_target', 2));

        if (
            $corpsTarget > 0 &&
            $actions === 0 &&
            random_int(1, 100) <= (int) round((float) config('bots.recycle.corps_build_chance', 0.6) * 100) &&
            $this->recyclerStock($snapshot) < $corpsTarget
        ) {
            foreach ($snapshot->planets as $planet) {
                if ((int) $planet->getPlanetId() === $this->homePlanetId($snapshot)) {
                    $actions += $this->queueUnits($planet, 'recycler', 1, withReserve: true);
                    break;
                }
            }
        }

        // Harvest jobs: one per (field, launching body) for the bot's own
        // coordinates (planets and moons alike), plus reported battlefields
        // away from home which launch from wherever the recyclers rest.
        /** @var array<int, array{key: string, coordinate: Coordinate, value: float, from: PlanetService|null, own: bool}> $jobs */
        $jobs = [];
        $ownKeys = [];

        foreach (array_merge($snapshot->planets, $snapshot->moons) as $body) {
            $debris = $snapshot->debrisFields[$body->getPlanetId()] ?? null;

            if ($debris === null) {
                continue;
            }

            $coordinate = $body->getPlanetCoordinates();
            $key = $coordinate->galaxy . ':' . $coordinate->system . ':' . $coordinate->position;
            $ownKeys[$key] = true;

            $jobs[] = [
                'key' => $key,
                'coordinate' => $coordinate,
                'value' => $debris->sum(),
                'from' => $body,
                'own' => true,
            ];
        }

        foreach ($this->salvageFields($snapshot, $now, $ownKeys) as $salvage) {
            $jobs[] = $salvage + ['from' => null, 'own' => false];
        }

        // The rumor mill (fork-original, best-effort, NOT documented
        // upstream): on a low-chance roll the bot "hears" where the
        // galaxy's wreckage is richest and adds the biggest live debris
        // field in range as a job — the one gated exception to the
        // reports-only rule above. Fields a report already vouches for,
        // own coordinates, and fields below the value floor are neither
        // duplicated nor considered.
        if (random_int(1, 100) <= (int) round((float) config('bots.recycle.peek_chance', 0.2) * 100)) {
            $knownKeys = $ownKeys;
            foreach ($jobs as $job) {
                $knownKeys[$job['key']] = true;
            }

            $rumor = $this->richestLiveDebrisField($snapshot, $knownKeys);
            if ($rumor !== null) {
                $jobs[] = $rumor + ['from' => null, 'own' => false];
            }
        }

        // Own yard before the road: debris on the bot's own planets and moons
        // is free money it already stands on, so it is cleared before any
        // travel run. Then rich fields before crumbs — humans hoover the big
        // wreck first.
        usort($jobs, static function (array $a, array $b): int {
            if ($a['own'] !== $b['own']) {
                return $a['own'] ? -1 : 1;
            }

            return $b['value'] <=> $a['value'];
        });

        // Field value already committed to by this visit's dispatches, so a
        // planet AND a moon at the same coordinates don't both ship a full
        // wave for one field.
        /** @var array<string, float> $claimed */
        $claimed = [];

        foreach ($jobs as $job) {
            if ($missions >= $maxMissions) {
                break;
            }

            // Fleet slots: the engine refuses a mission at the ceiling
            // (GameMission::start throws), so check the same budget up
            // front — a full sky never wastes a dispatch attempt, and a
            // bot with computer-tech headroom flies several fields in one
            // visit as long as recyclers rest for every wave.
            if ($snapshot->player->getFleetSlotsInUse() >= $snapshot->player->getFleetSlotsMax()) {
                break;
            }

            // The human eyeball on the numbers: the compared value is
            // misread by up to +/- fuzz, so fat fields occasionally get
            // ignored and crumb fields occasionally get a "what the heck".
            $misread = $job['value'] * (mt_rand(
                (int) round((1 - min(1.0, $fuzz)) * 100),
                (int) round((1 + $fuzz) * 100),
            ) / 100);

            if ($misread < $minDebrisValue) {
                continue;
            }

            $remaining = $job['value'] - ($claimed[$job['key']] ?? 0.0);
            if ($remaining <= 0) {
                continue;
            }

            // No duplicate salvage runs: a field with one of our recyclers
            // still flying to it is skipped entirely — own coordinates
            // included, because the debris sits uncollected until the
            // mission lands and a second visit would ship a redundant wave
            // at the same wreck.
            if ($this->hasRecycleInFlight($snapshot, $job['coordinate'])) {
                continue;
            }

            if ($job['own'] && $this->hasIncomingHostiles($snapshot, $job['coordinate'])) {
                // Recyclers loitering at a field are easy prey while an
                // attack fleet is inbound there — park them until it passes.
                continue;
            }

            $from = $job['from'] ?? $this->recyclerHarbor($snapshot);

            if ($from === null) {
                continue;
            }

            $payload = min(
                $from->getShipUnits()->getAmountByMachineName('recycler'),
                (int) ceil($remaining / $capacity),
            );

            if ($payload < 1) {
                continue;
            }

            $units = new UnitCollection();
            $units->addUnit($recycler, $payload);

            try {
                /** @var FleetMissionService $fleetMissionService */
                $fleetMissionService = resolve(FleetMissionService::class, ['player' => $snapshot->player]);
                $fleetMissionService->createNewFromPlanet(
                    $from,
                    $job['coordinate'],
                    PlanetType::DebrisField,
                    self::MISSION_TYPE_RECYCLE,
                    $units,
                    new Resources(0, 0, 0, 0),
                    10.0,
                );

                $claimed[$job['key']] = ($claimed[$job['key']] ?? 0.0) + $payload * $capacity;
                $missions++;
            } catch (Throwable) {
                // Fuel shortage, or the field vanished (vulture or decay)
                // while the report still vouched for it; retry next visit.
            }
        }

        return $actions + $missions;
    }

    /**
     * Whether any of the bot's own battle reports within the salvage TTL
     * still vouch for a debris field — wreckage its fleets made at the
     * target or witnessed at home. Ownership lives only on the delivered
     * message, so the reports table is joined through the messages table
     * (the same rule salvageFields uses). This is what lets the harvest run
     * skip the forget roll: the bot remembers the fight it just won or lost
     * and always sends recyclers to collect.
     */
    private function remembersBattleWreckage(BrainSnapshot $snapshot, int $now): bool
    {
        $ttlSeconds = max(1, (int) config('bots.recycle.salvage_ttl_hours', 6)) * 3600;
        $userId = $snapshot->player->getId();

        return BattleReport::query()
            ->whereNotNull('debris')
            ->where('created_at', '>=', date('Y-m-d H:i:s', $now - $ttlSeconds))
            ->whereExists(function (Builder $query) use ($userId): void {
                $query->select(DB::raw(1))
                    ->from('messages')
                    ->where('messages.user_id', $userId)
                    ->whereColumn('messages.battle_report_id', 'battle_reports.id');
            })
            ->exists();
    }

    /**
     * Battlefield debris the bot remembers: coordinates whose debris field
     * one of the bot's OWN battle reports (it made the wreck itself) or spy
     * reports saw within the salvage TTL. The live debris table is never
     * queried — a bot that peeked would know every field in reach the
     * moment it appeared, while humans only go where they saw wreckage.
     * Position 16 is excluded (regular recyclers cannot reach it; the
     * ExpeditionPolicy Pathfinder loop handles those fields).
     *
     * @param array<string, bool> $ownKeys Coordinates already covered by the snapshot's own bodies.
     * @return array<int, array{key: string, coordinate: Coordinate, value: float}>
     */
    private function salvageFields(BrainSnapshot $snapshot, int $now, array $ownKeys): array
    {
        $ttlSeconds = max(1, (int) config('bots.recycle.salvage_ttl_hours', 6)) * 3600;
        $maxSystems = (int) config('bots.recycle.max_system_distance', 5);
        $userId = $snapshot->player->getId();
        $since = date('Y-m-d H:i:s', $now - $ttlSeconds);

        $battleReports = BattleReport::query()
            ->whereNotNull('debris')
            ->where('created_at', '>=', $since)
            ->whereExists(function (Builder $query) use ($userId): void {
                $query->select(DB::raw(1))
                    ->from('messages')
                    ->where('messages.user_id', $userId)
                    ->whereColumn('messages.battle_report_id', 'battle_reports.id');
            })
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $spyReports = EspionageReport::query()
            ->whereNotNull('debris')
            ->where('created_at', '>=', $since)
            ->whereExists(function (Builder $query) use ($userId): void {
                $query->select(DB::raw(1))
                    ->from('messages')
                    ->where('messages.user_id', $userId)
                    ->whereColumn('messages.espionage_report_id', 'espionage_reports.id');
            })
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        /** @var array<string, array{key: string, coordinate: Coordinate, value: float}> $fields */
        $fields = [];

        $collect = static function (int $galaxy, int $system, int $position, array|null $debris) use (&$fields, $ownKeys, $snapshot, $maxSystems): void {
            if ($position === 16 || !is_array($debris)) {
                return;
            }

            $value = (float) (($debris['metal'] ?? 0) + ($debris['crystal'] ?? 0) + ($debris['deuterium'] ?? 0));

            if ($value <= 0) {
                return;
            }

            $key = $galaxy . ':' . $system . ':' . $position;

            if (isset($ownKeys[$key]) || isset($fields[$key])) {
                return;
            }

            $inRange = false;
            foreach ($snapshot->planets as $planet) {
                $home = $planet->getPlanetCoordinates();
                if ($home->galaxy === $galaxy && abs($home->system - $system) <= $maxSystems) {
                    $inRange = true;
                    break;
                }
            }

            if (!$inRange) {
                return;
            }

            $fields[$key] = [
                'key' => $key,
                'coordinate' => new Coordinate($galaxy, $system, $position),
                'value' => $value,
            ];
        };

        foreach ($battleReports as $report) {
            $collect((int) $report->planet_galaxy, (int) $report->planet_system, (int) $report->planet_position, $report->debris);
        }

        foreach ($spyReports as $report) {
            $collect((int) $report->planet_galaxy, (int) $report->planet_system, (int) $report->planet_position, $report->debris);
        }

        return array_values($fields);
    }

    /**
     * The richest live debris field within the salvage range — the rumor
     * mill's target (fork-original, best-effort). This is the one gated
     * exception to the reports-only rule: a low per-visit chance roll lets
     * the bot "hear" where the galaxy's wreckage is biggest and fly to it.
     * The range matches salvageFields (same galaxy, within
     * max_system_distance systems of any owned planet); position 16 is
     * excluded (regular recyclers cannot reach it); fields below the value
     * floor or already known to the bot (own coordinates, fields a report
     * vouches for) are skipped, so a rumor never doubles a known job.
     *
     * @param array<string, bool> $knownKeys Coordinates already jobbed this visit.
     * @return array{key: string, coordinate: Coordinate, value: float}|null
     */
    private function richestLiveDebrisField(BrainSnapshot $snapshot, array $knownKeys): array|null
    {
        $maxSystems = (int) config('bots.recycle.max_system_distance', 5);
        $minValue = (float) config('bots.recycle.min_debris_value', 10000);

        /** @var array<int, array{int, int}> $anchors */
        $anchors = [];
        foreach ($snapshot->planets as $planet) {
            $coords = $planet->getPlanetCoordinates();
            $anchors[] = [(int) $coords->galaxy, (int) $coords->system];
        }
        if ($anchors === []) {
            return null;
        }

        $galaxies = array_unique(array_map(static fn (array $anchor): int => $anchor[0], $anchors));

        $fields = DebrisField::query()
            ->whereIn('galaxy', $galaxies)
            ->whereRaw('(metal + crystal + deuterium) >= ?', [$minValue])
            ->where('planet', '!=', 16)
            ->get();

        $best = null;
        $bestValue = 0.0;

        foreach ($fields as $field) {
            $galaxy = (int) $field->galaxy;
            $system = (int) $field->system;
            $position = (int) $field->planet;

            $key = $galaxy . ':' . $system . ':' . $position;
            if (isset($knownKeys[$key])) {
                continue;
            }

            $inRange = false;
            foreach ($anchors as [$anchorGalaxy, $anchorSystem]) {
                if ($anchorGalaxy === $galaxy && abs($anchorSystem - $system) <= $maxSystems) {
                    $inRange = true;
                    break;
                }
            }
            if (!$inRange) {
                continue;
            }

            $value = (float) $field->metal + (float) $field->crystal + (float) $field->deuterium;
            if ($value > $bestValue) {
                $bestValue = $value;
                $best = [
                    'key' => $key,
                    'coordinate' => new Coordinate($galaxy, $system, $position),
                    'value' => $value,
                ];
            }
        }

        return $best;
    }

    /**
     * Recyclers resting in the bot's harbors (planets and moons).
     */
    private function recyclerStock(BrainSnapshot $snapshot): int
    {
        $stock = 0;

        foreach (array_merge($snapshot->planets, $snapshot->moons) as $body) {
            $stock += $body->getShipUnits()->getAmountByMachineName('recycler');
        }

        return $stock;
    }

    /**
     * The body with the most recyclers at rest — the launch harbor for a
     * salvage run away from home.
     */
    private function recyclerHarbor(BrainSnapshot $snapshot): PlanetService|null
    {
        $best = null;
        $bestCount = 0;

        foreach (array_merge($snapshot->planets, $snapshot->moons) as $body) {
            $count = $body->getShipUnits()->getAmountByMachineName('recycler');

            if ($count > $bestCount) {
                $best = $body;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /**
     * Whether an enemy attack fleet is inbound at these coordinates right
     * now (our own missions never count; mirrors the war policy's threat
     * query, but keyed on the coordinate so moons sharing a planet's spot
     * are covered too).
     */
    private function hasIncomingHostiles(BrainSnapshot $snapshot, Coordinate $coordinate): bool
    {
        $now = (int) Date::now()->timestamp;

        return FleetMission::query()
            ->where('galaxy_to', $coordinate->galaxy)
            ->where('system_to', $coordinate->system)
            ->where('position_to', $coordinate->position)
            ->whereIn('mission_type', [self::MISSION_TYPE_ATTACK, self::MISSION_TYPE_ACS_ATTACK])
            ->where('processed', 0)
            ->where('canceled', 0)
            ->where('time_arrival', '>', $now)
            ->where('user_id', '!=', $snapshot->player->getId())
            ->exists();
    }

    /**
     * Whether the bot's own recyclers are already flying to this debris
     * field (our own fleet history — no live-state peeking needed).
     */
    private function hasRecycleInFlight(BrainSnapshot $snapshot, Coordinate $coordinate): bool
    {
        return FleetMission::query()
            ->where('user_id', $snapshot->player->getId())
            ->where('mission_type', self::MISSION_TYPE_RECYCLE)
            ->where('galaxy_to', $coordinate->galaxy)
            ->where('system_to', $coordinate->system)
            ->where('position_to', $coordinate->position)
            ->where('processed', 0)
            ->where('canceled', 0)
            ->exists();
    }

    /**
     * Hourly production of a resource on a planet.
     */
    private function productionPerHour(PlanetService $planet, string $resource): float
    {
        return match ($resource) {
            'metal' => $planet->getMetalProductionPerHour(),
            'crystal' => $planet->getCrystalProductionPerHour(),
            'deuterium' => $planet->getDeuteriumProductionPerHour(),
            default => 0.0,
        };
    }

    /**
     * Storage capacity of a resource on a planet.
     */
    private function storageCapacity(PlanetService $planet, string $resource): float
    {
        return match ($resource) {
            'metal' => $planet->metalStorage()->get(),
            'crystal' => $planet->crystalStorage()->get(),
            'deuterium' => $planet->deuteriumStorage()->get(),
            default => 0.0,
        };
    }

    /**
     * Keep the profile's key officer hired (docs/BOT-AI-PLAN.md §7): renew
     * once the current period is down to the configured window, and never
     * spend Dark Matter that would take the bot below the DM reserve floor.
     */
    private function hireOfficer(PlayerService $player, Personality $personality): int
    {
        $officer = Officer::tryFrom(
            (string) config('bots.officers.profile_mapping.' . $personality->profile, '')
        );
        if ($officer === null) {
            return 0;
        }

        $user = $player->getUser();

        $renewWindow = (int) config('bots.officers.renew_within_days', 2);
        if ($this->officerService->getRemainingDays($user, $officer) > $renewWindow) {
            return 0;
        }

        $cost = $this->officerService->getHireCost($officer);
        if ($user->dark_matter < $cost + (int) config('bots.officers.dm_reserve', 1000)) {
            return 0;
        }

        try {
            $this->officerService->hire($user, $officer);
            return 1;
        } catch (Exception) {
            // Lost the Dark Matter to a concurrent debit; retry next heartbeat.
            return 0;
        }
    }

    /**
     * Queue N units of a machine name, pre-checked for affordability so a
     * silent UnitQueueService::add() no-op is never mistaken for success.
     */
    private function queueUnits(PlanetService $planet, string $machineName, int $amount, bool $withReserve): int
    {
        if ($amount <= 0 || !$this->isAffordable($planet, $machineName, $withReserve, $amount)) {
            return 0;
        }

        $objectId = ObjectService::getObjectByMachineName($machineName)->id;
        $before = (int) UnitQueue::where('planet_id', $planet->getPlanetId())
            ->where('object_id', $objectId)
            ->where('processed', 0)
            ->sum('object_amount');

        try {
            $this->unitQueueService->add($planet, $objectId, $amount);
        } catch (Throwable) {
            return 0;
        }

        // The queue service swallows unmet requirements and unaffordable
        // orders silently (it caps the order to what is buildable), so
        // "no exception" is not proof of a queued order — compare the
        // pending stock of this object before and after.
        $after = (int) UnitQueue::where('planet_id', $planet->getPlanetId())
            ->where('object_id', $objectId)
            ->where('processed', 0)
            ->sum('object_amount');

        return $after > $before ? 1 : 0;
    }

    /**
     * Check that the planet can pay the full build price, optionally keeping a
     * reserve buffer so bot economies never run their stocks to zero.
     */
    private function isAffordable(
        PlanetService $planet,
        string $machineName,
        bool $withReserve,
        int $amount = 1
    ): bool {
        try {
            $price = ObjectService::getObjectPrice($machineName, $planet);
        } catch (Throwable) {
            return false;
        }

        $current = $planet->getResources();
        $reserveFraction = $withReserve ? (float) config('bots.economy.reserve_fraction', 0.1) : 0.0;

        foreach (['metal', 'crystal', 'deuterium'] as $resource) {
            $balance = $current->$resource->get() - $price->$resource->get() * $amount;

            if ($balance < 0 || $balance < $current->$resource->get() * $reserveFraction) {
                return false;
            }
        }

        return true;
    }

    /**
     * The most units of one machine the planet can pay for right now, with no
     * upper cap: the biggest order the reserves still leave room for, under
     * the same math `isAffordable` gates with — so a count returned here
     * always passes that gate, and `queueUnits` (which re-checks through
     * `isAffordable` and caps at the engine's own max build amount) stays the
     * final arbiter regardless. Uncapped when no resource prices the machine;
     * zero when even a single unit is out of reach.
     */
    private function maxAffordableUnits(
        PlanetService $planet,
        string $machineName,
        bool $withReserve,
    ): int {
        try {
            $price = ObjectService::getObjectPrice($machineName, $planet);
        } catch (Throwable) {
            return 0;
        }

        $current = $planet->getResources();
        $reserveFraction = $withReserve ? (float) config('bots.economy.reserve_fraction', 0.1) : 0.0;

        $max = PHP_INT_MAX;

        foreach (['metal', 'crystal', 'deuterium'] as $resource) {
            $unitPrice = $price->$resource->get();

            if ($unitPrice <= 0) {
                // A free resource never binds the order size.
                continue;
            }

            $available = $current->$resource->get() * (1.0 - $reserveFraction);
            $max = min($max, (int) floor($available / $unitPrice));
        }

        return $max;
    }

    /**
     * Fraction of a resource storage that is currently full.
     */
    private function storageSaturation(PlanetService $planet, string $resource): float
    {
        $capacity = match ($resource) {
            'metal' => $planet->metalStorage()->get(),
            'crystal' => $planet->crystalStorage()->get(),
            'deuterium' => $planet->deuteriumStorage()->get(),
            default => 0.0,
        };

        if ($capacity <= 0) {
            return 0.0;
        }

        return min(1.0, $planet->getResources()->$resource->get() / $capacity);
    }

    /**
     * Highest research level the player has across all capped research lines.
     */
    private function highestResearchLevel(PlayerService $player): int
    {
        /** @var array<string, int> $caps */
        $caps = config('bots.research.caps', []);
        $highest = 0;

        foreach (array_keys($caps) as $machineName) {
            $highest = max($highest, $player->getResearchLevel($machineName));
        }

        return $highest;
    }
}
