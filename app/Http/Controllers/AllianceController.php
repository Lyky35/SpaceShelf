<?php

namespace OGame\Http\Controllers;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Log;
use OGame\Models\AllianceRank;
use OGame\Models\User;
use OGame\Services\AllianceService;
use OGame\Services\HighscoreService;
use OGame\Services\PlayerService;

class AllianceController extends OGameController
{
    /**
     * Shows the alliance index page
     *
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @param Request $request
     * @return View
     */
    public function index(AllianceService $allianceService, PlayerService $player, Request $request): View
    {
        $this->setBodyId('alliance');

        $userId = $player->getId();
        $userAllianceId = $player->getUser()->alliance_id;

        $alliance = null;
        $member = null;
        $members = collect();
        $ranks = collect();
        $applications = collect();
        $pendingInvites = collect();
        $targetAllianceId = null;

        // Check if applying to a specific alliance
        if ($request->has('alliance_id') && !$userAllianceId) {
            $targetAllianceId = (int)$request->input('alliance_id');
        }

        // If user is in an alliance, load alliance data
        if ($userAllianceId) {
            $alliance = $allianceService->getAllianceById($userAllianceId);
            $member = $allianceService->getAllianceMember($userAllianceId, $userId);
            $members = $allianceService->getAllianceMembers($userAllianceId);
            $ranks = $alliance !== null ? $alliance->ranks : collect();

            // Only load applications if user has permission
            if ($member && $member->hasPermission(AllianceRank::PERMISSION_SEE_APPLICATIONS)) {
                $applications = $allianceService->getPendingApplications($userAllianceId);
            }
        } else {
            // Alliance-less players see pending invitations as a banner
            $pendingInvites = $allianceService->getPendingInvitationsForUser($userId);
        }

        return view('ingame.alliance.index')->with([
            'alliance' => $alliance,
            'member' => $member,
            'members' => $members,
            'ranks' => $ranks,
            'applications' => $applications,
            'pendingInvites' => $pendingInvites,
            'targetAllianceId' => $targetAllianceId,
        ]);
    }

    /**
     * Shows the application form for a specific alliance
     *
     * @param int $alliance_id
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return View|RedirectResponse
     */
    public function showApplicationForm(int $alliance_id, AllianceService $allianceService, PlayerService $player): View|RedirectResponse
    {
        $this->setBodyId('alliance');

        // User must not already be in an alliance
        if ($player->getUser()->alliance_id) {
            return redirect()->route('alliance.index')->with('error', __('t_ingame.alliance.msg_already_in'));
        }

        // Get the alliance
        $alliance = $allianceService->getAllianceById($alliance_id);
        if (!$alliance) {
            return redirect()->route('alliance.index')->with('error', __('t_ingame.alliance.msg_not_found'));
        }

        // Check if alliance is open for applications
        if (!$alliance->is_open) {
            return redirect()->route('alliance.index')->with('error', __('t_ingame.alliance.msg_closed'));
        }

        // Bot-founded alliances (fork-original) auto-gate applicants; surface
        // the reason on the form itself so the player sees it up front.
        $isBotAlliance = $allianceService->isBotAlliance($alliance);
        $botGateReason = $isBotAlliance
            ? $allianceService->botAllianceJoinGateReason($player->getUser(), $alliance)
            : null;

        return view('ingame.alliance.apply')->with([
            'alliance' => $alliance,
            'isBotAlliance' => $isBotAlliance,
            'botGateReason' => $botGateReason,
        ]);
    }

    /**
     * Shows the alliance creation page
     *
     * @return View
     */
    public function create(): View
    {
        return view('ingame.alliance.create');
    }

