<?php

namespace OGame\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OGame\Services\AllianceClassService;
use OGame\Services\AllianceSystemService;
use OGame\Services\PlayerService;
use OGame\Services\SettingsService;

class AllianceClassController extends OGameController
{
    public function state(PlayerService $player, AllianceClassService $classes): JsonResponse
    {
        return response()->json($classes->state($player->getUser()))->header('Cache-Control', 'private, no-store');
    }

    public function operate(Request $request, PlayerService $player, AllianceClassService $classes): JsonResponse
    {
        $data = $request->validate([
            'request_id' => 'required|uuid', 'action' => 'required|in:free,buy,use,buy_use',
            'class_id' => 'required|integer|between:1,3', 'alliance_id' => 'required|integer|min:1',
            'revision' => 'required|integer|min:0',
        ]);
        foreach (['class_id', 'alliance_id', 'revision'] as $key) {
            $data[$key] = (int) $data[$key];
        }
        return response()->json($classes->operate($player->getId(), $data))->header('Cache-Control', 'private, no-store');
    }

    public function system(Request $request, PlayerService $player, AllianceSystemService $systems, SettingsService $settings): JsonResponse
    {
        $data = $request->validate([
            'request_id' => 'required|uuid', 'action' => 'required|in:espionage,phalanx',
            'galaxy' => 'required|integer|min:1|max:' . $settings->numberOfGalaxies(),
            'system' => 'required|integer|between:1,499', 'planet_id' => 'required|integer|min:1',
        ]);
        foreach (['galaxy', 'system', 'planet_id'] as $key) {
            $data[$key] = (int) $data[$key];
        }
        return response()->json($systems->execute($player->getId(), $data))->header('Cache-Control', 'private, no-store');
    }
}
