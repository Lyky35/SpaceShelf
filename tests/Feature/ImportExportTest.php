<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OGame\Services\ImportExport\ImportExportService;
use OGame\Services\ImportExport\OfferRules;
use RuntimeException;
use Tests\IsolatedAccountTestCase;

class ImportExportTest extends IsolatedAccountTestCase
{
    private function offer(): int
    {
        $this->withHeader('X-CSRF-TOKEN', (string) csrf_token());
        $id = $this->postJson(route('import-export.today'))->assertOk()->json('offer.id');
        DB::table('import_export_offers')->where('id', $id)->update(['tier' => 'bronze', 'price_points' => 5000, 'reroll_dm' => 500]);
        return $id;
    }

    private function act(int $id, string $action, int $revision, array $extra = [], string|null $request = null): TestResponse
    {
        return $this->postJson(route('import-export.transact', [$id, $action]), $extra + [
            'request_id' => $request ?? (string) Str::uuid(), 'expected_revision' => $revision]);
    }

    private function source(int $pid, int $metal = 0, int $crystal = 0): array
    {
        return ['planet_id' => $pid, 'metal' => (string) $metal, 'crystal' => (string) $crystal, 'deuterium' => '0'];
    }

    public function testDailyOfferIsPrivateStableAndSealedUntilPaid(): void
    {
        $this->get(route('merchant.index'))->assertOk()->assertSee(route('import-export.index'));
        $this->get(route('import-export.index'))->assertOk()->assertSeeHtml('ie-buy');
        $this->getJson(route('import-export.state'))->assertJsonPath('phase', 'needs_offer');
        $id = $this->offer();
        $this->postJson(route('import-export.today'))->assertJsonPath('offer.id', $id)->assertJsonMissingPath('offer.item');
        $this->assertDatabaseHas('import_export_offers', ['id' => $id, 'current_item_key' => null]);
        $this->actingAs($this->createUser());
        $this->act($id, 'claim', 0)->assertNotFound();
        $this->getJson(route('import-export.state'))->assertJsonPath('phase', 'needs_offer');
    }

    public function testMixedPurchaseAndTwoRerollsProduceOneFinalHolding(): void
    {
        $id = $this->offer();
        DB::table('users')->where('id', $this->currentUserId)->update(['honor' => 15, 'dark_matter' => 1200]);
        $secondPlanet = $this->secondPlanetService;
        $this->assertNotNull($secondPlanet);
        $second = $secondPlanet->getPlanetId();
        DB::table('planets')->whereIn('id', [$this->currentPlanetId, $second])->update([
            'metal' => 3000, 'crystal' => 1500, 'time_last_update' => now()->timestamp]);
        $inputs = ['sources' => [$this->source($second, 0, 1000), $this->source($this->currentPlanetId, 2000)], 'honor' => '15'];
        $uuid = (string) Str::uuid();
        $first = $this->act($id, 'buy', 0, $inputs, $uuid)->assertOk()->assertJsonPath('half_points', '10000')->json();
        $this->act($id, 'buy', 0, $inputs, $uuid)->assertExactJson($first);
        $this->getJson(route('import-export.receipt', $uuid))->assertExactJson($first);
        $this->act($id, 'buy', 0, ['honor' => '14'] + $inputs, $uuid)->assertConflict();
        $this->assertDatabaseHas('users', ['id' => $this->currentUserId, 'honor' => 0]);
        $this->assertDatabaseHas('planets', ['id' => $second, 'crystal' => 500]);
        $this->assertDatabaseHas('planets', ['id' => $this->currentPlanetId, 'metal' => 1000]);
        $rollId = (string) Str::uuid();
        $secondItem = $this->act($id, 'reroll', 1, [], $rollId)->assertOk()->json();
        $this->assertContains($secondItem['item_key'], OfferRules::candidates('bronze', 1, $first['item_key']));
        $this->act($id, 'reroll', 1, [], $rollId)->assertExactJson($secondItem);
        $this->act($id, 'claim', 1)->assertConflict();
        $item = $this->act($id, 'reroll', 2)->assertOk()->json('item_key');
        $this->act($id, 'reroll', 3)->assertConflict();
        $this->assertDatabaseHas('users', ['id' => $this->currentUserId, 'dark_matter' => 200]);
        $this->assertEquals(2, DB::table('dark_matter_transactions')->where('type', 'import_export_reroll')->where('user_id', $this->currentUserId)->count());
        $claimId = (string) Str::uuid();
        $this->act($id, 'claim', 3, [], $claimId)->assertOk();
        $this->act($id, 'claim', 3, [], $claimId)->assertOk();
        $this->assertDatabaseHas('player_items', ['user_id' => $this->currentUserId, 'item_key' => $item, 'quantity' => 1]);
        $this->assertEquals(1, DB::table('item_movements')->where('import_offer_id', $id)->count());
    }

