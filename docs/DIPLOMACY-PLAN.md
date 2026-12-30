# Diplomacy & Bot Alliances — Design Plan

Status: **"war" milestone (steps D-1 … D-4) implemented 2026-11-29**
(diplomacy states, post-attack declarations, war-aware bot targeting,
galaxy diplomacy window). Remaining: D-5 (ally-attack blocking + bug
fixes), D-6 … D-9 (bot alliances), D-10 (ACS cooperation) — see
`TODO.md` §6.

> **Vanilla note:** vanilla OGame has *no* player-vs-player diplomatic states
> (neutral/war), timed war declarations, or bot alliances. Everything in this
> plan is **fork-original, best-effort, NOT documented upstream**. Two parts do
> mirror reported vanilla alliance behaviour: alliances can *invite* members
> (vanilla has an "invite" officer right) and players *cannot attack their own
> alliance members* (see §9 — currently missing in this fork).

## 1. What exists today (verified)

| Area | State | Key files |
|---|---|---|
| Bot AI | `BotHeartbeatJob` → `UtilityBrain::play()` → `WarPolicy::conduct()` (fleet-saving, spying, raiding). Bots already attack **both players and other bots**; target pick = nearest-band + score-band + shuffle. | `app/Bots/Brain/WarPolicy.php` (conduct L76, scanTargets L684), `app/Jobs/BotHeartbeatJob.php` |
| Battle results | `AttackMission::processArrival()` runs the engine, then `createBattleReport()`. Winner = `defenderUnitsResult->getAmount() === 0`. Both `PlayerService`s in scope; bot flag via role `bot`. | `app/GameMissions/AttackMission.php` L90+, `BattleEngine::simulateBattle()` |
| Diplomacy states | **Nothing.** No table, no service. `WarPolicy` hostility is derived from fleet rows only. | — |
| Galaxy action icons | Rows rendered client-side; `getActions()` (legacy bundle L35612+) emits discover/espionage/chat/buddy/missile icons. Overlay dialog pattern exists (`openOverlay`, missile-attack overlay, fleet-union federation overlay). | `resources/js/ingame/e7c74974620fa35b197315ebdbb8c2.js`, `resources/views/ingame/galaxy/index.blade.php` |
| ACS | **Fully implemented**: mission 2 (ACS Attack), mission 5 (ACS Defend = hold), `FleetUnion` + `FleetUnionInvite` + `FleetUnionService` (create/join, arrival-window check `getMaxDelayTime` = 30 % remaining). | `app/Services/FleetUnionService.php`, `app/GameMissions/AcsDefendMission.php` |
| Alliance joining | **Apply → accept/reject only.** No invite table/method/UI anywhere. Application answering is rank-gated (`see_applications` / `edit_applications`). **No member cap anywhere.** | `app/Services/AllianceService.php` L175+, `app/Models/AllianceRank.php` L52–61 |
| Ally-attack block | **Missing server-side.** `AttackMission::isMissionPossible()` blocks only self/vacation/admins. | `app/GameMissions/AttackMission.php` L44–85 |
| Scores | `highscores` per player: `general`, `military` (+ built/destroyed/lost/honor). Alliance totals via `alliance_highscores`. No member ranking needed — join `highscores` by `users.alliance_id`. | `app/Models/Highscore.php`, `GenerateAllianceHighscores` |
| Bots in alliances | Nothing touches alliances in `app/Bots`, but `AllianceService` takes plain `int $userId` and **never filters bot role** — bots can already create/apply/join freely. | `app/Services/AllianceService.php` |

## 2. Diplomatic state model

**Scope: player-pair (account) level**, canonical ordering `a < b`.

New migration `..._create_diplomacy_states_table.php`:

```
diplomacy_states
  id
  user_a_id  (smaller user id)   FK users
  user_b_id  (larger user id)    FK users
  state      tinyint  0 = neutral, 1 = war   (default 0)
  declared_by_user_id nullable
  war_expires_at  timestamp nullable   (null while neutral)
  timestamps
  UNIQUE (user_a_id, user_b_id)
```

`DiplomacyService` (new):
- `pairOf(int $a, int $b)` → row or default neutral
- `statusFor(User $a, User $b)` → `neutral | war | part_of_alliance` (short-circuits when `AllianceService::arePlayersInSameAlliance`)
- `declareWar($declarerId, $targetId, int $days = 7)`
- `setNeutral($a, $b)`
- `atWar($a, $b)` for hot paths (cache per request)

