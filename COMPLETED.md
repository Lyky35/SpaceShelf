# SpaceShelf — Completed

Portions of `TODO.md` whose every sub-point, phase and step has shipped,
archived here verbatim (newest work first). Open work stays in `TODO.md`.

---

## Diplomacy + bot alliances — D-1 … D-10, shipped 2026-11-29 → 2026-12-04

Full design: **`docs/DIPLOMACY-PLAN.md`** (state model, hooks, phasing).
Everything is fork-original best-effort — vanilla OGame has no
player-vs-player neutral/war states, timed declarations, or bot alliances.
(Invites + ally-attack blocking do mirror vanilla alliance behaviour.)

Decisions locked by user (2026-11-29):
- war/neutral tracked **per account pair**, not per planet;
- declared war is **locked for the full 7 days** (no early-peace toggle);
- victims who are in an alliance are **skipped** by the auto-declaration;
- join gates (war check / ≤16 members / ≤leader score) apply to
  **bot-founded alliances only** — player alliances keep free apply/accept.

Steps below ship in order; each is its own PR. All schema changes are new
migrations. Probabilities/limits live in `config/bots.php` under a new
`war.diplomacy` + `alliance` block.

#### D-1. Diplomatic state core (backend only) — DONE (2026-11-29)
Shipped: `diplomacy_states` migration + `OGame\Models\DiplomacyState`
(canonical pair ordering, `pairOf`), `app/Services/DiplomacyService.php`
(statusFor/declareWar/atWar/warPartnerIds/warExpiresAt, request cache +
lazy expiry), scheduler command
`spaceshelf:scheduler:expire-diplomacy-wars` (every 5 min in
`routes/console.php`), 10 tests in `DiplomacyServiceTest`.
Needs: account-pair state so attacks, bot targeting and the UI share one
source of truth. Nothing exists today (`WarPolicy` derives hostility from
fleet rows only).
Impl:
- [ ] migration `..._create_diplomacy_states_table.php`: `user_a_id <
      user_b_id` canonical pair, `state` (0 neutral / 1 war),
      `declared_by_user_id`, `war_expires_at`, UNIQUE(a,b), indexes on both
      user ids + expires.
- [ ] `app/Services/DiplomacyService.php`: `pairOf/statusFor` (returns
      `part_of_alliance` short-circuit via `AllianceService::
      arePlayersInSameAlliance`), `declareWar(a,b,declarerId)` (7 days,
      rejects same-alliance pairs), `setNeutral`, `atWar` (request-level
      cache), `warPartners(userId)`.
- [ ] scheduler command `spaceshelf:scheduler:expire-diplomacy-wars`
      every 5 min (next to highscore jobs in `routes/console.php`):
      expired war rows → neutral.
Tests: service pair-canonicalization, same-alliance rejection, expiry job.

#### D-2. Automatic declarations after combat — DONE (2026-11-29)
Shipped: hook in `AttackMission::processArrival()` (post battle reports,
ACS = one roll per participating attacker; win = `defenderUnitsResult`
empty), `app/GameMessages/WarDeclared.php` + `t_messages.php` strings +
factory registration, config `bots.war.diplomacy.{declare_chance_win,
declare_chance_loss,war_days}`; declaration odds zeroed in
`IsolatedAccountTestCase::setUp` so legacy battle tests stay
deterministic; 4 tests in `FleetDispatch/FleetDispatchDiplomacyTest`.
Needs: "keep attacking a bot and it declares war" — 80 % when the attacker
wins, 50 % when it fails; victim declares; skip if victim in an alliance,
missile/expedition missions, vacation targets.
Impl:
- [ ] hook at end of `AttackMission::processArrival()` (post
      `createBattleReport()`, both PlayerServices in scope; win =
      `defenderUnitsResult->getAmount() === 0`): call
      `DiplomacyService::declareWar(defender, attacker)`.
- [ ] new `app/GameMessages/WarDeclared.php` (+ en strings) sent to both
      parties; wire message key.
- [ ] config: `war.diplomacy.declare_chance_win=0.8`,
      `declare_chance_loss=0.5`, `war_days=7`.
Tests: extend battle feature tests — outcome → probability roll (seeded),
allied victim skipped, message rows created.

#### D-3. War-aware bot targeting (`WarPolicy`) — DONE (2026-11-29)
Shipped: `scanTargets()` partitions via `DiplomacyService::warPartnerIds`
(war partners sorted first — stable `usort` after the shuffle — for both
spy and raid passes), alliance-mate exclusion in the target scan, war
partners use `bots.war.diplomacy.war_retarget_hours` (4 h) instead of the
12 h raid cooldown; `WarTarget` gained `bool $war`. 4 tests in
`Bots/BotDiplomacyAITest`.
Needs: "bots prefer to attack and spy those at war with them".
Impl:
- [ ] `scanTargets()` (L684): partition candidates by `DiplomacyService`
      state — war partners sorted first for both spy + raid passes.
- [ ] retarget cooldown: for war partners use
      `war.diplomacy.war_retarget_hours` (4 h) instead of the 12 h
      `recentlyAttacked` window.
