# SpaceShelf — TODO

Feature-gap inventory as of 2026-11-17 (after bot phases 0–4, random planet
names, the Collector/General/Discoverer class rework, the removal of the
Legor account, shop-tab removal and the full officer system including its
UI).
Verified against the codebase; file references included. Also includes an
audit of the open upstream OGameX issues (2026-11-17) — see *Inherited
upstream bugs* below.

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
- [ ] Commander: Interface perks (+40 favorites, shortcuts, transport scanner,
      advertisement-free) — no corresponding server-side features

### 2. Directives (quest system) — engine + Directives I–IV live (upstream #843)

**Status: P1 + P2 implemented (2026-11-19); P0 content now covers Directives
I–IV (2026-11-20; IV added 2026-11-23). The quest engine and the full overlay
UI are live;
Directive I missions ship screenshot-verified text, Directive II mission
titles and chapter bonus are verified, Directive III is best-effort with its
titles reusing the exact in-game research names, Directive IV is a
best-effort defense-structures chapter (fork stand-in for the confirmed
vanilla chapter "Deep Space"); chapters V/VII stay
pending a vanilla dump. Full spec and phase table in
`docs/DIRECTIVES-PLAN.md`.**

Implemented:

- `config/directives.php` catalog: **Directive I – A Sound Economy**
  ("Welcome Cadet!" → "Open the mission overview" → 500 DM, Nova dialogue
  verbatim) and **Directive II – The First Ship** (10 mission titles +
  chapter bonus 1,500/750/250 + 2,000 DM verified). Directive II per-mission
  rewards are best-effort, marked `// best-effort, not documented upstream`
  in the config. Directive VI – Alien Life stays skipped (lifeforms
  unimplemented, #228). New chapters drop into the config as tabs.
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
  (2026-11-23).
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
- Tests: `tests/Feature/DirectivesTest.php` (12 tests).

Remaining:

- [ ] P0 follow-up: chapters V, VII (plus Directive I chapter
      bonus, Directive II per-mission sub-steps/rewards, and the
      un-verified "Collect"/claim-feedback strings) — needs a live vanilla
      `ipioverview` dump; the engine is content-agnostic, so it is config
      + translation work only.
- [ ] P3 (optional): newbie `data-ipi-hint` highlights — depends on the
      #978 registration decision.

### 3. Diplomacy + bot alliances — shipped (D-1 … D-10, 2026-11-29 → 2026-12-04)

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

D-1 … D-10 all shipped. Full design + locked decisions in `docs/DIPLOMACY-PLAN.md`;
per-step implementation notes live in git history.

## Universe chat (shipped 2026-12-04)

Fork-original, best-effort (NOT documented upstream): public "Universe chat"
panel on the overview (directly under the events box) plus system announcements
(war declarations, moon creation, expedition "Best Picture Of The Universe")
posted as "Chatterbox 3000"; DM/alliance chats untouched. 12 tests in
`tests/Feature/PublicChatTest.php`.

Remaining:

- [ ] Bot participation in chat (bots read-only)
- [ ] BBCode
- [ ] Per-channel tabs
- [ ] DM/alliance links from the panel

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
(upstream issue numbers are cited for cross-reference). Verified-present bugs
have since been fixed here except #1341 — the fix write-ups live in git
history.


### Fleet mission crash chain (#1341 remaining — others fixed 2026-11-17)

Most operationally dangerous cluster: one broken fleet mission can lock an
account out of every in-game page.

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

## Bot AI roadmap (docs/BOT-AI-PLAN.md phases 2–6)

Phases 0–6 are all shipped: heartbeat, economy brain, colonisation, random
planet names, Collector/General/Discoverer behavior classes wired to the
in-game character class, fleet growth, war & spy AI, expeditions with
Pathfinder class ships, officer hiring, and the admin Bots page plus the
`spaceshelf:bot:report` tuning harness. Remaining polish lives in the
smaller-items list below.

### Smaller bot items

- [ ] Headless arrival sweeper for idle accounts (fairness; open decision #6
      in the plan doc)

## Open design decisions (plan doc §12, some answered by current setup)

- Bots visible on highscore: **yes** (current behavior)
- Bots attack real players: **yes, since Phase 3** — score-banded targets,
  top-ranked humans (with score floor) and vacationers protected, no
  farm-loops via cooldowns + avoid-list
- Bots vs bots free PvP: recommended yes (self-balances war AI)