Rules:
- **neutral** = default. Attacks always possible (subject to existing rules).
- **war** = 7 days, then a scheduler job (`spaceshelf:scheduler:expire-diplomacy-wars`, every 5 min, next to highscore jobs) resets to neutral. During war both sides' bots **prefer attacking and spying** that pair (see §5).
- **Part of Alliance** is *not stored* — derived. Players sharing an alliance can never be neutral/war; the UI shows the blue notice instead of the buttons (§4).

## 3. Automatic declarations (attack outcomes)

Hook: end of `AttackMission::processArrival()`, right after `createBattleReport()`
(both players + win/lose in scope; `CombatStatsService::recordBattle()` is already
called there and is a viable secondary hook).

After every resolved attack between players A (attacker) and B (defender):
1. Skip if same alliance, either is NPC/admin/vacation, or mission is missile/expedition.
2. The **victim (defender)** declares war on the attacker:
   - attacker won (defender wiped): **80 %** chance
   - attacker failed: **50 %** chance
3. If defender is in an alliance → skip personal war (alliance-level only; no personal state).
4. Declaration sets `state = war, war_expires_at = now + 7d` and sends a
   `WarDeclared` game message (new `app/GameMessages/WarDeclared.php`) to both parties.

This satisfies "if you keep attacking a bot, it may declare a war" — the roll runs
regardless of who is bot/human. Bots attacking you likewise auto-trigger your
war state (defender = you declares on the bot with the same 80/50 roll).

## 4. Player UI — diplomacy icon in the galaxy tab

- **Icon**: append to `getActions()` (bundle ~L35741) between buddy and missile,
  plus the empty-slot filler count (L35788) and own-planet branch (L35022). CSS in
  `resources/css/ingame/469500b3cd5158332fb20a56b14b2c.css` action-icon block
  (~L18262); reuse an existing sprite slot as placeholder (e.g. a flag-like icon).
- **Click** → `openOverlay()` route `GET /galaxy/diplomacy/{galaxy}/{system}/{position}/{type}`
  (pattern: `GalaxyController::missileAttackOverlay`). Target = the **planet owner**, not the planet.
- Overlay body (new blade `galaxy/diplomacy.blade.php`, modeled on
  `fleet/federation-overlay.blade.php`):
  - current state line (Neutral / **At war until X** / blue **Part of Alliance**)
  - if same alliance: no buttons, blue text `t_ingame.galaxy.diplomacy_part_of_alliance`
  - neutral: *Declare war* action; at war: **no actions** — locked for the
    full 7 days (resolved Q2, 2026-11-29)
  - POST `galaxy.diplomacy.set` → `DiplomacyService`; JSON contract = same
    `{status, message, newAjaxToken}` shape used everywhere.
- i18n keys → `t_ingame.php` galaxy section (L416+), surfaced via the blade `loca` map.

## 5. Bot AI changes (`WarPolicy`)

`scanTargets()` (L684) currently: distance band → filters → score band → shuffle. Add **diplomacy weighting** before the shuffle:

| Target relation | spy priority | raid priority |
|---|---|---|
| at war (`state=1`) | boost (scan first) | boost (raid even when loot below `war.loot` floor? no — keep loot floor, but sort first) |
| same alliance (own) | never target | never target (also hard-blocked server-side, §9) |
| neutral | as today | as today |

War targets also lift the `recentlyAttacked` 12 h cooldown (config knob
`bots.war.diplomacy.war_retarget_hours` = 4) so "bots will prefer to attack and
spy on those they're at war with" is actually felt.

All new knobs go in `config/bots.php` under `war.diplomacy.*`:
declaration rolls (`80/50`), war duration days (`7`), boosts, leave-chance (§8).

## 6. Alliance invites (new feature, applies to player + bot alliances)

Vanilla has officer-gated invites, so this is a fork reconstruction of a real vanilla feature.

Migration `..._create_alliance_invitations_table.php`:

```
alliance_invitations
  alliance_id FK, user_id FK (invitee), invited_by_user_id FK
  status tinyint 0=pending 1=accepted 2=declined  (unique alliance_id+user_id pending handled in code)
  timestamps
```

- New rank permission `PERMISSION_INVITE_USERS = 'invite_users'`, bitmask **1024**
  (bit currently unused in `convertBitmaskToPermissions`). Founder has all perms.
- `AllianceService::inviteToAlliance(inviterId, allianceId, inviteeUserId)` —
  inviter needs the perm; invitee must be alliance-less and not on cooldown;
  sends new `AllianceInviteReceived` game message.
