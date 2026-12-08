<?php

namespace OGame\Services;

use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use OGame\Enums\AllianceClass;
use OGame\GameObjects\Models\Calculations\CalculationType;
use OGame\Models\Alliance;
use OGame\Models\BuildingQueue;
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\ResearchQueue;
use OGame\Models\Resources;
use OGame\Models\UnitQueue;
use OGame\Models\User;
use OGame\Models\UserTech;
use RuntimeException;
use Throwable;

/**
 * Class PlayerService.
 *
 * Player object.
 *
 * @package OGame\Services
 */
class PlayerService
{
    /**
     * Number of consecutive processing failures after which a fleet mission is
     * quarantined (marked processed) so a permanently broken mission can no longer
     * block the player's account on every page load (upstream #1641).
     */
    private const MAX_FLEET_MISSION_UPDATE_FAILURES = 3;

    /**
     * The planet list object for this player.
     *
     * @var PlanetListService
     */
    public PlanetListService $planets;

    /**
     * The user object from the model of this player.
     *
     * @var User
     */
    private User $user;

    /**
     * The user tech object from the model of this player.
     *
     * @var UserTech
     */
    private UserTech $user_tech;

    /**
     * Private local cached general score for this player.
     *
     * @var int|null
     */
    private int|null $cachedGeneralScore = null;

    /**
     * Player constructor.
     *
     * @param int $player_id
     */
    public function __construct(int $player_id = 0)
    {
        // Load the player object if a positive player ID is given.
        if ($player_id !== 0) {
            $this->load($player_id);
        } else {
            // If no player ID is given then an actual player context will not be available.
            // This is expected for unittests, that's why we create a dummy user object here.
            $this->user = new User();
            $this->user->id = 0;
            $this->planets = resolve(PlanetListService::class, ['player' => $this]);
        }
    }

    /**
     * Checks if this object is equal to another object.
     *
     * @param PlayerService|null $other
     * @return bool
     */
    public function equals(PlayerService|null $other): bool
    {
        return $other !== null && $this->getId() === $other->getId();
    }

    /**
     * Load player object by user ID.
     *
     * @param int $id
     */
    public function load(int $id): void
    {
        // Fetch user from model
        $user = User::with('highscore')->where('id', $id)->first();
        if ($user === null) {
            throw new RuntimeException('User not found.');
        }

        $this->user = $user;

        // Fetch user tech from model
        /** @var UserTech $tech */
        $tech = $this->user->tech()->first();
        if (!$tech) {
            $tech = new UserTech();
            $tech->user_id = $user->id;
            $tech->save();
        }
        $this->setUserTech($tech);

        // Fetch all planets of user
        $planet_list_service = resolve(PlanetListService::class, ['player' => $this]);
        $this->planets = $planet_list_service;
    }

    /**
     * Checks is the supplied password is valid for this user. This method is used as
     * a security measure for critical operations like abandoning a planet.
     *
     * @param string $password
     * @return bool
     */
    public function isPasswordValid(string $password): bool
    {
        return Auth::attempt(['email' => $this->getEmail(), 'password' => $password]);
    }

    /**
     * Set user tech object.
     *
     * @param UserTech $userTech
     * @return void
     */
    public function setUserTech(UserTech $userTech): void
    {
        $this->user_tech = $userTech;
    }

    /**
     * Get current player ID.
     */
    public function getId(): int
    {
        return $this->user->id;
    }

    /**
     * Get the user model instance.
     *
     * @return User
     */
    public function getUser(): User
    {
        return $this->user;
    }

    /**
     * Reload the user model from the database.
     *
     * @return void
     */
    public function refreshUser(): void
    {
        $user = User::where('id', $this->user->id)->first();
        if ($user === null) {
            throw new RuntimeException('User not found.');
        }

        $this->user = $user;
    }

    /**
     * Saves current player object to DB.
     */
    public function save(): void
    {
        $this->user->save();
    }

    /**
     * Checks if the player is an admin.
     *
     * @return bool
     */
    public function isAdmin(): bool
    {
        return $this->user->hasRole('admin');
    }

    /**
     * Checks if the player is currently banned.
     *
     * @return bool
     */
    public function isBanned(): bool
    {
        return $this->user->isBanned();
    }