    public function testHalfPointLimitsAndSecondSourceRollback(): void
    {
        $id = $this->offer();
        $this->act($id, 'buy', 0, ['honor' => '0', 'sources' => [$this->source($this->currentPlanetId, 0, 3333)]])->assertUnprocessable();
        $this->act($id, 'buy', 0, ['honor' => '0', 'sources' => [$this->source($this->currentPlanetId, 0, 3335)]])->assertUnprocessable();
        DB::table('planets')->where('id', $this->currentPlanetId)->update(['crystal' => 4000.5, 'time_last_update' => now()->timestamp]);
        $foreign = $this->createForeignPlanet()->getPlanetId();
        $this->act($id, 'buy', 0, ['honor' => '0', 'sources' => [$this->source($this->currentPlanetId, 0, 3000), $this->source($foreign, 500)]])->assertForbidden();
        $this->assertDatabaseHas('planets', ['id' => $this->currentPlanetId, 'crystal' => 4000.5]);
        $this->act($id, 'buy', 0, ['honor' => '0', 'sources' => [$this->source($this->currentPlanetId, 0, 3334)]])->assertOk()->assertJsonPath('half_points', '10002');
        $this->assertDatabaseHas('planets', ['id' => $this->currentPlanetId, 'crystal' => 666.5]);
    }

    public function testMidnightReconcilesAndVacationKeepsPaidItem(): void
    {
        $this->travelTo(now('Etc/GMT-8')->setTime(23, 59, 59));
        $id = $this->offer();
        DB::table('users')->where('id', $this->currentUserId)->update(['honor' => -1]);
        $pay = ['honor' => '50', 'sources' => []];
        $this->act($id, 'buy', 0, $pay)->assertUnprocessable();
        DB::table('users')->where('id', $this->currentUserId)->update(['honor' => 70, 'dark_matter' => 1000]);
        $this->act($id, 'buy', 0, $pay)->assertOk();
        $item = $this->act($id, 'reroll', 1)->assertOk()->json('item_key');
        DB::table('users')->where('id', $this->currentUserId)->update(['vacation_mode' => true]);
        $this->act($id, 'reroll', 2)->assertForbidden();
        $this->travel(1)->seconds();
        $new = $this->postJson(route('import-export.today'))->assertOk()->json('offer.id');
        $this->assertNotEquals($id, $new);
        app(ImportExportService::class)->settleExpired();
        $this->act($id, 'claim', 2)->assertOk()->assertJsonPath('action', 'auto_claim');
        $this->act($new, 'buy', 0, $pay)->assertForbidden();
        $this->assertDatabaseHas('player_items', ['user_id' => $this->currentUserId, 'item_key' => $item, 'quantity' => 1]);
        $this->assertEquals(1, DB::table('item_movements')->where('import_offer_id', $id)->count());
    }

    public function testCatalogueTierAndRerollBoundaries(): void
    {
        foreach ([1 => 'bronze', 70 => 'bronze', 71 => 'silver', 95 => 'silver', 96 => 'gold', 100 => 'gold'] as $roll => $tier) {
            $this->assertSame($tier, OfferRules::tier($roll));
            $pool = OfferRules::candidates($tier, 1, null);
            $this->assertCount(6, $pool);
            foreach ($pool as $first) {
                $next = OfferRules::candidates($tier, 1, $first);
                $this->assertCount(2, $next);
                $this->assertNotContains($first, $next);
            }
        }
    }

    public function testReceiptFailureRollsBackDarkMatterAndInventory(): void
    {
        $id = $this->offer();
        DB::table('users')->where('id', $this->currentUserId)->update(['honor' => 50, 'dark_matter' => 500]);
        $first = $this->act($id, 'buy', 0, ['sources' => [], 'honor' => '50'])->assertOk()->json('item_key');
        $inject = true;
        DB::listen(function ($query) use (&$inject) {
            if ($inject && str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'import_export_actions')) {
                $inject = false;
                throw new RuntimeException('模拟回执写入中断');
            }
        });
        $this->act($id, 'reroll', 1)->assertStatus(500);
        $this->assertDatabaseHas('users', ['id' => $this->currentUserId, 'dark_matter' => 500]);
        $this->assertDatabaseMissing('dark_matter_transactions', ['user_id' => $this->currentUserId, 'type' => 'import_export_reroll']);
        $this->assertDatabaseHas('import_export_offers', ['id' => $id, 'rerolls_used' => 0, 'current_item_key' => $first]);
        $inject = true;
        $this->act($id, 'claim', 1)->assertStatus(500);
        $this->assertDatabaseMissing('item_movements', ['import_offer_id' => $id]);
        $this->assertDatabaseMissing('player_items', ['user_id' => $this->currentUserId, 'item_key' => $first]);
        DB::table('users')->where('id', $this->currentUserId)->update(['vacation_mode' => true]);
        $this->act($id, 'claim', 1)->assertOk();
    }
}
