<?php

namespace OGame\Services;

use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use OGame\Enums\AllianceClass;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\Alliance;
use OGame\Models\Enums\PlanetType;
use OGame\Models\Planet;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Models\User;

/**
 * Class AllianceSystemService.
 *
 * Whole-galaxy operations available to alliance classes (sensor phalanx
 * scans for Researchers).
 *
 * @package OGame\Services
 */
class AllianceSystemService
{
    public const PHALANX_COST = 40000;

    public function execute(int $uid, array $data): array
    {
        $hash = hash('sha256', json_encode([$data['action'], $data['planet_id'], $data['galaxy'], $data['system']], JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($uid, $data, $hash) {
            $allianceId = User::whereKey($uid)->value('alliance_id');
            $alliance = $allianceId ? Alliance::whereKey($allianceId)->lockForUpdate()->first() : null;
            $user = User::whereKey($uid)->lockForUpdate()->firstOrFail();
            $prior = DB::table('alliance_system_operations')->where(['user_id' => $uid, 'request_id' => $data['request_id']])->first();
            if ($prior) {
                abort_unless(hash_equals($prior->payload_hash, $hash), 409, __('alliance_class.changed'));
                return json_decode($prior->result, true, flags: JSON_THROW_ON_ERROR);
            }
            $required = $data['action'] === 'phalanx' ? AllianceClass::RESEARCHER : AllianceClass::WARRIOR;
            abort_unless($alliance && (int) $user->alliance_id === $alliance->id && $alliance->alliance_class === $required->value, 403, __('alliance_class.forbidden'));
            abort_if($user->vacation_mode, 403, __('alliance_class.vacation'));
            $body = Planet::whereKey($data['planet_id'])->where('user_id', $uid)->where('destroyed', 0)->lockForUpdate()->first();
            abort_unless($body !== null, 403, __('alliance_class.forbidden'));
            $player = app(PlayerServiceFactory::class)->make($uid, true);
            $planet = app(PlanetServiceFactory::class)->makeForPlayer($player, $body->id, false);
            $planet->update();
            $result = $data['action'] === 'phalanx' ? $this->phalanx($player, $planet, $data) : $this->espionage($player, $planet, $data);
            DB::table('alliance_system_operations')->insert([
                'user_id' => $uid, 'request_id' => $data['request_id'], 'payload_hash' => $hash,
                'result' => json_encode($result, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            return $result;
        }, 5);
    }

    /**
     * @return Builder<Planet>
     */
    private function targets(array $data): Builder
    {
        return Planet::where('galaxy', $data['galaxy'])->where('system', $data['system'])
            ->where('destroyed', 0)->whereNotNull('user_id')->orderBy('planet')->orderBy('planet_type')->orderBy('id');
    }

    private function espionage(PlayerService $player, PlanetService $origin, array $data): array
    {
        $fleets = app(FleetMissionService::class);
        $probeCount = max(1, $player->getEspionageProbesAmount() ?? 1);
        $results = [];
        foreach ($this->targets($data)->whereIn('planet_type', [1, 3])->where('user_id', '!=', $player->getId())->get() as $target) {
            if ($player->getFleetSlotsInUse() >= $player->getFleetSlotsMax() || $origin->getObjectAmount('espionage_probe') < $probeCount) {
                $results[] = ['position' => $target->planet, 'type' => $target->planet_type, 'success' => false, 'message' => __('alliance_class.limited')];
                continue;
            }
            $owner = app(PlayerServiceFactory::class)->make($target->user_id, true);
            app(PlanetServiceFactory::class)->makeForPlayer($owner, $target->id, false);
            $coordinates = new Coordinate($target->galaxy, $target->system, $target->planet);
            $units = new UnitCollection();
            $units->addUnit(ObjectService::getUnitObjectByMachineName('espionage_probe'), $probeCount);
            try {
                // Each target uses a savepoint so one failure does not roll back
                // completed targets; the request result commits with all dispatches.
                $mission = DB::transaction(fn () => $fleets->createNewFromPlanet($origin, $coordinates, PlanetType::from($target->planet_type), 6, $units, new Resources(), 10));
                $results[] = ['position' => $target->planet, 'type' => $target->planet_type, 'success' => true, 'mission_id' => $mission->id];
            } catch (QueryException $e) {
                throw $e;
            } catch (Exception $e) {
                $results[] = ['position' => $target->planet, 'type' => $target->planet_type, 'success' => false, 'message' => $e->getMessage()];
            }
            // Re-read the current moon after the atomic charge so the next target
            // cannot reuse a stale balance or probe count.
            $origin = app(PlanetServiceFactory::class)->makeForPlayer($player, $origin->getPlanetId(), false);
        }
        return ['success' => true, 'results' => $results, 'sent' => count(array_filter($results, fn ($r) => $r['success']))];
    }

    private function phalanx(PlayerService $player, PlanetService $moon, array $data): array
    {
        $phalanx = app(PhalanxService::class);
        $level = $moon->getObjectLevel('sensor_phalanx');
        abort_unless($moon->isMoon() && $level > 0, 422, __('alliance_class.moon_required'));
        $coordinates = $moon->getPlanetCoordinates();
        abort_unless($phalanx->canScanTarget($coordinates->galaxy, $coordinates->system, $level, new Coordinate($data['galaxy'], $data['system'], 1), $player->getId()), 422, __('alliance_class.out_of_range'));
        $movements = [];
        $targets = 0;
        foreach ($this->targets($data)->where('planet_type', 1)->where('user_id', '!=', $player->getId())->get() as $target) {
            $owner = app(PlayerServiceFactory::class)->make($target->user_id, true);
            if ($owner->isAdmin()) {
                continue;
            }
            $targets++;
            foreach ($phalanx->scanPlanetFleets($target->id, $player->getId()) as $movement) {
                $key = $movement['mission_id'] . ':' . (int) $movement['is_return_trip'];
                $movements[$key] = $movement;
            }
        }
        abort_unless($targets > 0, 422, __('alliance_class.no_targets'));
        abort_unless($moon->deductResourcesAtomic(new Resources(0, 0, self::PHALANX_COST, 0)), 422, __('alliance_class.deuterium_required'));
        $movements = array_values($movements);
        usort($movements, fn ($a, $b) => $a['display_time'] <=> $b['display_time']);
        return [
            'success' => true, 'scan_cost' => self::PHALANX_COST, 'fleet_count' => count($movements), 'server_time' => now()->timestamp,
            'content_html' => view('ingame.alliance.system_phalanx', ['movements' => $movements])->render(),
        ];
    }
}
