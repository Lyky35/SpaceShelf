# Performance Fix Plan (2026-12-01 audit follow-up)

Companion to the TODO.md "Query performance audit" section. The index migration
(`2026_12_01_000000_...`) already shipped; this document lays out the remaining
CODE fixes as independent work packages (WP) so they can be picked, ordered, or
skipped individually.

**Status (2026-12-01):** WP3 (all), WP4e, WP5a, WP5d, WP5e and WP7 shipped in
`d47f4aa6`..`6ca25e42` plus the far-hunt scan rework. WP1, WP2, WP4a-d, WP5b-c, WP6 open.

Baseline facts that shape the designs:

- `PlayerServiceFactory` / `PlanetServiceFactory` are per-request singletons
  (memo by user id / planet id / coordinate). `AllianceService`, `BuddyService`,
  `DebrisFieldService`, `PlanetMoveService`, `IncomingFleetIntelService` are NOT —
  each `app()` is a fresh instance with zero cross-row state.
- `PlayerService` per instance = ~3-4 queries (user+highscore, user_tech, planet
  list). `PlanetService` first-sight = 1 planets query + owner PlayerService.
- Cache store is `database` (`.env` still sets the obsolete `CACHE_DRIVER=file`,
  which Laravel ignores) — every `Cache::forget` is a DELETE on the `cache` table.
- Queue worker recycles every 120 s by design (code freshness); leave as is.

---

## WP 1 — Galaxy system AJAX batching (highest felt impact)

One system view ≈ 100-150 queries. Fixable to ~15-20.

| # | Change | Save |
|---|--------|------|
| 1a | `GalaxyController.php:543` — `Alliance::with(['highscore','members'])`: the `members` eager load is **never consumed** (only `members_count` + `highscore.general_rank` are). Drop it, keep `withCount('members')->with('highscore')`. | 1 query + whole collection hydration per allied row |
| 1b | `arePlayersInSameAlliance` (AllianceService.php:1200) runs 2× `User::find` **per row, twice per row** (:327 and :458) to compare `alliance_id` scalars that the already-held PlayerService instances carry in memory. Add an overload taking the two users/ids and comparing `getUser()->alliance_id` in PHP; compute once per row and pass the boolean to both call sites. | ~4 queries per foreign row |
| 1c | `areBuddies` (BuddyService.php:469) EXISTS per row → pluck the current user's accepted buddy ids **once** per request (1 query), check in PHP. | 1 per row |
| 1d | Debris: fresh `DebrisFieldService` per row (:202) → one `debris_fields` `whereIn` on the system's coordinates per request, map by coord (unique index `(galaxy,system,planet)` covers it). | ~15 per view |
| 1e | Empty rows re-run `getFleetSlotsInUse` (full-row fetch, PHP count!) and `getActiveMoveForPlanet` per position (:661, :689) with identical arguments. Compute once per request; switch to a COUNT query (covered by new `idx_fm_user_processed_arrival`). Reuse the `getActiveMovesForSystem` result that `getReservedPositions` already fetches. | ~30 per view |
| 1f | `getReservedPositions` :909 `Planet::find` in loop → the moves-for-system query can join planets. | ≤ a few |

Risk: low-medium — touches the most-used AJAX endpoint; galaxy feature tests exist.

## WP 2 — Fleet event widget batching (polled on every page)

| # | Change | Save |
|---|--------|------|
| 2a | `FleetEventsController.php:495` `User::find` per union member fleet (only username used) → one `User::whereIn(...)->pluck('username','id')`. | N per union |
| 2b | `IncomingFleetIntelService` runs 1 `users` value query per foreign row; batch one `whereIn` owner→alliance_id map per request (already has its own freshness comment; intra-request staleness is fine). | 1 per foreign row |
| 2c | Per-union `FleetUnion::find` + members + `COUNT(DISTINCT user_id)` → collect union ids first, batch both in 2 queries total. | ~2× unions |
| 2d | `getActiveFleetMissionsForCurrentPlayer` (FleetMissionService.php:272) has **no SQL ORDER BY** (PHP sorts later for hold/return synthesis — keep that), but adding `ORDER BY time_arrival` is free with the new index. | filesort off |

