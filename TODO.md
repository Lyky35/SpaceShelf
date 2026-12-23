# SpaceShelf — TODO

Feature-gap inventory as of 2026-11-17 (after bot phases 0–4, random planet
names, the Collector/General/Discoverer class rework, the removal of the
Legor account, shop-tab removal and the full officer system including its
UI).
Verified against the codebase; file references included. Also includes an
audit of the open upstream OGameX issues (2026-11-17) — see *Inherited
upstream bugs* below.

A portion moves to **COMPLETED.md** once every sub-point, phase and step in it
has shipped. Entries below are kept verbatim from the original audit notes.

## Game engine gaps

### 1. Officer system — implemented (2026-11-17), remaining sub-items

Shipped: `Officer` enum (weekly prices per classic OGame: Commander/Technocrat
10000, Admiral/Engineer 5000, Geologist 12500 DM), `OfficerService` (hire with
Dark Matter, expiry stacking), 5 `*_expires_at` columns on `users`,
`premium.officer.hire` route, hire forms + status on the premium page and
real `PlayerService::has*()` switches. Bonuses active: Engineer +10% energy,
Geologist +10% mines, Commanding Staff +2% mines/+2% energy/+1 fleet slot/
+1 espionage, Admiral +2 fleet slots, +1 expedition slot and tactical retreat
ratio 3, Technocrat -25% research time and +2 espionage levels (effective
level used in espionage missions, galaxy view and research page `(+N)` badge).

UI: two-line hire button (label + per-week cost) positioned inside each
officer card; top-bar officer icons show the colored sprite frame (`#officers
a.<officer>.on`) when hired and link to the premium page; the icon strip gets
the vanilla framed border when one / all officers are hired.

Remaining officer bonus items from the recruitment tooltips:

- [ ] Admiral: Combat simulation save slots +20 (no combat save feature exists)
- [x] Engineer: Halve losses to defenses — shipped (2026-11-17; defense repair
      is a shared post-battle pass in `BattleEngine::simulateBattle()`, not in
      the per-engine round code, so one boost covers both engines and the Rust
      binary was untouched. The defending planet owner's engineer halves the
      losses surviving the base repair rate, lifting the 70% default to the
      vanilla 85% and a 0% rate to 50%.)
- [ ] Commander: Interface perks (+40 favorites, shortcuts, transport scanner,
      advertisement-free) — no corresponding server-side features

### 2. Directives (quest system) — engine + Directives I–VI live (upstream #843)