    /**
     * Checks if the player is inactive.
     *
     * @return bool
     */
    public function isInactive(): bool
    {
        $lastActivity = Date::createFromTimestamp((int)$this->user->time);

        // If the player has not logged in in the last 7 days, then they are considered inactive.
        if ($lastActivity->diffInDays(now()) >= 7) {
            return true;
        }

        return false;
    }

    /**
     * Checks if the player is long inactive.
     *
     * @return bool
     */
    public function isLongInactive(): bool
    {
        $lastActivity = Date::createFromTimestamp((int)$this->user->time);

        // If the player has not logged in in the last 28 days, then they are considered long inactive.
        if ($lastActivity->diffInDays(now()) >= 28) {
            return true;
        }

        return false;
    }

    /**
     * Checks if the player is a newbie.
     *
     * @param PlayerService $comparedTo
     * @return bool
     */
    public function isNewbie(PlayerService $comparedTo): bool
    {
        // Sanity check: if player is inactive, then they cannot have the newbie status.
        if ($this->isInactive()) {
            return false;
        }

        $currentPlayerPoints = $this->getCachedGeneralScore();
        $comparedToPoints = $comparedTo->getCachedGeneralScore();

        // If the current player has less than 20% of points compared to the provided player, then they are considered weak / newbie.
        if ($currentPlayerPoints < ($comparedToPoints * 0.2)) {
            return true;
        }

        return false;
    }

    /**
     * Checks if the player is strong.
     *
     * @param PlayerService $comparedTo
     * @return bool
     */
    public function isStrong(PlayerService $comparedTo): bool
    {
        // Sanity check: if player is inactive, then they cannot have the newbie status.
        if ($this->isInactive()) {
            return false;
        }

        $currentPlayerPoints = $this->getCachedGeneralScore();
        $comparedToPoints = $comparedTo->getCachedGeneralScore();

        // If the current player has more than 500% of points compared to the provided player, then they are considered strong.
        if ($currentPlayerPoints > ($comparedToPoints * 5)) {
            return true;
        }

        return false;
    }

    /**
     * Set username property.
     *
     * @param string $username
     */
    public function setUsername(string $username): void
    {
        $this->user->username = $username;
        $this->user->username_updated_at = now();
    }

    /**
     * Validates a username.
     *
     * @param string $username
     * @return false|int
     */
    public function validateUsername(string $username): false|int
    {
        if (strlen($username) < 3) {
            return false;
        }

        return preg_match('/^[A-Za-z][A-Za-z0-9\s]*(?:_[A-Za-z0-9\s]+)*$/', $username);
    }

    /**
     * Validates if a username is already taken.
     *
     * @param string $username
     * @return bool
     */
    public function isUsernameAlreadyTaken(string $username): bool
    {
        return User::where('username', $username)->exists();
    }

    /**
     * Validates a username.
     *
     * @param string $username
     * @return array<string, mixed>
     */
    public function isUsernameValid(string $username): array
    {
        if (!$this->validateUsername($username)) {
            return [
                'valid' => false,
                'error' => __('Nickname :username contains invalid characters or your nickname has an invalid length!', ['username' => $username])
            ];
        }

        if ($this->isUsernameAlreadyTaken($username)) {
            return [
                'valid' => false,
                'error' => __('Player name already in use or invalid.')
            ];
        }

        return [
            'valid' => true,
            'error' => null
        ];
    }

    /**
     * Get the user's username.
     *
     * @param bool $formatted
     * @return string
     */
    public function getUsername(bool $formatted = true): string
    {
        if ($formatted && $this->isAdmin()) {
            return '<span class="status_abbr_admin">' . $this->user->username . '</span>';
        }
        return $this->user->username;
    }

    /**
     * Get the timestamp of the latest username change.
     *
     * @return Carbon|null
     */
    public function getLastUsernameChange(): Carbon|null
    {
        return $this->user->username_updated_at ? Date::parse($this->user->username_updated_at) : null;
    }

    /**
     * Set email address.
     *
     * @param string $email
     */
    public function setEmail(string $email): void
    {
        $this->user->email = $email;
    }