Risk: low. Impact: medium-high (event box polls constantly).

## WP 3 — Messages page (small, self-contained, low risk)

| # | Change | Save |
|---|--------|------|
| 3a | 11-12 unread COUNTs (MessagesController.php:25-32, :63-68) → ONE `SELECT key, COUNT(*) ... WHERE user_id=? AND viewed=0 GROUP BY key` (index `(user_id,key,viewed)` covers it), fan out to tabs/subtabs in PHP from a static key→tab map. Also kills the always-empty `favorites` COUNT. | 11 → 1 |
| 3b | Mark-viewed loop (MessageService.php:209) → single `whereIn('id',$ids)->update(['viewed'=>1])` **after** the GameMessage conversion (which clones the model, so unread styling is already captured; no observers exist on Message). | 10 → 1 UPDATE |
| 3c | `getMessagePaginationContext` (:312) unbounded `pluck('id')` → keyset prev/next via index `(user_id,key,created_at)` (`created_at >` / `<` + LIMIT 1), keep one indexed COUNT for the "N of M" display. Add the `id` tiebreaker the existing comment claims. | unbounded → 4 point queries |
| 3d | `BattleReport.php:164,182` use `reloadCache=true` in pure read paths — flip to false (flag contract is "after gaining a lock" for writes). | ~4-5 per battle-report row |

## WP 4 — Highscore (biggest background saver; splittable)

| # | Change | Save |
|---|--------|------|
| 4a | `GenerateHighscoreRanks` rewrites every rank with ~4000 single-row UPDATEs + 16 sorted passes per 5 min. MariaDB 11.4 supports the replacement: one `UPDATE highscores h JOIN (SELECT id, ROW_NUMBER() OVER (ORDER BY <score> DESC, users.created_at ASC) rn FROM ...) x ...` per rank column (×8 players + ×8 alliances). Legor/admin-zero rules become CASE arms. Add `withoutOverlapping()` to the three every-5-min commands. | ~5000 statements/5min → 16 |
| 4b | **Cache-key bug**: the sweep (`GenerateHighscoreRanks.php:52`) writes `highscores-{type}-{page}-0/-1` but the page key is `highscores-{type}-{page}-{hiddenBots}-{hiddenUsers}` — lists are only ever TTL-invalidated. Same stale pattern in `UserTechObserver.php:46` and `ServerSettingsController.php:167`. Fix by embedding a `highscore-view-{N}` version key in write keys (bump = 1 cache row) or targeted LIKE delete. 2403 `Cache::forget` DELETEs/run → ~1 write. | correctness + ~2400 DELETEs/5min |
| 4c | `GenerateHighscores` runs the identical `fleet_missions` query 3× per user (HighscoreService.php:80/116/160) — fetch once per user, pass the collection into the three helpers. | 3 → 1 per user × ~500 users |
| 4d | `getHighscorePlayers` per-row full PlayerService rebuild: blade needs only main-planet coords (+`total_ships` on military tab) beyond the already-eager `player/roles/alliance`. Replace with one bulk `planets` query for the page (smallest-position planet per player), keep per-row ship count only on the military tab. | ~500 → ~10 per page (cache-miss) |
| 4e | Stats timelines: 49 uncached queries per highscore page, history fetch unbounded forever. Window `buildTimeline` + `shipTimeline` to last 30 days (`WHERE date >= latest-30d`) — the chart renders 4-6 axis labels, so older points are invisible anyway — and `Cache::remember` 5 min like the list itself. | 49 → ~0 (cache) + bounded |

## WP 5 — Bot heartbeat (background, scales with bot pool)

