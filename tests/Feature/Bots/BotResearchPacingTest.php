<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use OGame\Bots\Brain\BotBrain;
use OGame\Bots\Brain\SnapshotBuilder;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Bot;
use OGame\Models\ResearchQueue;
use OGame\Models\Resources;
use OGame\Services\ObjectService;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use Tests\IsolatedAccountTestCase;

/**
 * Research pacing: a bot keeps exactly one research in its queue at a
 * time — no orders stack behind the one in flight — and every research
 * line the game has must be reachable by the priority list, or the bot
 * population sits at level 0 on that line forever.
 */
class BotResearchPacingTest extends IsolatedAccountTestCase
{
    /**
     * Create one bot with the random personality quirks pinned to known
     * values, so research caps and build orders are deterministic.
     */
    private function createBot(string $profile = 'collector'): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => $profile]));

        $bot = Bot::orderByDesc('id')->firstOrFail();

        // Snake_case keys — Personality::fromArray reads defense_bias,
        // military_share and research_drive, not their camelCase twins.
        $personality = $bot->personality;
        $personality['habits'] = [];
        $personality['aggression'] = 0.5;
        $personality['defense_bias'] = 0.5;
        $personality['military_share'] = 0.05;
        $personality['research_drive'] = 0.5;
        $bot->personality = $personality;
        $bot->save();

        return $bot;
    }

    /**
     * Reload the bot's player service with fresh state.
     */
    private function reloadPlayer(Bot $bot): PlayerService
    {
        return resolve(PlayerServiceFactory::class)->make($bot->user_id, true);
    }

    /**
     * The bot's (only) home planet.
     */
    private function homePlanet(PlayerService $player): PlanetService
    {
        $home = null;
        foreach ($player->planets->allPlanets() as $planet) {
            if ($home === null || $planet->getPlanetId() < $home->getPlanetId()) {
                $home = $planet;
            }
        }

        $this->assertNotNull($home);

        return $home;
    }

    /**
     * Run the brain exactly once against the bot's current state, mirroring
     * the heartbeat's "login" step first.
     */
    private function playOnce(Bot $bot): int
    {
        $player = $this->reloadPlayer($bot);

        $player->update();
        foreach ($player->planets->allPlanets() as $planet) {
            $planet->update();
        }

        return resolve(BotBrain::class)->play(
            resolve(SnapshotBuilder::class)->build($player),
            $bot->personalityObject(),
        );
    }

    /**
     * Set a building level directly (bypassing costs and requirements).
     */
    private function setLevel(PlanetService $planet, string $machineName, int $level): void
    {
        $planet->setObjectLevel(ObjectService::getObjectByMachineName($machineName)->id, $level);
    }

    /**
     * Number of pending (processed=0, canceled=0) research orders.
     */
    private function pendingResearch(PlanetService $planet): int
    {
        return ResearchQueue::where('planet_id', $planet->getPlanetId())
            ->where('processed', 0)
            ->where('canceled', 0)
            ->count();
    }

    /**
     * The bot keeps a single research in the queue: the first visit fills
     * the slot, a second visit stacks nothing behind it, and the visit
     * after the research finishes triggers the next line.
     */
    public function testBotQueuesOneResearchAtATime(): void
    {
        $bot = $this->createBot();
        $player = $this->reloadPlayer($bot);
        $planet = $this->homePlanet($player);

        // Make the priority list's head researchable: impulse drive wants
        // energy tech 1 plus lab 2. Fund it generously — the exact order
        // of the other branches must not decide this test.
        $this->setLevel($planet, 'research_lab', 2);
        $player->setResearchLevel('energy_technology', 1);
        $planet->addResources(new Resources(200_000, 100_000, 50_000, 0));

        // First visit: the single research slot fills.
        $this->playOnce($bot);
        $this->assertSame(1, $this->pendingResearch($planet), 'The first visit should fill the single research slot.');

        // Second visit: the slot is taken — nothing stacks behind it.
        $this->playOnce($bot);
        $this->assertSame(1, $this->pendingResearch($planet), 'A second research must not stack while one is in flight.');

        // The research finishes during the travel; the next visit's login
        // step processes it and the brain triggers the following line.
        $this->travel(4)->hours();
        $this->playOnce($bot);
        $this->assertSame(1, $this->pendingResearch($planet), 'After the research finishes the next line should queue.');
        $this->assertGreaterThanOrEqual(
            1,
            $this->reloadPlayer($bot)->getResearchLevel('impulse_drive'),
            'The finished research level should have landed.',
        );
    }

    /**
     * Every research line the game defines needs a slot in the priority
     * list and a cap: a line missing from either sits at level 0 for the
     * whole bot population forever.
     */
    public function testResearchPriorityCoversEveryTechLine(): void
    {
        /** @var array<int, string> $priority */
        $priority = config('bots.research.priority', []);
        /** @var array<string, int> $caps */
        $caps = config('bots.research.caps', []);

        $missing = [];
        foreach (ObjectService::getResearchObjects() as $object) {
            if (!in_array($object->machine_name, $priority, true) || !array_key_exists($object->machine_name, $caps)) {
                $missing[] = $object->machine_name;
            }
        }

        $this->assertSame([], $missing, 'Every research line needs a priority slot and a cap.');
    }
}
