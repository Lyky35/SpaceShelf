<?php

namespace OGame\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use OGame\Models\BattleReport;
use OGame\Models\Bot;
use OGame\Models\EspionageReport;
use OGame\Models\Planet;

/**
 * Combat-derived intel (fork-original, best-effort, NOT documented
 * upstream).
 *
 * When a battle ends, every participant reads a combat report listing the
 * force it faced. A bot folds that knowledge into its own espionage
 * history: the latest spy report on the battlefield — the one that failed
 * to reveal the fleet or the batteries (a shallow scan) — is filled in with
 * what the battle showed, so the next raid decision fights an honest
 * picture instead of attacking blind.
 *
 * Fleet composition comes from the report's aggregate blocks
 * (`attacker.units` / `defender.units` = the forces that started the
 * battle). Batteries never appear there — but the per-round log records the
 * defender's full fighting force (`defender_ships` carries the battery
 * entries), so the wall a bot walked into is reconstructed as: first-round
 * survivors plus the batteries that round recorded as lost.
 */
class CombatIntelService
{
    /**
     * Fold a resolved battle into the intel of the bots that fought it.
     *
     * The attacker's bot learns the defender's fleet and batteries at the
     * battlefield; the defender's bot learns the attacking fleet at the
     * attacker's home world. Only bots learn — a human reads the report
     * themselves. Only fields a report never revealed (NULL) are filled;
     * a revealed field is never overwritten, and a bot with no report on
     * the coordinates has nothing to fill.
     */
    public function learnFromBattle(int $reportId): void
    {
        $report = BattleReport::find($reportId);
        if ($report === null) {
            return;
        }

        $attacker = is_array($report->attacker) ? $report->attacker : [];
        $defender = is_array($report->defender) ? $report->defender : [];

        // Attacker side: the force it faced at the battlefield — the
        // defender's parked fleet plus the batteries that fought it.
        $defenderShips = $defender['units'] ?? null;
        if (is_array($defenderShips)) {
            $this->backfill(
                (int) ($attacker['player_id'] ?? 0),
                (int) $report->planet_galaxy,
                (int) $report->planet_system,
                (int) $report->planet_position,
                $defenderShips,
                $this->reconstructDefenses(is_array($report->rounds) ? $report->rounds : []),
            );
        }

        // Defender side: the attacking force at the attacker's home world.
        // The battle never shows the attacker's home batteries, so only the
        // fleet is learned.
        $attackerShips = $attacker['units'] ?? null;
        $homePlanetId = (int) ($attacker['planet_id'] ?? 0);
        if (is_array($attackerShips) && $homePlanetId > 0) {
            $home = Planet::find($homePlanetId);
            if ($home !== null) {
                $this->backfill(
                    (int) ($defender['player_id'] ?? 0),
                    (int) $home->galaxy,
                    (int) $home->system,
                    (int) $home->planet,
                    $attackerShips,
                    null,
                );
            }
        }
    }

    /**
     * Reconstruct the defender's starting batteries from the round log.
     *
     * Round 0's `defender_ships` is the surviving force AFTER the first
     * round (batteries included), and `defender_losses_in_this_round` names
     * the batteries that died in it. Starting count = first-round survivors
     * plus first-round losses; later rounds are already netted out of the
     * round-0 figure. Returns null when the log is empty (nothing observed).
     *
     * @param array<mixed> $rounds
     * @return array<string, int>|null
     */
    private function reconstructDefenses(array $rounds): array|null
    {
        if ($rounds === []) {
            return null;
        }

        $first = $rounds[0];
        if (!is_array($first)) {
            return null;
        }

        $defenseNames = [];
        foreach (ObjectService::getDefenseObjects() as $object) {
            $defenseNames[$object->machine_name] = true;
        }

        $counts = [];

        // First-round survivors, then the batteries that died in that same
        // round — together they are the count the battle started from.
        foreach ([$first['defender_ships'] ?? [], $first['defender_losses_in_this_round'] ?? []] as $entries) {
            if (!is_array($entries)) {
                continue;
            }

            foreach ($entries as $machineName => $amount) {
                if (isset($defenseNames[$machineName]) && $amount > 0) {
                    $counts[$machineName] = ($counts[$machineName] ?? 0) + (int) $amount;
                }
            }
        }

        return $counts;
    }

    /**
     * Fill the latest espionage report this player holds on the coordinates
     * with whatever the battle revealed. Only fields the report never
     * revealed (NULL) are filled. Ownership lives only on the delivered
     * message, so the reports table is joined through the messages table —
     * the same rule the war policy's intel lookup uses.
     *
     * @param array<string, int> $ships
     * @param array<string, int>|null $defense
     */
    private function backfill(int $userId, int $galaxy, int $system, int $position, array $ships, array|null $defense): void
    {
        if ($userId <= 0 || !Bot::query()->where('user_id', $userId)->exists()) {
            return;
        }

        $report = EspionageReport::query()
            ->where('planet_galaxy', $galaxy)
            ->where('planet_system', $system)
            ->where('planet_position', $position)
            ->whereExists(function (Builder $query) use ($userId): void {
                $query->select(DB::raw(1))
                    ->from('messages')
                    ->where('messages.user_id', $userId)
                    ->whereColumn('messages.espionage_report_id', 'espionage_reports.id');
            })
            ->orderByDesc('id')
            ->first();

        if ($report === null) {
            return;
        }

        $filled = false;

        if (!is_array($report->ships)) {
            $report->ships = $ships;
            $filled = true;
        }

        if ($defense !== null && !is_array($report->defense)) {
            $report->defense = $defense;
            $filled = true;
        }

        if ($filled) {
            $report->save();
        }
    }
}