    /**
     * Validates whether input matches current users password.
     *
     * @param string $password
     * @return bool
     */
    public function validatePassword(string $password): bool
    {
        if (Auth::attempt(['email' => $this->getEmail(), 'password' => $password])) {
            return true;
        }

        return false;
    }

    /**
     * Get email address.
     *
     * @return string
     */
    public function getEmail(): string
    {
        return $this->user->email;
    }

    /**
     * Get espionage probes amount preference.
     *
     * @return int|null
     */
    public function getEspionageProbesAmount(): int|null
    {
        return $this->user->espionage_probes_amount;
    }

    /**
     * Set espionage probes amount preference.
     *
     * @param int|null $amount
     */
    public function setEspionageProbesAmount(int|null $amount): void
    {
        $this->user->espionage_probes_amount = $amount;
    }

    /**
     * Gets the level of a research technology for this player.
     *
     * @param string $machine_name
     * @return int
     */
    public function getResearchLevel(string $machine_name): int
    {
        $research = ObjectService::getResearchObjectByMachineName($machine_name);

        $research_level = $this->user_tech->{$research->machine_name} ?? 0;
        if ($research_level) {
            return $research_level;
        } else {
            return 0;
        }
    }

    /**
     * Set the level of a research technology for this player.
     *
     * @param string $machine_name
     * @param int $level
     * @param bool $save_to_db
     * @return void
     */
    public function setResearchLevel(string $machine_name, int $level, bool $save_to_db = true): void
    {
        $research = ObjectService::getResearchObjectByMachineName($machine_name);
        $this->user_tech->{$research->machine_name} = $level;

        if ($save_to_db) {
            $this->user_tech->save();
        }
    }

    /**
     * Calculate the maximum range for interplanetary missiles based on Impulse Drive research level.
     *
     * Formula: (impulse_drive_level × 5) - 1
     *
     * Examples:
     *   - Level 0: 0 systems (no Impulse Drive = no missiles)
     *   - Level 1: 4 systems
     *   - Level 2: 9 systems
     *   - Level 5: 24 systems
     *   - Level 10: 49 systems
     *
     * @return int Maximum range in systems within same galaxy
     */
    public function getMissileRange(): int
    {
        $impulseDriveLevel = $this->getResearchLevel('impulse_drive');

        // If no Impulse Drive research, missiles cannot be launched
        if ($impulseDriveLevel === 0) {
            return 0;
        }

        // Calculate range: (level × 5) - 1
        return ($impulseDriveLevel * 5) - 1;
    }

    /**
     * Get planet ID that player has currently selected / is looking at.
     *
     * The selection is stored per session (not on the user record), so that a fresh
     * login or a second browser/device always starts on the home planet.
     *
     * @return int
     */
    public function getCurrentPlanetId(): int
    {
        // Reading is safe in any context: without a session (console, queue) this
        // simply resolves to null and falls back to the first planet below.
        $sessionPlanetId = session('current_planet_id');
        if (is_int($sessionPlanetId) && $this->planets->planetExistsAndOwnedByPlayer($sessionPlanetId)) {
            return $sessionPlanetId;
        }

        // If no (or an invalid, e.g. destroyed) current planet is set for this
        // session, return the first planet of the player.
        $firstPlanet = $this->planets->first();
        if ($firstPlanet === null) {
            throw new RuntimeException('Player has no planets.');
        }

        return $firstPlanet->getPlanetId();
    }

    /**
     * Set current planet ID for the current HTTP session.
     *
     * @param int $planet_id
     */
    public function setCurrentPlanetId(int $planet_id): void
    {
        if (!app('session')->driver()->isStarted()) {
            // Console and queue jobs run without a started session; the current planet
            // there always resolves to the first planet of the player.
            return;
        }

        // Check if user owns this planet ID.
        // Planet ID 0 is always valid as that will reset the selection back to the first planet of the player.
        if ($planet_id == 0) {
            session()->forget('current_planet_id');
        } elseif ($this->planets->planetExistsAndOwnedByPlayer($planet_id)) {
            session(['current_planet_id' => $planet_id]);
        }
    }