- [ ] never target same-alliance players (belt to D-5's suspenders).
Tests: `BotWarAITest`-style — bot at war prefers war target over nearer
neutral; cooldown override.

#### D-4. Galaxy diplomacy icon + window (first UI step) — DONE (2026-11-29)
Shipped: `GET /overlay/galaxy/diplomacy` (`galaxy.diplomacy.overlay`) +
`POST /ajax/galaxy/diplomacy` (`galaxy.diplomacy.set`) on
`GalaxyController`, blade `ingame/galaxy/diplomacy.blade.php` (Neutral /
red "At war until X" with no actions / blue "Part of Alliance" + error
boxes), `getPlanetActions()` now emits `canDiplomacy`/`diplomacyLink`,
bundle `getActions()` renders the `icon_diplomacy` overlay icon between
buddy and missile (sprite slot 0 -80px as placeholder), `t_ingame.galaxy`
diplomacy keys + `LOCA_GALAXY_DIPLOMACY`. 9 tests in
`GalaxyDiplomacyTest`.
Needs: user spec — action-column icon → window to pick neutral/war; allied
pairs see blue "Part of Alliance" instead of controls; war locked 7 days.
Impl:
- [ ] legacy bundle `getActions()` (~L35612 in
      `resources/js/ingame/e7c74974620fa35b197315ebdbb8c2.js`): new
      `icon_diplomacy` link (placeholder sprite slot), update
      `getEmptySlotActions()` count + own-planet branch; CSS in
      `resources/css/ingame/469500b3cd5158332fb20a56b14b2c.css` action-icon
      block. `npm run build` on host.
- [ ] `GET /galaxy/diplomacy-overlay/{coords}` route + blade
      `galaxy/diplomacy.blade.php` (pattern: missile-attack overlay /
      `openOverlay()`). Shows: Neutral | **At war until X (locked)** |
      blue **Part of Alliance**. Neutral → "Declare war" button;
      at war → no buttons (locked decision 2026-11-29).
- [ ] `POST /galaxy/diplomacy` handler in `GalaxyController` →
      `declareWar` with same JSON contract; CSRF via `_token`.
- [ ] i18n: `t_ingame.php` galaxy section (L416+) + `loca` map in
      `galaxy/index.blade.php`.
Tests: overlay render for neutral/war/allied/self/none-target cases; POST
declares war; POST while allied rejected; locked state renders no buttons.

#### D-5. Ally-attack blocking + related bug fixes (vanilla-consistent) — DONE (2026-11-29)
Shipped: shared `GameMission::checkSameAllianceTarget()` helper (compares
via `AllianceService::arePlayersInSameAlliance()` so no stale-model leaks;
skips destroyed bodies), applied to `AttackMission`, `MissileMission` and
`MoonDestructionMission` `isMissionPossible()`. The missile dispatch path
also needed the block in `GalaxyController::missileAttack()` (it duplicates
its own guards, never calls `MissileMission`) plus the `missileAttackLink`
hidden for allies in `getPlanetActions()`. `getAvailableMissions()`: attack
+ moon-destroy links hidden for allies, ACS-defend link now buddy OR ally
(matches `AcsDefendMission` gate), moon-destroy link fixed to mission id 9
(was 10 = Missile). `FleetController::dispatchCheckTarget()`
`targetIsBuddyOrAllyMember` now a real buddy/alliance computation.
New `resources/lang/en/t_acs.php` with the 9 `t_acs.error_*` keys that
`FleetUnionService`/`FleetController` referenced raw. 11 tests in
`FleetDispatchAllianceBlockTest` + `GalaxyAllianceMissionLinksTest`.

#### D-6. Alliance invitation system (player + bot usable) — DONE (2026-11-29)
Shipped: migration `2026_11_29_000002_create_alliance_invitations_table`
(+ `AllianceInvitation` model, status 0 pending/1 accepted/2 declined,
unique per alliance+user), `AllianceRank::PERMISSION_INVITE_USERS` on
bitmask **1024** (map + ranks-tab column in `management.blade.php`,
header icon reuses the circular-msg gif as placeholder),
`AllianceService::inviteToAlliance` (perm gate, alliance-less +
leave-cooldown checks, pending dedupe, `AllianceInviteReceived` message)
and `respondToInvitation` (accept = application-acceptance membership
path with newcomer rank + clears other pending invites; decline marks +
`AllianceInviteResponded` to the inviter), `getPendingInvitationsForUser`.
Routes `POST /alliance/invite` + `POST /alliance/invite/respond`;
native-form invite input under the member list (perm-gated) and a
pending-invites banner — placed on the alliance **index shell** instead
of the overview tab, since alliance-less invitees have no overview tab.
`AllianceInviteReceived`/`AllianceInviteResponded` registered in
`GameMessageFactory` + `t_messages`. 10 tests in `AllianceInviteTest`.

#### D-7. Bot alliance founding, names, rank ladder — DONE (2026-11-29)
Shipped: command `spaceshelf:bot:diplomacy` (`BotDiplomacy`, every 6 h
in `routes/console.php`) running `BotAllianceService::runFoundingPass()`:
one pass per cycle groups enabled, active, alliance-less bots by shared
war enemy from `diplomacy_states` (active wars only); group ≥
`bots.alliance.min_group_size` (2) + combined general score ≥
`bots.alliance.min_found_score` → found. Bots already allied (checked
fresh per group, incl. earlier groups in the same pass) are skipped, so
no double-founding. `AllianceNameGenerator` draws "Prefix Suffix" names
+ 6-letter tags (numeric fallback, unique) from new
`bots.alliance.name_prefixes/.name_suffixes/.rank_titles` config, using
mt_rand so seeded runs are deterministic. Three same-family ranks are
created (top: see/edit applications, see members, **invite_users**,
manage_ally + right_hand — right_hand deliberately included so the
retirement hand-off stays compatible with `passOnAlliance`); remaining
members are sorted by general+military score and cut into thirds across
the ladder. Founder-bot retirement: `BotRetirementService::retire()`
now calls `handOffFounderAlliances()` BEFORE deleting the account
(alliances cascade off founder_user_id) — hands over to the best
remaining member (rank stripped, mirroring `passOnAlliance`, minus its
right-hand gate since this is housekeeping) or disbands when alone.
8 tests in `BotAllianceFoundingTest`.

#### D-8. Join gates + application auto-review (bot alliances only) — DONE (2026-11-29)
Shipped: `bots.alliance.max_members` (16) + `max_invites` (12) config;
`AllianceService::isBotAlliance()` (founder has the `bot` role) and
`botAllianceJoinGateReason()` (no active war with any member /
general score ≤ founder's / free spots) with i18n reasons
`err_gate_full|war|score`; `applyToAlliance` enforces the gates for bot
alliances only (human alliances untouched), and the apply form now
shows the reason up front (`isBotAlliance` + `botGateReason` passed to
`apply.blade.php`, plus a requirements note). `acceptApplication`/
`rejectApplication` now send `AllianceApplicationAccepted/Rejected`
game messages (registered in `GameMessageFactory` + `t_messages`).
`DiplomacyService::warPartnersOfUserIds()/atWarWithAnyOf()` graph
helpers. `BotAllianceService`: every bot:diplomacy pass also invites
shared-enemy targets for ALL bot alliances (two war-graph hops, pending
cap 12, member cap 16, never re-invite, enemies excluded);
`runHeartbeatDuties(Bot)` runs from `BotHeartbeatJob` per heartbeat —
bot invitees auto-accept bot-alliance invites while the shared war
enemy still holds (and they are not at war with members), and
founders/officers with edit_applications auto-review pending
applications through the same 3 gates. `respondToInvitation` enforces
the member cap for bot alliances. 12 tests in
`BotAllianceJoinGatesTest`.

#### D-9. Bot alliance leaving rule — DONE (2026-12-04)
Shipped: `bots.last_alliance_leave_roll_at` migration (+ model
fillable/cast); config `bots.alliance.leave_chance` (0.1) /
`leave_roll_days` (7) / `leave_top_protected` (6).
`BotAllianceService::maybeLeaveAlliance()` runs inside the per-heartbeat
duties: members of a bot-founded alliance ranked outside the top-N of
members by `highscores.general` roll 10 % once every 7 days (per-bot
dice clock, advanced on each roll) → `leaveAlliance()` with the normal
leave cooldown. Founders and the protected core never roll and their
dice clock stays untouched; human-founded alliances are exempt.
7 tests in `BotAllianceLeaveTest` (mt_srand-pinned fire/skip rolls —
seeds depend on the container's PHP mt_rand sequence).

#### D-10. Ally cooperation: defence + joint ACS attacks — DONE (2026-12-04)
Shipped in `WarPolicy`:
- `garrisonAllies()` (runs after the fleet-save pass): incoming hostile
  attacks on alliance-mate planets draw the bot's strike fleet onto the
  victim via ACS Defend (mission 5) with a `bots.war.garrison.hold_hours`
  hold, but only when the hold-speed ETA physically beats the earliest
  attacker arrival; fuel-checked, one garrison per coordinate per visit.
- `leadUnion()` (hooked into `raid()` right after an attack launch):
  alliance founders/officers (rank with `manage_ally`) at or above
  `bots.war.acs.min_aggression_lead` convert the fresh attack into a
  `FleetUnion` and `FleetUnionInvite` (message included) the mates whose
  100 %-speed arrival from any of their planets still fits the union's
  delay window; quieter profiles and plain members only ever join.
- `respondToUnionInvites()` (runs before raids each heartbeat): invited
  bots attack the union target with their own strike fleet, cruising at
  10 % speed when that catches the window and burning to 100 % only when
  it must, then bind the mission via `joinUnion()`; unions past their
  arrival retire the invite row, too-slow allies never even launch.
- `raid()` now skips coordinates that already have one of our attack or
  ACS-attack missions inbound; `dispatchMission` returns the created
  `FleetMission` (or null) and takes speed/hold parameters.
Config: `bots.war.garrison.*` + `bots.war.acs.*`. 7 tests in
`BotAllyCooperationTest` (garrison dispatch + arrival-before-attacker,
too-late and non-ally refusals, union + invite rows with the unreachable
mate excluded, aggression gate, invited-ally join sync, closed-window
refusal). Full suite 1445 passed + 42 notices.

### Diplomacy track status: D-1 … D-10 all shipped.

Sequencing note: D-1→D-3 are backend and invisible until D-4; ship D-1..D-4
as the "war" milestone (verify live in dev universe), D-5 any time, D-6..D-9
as the "bot alliances" milestone, D-10 last (needs tuning patience).

---

## Inherited upstream bugs — portions where every audited entry is fixed
(audit 2026-11-17; fixes shipped 2026-11-17 → 2026-11-22)

### Ops — root-owned daily log disables php-fpm error logging — fixed (2026-11-17)

- [x] **#1642 — daily log rotation writes a root-owned file.** Verified
      live in our deployment: `storage/logs/laravel-<today>.log` is owned
      by `root:root` (created by the root scheduler/cron process) while the
      php-fpm pool runs as `www-data` and cannot append to it the rest of
      the day. Run scheduled tasks as `www-data` in the container (or make
      the log dir group-writable) so php-fpm errors don't silently vanish.
      Fixed in `docker/entrypoint.sh`: scheduler, queue-worker and reverb
      roles now `su` their PHP process to `www-data` and chown
      `storage/`+`bootstrap/cache` on start, so midnight rotations and
      every file a background job creates are pool-writable.

### Production factor math (#1660 / #1661; pairs with #1629 energy display)

- [x] **#1660 — production factor floored to a whole percent before use.**
      `getResourceProductionFactor()` did `floor($production / $consumption
      * 100)` and fed that floored value to the stored-stats path and the
      per-object path, underpaying mines by up to ~1 percentage point on
      fractional energy deficits.
      **Fixed 2026-11-17:** the method now returns the exact ratio as a float
      (clamped 0–100, docblock updated); `updateResourceProductionStatsInner`,
      `getObjectProductionIndex` and the bot/utility comparisons consume it
      unscaled. Only the `ResourcesController::settings()` label floors
      (`(int) floor(...)`) to keep the vanilla "Production factor: X%" display.
      `ResourceProductionTest::testProductionFactorAppliedAsExactRatio` covers
      a 98.75% deficit (exact ratio vs floored 98% diverges on both the mine
      row and stored per-hour metal).
- [x] **#1661 — fusion reactor deuterium burn scaled by the production
      factor.** `updateResourceProductionStatsInner()` ran
      `$building_production_total->multiply($production_factor)` on a total
      that already contained the reactor's negative deuterium formula, so
      deficit planets burned less deuterium than they should; the per-object
      path (`calculateMine`) scaled it the same way.
      **Fixed 2026-11-17:** the production factor is now a separate argument
      to `GameObjectProduction::calculate()`/`calculateMine()` (previously
      merged into `$building_percentage`) and is applied only to mine output —
      metal, crystal and positive deuterium (synthesizer) — never to a
      negative deuterium formula (the reactor's burn). In the stored-stats
      path the reactor's deuterium is stripped before `multiply()` and added
      back unscaled, mirroring the existing energy restore.
      `testFusionReactorDeuteriumBurnNotReducedByProductionFactor` asserts
      identical per-object and stored −11/h burn at 98.75% and 100% factors.
- [x] **#1629/#1630 — energy values on the resource settings page do not
      match the header when the production factor is below 100%.** With an
      energy deficit, the per-building energy rows, the building-overlay
      energy values and the "Total per hour" energy cell were all reduced
      by the production factor while the header used unscaled stored
      values. **Fixed 2026-11-18** (audit of the "presumed present"
      cluster confirmed the bug: upstream #1629 is open and PR #1630
      unmerged). Because #1661 above already split `$production_factor`
      from `$building_percentage`, the fork only needed two changes rather
      than the full upstream PR port: `calculateMine()` no longer
      multiplies the energy formula by `$production_factor` (the player's
      building percentage still applies to energy, as in vanilla), and
      `ResourcesController::settings()` now overrides the energy cell of
      the totals row with the same stored `PlanetService::energy()` value
      the header uses. The single-factor `actual_energy_use` column and
      the building-overlay callers (`ObjectAjaxTrait`) were already
      arithmetic-correct and become nominal for free. Tests:
      `ResourceProductionTest::testProductionFactorDoesNotAffectEnergy`
      (per-object energy identical with and without the factor) and
      `ResourceSettingsEnergyTest` (totals match the header, solar plant
      row shows nominal production, mine rows show nominal consumption
      with actual floored by the factor once).

### Chat cluster (#1644–#1651) — chat ships from upstream unmodified

- [x] **#1644 — alliance chat history has no membership check.**
      `ChatService` queries history by the request-supplied alliance id
      (`:88`), so any logged-in user can pull another alliance's history.
      **Fixed 2026-11-17:** the gap was `ChatController::loadMore()`
      (`/chat/more`) — the only alliance-chat entry point without a
      membership check (`index()`, `sendMessage` mode 3 and `getHistory`
      mode 4 already compared `$user->alliance_id` against the request's
      `associationId`). `loadMore()` now returns `NOT_AUTHORIZED` for
      non-members, and the Reverb `chat.alliance.{id}` channel auth
      (`routes/channels.php`) already required membership. Tests:
      `ChatTest` verifies non-members are rejected from `/chat/more` and
      members can still page through their own alliance chat.
- [x] **#1648 — player names inserted into HTML unescaped.**
      `resources/js/ingame/chat.js:517` string-concatenates names into
      markup (XSS). Same class of issue nearby: `espionage_report.blade.php:7`
      renders `{!! $playername !!}`.
      **Fixed 2026-11-17:** escaped at the server root plus the client
      render sites. `GameMessage::replacePlaceholders()` now `e()`s the
      `[player]` and `[planet]` callback results, covering every game
      message body/subject rendered via `{!! !!}` (chat content was already
      `e()`'d server-side). Both espionage report templates render
      `$playername` with `{{ }}`. `chat.js` gained an `ogame.chat.escapeHtml()`
      helper applied at the four name-injection sites: chat bar tab, message
      title, reply-reference author, and the online player list. Tests:
      `MessagesTest` asserts crafted usernames/planet names reach message HTML
      escaped only.
- [x] **#1647 — no rate limiting on the chat send endpoint.** No throttle
      on the `chat.send` route nor in `ChatController`.
      **Fixed 2026-11-17:** named `chatsend` limiter (30 sends/minute per
      authenticated user, keying by user id) defined in
      `AppServiceProvider` following the `FortifyServiceProvider` login
      limiter convention, applied via `->middleware('throttle:chatsend')`
      on the `chat.send` route. Overshoots now return 429;
      `ChatTest::testChatSendRateLimited` covers it.
- [x] **#1649 — Reverb accepts WebSocket connections from any origin.**
      `config/reverb.php:85` sets `'allowed_origins' => ['*']`.
      **Fixed 2026-11-17:** `allowed_origins` defaults to the host of
      `APP_URL`, overridable via comma-separated `REVERB_ALLOWED_ORIGINS`
      (hosts with `*` wildcards; full URLs are normalized to their host,
      since Reverb's `verifyOrigin()` compares hostnames only via
      `Str::is`). Verified against the live server: `APP_URL` host clients
      establish normally, foreign origins get Pusher error 4009. Guarded
      by `WebsocketConfigTest`.
- [x] **#1645 / #1646 / #1650 / #1651** — realtime silently disabled in
      production, NOT_AUTHORIZED reply re-send loop, missing reply author
      on live messages, no mobile WS reconnect/fallback. Same unmodified
      chat code; present as reported (not individually re-verified).
      **Fixed 2026-11-18:**
      **#1645:** the Reverb/Echo vars in `main.blade.php` now read
      `config('broadcasting.connections.reverb.*')` instead of `env()`, so they
      survive `config:cache` in the production entrypoint; stale
      `.env.example-prod` refreshed (`BROADCAST_CONNECTION`/`QUEUE_CONNECTION`
      renamed, `REVERB_*` block added). Regression test:
      `ChatTest::testReverbChatConfigVarsRenderFromConfig`.
      **#1646:** `chat.js` `sendMessage` no longer re-posts on
      `NOT_AUTHORIZED` (endless loop); it now shows
      `t_ingame.layout.chat_not_authorized` and stops.
      **#1650:** live-message reply reference showed no author because
      `chat.js` read `h.refAuhtor` (typo) — now `h.refAuthor`, matching the
      `ChatMessageSent` broadcast payload. (The same typo lingers in
      `e7c7…js`, but only inside the dead `_ogame_chat_removed` block.)
      **#1651:** new `watchConnection()` hooks Echo's pusher-js connection
      state — on `disconnected`/`unavailable` it starts polling the open chat
      boxes every 5s (also used when Reverb isn't configured at all), and on
      `failed` it nudges the client to reconnect via `retryConnection()`
      (which previously was dead code re-running `initConnection()`, risking
      duplicate listeners). The `isMobile` gate that skipped Echo on mobile
      was removed — mobile uses the same layout and bundle, so it only broke
      realtime.

### Mechanics & correctness (verified present)

- [x] **#1624 / #1625 — teardown blocked by completed research.**
      `ObjectService::canDowngradeBuilding()` (`:967–1035`) blocks a
      downgrade whenever any dependent object — including *completed*
      research — meets the requirement level. Vanilla only blocks active
      dependencies.
      **Fixed 2026-11-18:** ported upstream PR #1625 (still unmerged
      upstream) semantically — removed the requirement loop from the
      tear-down gate entirely (vanilla: requirements only gate
      *starting* a build/research, never tearing one down). Added
      `GameObject::$canBeTornDown` (Terraformer/Lunar Base/Space Dock
      permanent → no button at all); Nanite Factory stays blocked while
      ships/defense are queued; a queued tear-down now counts as a
      construction (`objectInBuildingQueue` level param nullable,
      `isBuildingObject` no longer defaults to current+1), so research
      cannot be started while the lab is being dismantled; the button is
      disabled with a reason tooltip instead of hidden. Tests: 3
      `BuildQueueTest` feature tests + 5 `ObjectServiceTest` unit tests.
- [x] **#1537 — wreck field loaded by coordinates without owner scope.**
      `WreckFieldService::loadForCoordinates()` (`:98`) took whatever
      field row matched the coordinates; needs owner scoping.
      **Fixed 2026-11-18:** scoped by the service's player id and ordered
      like `getAllWreckFieldsForCurrentPlanet` (repairing → active →
      blocked → completed, oldest first), so the facilities UI's display
      check and the subsequent `startRepairs`/`burnWreckField` act on the
      same record; previously two players' wreck fields at one coordinate
      let one player start repairs on (or burn) another's field. The two
      unscoped siblings (`loadOrCreateForCoordinates`,
      `loadActiveOrBlockedForCoordinates`) have zero call sites and are
      left as-is. `WreckFieldTest`: five fixtures now pin
      `owner_player_id` to the current user (they previously relied on the
      factory's random-user owner plus the unscoped load), plus three new
      regression tests: cross-owner load isolation, foreign-only → false,
      and primary-status ordering incl. burned-never-loaded.
- [x] **#1203 — admin accounts are attackable.** No admin/role check in
      the fleet dispatch validation path.
      **Fixed 2026-11-18:** the fork already had `checkAdminProtection()`
      in AttackMission/EspionageMission, but it keyed on the username
      `'Legor'` (the lore planet) instead of the spatie `admin` role, so
      the real admin account was unprotected in any universe without a
      user literally named Legor; MissileMission had no check at all.
      The helper now checks `hasRole('admin')` on the target planet's
      owner (Legor is covered: the InitializeLegorAccount command
      assigns the admin role). Added the same check to
      MissileMission::isMissionPossible(), to GalaxyController's
      missile-attack overlay POST handler and its GET overlay (those
      create the missile's FleetMission row directly, bypassing
      GameMission::start() and thus isMissionPossible), and to the bot
      brain (WarPolicy::scanTargets target filter replaces the
      username skip with the role check, plus a guard in the bot's
      manual missile launch). ACS attack inherits the block (mission
      type 2 is only enabled when attack is possible and resolves to
      AttackMission). New `AdminProtectionTest`: check-target disables
      attack/espionage, attack/missile/espionage dispatches through
      send-fleet are rejected, galaxy missile overlay POST rejected with
      no mission row created, and non-admin targets stay attackable.
- [x] **#1288 — current planet selection shared across sessions.** It is
      user-record state (`PlayerService::setCurrentPlanetId()`), not
      session state, so a new login resumes on the last visited planet
      (hide-activity abuse + cross-device clobbering). Vanilla: per-session,
      home planet on fresh login.
      **Fixed 2026-11-18:** current-planet selection now lives in the HTTP
      session (`current_planet_id` key); `PlayerService::get/setCurrentPlanetId()`
      read/write it (writes guarded on `session()->driver()->isStarted()`,
      reads null-safe so console/queue contexts get the home-planet default).
      The `users.planet_current` column was dropped via a new migration
      (applied on the live DB). `CurrentPlanetSessionTest`: 4 tests pinning
      fresh-session → home planet, per-session isolation (flush+save
      simulation), and cross-process behaviour.
- [x] **#1516 — galaxy colonise ignores the colony-slot cap.**
      `PlayerService::canColonizePosition()` (`:894`) checks astrophysics
      level/position only and never consults `getMaxPlanetAmount()`; the
      mission itself fails, but the galaxy UI offers an impossible action.
      **Fixed 2026-11-18:** galaxy-UI scope only (per the upstream issue):
      new `PlayerService::hasFreeColonySlot()`; empty-slot colonise link and
      its tooltip plus the AJAX `system.canColonize` endpoint now respect
      `getMaxPlanetAmount()` (new tooltip text reuses vanilla arrival-failure
      wording, key `t_galaxy.mission.colonize.astro_limit`). The dispatch
      path stays lenient on purpose — arrival-failure semantics remain pinned
      by `FleetDispatchColoniseTest`. 2 `GalaxyTest` tests.
- [x] **#1188 — spy report never shows the player class.**
      `espionage_report.blade.php:13` (`<!-- TODO: implement player
      class -->`) and `espionage_report_full.blade.php:45` hardcode
      "Class: Unknown".
      **Fixed 2026-11-18:** `EspionageMission` now snapshots the target's
      `character_class` into the report's `player_info['player_class']` at
      creation ('0' = no class). Both templates resolve the class label at
      render time: snapshot → legacy fallback to the current owner's class
      (for pre-existing reports) → Unknown; a player with no class renders
      the existing `t_ingame.layout.class_none` string. No new lang strings.
      3 `MessagesTest` tests (snapshot capture, legacy fallback via the
      factory-resolved service instance, no-class rendering).

### Battle engine / reports / UI (verified present)

- [x] **#1558 — Rust FFI memory leak.** **Fixed 2026-11-22** by
      cherry-picking only the memory-fix hunks of upstream PR #1558
      (its v2 engine rewrite stays out of scope): a
      `free_battle_result` export in `rust/battle_engine_ffi/src/lib.rs`
      (`CString::from_raw` drop) + the cdef entry and call right after
      the `FFI::string()` copy in `RustBattleEngine.php`. Before the fix,
      `fight_battle_rounds` returned `CString::into_raw()` with no free
      counterpart, so every battle leaked its output JSON for the
      lifetime of the PHP process — measured ~13-32 kB RSS per battle,
      and the exposure was unbounded (default engine is rust; queue
      worker runs without `--max-memory`, php-fpm workers never
      recycle). Steady-state probe after the fix (400 battles): RSS
      grows ~1.1 MB during allocator warm-up then stays perfectly flat
      (+1140 kB at battle 100, 200, 300 and 400), while the no-free path
      kept growing linearly ~12.6 kB/battle. Kept upstream's exact API
      so the fork hunk converges when PR #1558 lands. The .so is built
      from source at container start (docker/entrypoint.sh runs
      rust/compile.sh), so deploys pick this up automatically; the .so
      is not git-tracked. The unconditional per-round
      `update_peak_memory()` metrics polling (PHP never reads it;
      measured negligible) remains as upstream v1 code for now.
- [x] **#1561 — battle report templates carry stale hardcoded `data-raw-*`
      mock metadata** (`battle_report_full.blade.php:74–76`: fixed
      timestamp, fake hashcode).
      **Fixed 2026-11-18:** audited both templates — the entire
      `<div class="rawMessageData">` blocks were unused 2024 client-dump
      mocks (hidden via `.rawMessageData{display:none}`, zero JS
      consumers). Removed the divs from `battle_report.blade.php` and
      `battle_report_full.blade.php`, dropped the now-dead CSS rule, and
      rebuilt assets. Visible report text unchanged; `testBattleReport`
      now asserts no `data-raw-` metadata in the full report or the
      message list preview.
- [x] **#1216 — fleet event tooltip hardcodes "Own fleet"** for every
      row including hostile ones (`eventrow.blade.php`, both row variants).
      **Fixed 2026-11-18:** new `FleetEventRowViewModel::getOwnershipLabel()`
      maps the row's `friendly_status` to the vanilla labels ("Own fleet" /
      "Enemy fleet" / "Friendly fleet") and both `eventrow.blade.php` tooltips
      use it; the synthetic return/wait-end rows inherit the parent's status;
      `determineFriendly()` now classifies incoming Colonisation (type 7) as
      hostile too (types 1/2/6/9/10 already were). Tests:
      `FleetDispatchEventLabelsTest` (sender sees "Own fleet", victim sees
      "Enemy fleet").
- [x] **#1514/#1541 — Recycle mission is not auto-selected for the
      expedition debris field at position 16.** Once #1497 (fork commit
      `6ed418f7`, upstream commit 2026-07-21) blocked expedition missions
      on debris fields, Recycle became the only available mission for
      pos-16 expedition debris, yet Fleet Dispatch II still defaults to no
      mission selected. **Fixed 2026-11-18** (bug verified present: the
      server's `checkTarget` `orders` map enables only mission 8 for a
      pos-16 debris target, and `refreshMissions` in the bundle only
      auto-selects Expedition). Ported upstream PR #1541 verbatim:
      `refreshMissions` now also selects the Recycle mission when it is
      the only available one (`isOnlyMissionAvailable` + no currently
      valid mission), mirroring the Expedition branch and leaving
      multi-mission targets untouched. JS-only change in
      `resources/js/ingame/e7c74974620fa35b197315ebdbb8c2.js`; assets
      rebuilt (`node --check` clean, `npm run build` → hashed
      `ingame-5fd92af6.js` + manifest).
- [x] **#1542/#1539 — Facilities menu shortcut icon does not reach the
      Space Dock.** On planets the little icon next to "Facilities" in the
      top menu was a dead `<div>` (only moons with a Jump Gate got a live
      shortcut). Upstream #1539 is still open and PR #1542 unmerged.
      **Fixed 2026-11-18** (audit confirmed the bug present, while the fork
      already carried the receiving half: `facilities/index.blade.php`
      auto-clicks the Space Dock card on `?openSpaceDock=1`): ported PR
      #1542 verbatim — `@elseif ($currentPlanet->isPlanet())` in
      `main.blade.php` wraps the icon in a link to
      `/facilities?openSpaceDock=1` titled with
      `t_resources.space_dock.title`; Jump Gate shortcut on moons and the
      inert icon on moonless-without-gate remain unchanged. Ported the PR's
      regression test as `FacilitiesMenuShortcutTest` (overview must render
      the Space Dock shortcut href), based on the fork's
      `IsolatedAccountTestCase` instead of upstream's `AccountTestCase`.
- [x] **#1004 — class selection screen clips into the fleet event widget.**
      The class-selection page tags `<body id="characterclassselection">`,
      and its CSS rule `#characterclassselection p { padding: 10px }`
      leaked into the collapsed fleet-event widget's two `p.event_list`
      paragraphs, inflating the widget content to 77px inside its
      deliberately 38px `#messages_collapsed` box; the "Next: …" row
      overflowed behind the page's 250px header banner. Reproduced
      headlessly (Chromium+Playwright against the live app, with a real
      active expedition fleet): widget text spanned y=136–153 and was
      clipped by the banner top at y=143. **Fixed 2026-11-18:** added
      `padding: 0` to `#messages_collapsed .event_list` in
      `469500b3…css` so the shared widget is immune to page-scoped `p`
      rules (this also immunises it against the identical
      `#allianceclassselection p` leak). Upstream has the same rule and
      no fix PR exists. Assets rebuilt (`ingame-CwR1lBWK.css`); live
      headless re-check: content fits (scrollHeight 38) and the "Next"
      row renders fully inside the box at y=116–133.

- [x] **#296 — full battle report loot/debris tooltips show nothing.**
      Hovering a loot or debris amount in the full combat report showed
      no tooltip at all: the 2024-scraped template carries the amounts
      in `data-tooltip-title`, but this UI's legacy Tipped tooltip
      engine (`tooltips.js`) only reads the `title` attribute and skips
      elements without one — the correct amount was already rendered,
      just never displayed. The espionage report already uses `title=`
      for its resource amounts, making the battle report the outlier.
      Upstream #296 is still open (maintainer TODO: audit all tooltip
      occurrences in messages). **Fixed 2026-11-18:** converted the 19
      `data-tooltip-title` attributes holding correct dynamic amounts in
      `battle_report_full.blade.php` to `title=` (the loot
      metal/crystal/deuterium rows plus the debris total and
      metal/crystal/deuterium breakdown rows in the total,
      attacker-collected, defender-collected and remaining sections);
      visible content unchanged. Chrome tooltips (buttons, planet icon,
      retreat info), the commented-out food/population rows and the
      stale hardcoded API-key hashcode tooltip deliberately left
      untouched. `testBattleReport` now asserts `title="1,000"` and
      `title="500"` render and that no `res_value` span carries
      `data-tooltip-title` anymore; live Chromium+Playwright check
      against a real report message showed a `tpd-skin-cloud` tooltip
      with "70,000" when hovering "70K".

- [x] **#1510/#668 — incoming fleet details not gated by espionage
      level.** The fleet event list and the fleet movement page revealed
      a foreign attacker's full fleet composition and cargo to the
      target at any espionage technology, and the sensor phalanx overlay
      shipped a per-ship breakdown (`ships` map + "Fleet details"
      tooltip) for every fleet in range. Vanilla gates foreign fleet
      intel on Espionage Technology: 0-1 shows only the attack
      notification, 2-3 the total ship count, 4-7 the ship types without
      counts and 8+ the exact per-type counts; cargo is never revealed
      for foreign fleets while own and alliance ("gold") fleets stay
      fully visible. Upstream #668 and its duplicate #1510 are still
      open; #1510 is a Cursor-authored report whose author admits vanilla
      errors in the linked stalled PR, so it was treated as reference
      only. **Fixed 2026-11-18:** added `FleetIntelLevel` enum,
      `FleetIntel` value object and `IncomingFleetIntelService` (tier
      from `getEffectiveEspionageLevel()`; the own/alliance check reads
      the fleet owner's alliance straight from the database to dodge
      stale `PlayerServiceFactory` cache state), wired into
      `FleetEventsController` (main rows, hold/return synthetic rows,
      foreign ACS member rows, union summary — a union is gated by its
      initiator and foreign unions get the merged ship-type table the
      allowed tier reveals) and `FleetController::movement`; blades
      (`eventrow`, `eventrow-union`, `movement-row`) render through new
      `sees*()` view-model helpers; `PhalanxService` now sends totals
      only and the phalanx template dropped its composition tooltip
      (vanilla phalanx never shows fleet composition). New
      `IncomingFleetEspionageIntelTest` (8 tests) covers all four tiers,
      own-fleet visibility, the alliance rule and both pages;
      `PhalanxTest::testSuccessfulScanWithIncomingFleet` now asserts the
      scan shows no composition. Live check with three throwaway users
      at 1:26:4: the defender's event list showed nothing (spy 0), the
      union total 17 only (spy 2), merged ship types without counts
      (spy 4) and exact per-type counts (spy 8) — never "Shipment" —
      and a real ACS union (two allied attackers, one defender)
      exercised the union summary/member gates including per-member
      counts; the movement page matched; the union initiator still saw
      the full member-breakdown tooltip. Audit users removed afterwards.

---

## Game engine gaps — closed portions

### 2. ACS (multi-attacker) battle polish

ACS fleet unions exist (`AcsDefendMission`, union routes) but battle reports
are incomplete:

- [x] Send battle report to all ACS Attack participants — shipped (2026-11-17;
      every union member that dispatched a fleet now receives the same combat
      report, and a first-round wipe sends exactly one lost-contact message per
      participant). `AttackMission.php:447` fixed, `BattleReport.php:145` was
      the message fan-out path.
- [x] Show individual participating fleets/defenders in reports
      (`AttackMission.php:717` data layer — per-fleet data was available in
      `$battleResult->attackerFleetResults` / `defenderFleetResults` but unused;
      battle reports now store a per-fleet breakdown (owning player, origin
      coordinates snapshotted at report creation, unit composition and losses)
      and the report view lists each fleet separately under the aggregated
      totals whenever a side has more than one fleet, matching the original
      game's ACS combat reports)
- [x] Reaper debris share for multi-attacker battles — shipped (2026-11-17;
      collected debris pool is split between union fleets by surviving Reaper
      cargo capacity, credited to each fleet's return mission, one harvest
      message per harvesting player; previously the pool vanished in ACS
      battles). `AttackMission.php:250` fixed.
- [x] Include ACS Defend fleets in espionage reports
      (`EspionageMission.php:503`) and in counter-espionage chance
      (`EspionageMission.php:118`) — shipped (2026-11-17; verified against the
      original game: the ACS wiki states "when a planet with an ACS defence is
      being probed, the number of ACS ships will be added to the planet's
      original fleet", so docked ACS Defend fleet ships now raise the
      counter-espionage chance and appear merged into the spy report's fleet
      section; snapshot taken before any counter-espionage battle).

### 3. Expedition battle debris

- [x] Collect debris fields from expedition combat battles
      (`BattleReport.php:246`) — shipped (2026-11-17; verified against the
      original game: deep space (position 16) debris fields created by
      expedition battles can only be harvested by Pathfinders, so battle
      reports of expedition battles now hint at the required Pathfinder count
      instead of Recyclers; the pos-16 debris field creation itself already
      existed)

### 4. Robustness / correctness debt (~72 TODOs, notable ones)

- [x] DB transaction wrappers in `PlayerService` (`:685`, `:1816` area
      `PlanetService`) and related queue-service paths — shipped (2026-11-17;
      the two `@TODO: add DB transaction wrapper` markers were in
      `PlayerService::updateResearchQueue()` and
      `PlanetService::updateUnitQueue()`, now both wrapped in
      `DB::transaction()` so queue completion, level/unit awarding and next-item
      scheduling commit atomically; the `spaceshelf:test:race-condition-unitqueue`
      command fails identically on unmodified HEAD, so its remaining race is
      unrelated to this change)
- [x] Espionage: validate probe slot 16 edge case (`EspionageMission.php:494`)
      — shipped (2026-11-17; verified the report builder is unreachable for deep
      space: `isMissionPossible()` rejects non-planet/moon targets and missing
      target planets and `processArrival()` requires a target planet ID, so a
      target player is always present; documented in code and covered by the new
      `testFleetCheckToPosition16Error` asserting probes to slot 16 are rejected
      as both planet and debris-field targets, matching vanilla's lack of a spy
      option on debris fields)
- [x] Bulk-delete mission rows to avoid per-mission bottleneck
      (`PlayerService.php:914`) — shipped (2026-11-17; `PlayerService::delete()`
      now collects the involved mission IDs once per planet and issues two bulk
      `DELETE`s — children via `parent_id` first, then the involved rows —
      matching the row-by-row behavior for the realistic two-level
      outbound/return chains; covered by the new `PlayerServiceDeleteTest`)
- [x] Unit/feature tests for battle report edge cases (deleted planets,
      attacker/defender research levels) and fractional-resource updates
      (`BattleReport.php:119/335`, `PlanetService.php:1395/1400`) — shipped
      (2026-11-17; new tests: `testBattleReportRendersAfterTargetPlanetDeletion`
      (report falls back to stored coordinates after the production
      `permanentlyDeletePlanet()` purge),
      `testBattleReportShowsAttackerAndDefenderResearchLevels` (both sides'
      snapshotted tech render as ×10 percent),
      `testDispatchFleetResourcesArriveAtDestination` (transport cargo lands on
      the destination), `testUpdateResourcesAccumulatesFractionalProduction`
      (30 updates × 30s at 30/h still yields 30) and
      `testBulkResourceUpdateIsCappedAtStorageLimit` (2 days' production stops
      at the storage cap); the stale TODO comments in
      `BattleReport.php`/`PlanetService.php` are replaced accordingly)

---

## Bot AI roadmap (docs/BOT-AI-PLAN.md) — phases 0–6 shipped

Phases 0–6 are all shipped: heartbeat, economy brain, colonisation,
random planet names, Collector/General/Discoverer behavior classes wired to the
in-game character class, fleet growth, war & spy AI, expeditions with
Pathfinder class ships, officer hiring, and the admin Bots page plus the
`spaceshelf:bot:report` tuning harness.

- [x] **Phase 2 — Fleet & growth**: shipped — inter-planet transports move a
      resource from storage-saturated planets with no own demand to planets
      whose unfinished queue backlog outruns their stock+production (cargo is
      capped by harbor `large_cargo`, transporters are built on demand; see
      `bots.transport` + `UtilityBrain::transportResources()`); recyclers
      harvest the debris fields at the bot's own planets and are built when
      debris exists with none in stock (`bots.recycle` +
      `UtilityBrain::recycleDebris()`); crawlers grow toward the engine's
      usable bonus cap of 8 per total mine level, gated to the Collector
      character class (`bots.harvest` + `UtilityBrain::crawlerCap()`).
- [x] **Phase 3 — War & spy AI**: shipped — `WarPolicy` runs after the
      recycle step: fleet saving (incoming attack fleet that outsamples our
      fleet + defense above the configured win ratio is evacuated to another
      own, unthreatened planet, or to an astrophysics-gated deep-space
      expedition fallback), an espionage scouting loop (probe stock of 3
      kept on the home planet, neighbours re-scanned when intel is older
      than 12h), and personality-scaled loot raids (aggression gates the
      raid roll; PhpBattleEngine pre-simulation averaged over 3 samples
      sizes the smallest fleet fraction that wins with 70% probability;
      large cargo rides along for the loot; unaffordable fuel skips the
      raid). All war "memory" derives from our own fleet missions (12h
      per-coordinate attack cooldown, 30%-loss avoid list reconstructed
      from return missions via `parent_id`) plus delivered espionage
      reports. Protected humans (top 10 on highscore with a ≥100k score
      floor so small worlds stay raidable), vacationers and out-of-score-
      band players ([0.2, 2.5]× ours; ≤50000 while we are unranked) are
      never scouted or raided; bots are always fair game. See
      `config/bots.php` `bots.war` + `app/Bots/Brain/WarPolicy.php`
      (tests: `tests/Feature/Bots/BotWarAITest.php`).
- [x] **Phase 4 – Expeditions**: shipped — `ExpeditionPolicy` runs after the
      war step: personality-gated expedition dispatch (per-profile per-visit
      odds: discoverer 1.0 / general 0.7 / collector 0.4; astrophysics ≥1
      gates it exactly like a human fleet and fixes the hold time; the fleet
      is 15% of the harbour's strike stock launched from the planet that can
      pay the trip (incl. hold-time burn) and keep a 1000 D war-fuel reserve;
      the engine's own slot cap throttles it — Discoverers' +2 class slots
      keep them sailing — and a 4h redispatch cooldown paces the gap after a
      return, read back from our own finished expedition return missions),
      plus Pathfinder salvage of expedition battle debris at position 16
      (stock-gated, ≥10k metal+crystal, fleet sized to the field; recyclers
      cannot touch deep-space debris). Expedition rewards — including Dark
      Matter — are the bots' recurring income stream for Phase 5 officer
      upkeep. See `config/bots.php` `bots.expedition` +
      `app/Bots/Brain/ExpeditionPolicy.php`
      (tests: `tests/Feature/Bots/BotExpeditionTest.php`).
- [x] **Class ships**: shipped — Generals build a small Reaper pack
      (`bots.classships.reaper_stock_target`, home planet) and Discoverers a
      Pathfinder pack (`pathfinder_stock_target`); the expedition policy rides
      exactly one Pathfinder when stock exceeds `bots.expedition.pathfinder_reserve`
      (`ExpeditionPolicy::expeditionFleet()`). The Pathfinder expedition Dark
      Matter bonus is enabled in `ExpeditionMission` (verified against the
      original game: a Pathfinder doubles positive expedition finds;
      `FleetDispatchExpeditionTest` covers both DM bands). (Crawlers for the
      Collector mine bonus shipped with Phase 2.)
- [x] **Phase 5 — Officer hiring**: shipped — each profile keeps its key
      officer hired (collector→Geologist, general→Admiral,
      discoverer→Technocrat, renew ≤2 days left, DM reserve floor 1000; see
      `config/bots.php` `officers` + `UtilityBrain::hireOfficer()`). Throttled
      by DM income: bots currently only have the 8000 signup bonus, so
      sustainable upkeep needs Phase 4 expedition rewards.
- [x] **Phase 6 — Scale & tuning**: shipped — admin "Bots" page
      (`/admin/bots`: pause/resume, profile switch that re-jitters the
      personality and syncs the character class — class sync rides the
      engine's cost/active-fleet rules and flashes an error when it cannot
      apply; per-bot highscore opt-out via `bots.hide_from_highscore`,
      filtered in `HighscoreService` with the hidden count in the cache key),
      and `spaceshelf:bot:report` as the tuning harness: live per-profile
      score, mission-mix and Dark Matter income instead of a separate
      simulator. Profile→class map now lives in `PersonalityFactory::CLASS_MAP`.