    /**
     * AJAX endpoint for alliance creation form
     *
     * @return JsonResponse
     */
    public function ajaxCreate(): JsonResponse
    {
        return response()->json([
            'content' => [
              'alliance/alliance_create' => view('ingame.alliance.create')->render(),
            ],
            'files' => [
              'js' => [],
              'css' => [],
            ],
            'newAjaxToken' => csrf_token(),
            'page' => [
              'stateObj' => [],
              'title' => 'SpaceShelf',
              'url' => route('alliance.index'),
            ],
            'serverTime' => time(),
            'target' => 'alliance/alliance_create',
            'urlCreateAlliance' => route('alliance.store'),
        ]);
    }

    /**
     * AJAX endpoint for alliance overview page
     *
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function ajaxOverview(AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        $userId = $player->getId();
        $userAllianceId = $player->getUser()->alliance_id;

        if (!$userAllianceId) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_not_in_alliance'),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }

        $alliance = $allianceService->getAllianceById($userAllianceId);
        $member = $allianceService->getAllianceMember($userAllianceId, $userId);
        $members = $allianceService->getAllianceMembers($userAllianceId);
        $ranks = $alliance !== null ? $alliance->ranks : collect();

        return response()->json([
            'content' => [
                'alliance/alliance_overview' => view('ingame.alliance.overview')->with([
                    'alliance' => $alliance,
                    'member' => $member,
                    'members' => $members,
                    'ranks' => $ranks,
                ])->render(),
            ],
            'files' => [
                'js' => [],
                'css' => [],
            ],
            'newAjaxToken' => csrf_token(),
            'page' => [
                'stateObj' => [],
                'title' => 'SpaceShelf',
                'url' => route('alliance.index'),
            ],
            'serverTime' => time(),
            'target' => 'alliance/alliance_overview',
            'urlKickMember' => route('alliance.members.kick'),
            'urlSubmitRanks' => route('alliance.members.assign-rank'),
            'urlLeaveAlliance' => route('alliance.action'),
        ]);
    }

    /**
     * AJAX endpoint for alliance management page
     *
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function ajaxManagement(AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        $userId = $player->getId();
        $userAllianceId = $player->getUser()->alliance_id;

        if (!$userAllianceId) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_not_in_alliance'),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }

        $alliance = $allianceService->getAllianceById($userAllianceId);
        $member = $allianceService->getAllianceMember($userAllianceId, $userId);
        $ranks = $alliance !== null ? $alliance->ranks : collect();

        return response()->json([
            'content' => [
                'alliance/alliance_management' => view('ingame.alliance.management')->with([
                    'alliance' => $alliance,
                    'member' => $member,
                    'ranks' => $ranks,
                ])->render(),
            ],
            'files' => [
                'js' => [],
                'css' => [],
            ],
            'newAjaxToken' => csrf_token(),
            'page' => [
                'stateObj' => [],
                'title' => 'SpaceShelf',
                'url' => route('alliance.index'),
            ],
            'serverTime' => time(),
            'target' => 'alliance/alliance_management',
            'urlCreateRank' => route('alliance.rank.create'),
            'urlUpdateRank' => route('alliance.action') . '?action=update_rank',
            'urlDeleteRank' => route('alliance.action') . '?action=delete_rank',
            'urlUpdateAllianceText' => route('alliance.text.update'),
            'urlUpdateSettings' => route('alliance.action') . '?action=update_settings',
            'urlUpdateTag' => route('alliance.action') . '?action=update_tag',
            'urlUpdateName' => route('alliance.action') . '?action=update_name',
            'urlUpdateTagName' => route('alliance.action') . '?action=update_tag_name',
            'urlDissolve' => route('alliance.dissolve'),
            'urlTransferLeadership' => route('alliance.transfer-leadership'),
        ]);
    }

    /**
     * AJAX endpoint for alliance broadcast page
     *
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function ajaxBroadcast(AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        try {
            $userId = $player->getId();
            $userAllianceId = $player->getUser()->alliance_id;

            if (!$userAllianceId) {
                return response()->json([
                    'status' => 'failure',
                    'message' => __('t_ingame.alliance.msg_not_in_alliance'),
                    'newAjaxToken' => csrf_token(),
                ], 400);
            }

            $alliance = $allianceService->getAllianceById($userAllianceId);
            $member = $allianceService->getAllianceMember($userAllianceId, $userId);
            $ranks = $alliance !== null ? $alliance->ranks : collect();

            return response()->json([
                'content' => [
                    'alliance/alliance_broadcast' => view('ingame.alliance.broadcast')->with([
                        'alliance' => $alliance,
                        'member' => $member,
                        'ranks' => $ranks,
                    ])->render(),
                ],
                'files' => [
                    'js' => [],
                    'css' => [],
                ],
                'newAjaxToken' => csrf_token(),
                'page' => [
                    'stateObj' => [],
                    'title' => 'SpaceShelf',
                    'url' => route('alliance.index'),
                ],
                'serverTime' => time(),
                'target' => 'alliance/alliance_broadcast',
                'urlSend' => route('alliance.action') . '?action=send_broadcast&asJson=1',
            ]);
        } catch (Exception $e) {
            Log::error('Alliance broadcast error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'status' => 'failure',
                'message' => 'Error loading broadcast: ' . $e->getMessage(),
                'newAjaxToken' => csrf_token(),
            ], 500);
        }
    }

    /**
     * AJAX endpoint for alliance applications page
     *
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function ajaxApplications(AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        $userId = $player->getId();
        $userAllianceId = $player->getUser()->alliance_id;

        if (!$userAllianceId) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_not_in_alliance'),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }

        $alliance = $allianceService->getAllianceById($userAllianceId);
        $member = $allianceService->getAllianceMember($userAllianceId, $userId);
        $applications = collect();

        // Only load applications if user has permission
        if ($member && $member->hasPermission(AllianceRank::PERMISSION_SEE_APPLICATIONS)) {
            $applications = $allianceService->getPendingApplications($userAllianceId);
        }

        return response()->json([
            'content' => [
                'alliance/alliance_applications' => view('ingame.alliance.applications')->with([
                    'alliance' => $alliance,
                    'member' => $member,
                    'applications' => $applications,
                ])->render(),
            ],
            'files' => [
                'js' => [],
                'css' => [],
            ],
            'newAjaxToken' => csrf_token(),
            'page' => [
                'stateObj' => [],
                'title' => 'SpaceShelf',
                'url' => route('alliance.index'),
            ],
            'serverTime' => time(),
            'target' => 'alliance/alliance_applications',
            'urlAccept' => route('alliance.action'),
            'urlDeny' => route('alliance.action'),
            'urlReport' => route('alliance.action'),
        ]);
    }

    /**
     * AJAX endpoint to get the alliance classes tab
     *
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function ajaxClasses(AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        $userId = $player->getId();
        $userAllianceId = $player->getUser()->alliance_id;

        if (!$userAllianceId) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_not_in_alliance'),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }

        $alliance = $allianceService->getAllianceById($userAllianceId);
        $member = $allianceService->getAllianceMember($userAllianceId, $userId);

        return response()->json([
            'content' => [
                'alliance/alliance_classes' => view('ingame.alliance.classes')->with([
                    'player' => $player,
                    'alliance' => $alliance,
                    'member' => $member,
                ])->render(),
            ],
            'files' => [
                'js' => [],
                'css' => [],
            ],
            'newAjaxToken' => csrf_token(),
            'page' => [
                'stateObj' => [],
                'title' => 'SpaceShelf',
                'url' => route('alliance.index'),
            ],
            'serverTime' => time(),
            'target' => 'alliance/alliance_classes',
        ]);
    }

    /**
     * AJAX endpoint to get the application form for a specific alliance
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function ajaxNewApplication(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        $allianceId = $request->input('appliedAllyId');
        $userAllianceId = $player->getUser()->alliance_id;

        // User must not already be in an alliance
        if ($userAllianceId) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_already_in'),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }

        // Validate alliance exists
        if (!$allianceId) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_id_required'),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }

        $alliance = $allianceService->getAllianceById($allianceId);
        if (!$alliance) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_not_found'),
                'newAjaxToken' => csrf_token(),
            ], 404);
        }

        // Check if alliance is open for applications
        if (!$alliance->is_open) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_closed'),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }

        return response()->json([
            'content' => [
                'alliance/alliance_handleApplication' => view('ingame.alliance.handle_application')->with([
                    'alliance' => $alliance,
                    'allianceId' => $allianceId,
                ])->render(),
            ],
            'files' => [
                'js' => [],
                'css' => [],
            ],
            'newAjaxToken' => csrf_token(),
            'page' => [
                'stateObj' => [],
                'title' => 'SpaceShelf',
                'url' => route('alliance.index'),
            ],
            'serverTime' => time(),
            'target' => 'alliance/alliance_handleApplication',
            'urlSendApplication' => route('alliance.apply'),
        ]);
    }

    /**
     * AJAX endpoint for handling alliance application (from galaxy view)
     *
     * @param int $alliance_id
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function ajaxHandleApplication(int $alliance_id, AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        $userAllianceId = $player->getUser()->alliance_id;

        // User must not already be in an alliance
        if ($userAllianceId) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_already_in'),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }

        $alliance = $allianceService->getAllianceById($alliance_id);
        if (!$alliance) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_not_found'),
                'newAjaxToken' => csrf_token(),
            ], 404);
        }

        // Check if alliance is open for applications
        if (!$alliance->is_open) {
            return response()->json([
                'status' => 'failure',
                'message' => __('t_ingame.alliance.msg_closed'),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }

        return response()->json([
            'content' => [
                'alliance/alliance_handleApplication' => view('ingame.alliance.handle_application')->with([
                    'alliance' => $alliance,
                    'allianceId' => $alliance_id,
                ])->render(),
            ],
            'files' => [
                'js' => [],
                'css' => [],
            ],
            'newAjaxToken' => csrf_token(),
            'page' => [
                'stateObj' => [],
                'title' => 'SpaceShelf',
                'url' => route('alliance.index', ['alliance_id' => $alliance_id]),
            ],
            'serverTime' => time(),
            'target' => 'alliance/alliance_handleApplication',
            'urlSendApplication' => route('alliance.apply'),
        ]);
    }

    /**
     * Create a new alliance
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse|RedirectResponse
     */
    public function store(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'tag' => 'required|string|min:3|max:8',
            'name' => 'required|string|min:3|max:30',
        ]);

        try {
            $allianceService->createAlliance(
                $player->getId(),
                $validated['tag'],
                $validated['name']
            );

            $message = __('t_ingame.alliance.msg_created');

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'success',
                    'message' => $message,
                    'redirectUrl' => route('alliance.index'),
                    'newAjaxToken' => csrf_token(),
                ]);
            }

            return redirect()->route('alliance.index')->with('success', $message);
        } catch (Exception $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'failure',
                    'message' => $e->getMessage(),
                    'errors' => [['message' => $e->getMessage()]],
                    'newAjaxToken' => csrf_token(),
                ], 400);
            }

            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Apply to join an alliance
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse|RedirectResponse
     */
    public function apply(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'alliance_id' => 'required|integer|exists:alliances,id',
            'message' => 'nullable|string|max:2000',
        ]);

        try {
            $allianceService->applyToAlliance(
                $player->getId(),
                $validated['alliance_id'],
                $validated['message'] ?? null
            );

            $message = __('t_ingame.alliance.msg_applied');

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'newAjaxToken' => csrf_token(),
                ]);
            }

            return redirect()->route('alliance.index')->with('success', $message);
        } catch (Exception $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'newAjaxToken' => csrf_token(),
                ], 400);
            }

            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Handle alliance actions (accept/reject applications, kick members, etc.)
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse|RedirectResponse
     */
    public function action(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse|RedirectResponse
    {
        $action = $request->input('action');
        $userId = $player->getId();

        try {
            $message = '';
            $redirectUrl = null;

            switch ($action) {
                case 'acceptApplication':
                case 'accept_application':
                    $applicationId = $request->input('application_id');
                    $allianceService->acceptApplication($applicationId, $userId);
                    $message = __('t_ingame.alliance.msg_accepted');
                    break;

                case 'denyApplication':
                case 'reject_application':
                    $applicationId = $request->input('application_id');
                    $allianceService->rejectApplication($applicationId, $userId);
                    $message = __('t_ingame.alliance.msg_rejected');
                    break;

                case 'kick_member':
                    $memberUserId = $request->input('member_user_id');
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    $allianceService->kickMember($allianceId, $memberUserId, $userId);
                    $message = __('t_ingame.alliance.msg_kicked');
                    break;

                case 'leave_alliance':
                    $allianceService->leaveAlliance($userId);
                    $message = __('t_ingame.alliance.msg_left');
                    break;

                case 'assign_rank':
                    $memberUserId = $request->input('member_user_id');
                    $rankId = $request->input('rank_id');
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    $allianceService->assignRank($allianceId, $memberUserId, $rankId, $userId);
                    $message = __('t_ingame.alliance.msg_rank_assigned');
                    break;

                case 'update_rank':
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    // Extract rank permissions from request
                    // JavaScript sends params like: rankId_36: 123, rankId_37: 456
                    $rankPermissions = [];
                    foreach ($request->all() as $key => $value) {
                        if (str_starts_with($key, 'rankId_')) {
                            $rankId = (int)str_replace('rankId_', '', $key);
                            $rankPermissions[$rankId] = (int)$value;
                        }
                    }
                    $allianceService->updateRankPermissions($allianceId, $rankPermissions, $userId);
                    $message = __('t_ingame.alliance.msg_rank_perms_updated');
                    break;

                case 'update_texts':
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    $allianceService->updateTexts(
                        $allianceId,
                        $userId,
                        $request->input('internal_text'),
                        $request->input('external_text'),
                        $request->input('application_text')
                    );
                    $message = __('t_ingame.alliance.msg_texts_updated');
                    break;

                case 'update_settings':
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    $allianceService->updateSettings(
                        $allianceId,
                        $userId,
                        [
                            'homepage' => $request->input('homepageUrl'),
                            'logo_url' => $request->input('logoUrl'),
                            'open' => $request->input('state'),
                            'founder_rank_name' => $request->input('foundername'),
                            'newcomer_rank_name' => $request->input('newcomerrankname'),
                            'language' => $request->input('language'),
                        ]
                    );
                    $message = __('t_ingame.alliance.msg_settings_updated');
                    break;

                case 'update_tag':
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    $allianceService->updateTag(
                        $allianceId,
                        $userId,
                        $request->input('newTag')
                    );
                    $message = __('t_ingame.alliance.msg_tag_updated');
                    break;

                case 'update_name':
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    $allianceService->updateName(
                        $allianceId,
                        $userId,
                        $request->input('newName')
                    );
                    $message = __('t_ingame.alliance.msg_name_updated');
                    break;

                case 'update_tag_name':
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    $allianceService->updateTag(
                        $allianceId,
                        $userId,
                        $request->input('newTag')
                    );
                    $allianceService->updateName(
                        $allianceId,
                        $userId,
                        $request->input('newName')
                    );
                    $message = __('t_ingame.alliance.msg_tag_name_updated');
                    break;

                case 'disband_alliance':
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    $allianceService->disbandAlliance($allianceId, $userId);
                    $message = __('t_ingame.alliance.msg_disbanded');
                    $redirectUrl = route('alliance.index');
                    break;

                case 'pass_on_alliance':
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }
                    $allianceService->passOnAlliance($allianceId, (int)$request->input('member_user_id'), $userId);
                    $message = __('t_ingame.alliance.msg_passed_on');
                    break;

                case 'send_broadcast':
                    $allianceId = $player->getUser()->alliance_id;
                    if ($allianceId === null) {
                        throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
                    }

                    // Support both old (rankIds/broadcastText) and new (recipients/text) parameter names
                    $text = $request->input('text') ?: $request->input('broadcastText');
                    $recipients = $request->input('recipients') ?: $request->input('rankIds', []);

                    // Ensure recipients is always an array
                    if (!is_array($recipients)) {
                        $recipients = [];
                    }

                    $allianceService->sendBroadcastMessage(
                        $allianceId,
                        $userId,
                        $text,
                        $recipients
                    );

                    $message = __('t_ingame.alliance.msg_broadcast_sent');
                    break;

                default:
                    throw new Exception(__('t_ingame.alliance.msg_invalid_action'));
            }

            if ($request->expectsJson()) {
                $response = [
                    'status' => 'success',
                    'message' => $message,
                    'newAjaxToken' => csrf_token(),
                ];

                if ($redirectUrl) {
                    $response['redirectUrl'] = $redirectUrl;
                }

                return response()->json($response);
            }

            return redirect()->route('alliance.index')->with('success', $message);
        } catch (Exception $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'failure',
                    'message' => $e->getMessage(),
                    'newAjaxToken' => csrf_token(),
                ], 400);
            }

            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Dissolve (delete) the current player's alliance.
     *
     * Separate endpoint because the vanilla Alliance JS in the legacy bundle
     * posts { _token } to urlDissolve (no action field). The JSON shape matches
     * Alliance.handleResponse: status/message/newAjaxToken (+ redirectUrl).
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function dissolve(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        try {
            $allianceId = $player->getUser()->alliance_id;
            if ($allianceId === null) {
                throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
            }

            $allianceService->disbandAlliance($allianceId, $player->getId());

            return response()->json([
                'status' => 'success',
                'message' => __('t_ingame.alliance.msg_disbanded'),
                'newAjaxToken' => csrf_token(),
                'redirectUrl' => route('alliance.index'),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'failure',
                'message' => $e->getMessage(),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }
    }

    /**
     * Pass the alliance on (transfer foundership) to a Right Hand member.
     *
     * Separate endpoint because the vanilla Alliance JS posts
     * { newLeaderId, _token } to urlTransferLeadership when the management
     * tab's .transferLeadership button (#assignally) is clicked.
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function transferLeadership(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        try {
            $allianceId = $player->getUser()->alliance_id;
            if ($allianceId === null) {
                throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
            }

            // The vanilla bundle's field name for the takeover target.
            $allianceService->passOnAlliance($allianceId, (int)$request->input('newLeaderId'), $player->getId());

            return response()->json([
                'status' => 'success',
                'message' => __('t_ingame.alliance.msg_passed_on'),
                'newAjaxToken' => csrf_token(),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'failure',
                'message' => $e->getMessage(),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }
    }

    /**
     * Create a new rank
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse|RedirectResponse
     */
    public function createRank(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'rankName' => 'required|string|max:30',
            'permissions' => 'nullable|array',
        ]);

        try {
            $allianceId = $player->getUser()->alliance_id;
            if ($allianceId === null) {
                throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
            }
            $allianceService->createRank(
                $allianceId,
                $validated['rankName'],
                $validated['permissions'] ?? [],
                $player->getId()
            );

            $message = __('t_ingame.alliance.msg_rank_created');

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'success',
                    'message' => $message,
                    'newAjaxToken' => csrf_token(),
                ]);
            }

            return redirect()->route('alliance.index')->with('success', $message);
        } catch (Exception $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'failure',
                    'message' => $e->getMessage(),
                    'newAjaxToken' => csrf_token(),
                ], 400);
            }

            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Kick a member from the alliance
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function kickMemberAction(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
        ]);

        try {
            $userId = $player->getId();
            $userAllianceId = $player->getUser()->alliance_id;

            if (!$userAllianceId) {
                throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
            }

            $allianceService->kickMember($userAllianceId, $validated['user_id'], $userId);

            return response()->json([
                'status' => 'success',
                'message' => __('t_ingame.alliance.msg_kicked_success'),
                'newAjaxToken' => csrf_token(),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'failure',
                'message' => $e->getMessage(),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }
    }

    /**
     * Assign a rank to an alliance member
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function assignRankAction(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'rank_id' => 'nullable|integer|exists:alliance_ranks,id',
        ]);

        try {
            $userId = $player->getId();
            $userAllianceId = $player->getUser()->alliance_id;

            if (!$userAllianceId) {
                throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
            }

            $allianceService->assignRank(
                $userAllianceId,
                $validated['user_id'],
                $validated['rank_id'],
                $userId
            );

            $alliance = $allianceService->getAllianceById($userAllianceId);
            if ($alliance === null) {
                throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
            }
            $rankName = $validated['rank_id']
                ? $alliance->ranks->firstWhere('id', $validated['rank_id'])?->rank_name
                : $alliance->newcomer_rank_name;

            return response()->json([
                'status' => 'success',
                'message' => __('t_ingame.alliance.msg_rank_assigned_to', ['name' => $rankName]),
                'newAjaxToken' => csrf_token(),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'failure',
                'message' => $e->getMessage(),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }
    }

    /**
     * Update alliance text (internal, external, or application text)
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return JsonResponse
     */
    public function updateAllianceText(Request $request, AllianceService $allianceService, PlayerService $player): JsonResponse
    {
        try {
            $userId = $player->getId();
            $userAllianceId = $player->getUser()->alliance_id;

            if (!$userAllianceId) {
                throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
            }

            $validated = $request->validate([
                'submitType' => 'required|in:intern,extern,candidacy',
                'allianceText' => 'nullable|string|max:50000',
            ]);

            $submitType = $validated['submitType'];
            $allianceText = $validated['allianceText'] ?? '';

            // Get current alliance to preserve other texts
            $alliance = $allianceService->getAllianceById($userAllianceId);
            if ($alliance === null) {
                throw new Exception(__('t_ingame.alliance.msg_not_in_alliance'));
            }

            // Update only the specified text type
            $internalText = $alliance->internal_text;
            $externalText = $alliance->external_text;
            $applicationText = $alliance->application_text;

            switch ($submitType) {
                case 'intern':
                    $internalText = $allianceText;
                    break;
                case 'extern':
                    $externalText = $allianceText;
                    break;
                case 'candidacy':
                    $applicationText = $allianceText;
                    break;
            }

            $allianceService->updateTexts(
                $userAllianceId,
                $userId,
                $internalText,
                $externalText,
                $applicationText
            );

            return response()->json([
                'status' => 'success',
                'message' => __('t_ingame.alliance.msg_text_updated'),
                'newAjaxToken' => csrf_token(),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'failure',
                'message' => $e->getMessage(),
                'newAjaxToken' => csrf_token(),
            ], 400);
        }
    }

    /**
     * Show alliance information page (opens in new window)
     *
     * @param int $alliance_id
     * @param AllianceService $allianceService
     * @param HighscoreService $highscoreService
     * @return View
     */
    public function info(int $alliance_id, AllianceService $allianceService, HighscoreService $highscoreService, PlayerService $player): View
    {
        $alliance = $allianceService->getAllianceById($alliance_id);

        if (!$alliance) {
            abort(404, 'Alliance not found');
        }

        // Get member count
        $memberCount = $allianceService->getAllianceMembers($alliance_id)->count();

        // Get alliance rank in highscore (default to overall points - type 0)
        $highscoreService->setHighscoreType(0);
        $allianceRank = $highscoreService->getHighscoreAllianceRank($alliance_id);

        // Check if user can apply
        $canApply = $alliance->is_open && !$player->getUser()->alliance_id;

        return view('ingame.alliance.info')->with([
            'alliance' => $alliance,
            'memberCount' => $memberCount,
            'allianceRank' => $allianceRank > 0 ? $allianceRank : null,
            'canApply' => $canApply,
        ]);
    }

    /**
     * Alliance information fragment for the galaxy overlay window (SpaceShelf
     * fork-original: opens in the in-game overlay like the diplomacy and
     * missile-attack actions instead of a new browser tab). Same data as
     * info(), but rendered without the standalone page wrapper.
     *
     * @param int $alliance_id
     * @param AllianceService $allianceService
     * @param HighscoreService $highscoreService
     * @return View
     */
    public function infoOverlay(int $alliance_id, AllianceService $allianceService, HighscoreService $highscoreService, PlayerService $player): View
    {
        $alliance = $allianceService->getAllianceById($alliance_id);

        if (!$alliance) {
            abort(404, 'Alliance not found');
        }

        // Get member count
        $memberCount = $allianceService->getAllianceMembers($alliance_id)->count();

        // Get alliance rank in highscore (default to overall points - type 0)
        $highscoreService->setHighscoreType(0);
        $allianceRank = $highscoreService->getHighscoreAllianceRank($alliance_id);

        // Check if user can apply
        $canApply = $alliance->is_open && !$player->getUser()->alliance_id;

        return view('ingame.alliance.info_overlay')->with([
            'alliance' => $alliance,
            'memberCount' => $memberCount,
            'allianceRank' => $allianceRank > 0 ? $allianceRank : null,
            'canApply' => $canApply,
        ]);
    }

    /**
     * Send an alliance invitation to a player (POST /alliance/invite).
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return RedirectResponse
     */
    public function inviteAction(Request $request, AllianceService $allianceService, PlayerService $player): RedirectResponse
    {
        $validated = $request->validate([
            'username' => 'required|string|max:255',
        ]);

        $userAllianceId = $player->getUser()->alliance_id;
        if ($userAllianceId === null) {
            return redirect()->route('alliance.index')->withErrors(['error' => __('t_ingame.alliance.msg_not_in_alliance')]);
        }

        $target = User::where('username', trim($validated['username']))->first();
        if ($target === null) {
            return redirect()->route('alliance.index')->withErrors(['error' => __('t_ingame.alliance.msg_invite_player_not_found')]);
        }

        try {
            $allianceService->inviteToAlliance($player->getId(), $userAllianceId, $target->id);

            return redirect()->route('alliance.index')
                ->with('success', __('t_ingame.alliance.msg_invite_sent', ['username' => $target->username]));
        } catch (Exception $e) {
            return redirect()->route('alliance.index')->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Accept or decline an alliance invitation (POST /alliance/invite/respond).
     *
     * @param Request $request
     * @param AllianceService $allianceService
     * @param PlayerService $player
     * @return RedirectResponse
     */
    public function respondInviteAction(Request $request, AllianceService $allianceService, PlayerService $player): RedirectResponse
    {
        $validated = $request->validate([
            'invitation_id' => 'required|integer|exists:alliance_invitations,id',
            'action' => 'required|string|in:accept,decline',
        ]);

        $accept = $validated['action'] === 'accept';

        try {
            $allianceService->respondToInvitation((int)$validated['invitation_id'], $player->getId(), $accept);

            $message = $accept
                ? __('t_ingame.alliance.msg_invite_accepted')
                : __('t_ingame.alliance.msg_invite_declined');

            return redirect()->route('alliance.index')->with('success', $message);
        } catch (Exception $e) {
            return redirect()->route('alliance.index')->withErrors(['error' => $e->getMessage()]);
        }
    }
}