    /**
     * Get the amount of fleet slots that the player is currently using.
     *
     * This corresponds to the amount of fleet missions that are currently active for this player.
     *
     * @return int
     */
    public function getFleetSlotsInUse(): int
    {
        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $this]);
        $activeMissions = $fleetMissionService->getActiveFleetMissionsSentByCurrentPlayer();

        // Exclude missile attacks (type 10) as they don't use fleet slots
        // All other missions use fleet slots for their entire duration (travel + hold + return)
        $fleetMissions = $activeMissions->filter(function ($mission) {
            // Exclude missile attacks
            if ($mission->mission_type === 10) {
                return false;
            }

            return true;
        });

        return $fleetMissions->count();
    }

    /**
     * Get the (maximum) amount of fleet slots that the player has available.
     *
     * This is calculated based on the player's research level and optional bonuses that may apply.
     *
     * @return int
     */
    public function getFleetSlotsMax(): int
    {
        // Calculate max fleet slots based on the user's computer research level.
        $object = ObjectService::getResearchObjectByMachineName('computer_technology');
        $fleet_slots_from_research = $object->performCalculation(CalculationType::MAX_FLEET_SLOTS, $this->getResearchLevel('computer_technology'));

        // Add General class bonus (+2 fleet slots)
        $characterClassService = app(CharacterClassService::class);
        $user = $this->getUser();
        $fleet_slots_bonus = $characterClassService->getAdditionalFleetSlots($user);

        // Add Admiral officer bonus (+2 fleet slots)
        if ($this->hasAdmiral()) {
            $fleet_slots_bonus += 2;
        }

        // Add Commanding Staff bonus (all officers hired, +1 fleet slot)
        if ($this->hasCommandingStaff()) {
            $fleet_slots_bonus += 1;
        }

        return $fleet_slots_from_research + $fleet_slots_bonus;
    }

    /**
     * Get the amount of expedition slots that the player is currently using.
     *
     * This corresponds to the amount of expedition missions that are currently active for this player.
     *
     * @return int
     */
    public function getExpeditionSlotsInUse(): int
    {
        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $this]);
        $activeMissions = $fleetMissionService->getActiveFleetMissionsSentByCurrentPlayer();

        // Count only missions that are of type 15 (expedition)
        $expeditionMissions = $activeMissions->filter(function ($mission) {
            return $mission->mission_type === 15;
        });

        return $expeditionMissions->count();
    }

    /**
     * Get the (maximum) amount of expedition slots that the player has available.
     *
     * This is calculated based on the player's research level and optional bonuses that may apply.
     *
     * @return int
     */
    public function getExpeditionSlotsMax(): int
    {
        // Calculate max expedition slots based on the user's astrophysics research level.
        $object = ObjectService::getResearchObjectByMachineName('astrophysics');
        $expedition_slots_from_research = $object->performCalculation(CalculationType::MAX_EXPEDITION_SLOTS, $this->getResearchLevel('astrophysics'));

        // Add bonus expedition slots from settings
        $settingsService = app(SettingsService::class);
        $bonus_slots = $settingsService->bonusExpeditionSlots();

        // Add Discoverer class bonus (+2 expedition slots)
        $characterClassService = app(CharacterClassService::class);
        $user = $this->getUser();
        $expedition_slots_bonus = $characterClassService->getExpeditionSlotsBonus($user);

        // Add Admiral officer bonus (+1 expedition slot)
        if ($this->hasAdmiral()) {
            $expedition_slots_bonus += 1;
        }

        return $expedition_slots_from_research + $bonus_slots + $expedition_slots_bonus;
    }

    /**
     * Update the player entity.
     *
     * This method is called every time the player logs in.
     * It updates the player's last IP and time properties.
     * It also updates the research queue.
     *
     * @return void
     * @throws Throwable
     */
    public function update(): void
    {
        DB::transaction(function () {
            // Attempt to acquire a lock on the row for this user. This is to prevent
            // race conditions when multiple requests are updating the same user and
            // potentially doing double insertions or overwriting each other's changes.
            $playerLock = User::where('id', $this->getId())
                ->lockForUpdate()
                ->first();

            if ($playerLock) {
                // ------
                // 1. Update research queue
                // ------
                $this->updateResearchQueue(false);

                // ------
                // 2. Update last_ip and time properties.
                // ------
                $this->user->time = (string)Date::now()->timestamp;
                $this->user->last_ip = request()->ip();

                $this->user->save();
            } else {
                throw new Exception('Could not acquire player update lock.');
            }
        });
    }

    /**
     * Update the research queue for this player.
     *
     * @param bool $save_user
     *   Optional flag whether to save the user in this method. This defaults to TRUE
     *   but can be set to FALSE when update happens in bulk and the caller method calls
     *   the save user itself to prevent on unnecessary multiple updates.
     *
     * @return void
     * @throws Exception
     */
    public function updateResearchQueue(bool $save_user = true): void
    {
        // Skip research queue processing if player is in vacation mode
        if ($this->isInVacationMode()) {
            return;
        }

        $queue = resolve(ResearchQueueService::class);
        $research_queue = $queue->retrieveFinishedForUser($this);

        // Completing a research item updates the research level, marks the queue
        // record as processed and immediately starts the next queued research item;
        // all of it must commit atomically so a crash cannot leave a finished item
        // unprocessed (double research) or a processed item without its level.
        DB::transaction(function () use ($research_queue, $queue): void {
            foreach ($research_queue as $item) {
                // Get object information of research object.
                $object = ObjectService::getResearchObjectById($item->object_id);

                // Update planet and update level of the building that has been processed.
                $this->setResearchLevel($object->machine_name, $item->object_level_target);

                // Update build queue record
                $item->processed = 1;
                $item->save();

                // Build the next item in queue (if there is any)
                $queue->start($this, $item->time_end);
            }
        });

        if ($save_user) {
            $this->user->save();
        }
    }

    /**
     * Process all fleet missions of this player that have reached their arrival time.
     *
     * Every mission is processed inside its own savepoint, so a mission that throws
     * half-way through only rolls back its own changes while the remaining arrived
     * missions still process and the request still completes. A mission that keeps
     * failing is quarantined after MAX_FLEET_MISSION_UPDATE_FAILURES attempts so it
     * can no longer lock the player's account (upstream #1641).
     *
     * @throws Throwable
     */
    public function updateFleetMissions(): void
    {
        DB::transaction(function () {
            // Attempt to acquire a lock on the row for this planet. This is to prevent
            // race conditions when multiple requests are updating the fleet missions for the
            // same planet and potentially doing double insertions or overwriting each other's changes.
            $planetIds = $this->planets->allIds();
            $planetMissionUpdateLock = Planet::whereIn('id', $planetIds)
                ->lockForUpdate()
                ->get();

            if ($planetMissionUpdateLock->count() !== count($planetIds)) {
                throw new RuntimeException('Could not acquire update fleet mission planet lock.');
            }

            $fleetMissionService = resolve(FleetMissionService::class, ['player' => $this]);
            $missions = $fleetMissionService->getArrivedMissionsByPlanetIds($planetIds);

            foreach ($missions as $mission) {
                // Attempt to acquire a lock on the row for this fleet mission. This is to prevent
                // race conditions when multiple requests are updating the same fleet mission and
                // potentially doing double insertions or overwriting each other's changes.
                $fleetMissionLock = FleetMission::where('id', $mission->id)
                    ->lockForUpdate()
                    ->first();

                if ($fleetMissionLock === null) {
                    continue;
                }

                try {
                    // The nested transaction is a SAVEPOINT on MariaDB: a failure half-way
                    // through this mission discards only this mission's writes, while the
                    // outer transaction (and its planet locks) stays intact for the rest
                    // of the batch. Without this isolation a single broken mission made
                    // every subsequent request fail with a 500 until it was fixed (#1641).
                    DB::transaction(fn () => $fleetMissionService->updateMission($mission));
                } catch (Throwable $e) {
                    $this->handleFleetMissionUpdateFailure($fleetMissionLock, $e);
                }
            }

            if ($missions->count() > 0) {
                // Update the current player object and all child planets to make sure any changes
                // to the fleet missions are reflected in the player/planet objects.
                $this->load($this->getId());
            }
        });
    }

    /**
     * Record a fleet mission processing failure and quarantine it once it is clearly
     * poisonous. A mission whose processing deterministically throws would otherwise be
     * retried on every request forever, spamming the error log and — before the savepoint
     * isolation — rolling back the whole batch (upstream #1641). After the threshold the
     * mission is marked processed and removed from the arrival queue; the full error and
     * mission state are logged so admins can repair the fleet manually.
     */
    private function handleFleetMissionUpdateFailure(FleetMission $mission, Throwable $e): void
    {
        $mission->update_failures = (int) $mission->update_failures + 1;
        $quarantined = $mission->update_failures >= self::MAX_FLEET_MISSION_UPDATE_FAILURES;

        if ($quarantined) {
            $mission->processed = 1;
        }

        $mission->save();

        Log::error(
            'Could not update fleet mission with ID ' . $mission->id .
            ' (attempt ' . $mission->update_failures . '/' . self::MAX_FLEET_MISSION_UPDATE_FAILURES . ').' .
            ($quarantined ? ' Mission quarantined after exhausting retries.' : ''),
            ['exception' => $e]
        );
    }

    /**
     * Get the cached general score for this player from the database.
     *
     * @return int
     */
    public function getCachedGeneralScore(): int
    {
        if ($this->cachedGeneralScore === null) {
            $this->cachedGeneralScore = Highscore::where('player_id', $this->getId())->first()->general ?? 0;
        }
        return $this->cachedGeneralScore;
    }

    /**
     * Calculate and return planet score based on levels of buildings and amount of units.
     *
     * @return int
     */
    public function getResearchScore(): int
    {
        // For every research in the game, calculate the score based on how much resources it costs to build it.
        // For research it is the sum of resources needed for all levels up to the current level.
        // The score is the sum of all these values.
        $resources_spent = new Resources(0, 0, 0, 0);

        // Create object array
        $research_objects = ObjectService::getResearchObjects();
        foreach ($research_objects as $object) {
            $level = $this->getResearchLevel($object->machine_name);
            if ($level > 0) {
                $cumulative_cost = ObjectService::getObjectCumulativeCost($object->machine_name, $level);
                $resources_spent->add($cumulative_cost);
            }
        }

        // Divide the score by 1000 to get the amount of points. Floor the result.
        $resources_sum = $resources_spent->metal->get() + $resources_spent->crystal->get() + $resources_spent->deuterium->get();
        $score = floor($resources_sum / 1000);

        // Cap at PHP_INT_MAX to prevent overflow on PHP 8.5+
        if ($score > PHP_INT_MAX) {
            return PHP_INT_MAX;
        }

        return (int)$score;
    }

    /**
     * Get array with all research objects that this player has.
     *
     * @return array<string, int>
     */
    public function getResearchArray(): array
    {
        $array = [];
        $objects = ObjectService::getResearchObjects();
        foreach ($objects as $object) {
            if ($this->user_tech->{$object->machine_name} > 0) {
                $array[$object->machine_name] = $this->user_tech->{$object->machine_name};
            }
        }

        return $array;
    }

    /**
     * Get is the player researching any tech or not
     *
     * @return bool
     */
    public function isResearching(): bool
    {
        $research_queue = resolve(ResearchQueueService::class);
        return (bool) $research_queue->activeResearchQueueItemCount($this);
    }

    public function isBuildingShipsOrDefense(): bool
    {
        $unit_queue = resolve(UnitQueueService::class);

        return $unit_queue->isBuildingShipsOrDefense($this->getCurrentPlanetId());
    }

    /**
     * Get is the player researching the tech or not
     *
     * @param string $machine_name
     * @param int $level
     * @return bool
     */
    public function isResearchingTech(string $machine_name, int $level): bool
    {
        $research_queue = resolve(ResearchQueueService::class);
        return $research_queue->objectInResearchQueue($this, $machine_name, $level);
    }

    /**
     * Get the maximum amount of planets that this player can have based on research levels.
     *
     * @return int
     */
    public function getMaxPlanetAmount(): int
    {
        $astrophyicsLevel = $this->getResearchLevel('astrophysics');
        $astrophysicsObject = ObjectService::getResearchObjectByMachineName('astrophysics');

        // +1 to max_colonies to get max_planets because the main planet is not included in the calculation above.
        return 1 + $astrophysicsObject->performCalculation(CalculationType::MAX_COLONIES, $astrophyicsLevel);
    }

    /**
     * Check if the player still has a free colony slot to colonize a new planet with.
     * The maximum amount of planets is determined by the Astrophysics research level.
     *
     * @return bool
     */
    public function hasFreeColonySlot(): bool
    {
        return $this->planets->planetCount() < $this->getMaxPlanetAmount();
    }

    /**
     * Check if the player can colonize a specific planet position based on Astrophysics research level.
     *
     * @param int $position The planet position (1-15)
     * @return bool
     */
    public function canColonizePosition(int $position): bool
    {
        $astrophysicsLevel = $this->getResearchLevel('astrophysics');

        // Positions 1 and 15 require Astrophysics level 8
        if (($position === 1 || $position === 15) && $astrophysicsLevel < 8) {
            return false;
        }

        // Positions 2 and 14 require Astrophysics level 6
        if (($position === 2 || $position === 14) && $astrophysicsLevel < 6) {
            return false;
        }

        // Positions 3 and 13 require Astrophysics level 4
        if (($position === 3 || $position === 13) && $astrophysicsLevel < 4) {
            return false;
        }

        // Positions 4-12 have no special requirements
        return true;
    }

    /**
     * Delete the player and all associated records from the database.
     *
     * @return void
     */
    public function delete(): void
    {
        // Before the founder foreign key deletes the alliance, settle the
        // still-living members so no stale production snapshots are retained.
        foreach (Alliance::where('founder_user_id', $this->getId())->whereNotNull('alliance_class')->pluck('id') as $allianceId) {
            app(AllianceService::class)->disbandAlliance($allianceId, $this->getId());
        }
        // Include destroyed planets still awaiting purge so related rows are cleaned up.
        $planetIds = Planet::where('user_id', $this->getId())->pluck('id');

        foreach ($planetIds as $planetId) {
            // Delete all queue items.
            ResearchQueue::where('planet_id', $planetId)->delete();
            BuildingQueue::where('planet_id', $planetId)->delete();
            UnitQueue::where('planet_id', $planetId)->delete();
            // Delete all fleet missions involving this planet. The parent_id foreign
            // key (return missions pointing at their outbound mission) does not
            // cascade, so children must go before their parents: collect the involved
            // mission IDs once, then bulk-delete their children and finally the
            // involved missions themselves, instead of querying row by row.
            $involvedMissionIds = FleetMission::where('planet_id_from', $planetId)
                ->orWhere('planet_id_to', $planetId)
                ->pluck('id');

            if ($involvedMissionIds->isNotEmpty()) {
                FleetMission::whereIn('parent_id', $involvedMissionIds)->delete();
                FleetMission::whereIn('id', $involvedMissionIds)->delete();
            }
        }

        // Delete all messages.
        Message::where('user_id', $this->getId())->delete();

        // Delete highscore record.
        Highscore::where('player_id', $this->getId())->delete();

        // Delete tech record.
        UserTech::where('user_id', $this->getId())->delete();

        // Delete all planets.
        Planet::where('user_id', $this->getId())->delete();

        // Delete the actual user.
        $this->user->delete();
    }

    /**
     * Get is the player building the object or not
     *
     * @return bool
     */
    public function isBuildingObject(string $machine_name): bool
    {
        foreach ($this->planets->all() as $planet) {
            if ($planet->isBuildingObject($machine_name)) {
                return true;
            }
        }

        return false;
    }

    public function hasCommander(): bool
    {
        return $this->user->commander_expires_at !== null && $this->user->commander_expires_at->isFuture();
    }

    public function hasAdmiral(): bool
    {
        return $this->user->admiral_expires_at !== null && $this->user->admiral_expires_at->isFuture();
    }

    public function hasEngineer(): bool
    {
        return $this->user->engineer_expires_at !== null && $this->user->engineer_expires_at->isFuture();
    }

    public function hasGeologist(): bool
    {
        return $this->user->geologist_expires_at !== null && $this->user->geologist_expires_at->isFuture();
    }

    public function hasTechnocrat(): bool
    {
        return $this->user->technocrat_expires_at !== null && $this->user->technocrat_expires_at->isFuture();
    }

    public function hasCommandingStaff(): bool
    {
        return $this->hasCommander()
            && $this->hasAdmiral()
            && $this->hasEngineer()
            && $this->hasGeologist()
            && $this->hasTechnocrat();
    }

    /**
     * Get the player's espionage technology level including officer bonuses.
     *
     * The Technocrat officer adds +2 espionage levels and having all officers
     * hired (Commanding Staff) adds +1 espionage level. These bonus levels apply
     * to all espionage checks, but not to the actual research level in the database.
     *
     * @return int
     */
    public function getEffectiveCombatLevel(string $technology): int
    {
        $personal = app(CharacterClassService::class)->getAdditionalCombatResearchLevels($this->getUser());
        $alliance = app(AllianceClassService::class)->is($this->getUser(), AllianceClass::WARRIOR) ? 1 : 0;
        return $this->getResearchLevel($technology) + $personal + $alliance;
    }

    public function getEffectiveEspionageLevel(): int
    {
        $level = $this->getResearchLevel('espionage_technology');
        $level += app(AllianceClassService::class)->is($this->getUser(), AllianceClass::WARRIOR) ? 1 : 0;

        // Add Technocrat officer bonus (+2 espionage levels)
        if ($this->hasTechnocrat()) {
            $level += 2;
        }

        // Add Commanding Staff bonus (all officers hired, +1 espionage level)
        if ($this->hasCommandingStaff()) {
            $level += 1;
        }

        return $level;
    }

    public function getDarkMatter(): int
    {
        return $this->user->dark_matter ?? 0;
    }

    /**
     * Checks if the player is in vacation mode.
     *
     * @return bool
     */
    public function isInVacationMode(): bool
    {
        return (bool)$this->user->vacation_mode;
    }

    /**
     * Checks if the player can activate vacation mode.
     * Vacation mode can only be activated if no fleets are in transit.
     *
     * @return bool
     */
    public function canActivateVacationMode(): bool
    {
        // Check if player has any active fleet missions sent by themselves
        $fleetMissionService = resolve(FleetMissionService::class, ['player' => $this]);
        $activeFleetMissions = $fleetMissionService->getActiveFleetMissionsSentByCurrentPlayer();

        return $activeFleetMissions->isEmpty();
    }

    /**
     * Checks if the player can deactivate vacation mode.
     * Vacation mode can only be deactivated after the minimum duration (48 hours).
     *
     * @return bool
     */
    public function canDeactivateVacationMode(): bool
    {
        if (!$this->isInVacationMode()) {
            return false;
        }

        if ($this->user->vacation_mode_until === null) {
            return false;
        }

        return now()->greaterThanOrEqualTo($this->user->vacation_mode_until);
    }

    /**
     * Get the date when vacation mode can be deactivated.
     *
     * @return Carbon|null
     */
    public function getVacationModeUntil(): Carbon|null
    {
        return $this->user->vacation_mode_until;
    }

    /**
     * Activates vacation mode for the player.
     * Sets all mine production percentages to 0 across all planets.
     *
     * @return void
     */
    public function activateVacationMode(): void
    {
        $this->user->vacation_mode = true;
        $this->user->vacation_mode_activated_at = now();
        // Minimum duration: 48 hours
        $this->user->vacation_mode_until = now()->addHours(48);
        $this->save();

        // Set all production percentages to 0 for all player's planets
        $productionBuildings = ['metal_mine', 'crystal_mine', 'deuterium_synthesizer', 'solar_plant', 'fusion_plant', 'solar_satellite'];
        foreach ($this->planets->allPlanets() as $planet) {
            foreach ($productionBuildings as $buildingName) {
                $building = ObjectService::getObjectByMachineName($buildingName);
                $planet->setBuildingPercent($building->id, 0);
            }
        }
    }

    /**
     * Deactivates vacation mode for the player.
     * Production percentages remain at 0 and must be manually reset by the player.
     *
     * @return void
     */
    public function deactivateVacationMode(): void
    {
        $this->user->vacation_mode = false;
        $this->user->vacation_mode_activated_at = null;
        $this->user->vacation_mode_until = null;
        $this->save();

        // Note: Production percentages are intentionally left at 0.
        // Players must manually reset mine production to 100% after vacation mode ends.
    }
}