- Invitee accepts/declines via new `POST /alliance/invite` (action) + a small
  section in the alliance overview tab for pending invites ("You have been
  invited by TAG — Accept / Decline").
- **Join caps** (config `bots.alliance.*` for bot alliances; enforced at invite/apply
  time only when the alliance's founder holds the `bot` role):
  - total members ≤ **16** (`max_members`)
  - bot alliances invite at most **12** players/bots sharing the same war enemy
    (`max_invites`)

## 7. Player → bot-alliance joining (your conditions, made concrete)

Player applications already exist (`applyToAlliance` + applications tab). Enforce
your extra gates **only for bot-founded alliances**, inside `applyToAlliance`:

1. not already at war with **any** current member (`diplomacy_states` join) —
   otherwise reject with i18n message;
2. applicant `highscores.general` ≤ founder's `general` (the "alliance leader"
   score) — reject above;
3. member count < 16.

Bot alliances are created with `is_open = 1`, and a bot founder/officer
auto-reviews pending applications on heartbeat ticks using exactly these three
checks (accept → normal `acceptApplication`, which already messages the applicant).

Rank auto-assignment: new members get the highest-`sort_order` rank, so bot
alliances must create their themed rank ladder *at founding* (see §8) — new
joins land in the bottom rank automatically.

## 8. Bot alliance lifecycle

New command `spaceshelf:bot:diplomacy` (every 6 h, near `bot:tick` in
`routes/console.php`) — the alliance brain, run once per cycle (not per bot),
to keep it cheap:

**Founding**
1. Group bots by **shared war enemy** (bots at war with the same player/bot
   pairwise via `diplomacy_states`).
2. If ≥ 2 unallied bots share an enemy and the group's combined `general` score
   ≥ config threshold → found an alliance: founder = highest `general` bot.
3. Name: random space-themed generator (prefix + star/nebula word list in
   `config/bots.php`); tag = 3–8 letters from the name.
4. Rank ladder: 3 themed ranks derived from the same name family
   (e.g. alliance "Hydra Nebula" → ranks "Hydra Prime / Hydra Elite /
   Hydra Initiate"), `manage_ally` + `edit_applications` on the top rank only.
5. Assign ranks to members by score: sort by `(general, military)`,
   top third → rank 1, middle → rank 2, rest → rank 3.

**Victimization founding** (fork-original addition, 2026-12-06; coexists with
the shared-enemy path above — both run in one pass and share the claimed set):
a bot hit by an arrived attack/ACS mission from a **stronger** account
(attacker `general` strictly above the victim's) inside
`victimization.attack_window_days` (7) seeks a defensive pact:

1. Victims attacked by the **same** enemy band together; a group meeting the
   ≥ 2 size and combined-score bars founds jointly (highest scorer leads).
2. A victim left over (no qualifying group, or a group under the bars) founds
   **alone** when `victimization.allow_solo` is on, provided its own score
   clears the founding bar.
3. The pact is marked `alliances.founding_path = 'victimization'` (migration
   `2026_12_06_000000_add_founding_path_to_alliances_table`), which routes
   its invitations and auto-accept (below).

**Invites** (per founding group and later): bots invite other unallied
bots/players **at war with the same enemy**, up to `max_invites = 12` pending
invites per alliance, respecting the 16-member cap. Bot invitees auto-accept
next heartbeat if their own war state still matches.

Victimization pacts invite differently: alliance-less accounts that **never
raided any member** (no past attack/ACS mission to a member planet), score
within `[founder × invitee_score_floor_factor (0.5), founder]` ("similar or
lower"), and are not at war with a member — strongest band first. Bot
invitees auto-accept on the §7 join gate (score bar + war bar) instead of the
shared-enemy check.

**Joining by bots**: bot may also apply to another bot alliance via normal
`applyToAlliance` (the §7 gates then apply symmetrically).

**Leaving**
- Every heartbeat: if the bot is in a bot alliance, is **not** the founder, and
  is **outside the top 6 by `highscores.general`**, roll **10 % per 7 days**
  (deterministic-ish: store `last_alliance_leave_roll_at` on `bots`, roll at most
  once per 7-day window) → `leaveAlliance()` (sets the normal 3-day cooldown).
- Founder bot retiring (`BotRetirementService`): must `passOnAlliance()` to the
  top-score member first (or disband if it's alone) — prevents dangling
  `founder_user_id`.

**Inactive-member sweep** (fork-original addition, 2026-12-30): every bot
diplomacy cycle, each bot-founded alliance kicks members that went quiet —
bots on a population hiatus (`bots.inactive_since`) and humans past
`inactive_sweep.player_days` (7) without recorded activity (`users.time`; an
unset clock counts as never active). Humans in vacation mode are never
swept. The founder anchors and is never removed; a dangling founder leaves
no kicking authority and the alliance is skipped. Kicked members can rejoin
through the normal invite/apply paths.

## 9. Ally protection & cooperation (uses existing ACS machinery)

- **Block attacking allies** (vanilla-consistent; currently missing): add an
  `arePlayersInSameAlliance` check to `AttackMission::isMissionPossible()`
  (and `MissileMission`), and hide the attack tooltip link in
  `GalaxyController::getAvailableMissions()` for alliance members. Also flip
  the hardcoded `targetIsBuddyOrAllyMember => true` in
  `FleetController::dispatchCheckTarget()` (L446) to a real check.
- **Bot defense of allies**: `WarPolicy::saveFleet()` already scans incoming
  ATTACK/ACS missions. Extend it: when an incoming hostile fleet targets an
  **alliance-mate's** planet and the bot has escort-capable fleets, dispatch
  **mission 5 (ACS Defend / hold)** to that coord if it arrives within
  `FleetUnionService::getMaxDelayTime` of the defender's expected battle time.
- **Joint ACS attacks**: bot raid leader (a rank with `manage_ally`, typically
  the founder-bot) after `dispatchMission()` for an attack: `FleetUnionService::
  createUnion()` converts mission 1→2; then invite alliance members
  (`FleetUnionInvite` rows already supported) filtered by "can arrive on time"
  (the same 100 %-speed check FleetController L401–412 uses); bot members see a
  union-join pass in their next heartbeat (`joinUnion`, which already re-syncs
  arrival times).

## 10. Bugs found along the way (fix alongside)

1. `t_acs.*` lang file referenced by `FleetUnionService`/`FleetController`
   doesn't exist → raw keys shown in ACS errors. Add `resources/lang/en/t_acs.php`.
   — **fixed** (D-5, 2026-11-29).
2. `GalaxyController` L352–357 builds the moon-destroy link with `mission=>10`
   but the factory maps 9 = MoonDestruction, 10 = Missile.
   — **fixed** (D-5, 2026-11-29).
3. Alliance applications tab "report" button posts `action=report` — unhandled.
4. ACS-defend galaxy link gated on buddies only (GalaxyController L339–348)
   while `AcsDefendMission` also allows alliance members — align.
   — **fixed** (D-5, 2026-11-29).

## 11. Phasing

| Phase | Scope | Risk |
|---|---|---|
| **P1** | `diplomacy_states` + `DiplomacyService` + expiry job + attack-outcome declarations + `WarDeclared` message + WarPolicy war-priority | backend-only, additive |
| **P2** | Galaxy diplomacy icon + overlay window (incl. "Part of Alliance") + ally-attack blocking (§9 first bullet) + §10 bug fixes | legacy JS edits (like the diplomacy-window = openOverlay pattern), touches combat gating → regression tests |
| **P3** | Alliance invites (perm bit 1024, table, UI) + bot alliance founding/ranks/leave rules + join gates (§7) + `bot:diplomacy` command | most moving parts; new UI surface |
| **P4** | Bot ACS joint attacks + ally defense dispatch (mission 5) | fleet AI tuning, arrival-window math |

Tests per phase: service-level `DiplomacyService` + HTTP overlay tests;
`BotWarAITest`-style dispatch assertions; alliance invite/accept flow;
AttackMission same-alliance rejection (also confirms existing tests didn't
rely on ally attacks).

## 12. Decisions (resolved 2026-11-29)

- **Q1** War scope: **per player account** (pair), not per planet.
- **Q2** War is **locked for the full 7 days** — no manual early peace;
  `setNeutral()` remains internal (expiry job only).
- **Q3** Allied victims: **skip** the automatic personal declaration.
- **Q4** Join gates (war check / ≤16 members / ≤leader score):
  **bot-founded alliances only**; player alliances stay free apply/accept.
- **Q5** Bot-alliance founders **auto-approve** qualifying applications.

Step-by-step build TODO with per-step needs/implementation/tests lives in
`TODO.md` → "Game engine gaps §6" (steps D-1 … D-10).