| # | Change | Save |
|---|--------|------|
| 5a | `WarPolicy::scanTargets` (:1051): `User::find` + `Highscore::value('general')` + second `value('general_rank')` per candidate, and scanTargets runs twice per heartbeat (spy + raid). One `User::whereIn(...)->with('roles')` + one `Highscore::whereIn('player_id')->get(['player_id','general','general_rank'])` per call; memoize the target list between `spy()` and `raid()`. **Shipped 2026-12-01** as part of the far-hunt scan rework (batched lookups in `collectTargets` + `scanMemo` per brain visit). | ~2-3 per neighbour × 2 → 2 total |
| 5b | Per-target `hasActiveMission` / `recentlyAttacked` / `avoided` (+ its per-attack `parent_id` N+1) all key off the bot's own `fleet_missions` rows — preload the bot's unprocessed (+ recent processed-in-window) missions once per heartbeat and answer from coord-keyed maps. | 10-30 per heartbeat |
| 5c | `latestIntel` per target ×2 — batch latest espionage report per candidate coordinate in one query. | ~2× targets |
| 5d | `ColonisationTargetFinder` probes up to 600 single-row `exists()` — one `Planet::where(galaxy,system)->pluck('planet')` per candidate system (≤40 queries; the `(galaxy,system,planet,planet_type)` unique index prefix covers it). | 600 → ≤40 |
| 5e | DarkMatter regen (every 5 min): `User::...->get()` of all eligible users → `chunkById` (safe: per-user transaction + `lockForUpdate` + quarantine stay exactly as-is; paging is by id, not by the mutated column). | memory only — small |

Risk: medium — bot decisions must not change; dice are pinned off in tests, and existing bot tests pin the decision outputs, so batched lookups must reproduce identical inputs.

## WP 6 — Arrival sweep `due_at` column (schema; heaviest, optional)

The per-request arrival sweep's ACS-Defend branch `(time_arrival - time_holding) <= now`
is non-sargable (FleetMissionService.php:431). A persisted `due_at` (effective trigger
time) would let the whole sweep run off one index.

Design sketch: add `due_at` int + index `(processed, due_at)`; backfill with
type-5-outbound → `time_arrival - time_holding`, others → `time_arrival + COALESCE(time_holding,0)`.
Maintenance surface is the reason this is heavy: **11 write sites** touch
time_arrival/time_holding (dispatch, startReturn, missile launches ×2, planet-move
self-deploy, recall, force-arrive on destruction, hold extension, union join/retime,
3 admin fast-forward tools). Every one must update `due_at` inside the same
transaction the processing locks already use.

Alternative (cheaper): skip the column — the shipped `idx_fm_from_processed` /
`idx_fm_to_processed_arrival` composites already turned this from scan into
index_merge + filter; residual cost is the arithmetic filter over each player's own
missions, which is small per player. Revisit only if the table grows big.

## WP 7 — Every-request micro-cleanups

- `GlobalGame` middleware runs the global due-moves query (:66, unindexed full
  scan of `planet_moves`) AND `getActiveMoveForPlanet` (:77) — let `processDueMoves`
  return/report the pending move so one fetch serves both. Add a
  `(processed, canceled, time_arrive)` index on `planet_moves` (tiny table, but
  scanned by every authenticated request).
- `IngameMainComposer` online-contacts badge hydrates all buddies + all alliance
  members per page load: replace with two COUNT joins (`buddy_requests` /
  `alliance_members` JOIN `users` ON `users.time >= now-900`), buddy-exclusion via
  NOT EXISTS. Note `users.time` is a string-typed unix ts, write-hot — compare via
  CAST, no new index.

---

## Suggested ordering (each row independently shippable)

1. **Quick wins** (S effort): WP3 all, WP4e window, WP5d, WP5e, WP7 — ~1 session.
2. **Page hot paths** (M): WP1, WP2 — galaxy + event widget, felt on live demo.
3. **Highscore core** (M): WP4a/4b/4c/4d.
4. **Bots** (M): WP5a/5b/5c.
5. **Optional**: WP6 only if the table outgrows the composite indexes.
