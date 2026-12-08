<?php

namespace OGame\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OGame\Services\Auction\AuctionInventory;
use OGame\Services\Auction\AuctionService;
use OGame\Services\PlayerService;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AuctionController extends OGameController
{
    public function index(PlayerService $player, AuctionService $auction): View
    {
        $this->setBodyId('traderOverview');
        return view('ingame.merchant.auction', ['initial' => $auction->state($player), 'player' => $player]);
    }

    public function state(Request $request, PlayerService $player, AuctionService $auction): JsonResponse
    {
        $request->validate(['source_ids' => 'sometimes|array', 'source_ids.*' => 'integer|min:1|distinct']);
        return response()->json($auction->state(
            $player,
            $request->integer('history_limit') === 10 ? 10 : 3,
            array_map('intval', $request->input('source_ids', []))
        ))
            ->header('Cache-Control', 'private, no-store');
    }

    public function bid(int $round, Request $request, PlayerService $player, AuctionService $auction): JsonResponse
    {
        abort_if(array_diff(array_keys($request->all()), ['request_id', 'expected_seq', 'sources']) !== [], 422, __('auction.invalid'));
        $data = $request->validate([
            'request_id' => 'required|uuid', 'expected_seq' => 'required|integer|min:0',
            'sources' => 'required|array|list|min:1', 'sources.*' => 'required|array:planet_id,metal,crystal,deuterium',
            'sources.*.planet_id' => 'required|integer|min:1|distinct',
            'sources.*.metal' => ['required','regex:/^\d{1,16}$/D'],
            'sources.*.crystal' => ['required','regex:/^\d{1,16}$/D'],
            'sources.*.deuterium' => ['required','regex:/^\d{1,16}$/D'],
        ]);
        try {
            return response()->json($auction->bid($player, $round, $data));
        } catch (HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage(), 'state' => $auction->state($player)], $e->getStatusCode());
        }
    }

    public function receipt(string $requestId, PlayerService $player, AuctionService $auction): JsonResponse
    {
        $found = $auction->receipt($player->getId(), $requestId);
        abort_unless($found !== null, 404);
        return response()->json($found)->header('Cache-Control', 'private, no-store');
    }

    public function inventory(Request $request, PlayerService $player, AuctionInventory $items): JsonResponse
    {
        $result = $request->filled('item_key')
            ? $items->preview($player->getId(), $request->string('item_key')->toString(), $request->integer('item_version'), $request->integer('planet_id'))
            : $items->holdings($player->getId());
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function useItem(Request $request, PlayerService $player, AuctionInventory $items): JsonResponse
    {
        $data = $request->validate(['request_id' => 'required|uuid', 'item_key' => 'required|string|size:40',
            'item_version' => 'required|integer|in:1', 'planet_id' => 'nullable|integer|min:0', 'token' => 'required|string|max:32']);
        return response()->json($items->consume($player, $data));
    }
}