**Status: P1 + P2 implemented (2026-11-19); P0 content now covers Directives
I–VI (2026-11-20; IV added 2026-11-23; V + VI added 2026-12-23). The quest
engine and the full overlay UI are live;
Directive I missions ship screenshot-verified text, Directive II mission
titles and chapter bonus are verified, Directive III is best-effort with its
titles reusing the exact in-game research names, Directive IV is a
best-effort defense-structures chapter (fork stand-in for the confirmed
vanilla chapter "Deep Space"), Directive V is a best-effort fleet chapter
(10/100/1000 of every shipyard ship) and Directive VI is a best-effort
defense chapter (10/100/1000 of every defense structure, repurposing
vanilla's "Alien Life" slot); chapter VII stays
pending a vanilla dump. Full spec and phase table in
`docs/DIRECTIVES-PLAN.md`.**

Implemented:

- `config/directives.php` catalog: **Directive I – A Sound Economy**
  ("Welcome Cadet!" → "Open the mission overview" → 500 DM, Nova dialogue
  verbatim) and **Directive II – The First Ship** (10 mission titles +
  chapter bonus 1,500/750/250 + 2,000 DM verified). Directive II per-mission
  rewards are best-effort, marked `// best-effort, not documented upstream`
  in the config. Vanilla Directive VI – Alien Life stays skipped (lifeforms
  unimplemented, #228) and its slot is repurposed by the fork for a defense
  chapter; new chapters drop into the config as tabs.
  Directive I gained 9 best-effort resource-collection missions (one per
  mine/storage/solar/fusion/satellite build), themed on "A Sound Economy"
  (2026-11-20); **Directive III – The Pursuit of Knowledge** adds 14
  best-effort `research_level` missions (one per remaining tech at level 1;
  titles are the exact in-game research names, skipping energy technology
  and combustion drive which Directive II already covers) (2026-11-20);
  **Directive IV – A Planet Defended** adds 9 best-effort `building_level`
  missions (one per defense structure at level 1, in defense-screen order;
  titles are the exact in-game defense structure names) as the fork's
  defense-themed stand-in for the confirmed vanilla chapter "Deep Space"
  (2026-11-23); Directive IV gained the missing Interplanetary Missiles
  mission on 2026-12-23 (all 10 defense structures now covered, matching the
  defense screen).
  **Directive V – A Strong Fleet** adds 51 best-effort `unit_count`
  missions (10/100/1000 held of every one of the 17 shipyard ships, in
  screen order; titles are "Build N <name>" with the exact in-game ship
  names) and **Directive VI – A World Fortified** adds 30 best-effort
  `unit_count` missions (10/100/1000 held of every one of the 10 defense
  structures, in screen order), repurposing vanilla's Alien Life slot for
  defense — a fork divergence; the `unit_count` condition now sums ship AND
  defense units to support it (2026-12-23).
- `directive_progress` + `directive_activity_markers` migrations,
  `DirectiveProgressStatus` enum, `DirectiveService` condition engine
  (`activity` / `alliance` / `building_level` / `research_level` /
  `unit_count`), lazy evaluation throttled to 60 s/player in the
  `GlobalGame` middleware, atomic claims (conditional update inside a
  transaction; resources/units to the **active** planet at claim time, Dark
  Matter credited to the account via a `DIRECTIVES` transaction type), and
  "Claim All" chapter bonus rows (`mission_id=''`) that unlock once every
  mission of a chapter is claimed.
- UI: `#ipioverviewlayer` overlay (chapter tabs, accordion mission rows,
  reward sprites, Claim All strip) built on the vendored vanilla CSS,
  opened through the vanilla `a.overlay` framework — the dead `#TODO_`
  href is gone; `resources/js/ingame/directives.js` drives tabs/accordions/
  claims via event delegation. Left panel now shows the claimable-count
  badge (`.ipiHintCollect`) and the current mission.
- Activity hooks: overlay open (`directives_opened`), planet rename
  (`PlanetAbandonController::rename`), buddy request
  (`BuddyService::sendRequest`).
- Tests: `tests/Feature/DirectivesTest.php` (16 tests).

Remaining:

- [ ] P0 follow-up: the vanilla text of chapters V, VI and VII (the fork's
      V/VI are best-effort stand-ins and vanilla VI is the "Alien Life"
      chapter repurposed here for defense), plus the Directive I chapter
      bonus, Directive II per-mission sub-steps/rewards, and the
      un-verified "Collect"/claim-feedback strings — needs a live vanilla
      `ipioverview` dump; the engine is content-agnostic, so it is config
      + translation work only.
- [ ] P3 (optional): newbie `data-ipi-hint` highlights — depends on the
      #978 registration decision.

## Universe chat (post-D-10, shipped 2026-12-04)

Fork-original, best-effort (NOT documented upstream): a small public
"Universe chat" panel at the bottom of the overview page's middle column
where every player can talk, and system announcements surface:

- War declarations (hook in `DiplomacyService::declareWar`, after the save;
  already-at-war early-return prevents re-announcement spam)
- Moon creation (hook in `AttackMission`'s moon-creation branch)
- Expedition "Best Picture Of The Universe" (hook in `ExpeditionMission`
  when `ExpeditionFailed` variation 9 is rolled — photo entry). Since the
  2026-12-22 rebalance the photo outcome is rarer (nothing weight
  22.004 → 16.503, items 4.857 → 10.358) and each photo records an entry
  in `expedition_best_picture_entries`; the daily
  `spaceshelf:scheduler:award-best-picture-winner` draw (00:05) consumes
  one undrawn entry, grants a random catalog item ('contest' movement,
  `ExpeditionGainItem` variation 4) and announces the winner in chat.

Implementation: reuses the upstream `chat_messages` table via migration
`2026_12_04_000001` (`channel` = 'public' rows, `sender_name` for system
announcements, `sender_id` now nullable; DM/alliance rows keep channel NULL
and existing queries are untouched — public rows never leak into DM
conversation lists or unread counts). Announcements post under the
"Chatterbox 3000" display name. Send endpoint `POST /chat/public/send`
(reuses the `chatsend` throttle, 200-char cap, 3s per-player min interval
via `ChatService::canSendPublicMessage`); history `GET /chat/public/history`;
overview widget polls every 20s with inline vanilla JS (no npm build).
The panel spans the full middle-column width and sits directly under the
events box (above the planet header/production boxes), as a fixed-height

scrollable window (250px) showing messages up to 3 days old, each with a
timestamp (HH:MM for today, dd.MM HH:MM for older; JS mirrors it).

No broadcast event for public rows (empty channels = safe no-op; upstream
`ChatMessageSent::broadcastWith` would crash on null sender).
12 tests in `tests/Feature/PublicChatTest.php`; full suite 1457 passed +
42 notices.
 Not yet done: bot participation in chat (bots read-only),
BBCode, per-channel tabs, DM/alliance links from the panel.

## Test / CI quirks

### 1. The "42 notices" in parallel test runs — diagnosed (2026-11-20), fix pending

`pest --parallel` (and the CI `--shard=X/3 --parallel` jobs) print a yellow
run of `!` marks and `Tests: 42 notices` even though everything passes.
Diagnosed 2026-11-20; deliberately left unfixed, documented here so nobody
re-investigates.

- **Not a PHP notice, not a race, not a code bug.** They are PHPUnit 13
  "PHPUnit Notice" events: *"No expectations were configured for the mock
  object for `…`. Consider refactoring your test code to use a test stub
  instead. The `#[AllowMockObjectsWithoutExpectations]` attribute can be
  used to opt out of this check."* — raised by `MockObjectRegistry` when a
  `createMock()` double is built as a pure placeholder (no `expects()`,
  no stubbed methods, none ever called).
- **All 42 come from two files** (deterministic, sums exactly):
  - `tests/Unit/CharacterClassServiceTest.php` — 34 tests, `DarkMatterService`
    + `SettingsService` mocked in `setUp()`, never configured → 34 notices
    (CI shard 2).
  - `tests/Unit/JumpGateCooldownTest.php` — 8 tests, one placeholder
    `SettingsService` mock (line 169) → 8 notices (CI shard 3).
- **Why only parallel:** serial Pest treats PHPUnit-Notice events as
  informational (a serial `./vendor/bin/pest` run of the whole suite reports
  1355 passed, zero notices). The parallel `WrapperRunner` aggregates
  `testTriggeredPhpunitNoticeEvents()` from worker streams and
  `StateGenerator.php:118/142` maps them onto `TestResult::NOTICE`, which
  produces the `!` marks and the summary line. Reporting-path asymmetry only;
  exit code stays 0 and CI stays green.
- **Fix options when desired** (pick one, ~1 line each file):
  1. Add `#[AllowMockObjectsWithoutExpectations]` to the two test classes
     (PHPUnit's own opt-out — recommended).
  2. Replace `createMock()` with `createStub()` for the placeholder mocks.
  3. Leave as-is (cost: confusing "N notices" line in every CI log).
- **Re-counting / attribution recipe** if the number ever changes: bisect by
  test class — `pest tests/Unit --parallel --filter "Tests.Unit.[A-E]"`, etc.
  (paratest takes a single path, so split with `--filter` regexes, not
  multiple file args), then per file
  `pest tests/Unit/SomeTest.php --parallel --display-notices` to see the
  message text.

## Inherited upstream bugs — open OGameX issues verified present (2026-11-17)

Audit of all 113 open issues on the upstream repository (`lanedirt/OGameX`).
The fork has merged upstream up to tip `a3d5822d` (2026-11-16), so an open
upstream bug lives in this tree unless the fork's own diff already touches
the affected code. Every entry below was checked against the current tree
(upstream issue numbers are cited for cross-reference).

### Fleet mission crash chain (#1639 / #1640 / #1641 / #1341)

Most operationally dangerous cluster: one broken fleet mission can lock an
account out of every in-game page.

- [x] **#1641 — one failing fleet mission → 500 on every page.**
      `GlobalGame.php:61` calls `PlayerService::updateFleetMissions()` on
      every in-game request; `PlayerService.php:729–776` processed all
      arrived missions in a single `DB::transaction` and rethrew any
      per-mission exception, so the broken mission replayed on every page
      load (admins impersonating the victim were locked out too). Related:
      `getArrivedMissionsByPlanetIds()` (`FleetMissionService.php:411`) had
      no `orderBy`, so arrival order wasn't guaranteed even today.
      **Fixed 2026-11-17 (containment):** each mission now processes inside
      a savepoint (nested transaction), so one failure rolls back only that
      mission and never reaches the request; a mission that fails 3 times
      is quarantined (`update_failures` column, logged, marked processed) so
      it stops being retried forever; arrivals are now ordered by
      `time_arrival, id`. Root causes (#1639/#1640) remain below.
- [x] **#1639 — fleet arriving at an abandoned moon fights a battle and
      crashes the attacker.** `markAsDestroyed()` (`PlanetService.php:233`,
      fork-modified) blocks abandoning only while the **owner's own** fleets
      are outbound; incoming foreign fleets were not handled:
      `checkDestroyedTarget()` (`GameMission.php:487`) runs at dispatch
      only, `GameMission::process()` had no destroyed-target check, and the
      battle at the destroyed moon reached `calculateWreckField()`
      (`BattleEngine.php:727`) which calls `->planet()` unconditionally →
      throws → chains into #1641.
      **Fixed 2026-11-17:** `GameMission::process()` now validates the
      destination at arrival (`handleDestroyedTargetArrival`): return
      fleets are rerouted to the parent planet (same rebind the daily
      purge already does), every other fleet does nothing at the dead
      moon and returns home intact, and no battle is ever fought there.
      Destroyed planets stay attackable by design.
- [x] **#1640 — `planet()`/`hasPlanet()` miss a destroyed parent planet.**
      Both resolved through the player's planet list
      (`PlanetService.php:1640–1677`), which filters `destroyed = 0`
      (`PlanetListService.php:44`), while `moon()`/`getParentPlanet()`
      resolve via the factory and do find destroyed bodies. This was the
      crash site for #1639 (`No planet found for this moon.`).
      **Fixed 2026-11-17:** `planet()`/`hasPlanet()` now resolve through
      `getParentPlanet()` (coordinate factory, destroyed bodies included),
      consistent with `moon()`.
- [ ] **#1341 — destroyed moons break messages.** Upstream fix PR #1494
      (`FleetMissionPlanetFormatter` + mission redirection + battle-report
      origin snapshots) is still unmerged and absent from this tree;
      messages and combat reports for bodies purged mid-flight render
      broken `[planet][/planet]` placeholders.
      **Partial fix 2026-11-17 (crash):** espionage reports whose reported
      player's account was deleted (`planet_user_id` FK is `ON DELETE
      SET NULL`) no longer 500 the messages page —
      `EspionageReport::getEspionageReportParams()` now resolves the
      display name via the current planet owner, the stored user id, the
      report's own `player_info` name snapshot, then `__('Unknown')`,
      mirroring the `BattleReport` convention. Placeholder rendering for
      purged bodies remains upstream #1494 work.

### Presumed present (identical upstream code; not individually verified)

None remaining — every entry has been audited; the last one (#1538) moved
to the audit exclusions below on 2026-11-19.

### Audit exclusions (verified NOT present — don't re-investigate)

- **#307** (large shipyard orders build fewer units than requested) —
  upstream still open, but root cause (planet row saved with data read
  before the update lock was acquired; lost-update race wiped granted
  units) was fixed upstream by PR #321, which this fork carries:
  `PlanetService::update()` takes `lockForUpdate()` on the planet row and
  `reloadPlanet()`s before processing, all inside one transaction. The
  award math itself cannot lose units (full remainder is granted once
  `now >= time_end`, and float→int truncation of `time_progress` only
  ever awards early). Upstream's #321 regression tests are present and
  green on HEAD: `UnitQueueTest::testUnitQueueLargeAmountLowShipyardLevel`
  (1000 units) and `testUnitQueueLargeAmountHighShipyardLevel` (10000
  units). Upstream keeps #307 open only for the full architectural race
  rewrite (#322); out of scope.
- **#1350** (quick mining yields half of expedition debris) — quick mining
  is not implemented in this fork; deep-space pos-16 debris is Pathfinder
  harvested (fork feature, covered by `PathfinderExpeditionDebrisHarvestTest`).
- **#1670** (plasma bonus missing from hourly production) — the plasma row
  is computed in `GameObjectProduction::calculate()` (`:124`), summed into
  the total (`:558`) and included in the resource page breakdown
  (`ResourcesController.php:131`); the upstream report is self-uncertain
  and no code-level gap was found.
- **#1613** (docker startup errors) — reporter-environment specific; our
  stack runs.
- **#1168** (galaxy mini-fleet dispatch green text lists ship names instead
  of the vanilla `Fleet dispatch [g:s:p] (n) Ok`) — the upstream issue is
  still open but was already fixed upstream, and the fork carries the fix:
  upstream commits `00c9fa24` (2026-03-08) and `39e15a4c` (2026-03-18)
  replaced the old ship-name messages ("Send recycler to:", "Send pathfinder
  to:", "Send espionage probe to:") with
  `__('t_ingame.fleet.fleet_dispatch')` = "Fleet dispatch" in all three
  mini-dispatch cases. The JS bundle is byte-identical to upstream HEAD: the
  only live call sites are `sendShips` (debris recycler icons, expedition
  pos-16 debris Pathfinder send, spy-probe icons; `sendShipsWithPopup` is
  dead code with zero callers) → `displayMiniFleetMessage` appends
  `' [g:s:p]'`, and `addToTable` appends `' (shipsSent) Ok'`
  (`LocalizationStrings.ok` = "Ok") to the green `#fleetstatusrow` at the
  bottom of the galaxy — rendering exactly the vanilla string. No fork
  change needed.
- **#1513** (dev shortcut for expedition debris field reports success but
  creates nothing) — still open upstream, but the symptom does not
  reproduce here. `DeveloperShortcutsController::createDebris()` (blame:
  unchanged since 2024-11, predating the 2026-07-21 report; fork code
  byte-identical to upstream HEAD) runs
  `loadOrCreateForCoordinates` → `appendResources` → `save()`, and an
  empirical tinker run of that exact flow persisted a full-resources
  debris_fields row at 1:1:16. The display half is present since 2025-12:
  `GalaxyController::createExpeditionDebrisRow()` renders the pos-16 row
  whenever `getResources()->any()`, gated behind `hasExpeditionDebrisFieldsVisible`
  (Discoverer class only, by design — a non-Discoverer tester creating
  pos-16 debris would see success but no row, which likely explains the
  original misdiagnosis). Upstream's maintainer himself routes further
  work to PR #1541 (the Recycle auto-selection, shipped here on
  2026-11-18). No fork change needed.
- **#305** (admin server settings form has no validation) — verified
  present, but *present by design and upstream scope*: upstream keeps
  it as an open **enhancement** whose UX the maintainer has not settled
  (the issue body contrasts basic vs per-field validation; the comment
  thread adds a third "dynamic validation" option the maintainer
  prefers, plus a generic wrapper for admin and user forms, with open
  questions about Laravel's built-in validation). The fork's
  `Admin\ServerSettingsController::update()` is byte-identical to
  upstream HEAD and writes all ~50 `request()` values unvalidated.
  Impact is an admin-only footgun: the page sits behind the `admin`
  middleware and every `SettingsService` getter casts (`(int)`,
  `(float)`), so garbage input degrades predictably ("abc" → 0) rather
  than crashing or reaching players — nothing a regular bug fix would
  address. A fork-side fix would mean committing to one undecided UX
  for ~50 fields and colliding with whatever upstream ships. Skip;
  revisit only if upstream implements a design worth porting.
- **#1538** (flaky `testFleetDispatchValidSpeeds` — random foreign-planet
  fixture in `tests/Traits/CreatesForeignFixtures.php`) — the upstream
  flake mechanism does not exist in the fork. The Cursor-authored upstream
  report claims `getNearbyForeignPlanet()` picks a target with
  `inRandomOrder()` and can land on a vacation-mode player whose account
  blocks attack dispatch, failing the `speed 1` assertion. The fork
  replaced those probes: `CreatesForeignFixtures::createForeignPlanet()`
  always creates a fresh `User::factory()` player, and the factory sets
  neither `vacation_mode` nor any ban flag; separately, the fork's fleet
  dispatch path has no vacation-mode gate at all (`vacation_mode` appears
  only in views and the dev `PreviewSeedUsers` command). The fixture's
  remaining randomness is bounded: `TestCase::getSafeEmptyCoordinate()`
  (`:31`) stays in the viewer's own galaxy, picks systems anchor±10 at
  positions 13–15 with a DB collision check, so the worst-case fuel for
  one light fighter at 10% speed is ~20k deuterium against the 1M granted
  by `FleetDispatchAttackTest::basicSetup()` (`:56`). 40 consecutive
  green runs of the test on HEAD (1.5s each, 40 assertions) show no
  flakiness; no code change needed.

## Bot AI roadmap (docs/BOT-AI-PLAN.md) — phases 0–6 shipped, log in COMPLETED.md

Remaining polish lives in the smaller-items list below.

### Smaller bot items

- [x] Defense depth: `UtilityBrain::buildDefense()` now grows the shooting tiers
      to target, then spends the surplus on depth — shield dome layers
      (`shield_dome_target`), a missile silo raised through the scored building
      pass (`abm_silo_level`), and an ABM stock capped by `abm_target` and the
      engine's 10-per-silo-level storage.
- [x] Moon play for bots — shipped (2026-11-17; every owned moon gets the
      lunar facility line (lunar base, sensor phalanx, then robot factory and
      shipyard, which this fork gates moon defense behind) and defensive
      personalities garrison half their planetary combat target there. Moons
      produce nothing, so `transportResources()` ships the development plan's
      cost from storage-saturated planets. Moon destruction remains out of scope.)
- [ ] Headless arrival sweeper for idle accounts (fairness; open decision #6
      in the plan doc)

## Bot war AI — potential issues (2026-12-06 review)

Full review of the hunt/farm/upward targeting layers and every fleet-assembly
path after the upward-scouting + recycler-escort work. The new layers audited
**clean**: the per-heartbeat `scanMemo` lifecycle, spy-probe isolation (probes
fly espionage only — every attack/ACS/garrison fleet routes through the
combat-only `strikeFleet()` plus cargo/recycler escorts), NULL-`time` inactive
semantics matching `PlayerService::isInactive()`, the cooldown / avoid-list /
loot-floor gating in `raid()`, queue ordering (war > inactive > upward), and the
config edge guards (`max_score_multiple <= 0`, `inactive_days` and
`extra_system_distance` floors) all verified. Findings worth recording:

- [ ] **Fleet-union (ACS) joins bypass target-quality gating.** The ACS-join path
      (`WarPolicy.php` ~540–620) checks union expiry, strike size, arrival
      deadline and fuel — but never calls `recentlyAttacked()` or `avoided()`,
      runs no battle sim, and does not check for an existing active mission to the
      coordinate. A bot will therefore join a union attack on (a) a coordinate it
      recently solo-raided inside the cooldown window, and — the sharp case — (b)
      a coordinate on its avoid-list (a defended base that recently burned its
      fleet), defeating the fear response and potentially feeding fleets into a
      base a solo raid would refuse. **Decision pending** (user stance: document
      only for now): (a) add avoid-list + cooldown checks to ACS joins (minimal,
      keeps unions human-like), (b) full raid gating incl. the sim (most
      conservative — unions get rare as the bot second-guesses the leader), or
      (c) leave as-is (humans join unions on faith, not sims).
- [ ] **Missile-softening vs farm-cooldown gating inconsistency (minor).**
      `missileVolley()` grants eager softening (higher probability + the short
      farm retarget clock) to inactive/upward targets gated on `farm.enabled`
      *alone*, while `raid()`'s farm-aware cooldown / avoid-waiver / loot-floor
      need `farm.enabled && aggression >= farm.min_aggression`. Harmless under
      defaults (missile gate 0.5 >= farm gate 0.2, so eager softening implies a
      farming profile); only diverges if `farm.min_aggression` is ever raised
      above `missiles.min_aggression`, yielding eager softening but a non-farming
      raid (normal cooldown, no avoid waiver, full loot floor). Document; revisit
      only if those knobs are re-tuned.

### Reviewed and cleared — not bugs (don't re-investigate)

- **Hidden-rank / highscore opt-out inconsistency.** `hide_from_highscore` is
  display-only: `GenerateHighscoreRanks` still assigns ranks to opted-out
  players (only Legor and, when disabled, admins get rank 0), and the bot reads
  the true `general`/`general_rank` straight from the row, so top-10 protection
  stays intact for hidden players. No inconsistency between what the bot sees and
  the public leaderboard.
- **Newbie shields.** The engine never blocks attacks on newbies (`isNewbie` is
  GalaxyController-display only — no FleetMissionService gate). The loot score
  band's floor stops bots farming *active* newbies; only AFK newbies or hunt-ring
  weak prey are targeted — the latter is the intended "aggressive bots bully
  weaker far targets" directive. Design choice, not a bug.
- **ACS joins attach recyclers but not cargo.** Correct: battle debris is
  collected by recyclers, and cargo is raid-loot transport only.

## Query performance audit (2026-12-01) — code fixes pending

Index-only fixes shipped the same day: migration
`2026_12_01_000000_add_hot_query_indexes_to_fleet_missions_and_jobs_tables`
(fleet_missions arrival/destination/user/admin access paths + database-queue
poll composite on `jobs`). Remaining CODE-level fixes, ranked by impact:

- [ ] Galaxy system AJAX is the hottest page (~100+ queries per view):
      `Alliance::with('members')` loads every member per row just for the
      count (GalaxyController.php:543); `arePlayersInSameAlliance()` runs
      2× User::find per foreign row and is called twice per row (:327 + :458);
      per-row debris-field and hasMoon lookups (:202); identical
      PlanetMove + fleet-slot queries re-run per empty row (:689);
      Planet::find inside the reserved-positions loop (:908).
- [ ] Fleet event list/box (polled constantly): fresh planet/player service
      load per mission row (FleetEventsController.php:226) and User::find
      per union member fleet (:495) — batch the lookups per request.
- [x] Messages page: ~11-12 COUNT queries per render
      (MessagesController.php:25-32, acknowledged in code), per-row save()
      loop when marking viewed (MessageService.php:197 — one bulk UPDATE
      instead), battle/espionage report models lazy-load per row, and the
      prev/next context plucks EVERY message id in a subtab (:334 — unbounded).
      (Shipped 2026-12-01: one GROUP BY key-count map feeds all tab/subtab
      counts, bulk mark-viewed, keyset prev/next on the (user_id,key,created_at)
      index, report read paths stop busting the service caches. Remaining:
      per-row report model lazy-loads.)
- [ ] Highscore: getHighscorePlayers rebuilds a full PlayerService per row
      (HighscoreService.php:354) and the score calc runs the identical
      fleet_missions query 3x per player (:80/:116/:160); the stats
      timelines add ~50 uncached queries per page load
      (HighscoreController.php:66); ScoreHistoryService.php:272 fetches
      every snapshot row for the top-15 with no date window.
      (Shipped 2026-12-01: timelines windowed to 30 days + page-level 5-min
      cache. Remaining: per-row rebuild, 3x fleet query dedup, rank cron
      rewrite — see docs/PERF-FIX-PLAN.md WP4a-d.)
- [ ] GenerateHighscoreRanks rewrites ALL rank rows (one single-row UPDATE
      per row per type, 8 passes every 5 min) with no withoutOverlapping
      (GenerateHighscoreRanks.php:27,117) — needs chunked bulk updates +
      overlap guard.
- [x] Bot WarPolicy::scanTargets: 2-3 N+1 queries per neighbour planet,
      executed TWICE per heartbeat (WarPolicy.php:1075-1141);
      ColonisationTargetFinder probes up to 600 single-row planet SELECTs
      per attempt (ColonisationTargetFinder.php:47).
      (Shipped 2026-12-01: colonisation probing is now one query per
      candidate system; scanTargets batching + a per-heartbeat scan memo
      landed with the far-hunt rework.)
- [x] DarkMatterRegenerate (every 5 min) materialises all eligible users
      with no index on dark_matter_last_regen (DarkMatterService.php:212).
      (Shipped 2026-12-01: chunkById over eligible users; per-user
      transaction + lock unchanged.)
- [ ] The arrival sweep ACS-Defend branch whereRaw(time_arrival -
      time_holding <= now) is non-sargable (FleetMissionService.php:431) —
      persist a due_at column at dispatch (or generated column) and index it.
- [x] GlobalGame middleware fires the due-moves query twice per request
      (:66 and :77); IngameMainComposer hydrates the whole alliance member
      list per page load just for the online-count badge (:163).
      (Shipped 2026-12-01: badge is now two SQL COUNTs; the two middleware
      queries differ in shape (global due vs current-planet pending), the
      new (processed,canceled,time_arrive) index on planet_moves covers the
      scan — no further merge needed.)

## Open design decisions (plan doc §12, some answered by current setup)

- Bots visible on highscore: **yes** (current behavior)
- Bots attack real players: **yes, since Phase 3** — score-banded targets,
  top-ranked humans (with score floor) and vacationers protected, no
  farm-loops via cooldowns + avoid-list
- Bots vs bots free PvP: recommended yes (self-balances war AI)
