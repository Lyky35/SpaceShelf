<?php

namespace OGame\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OGame\Services\ImportExport\ImportExportService;
use OGame\Services\PlayerService;

class ImportExportController extends OGameController
{
    public function index(PlayerService $player, ImportExportService $service): Response
    {
        $this->setBodyId('traderOverview');
        return response()->view('ingame.merchant.import-export', ['player' => $player, 'initial' => $service->state($player)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function state(Request $request, PlayerService $player, ImportExportService $service): JsonResponse
    {
        $data = $request->validate(['source_ids' => 'sometimes|array|list', 'source_ids.*' => 'integer|min:1|distinct']);
        return $this->json($service->state($player, array_map('intval', $data['source_ids'] ?? [])));
    }

    public function today(PlayerService $player, ImportExportService $service): JsonResponse
    {
        $service->today($player->getId());
        return $this->json($service->state($player));
    }

    public function transact(int $offer, string $action, Request $request, PlayerService $player, ImportExportService $service): JsonResponse
    {
        $rules = ['request_id' => 'required|uuid', 'expected_revision' => 'required|integer|min:0|max:4'];
        if ($action === 'buy') {
            $qty = ['required', 'regex:/^[0-9]{1,16}$/D'];
            $rules += ['honor' => $qty, 'sources' => 'present|array|list', 'sources.*' => 'array:planet_id,metal,crystal,deuterium',
                'sources.*.planet_id' => 'required|integer|min:1|distinct', 'sources.*.metal' => $qty,
                'sources.*.crystal' => $qty, 'sources.*.deuterium' => $qty];
        }
        $allowed = $action === 'buy' ? ['request_id', 'expected_revision', 'honor', 'sources'] : ['request_id', 'expected_revision'];
        abort_if(array_diff(array_keys($request->all()), $allowed) !== [], 422, __('auction.invalid'));
        return $this->json($service->execute($player, $offer, $action, $request->validate($rules)));
    }

    public function receipt(string $requestId, PlayerService $player, ImportExportService $service): JsonResponse
    {
        $found = $service->receipt($player->getId(), $requestId);
        abort_unless($found !== null, 404);
        return $this->json($found);
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
