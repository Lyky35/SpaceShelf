0.17.9
======
December 22, 2026

Features
--------
* Expedition combat is a real fight (fork-original, best-effort, NOT
  documented upstream): expeditions now roll a 30% encounter gate
  instead of burying pirates and aliens inside the outcome weights,
  and an encounter splits 50/50 between the two enemy types — 15%
  pirates, 15% aliens. The Discoverer halving is gone and every class
  rolls the full gate. NPC fleets are pure war fleets: the budget is
  spent entirely on attack ships drawn from the vanilla type and tier
  pools (pirates light fighter, heavy fighter, cruiser and battle;
  aliens add the battle cruiser and the tier-3 hulls), sized in three
  bands — 80% of encounters generate a fleet worth 90-110% of the one
  sent, 10% a smaller one at 50-80%, 10% a larger one at 125-200% —
  and never empty. Battle rewards: beating aliens grants a random
  Gold-tier shop item as a war trophy; beating pirates captures 10-50%
  of their fleet per ship type plus a random resource find up to the
  surviving fleet's free cargo capacity; a beaten fleet with survivors
  salvages a Bronze-tier item; a total loss grants nothing.
* The expedition items outcome is alive (fork-original, best-effort,
  NOT documented upstream): it carried weight 0 and was missing from
  both the weight list and the outcome mapping, so no configuration
  could ever roll it and the Discoverer perk ("they can find items
  out on expeditions") could never fire. Each find now grants one
  shop catalog item rolled with the auction's 70/25/5
  bronze/silver/gold split, logged under a new 'loot' movement kind,
  and the expedition message names the item. The peaceful pool was
  rebalanced so every weight reads directly as its final
  per-expedition percentage — dark matter 21.59%, nothing 16.50%,
  items 10.36%, delay 6.60%, resources 6%, ships 6%, speed-up 2.42%,
  merchant 0.35%, black hole 0.18% — summing to 70, the peaceful
  share of the 30% gate.
* The Best Picture Of The Universe contest (fork-original,
  best-effort, NOT documented upstream): the super-nova photo, the
  rarest shout in the game, now also records an entry in a contest
  table, and a daily 00:05 draw picks one photographer at random,
  grants them a random catalog item with the auction's tier split
  under a new 'contest' movement kind, and announces the winner and
  the prize in the public chat. The photo shout itself was dialed
  down — the nothing weight falls from 22.004 to 16.503, about 1.47%
  down to 1.10% per expedition — and the freed points more than
  double the item finds, from 4.857 to 10.358.
* Passive Dark Matter production (fork-original, best-effort, NOT
  documented upstream): every player regenerates 100 DM per hour. The
  regeneration command grants one amount per elapsed period with
  catch-up for missed periods and advances the timestamp by whole
  periods, so the faucet stays aligned instead of drifting low and
  dropping grants after scheduler downtime. The admin settings
  overlay shows sub-daily periods in hours instead of '0 days'.
* The unit production queue is capped at five items, like the building
  queue (fork-original, best-effort, NOT documented upstream): ship
  orders used to stack indefinitely — collector economies ran
  20+-order backlogs, about a day of shipyard time, while nothing
  else could be queued. A sixth order is now rejected with the same
  message the building queue uses.

Bots
----
* Military ambition scales with the general score (fork-original,
  best-effort, NOT documented upstream): the combat defense bar and
  the standing fleet target multiply by one plus the general score
  over 100k, so the stronger a bot gets the more defenses and fleets
  it aims for — and since every build feeds the score, the yard never
  truly finishes. The profile biases rise with it: the collector
  doubles from 0.9 to 1.8 (the bunker identity), the general rises
  from 0.25 to 0.5 and the discoverer from 0.4 to 0.8. A migration
  resyncs the live personalities — live generals were created at the
  old 0.0 base, where doubling would have stayed zero. The flat floor
  still gates the dome and ABM depth layer, and the moon garrison
  rides half the scaled bar.
* The defense ladder funds partial batches: a strong tier the purse
  only partly affords still wins over dropping to a cheaper one — the
  wallet orders the strongest tier's full batch when it stretches that
  far, and otherwise a partial order of however many units it does
  afford. Only unmet research and shipyard gates, or a purse that
  cannot fund even one unit, fall through to the next cheaper tier.
* Salvage-first raiding: general-class bots hold their raids — attack
  fleets and the missile volley after a lost sim alike — until they
  own at least one recycler resting across their planets and moons,
  because a raid without recyclers turns every kill into a debris
  field nobody harvests. The resting recycler then rides the strike
  fleet as escort, so the battlefield is looted the hour the fight
  ends; the standing salvage corps builds the first hull
  independently, so the unlock path never deadlocks.
* Production discipline across the board: spy probes hit a hard stock
  cap (bots.war.spy.probe_hard_cap, default 25, counting stock,
  pending orders and probes in flight alike); crawler builds roll a
  0.35 dice (bots.harvest.crawler_build_chance) and need 100 positive
  power headroom (bots.harvest.crawler_min_energy), with pending
  orders counting toward the usable cap; and bots keep a single
  research in the queue while hyperspace drive and graviton join the
  priority list and caps — both gate the battlestar-class and
  deathstar hulls, yet the whole population had sat at level 0 on
  them forever.
* Recycling got wave-sized: emergency replacement batches ride the
  field size (a one-hold wreck orders one hull, not a flat three);
  the per-visit mission cap rises to 5 with a fleet-slot check up
  front; waves already in the air over the bot's own yard are no
  longer duplicated; and the rumor mill (bots.recycle.peek_chance,
  default 0.2) lets a visit occasionally hear where the galaxy's
  wreckage is richest and add the biggest live debris field in range
  as a job.
* Bots strip confirmed-empty AFK farms with cargo ships only: when
  the latest deep espionage report shows both ships and defenses at
  zero, the war fleet stays home and the transport bank flies the
  loot run alone. Shallow intel never qualifies, and targets with
  reported defenses, active accounts or no cargo bank fall through to
  the standard strike-fleet path unchanged.

Bug Fixes
---------
* Shield domes stay one-per-planet: the cap counted delivered stock
  only, so two domes of one type could be ordered back-to-back while
  the first was still in the shipyard — two live collector worlds
  carried duplicate small domes from exactly that race. Queued orders
  now count toward the cap (the way the missile silo already counts
  queued IPM and ABM), and the bot depth policy never orders a second
  dome of a kind it already holds.

0.17.8
======
December 18, 2026

Features
--------
* Safety-net sweeper for overdue fleet missions (fork-original,
  best-effort, NOT documented upstream): missions resolve lazily on the
  owner's next tick, so accounts that stop ticking — dormant players,
  bots on population hiatus — left attacks, transports and espionage
  probes parked past their arrival time, sometimes for weeks, and
  because nothing ever attempted them the failure quarantine never
  engaged either. The new spaceshelf:scheduler:process-overdue-missions
  command (every five minutes) sweeps accounts whose missions are more
  than 15 minutes overdue through the exact processing path a normal
  tick uses — row locks, savepoint isolation and the three-strike
  quarantine included — oldest backlog first, capped at 50 accounts per
  run. Readiness mirrors the engine's own rule (arrival plus holding
  time), and a swept mission resolves against current state, the same
  behaviour as any late tick.
* Daily purge of inactive accounts (fork-original, best-effort, NOT
  documented upstream): the 35-day deletion window only ever applied to
  bots, so abandoned human accounts — and test artifacts from suite
  runs — piled up forever, some of them sitting on the public
  highscores. The new spaceshelf:scheduler:purge-inactive-accounts
  command (04:30, after the 04:00 bot population pass) permanently
  deletes non-admin accounts with no web activity for
  accounts.inactive_delete_days (default 35, matching the bot deletion
  window), measured from registration for accounts that never logged
  in. Bots keep their own lifecycle via BotPopulation.

Bug Fixes
---------
* Salvage corps prerequisite research now runs ahead of the lab
  discipline floor: the floor (any line at level 7 keeps the lab at 8)
  paused the whole research phase — including the salvage corps
  prerequisite errand — so a gated bot with lab 6 could not research the
  shielding technology its recycler path required, and the stall could
  stretch indefinitely while probe spam kept draining crystal. The
  floor still paces the normal priority list as before.
* Every test runs in a rolled-back transaction: the suite shared the
  live database with no isolation and unit-test settings writes
  persisted — a suite run had silently reverted the admin-tuned defense
  repair rate — while test users, planets and messages accumulated in
  the live database. The base TestCase now wraps every test in
  DatabaseTransactions, so the suite can never change the live server.

Bots
----
* Fleet policy is now per behavior profile: collectors turtle with
  cruisers, battleships and rare deathstars, generals hunt with the
  full heavy line and discoverers balance the heavy and light lines.
  The draw respects the class-ship stock caps, the standing transport
  bank switches to large cargos once shipyard 4 and combustion drive 6
  are met (ten times the hold per queue slot), and the recycle standby
  target rises from 2 to 4. Generals keep a token planetary defense
  bias (0.25) but under the new defense_depth_min_bias (0.3) never
  build the dome/ABM depth layer, reserving the missile silo for the
  interplanetary bank.
* Scouting became a trickle instead of a treadmill: probe builds are
  paced by a 0.25 dice rather than refilled below target every visit
  (losses to counter-espionage were an economy-wide crystal drain),
  intel ages out after 24 hours instead of 12, a quarter of visits skip
  scouting outright, and the probe choices lean to lone pings and
  textbook 2s. Per-profile scouting activity: collector 0.3,
  discoverer 0.7, general 1.0.
* Recyclers clear debris on their own planets before travel runs and
  chase remembered battlefields up to 170 systems out (same galaxy).
  The no-peeking design is untouched: bots still only chase fields
  their own battle or spy reports remember (at most 6 hours old).

0.17.7
======
December 14, 2026

Features
--------
* Defense repair rate becomes an admin-setting knob (fork-original,
  best-effort, NOT documented upstream): the post-battle chance each
  destroyed defense rebuilds for free — vanilla 70%, lifted to 85% when
  the defending planet owner has an Engineer officer — was only
  settable through the settings table, with no admin field, seeder or
  config default anywhere. It now sits on the admin server-settings
  page next to the debris-field rates (0/30/50/70/85/100%), and writes
  are clamped into 0..100. A wild 100% had silently restored every
  destroyed defense after every battle, so attacks appeared to destroy
  nothing.

Bug Fixes
---------
* Parked ACS Defend fleets no longer duplicate when they intercept an
  espionage or moon destruction wave: the battle handler spawned a
  full-load return mission per interception wave without deactivating
  the parked mission, so every later spy wave added another return row
  and each return landed its own copy of the fleet. A live incident
  duplicated a 1,376-light-fighter fleet 8x onto a single planet and
  inflated the military highscore with the in-transit copies. The
  interception now updates the parked mission's unit counts and
  proportional resources in place, and the hold-expiry arrival creates
  the single official return.

0.17.6
======
December 11, 2026

Features
--------
* Ion technology grants cruisers and ion cannons +1% attack per level
  (fork-original balance tweak, best-effort, NOT documented upstream):
  mirrors the laser-tower/laser-tech rule, stacks with the weapon
  technology bonus through the same property path, and both battle
  engines pick it up — display, PHP and Rust combat included.
* Plasma technology grants bombers and plasma turrets +1% attack per
  level: the same rule as the ion tweak, for the plasma tier.

Bots
----
* Bots join the hourly auctioneer (fork-original, best-effort): a 10%
  participation roll per item decides who shows up for a round, a
  showing account always bids the minimum amount that takes the lead,
  and no bid commits more than 25% of the bot's stockpile.
* Bots spend what they win at the auction house: resource boosters go
  on the best production planet, queue robots are only spent when the
  matching queue is at least as long as the robot's reduction (a
  6-hour robot is never burned on a 30-minute job), and a bot bids at
  most once per calendar day.
* Salvage corps bots lift the research-lab floor until the recycler
  shielding prereq is researchable — a fix for a hard dead end:
  shielding 2 sits behind lab 6, but the highest-research lab pacing
  only ever asked for lab 3, so the whole bot population sat at zero
  recyclers. The nudge's shielding orders failed their requirement
  check and the corps trickle queued recycler builds the engine
  silently rejected, visit after visit. The lab now climbs to the
  highest lab requirement among the recycler's still-missing prereqs,
  priced above the economy line while it binds.
* Research discipline: a research line at level 5 keeps the lab at 6,
  a line at level 7 keeps it at 8. While the lab lags the floor no
  additional research is scheduled and the lab wins queue slots over
  the economy line; the visit the floor is met, the research list
  leads again.
* Infrastructure priority: once a planet's solar plant passes level
  17 the power grid counts as sorted and the build order shifts to the
  infrastructure trio — robot factory, shipyard, research lab — while
  they sit below their pacing targets; economy drops to second
  priority. The red power bar still wins everything.
* Infrastructure maturity: once robot factory, shipyard and research
  lab all reach level 9 the trio stops being a priority build —
  further levels drop back to plain pacing scores — and the visit
  flips: research, fleet and defense run before the economy structures
  and claim the stockpile first (queued orders charge at queue time).
  The infrastructure is standing; the fleet is not.

0.17.5
======
December 08, 2026

Features
--------
* Alliance classes (Milestone D port, fork-original, best-effort, NOT
  documented upstream): three mutually exclusive classes per alliance —
  Warrior (fleets to alliance bodies +10% speed, +1 effective combat
  level stacking with the personal General class, whole-system spy
  dispatch), Trader (+10% cargo speed, +5% production, +10% storage) and
  Researcher (+5% size on newly colonised planets, +10% expedition speed,
  whole-galaxy sensor phalanx scans). One free selection once the
  alliance is 14 days old, paid changes for 500,000 dark matter, and
  departure-time speed snapshots so class changes never alter in-flight
  durations. Galaxy page shows class badges and hosts the operations.
* Auctioneer (Milestone C port, fork-original, best-effort): hourly
  universe-wide auction rounds (GMT+8) selling the official 2021 item
  set — resource production boosters (+10/20/30% for 7 days) and
  building/research/unit queue-reducer robots in bronze/silver/gold
  tiers. Bids are paid with resources drawn from several celestial
  bodies; won/outbid game messages included.
* Import-export merchant (Milestone C port, fork-original, best-effort):
  one sealed offer per account per day (bronze/silver/gold roll), paid
  with resources plus positive honor, two dark-matter rerolls and
  midnight auto-claim of paid-but-unclaimed cargo.
* Techtree: server-side layout engine replaces the client-side column
  grid — node positions, orthogonal SVG edge routes with row gutters and
  localized property tooltips are computed on the server.

Bug Fixes
---------
* ACS defending fleets now resolve shield/attack/hull from their own
  owner's tech and character class instead of the garrisoned planet's
  owner's.
* users.lang widened from varchar(2) to varchar(16) so regional locale
  codes (e.g. zh-TW) survive a round-trip; new registrations store the
  visitor's locale instead of hardcoded 'en'.
* Fleet mission type 2 renders the localized "ACS Attack" label instead
  of a hardcoded "Attack" in event lists and tooltip summaries.
* Universe chat widget opens scrolled to the latest message on initial
  page load (the 3-day window renders oldest-first, so it used to open
  at the top); the 20s poller already re-pinned to the bottom.

Other
-----
* Bots: recycler research prereqs — once the colony gates (impulse 3,
  espionage 4, astrophysics 1) are open, the research brain pulls
  combustion drive 6 + shielding technology 2 to the front of the list
  while the salvage corps policy is active. Previously the priority list
  parked shielding behind ~100 levels of economy tech, so the whole bot
  population sat at shielding 0 and the standing corps dice silently
  evaporated against an unbuildable ship.
* README: full setup guide (requirements, .env reference, bot seeding,
  admin roles, dev commands).

0.17.4
======
December 08, 2026

Highscore
---------
* Highscore pipeline switched to a vanilla-style daily midnight snapshot:
  scores, alliance totals and ranks are all generated together at 00:00
  (the rank pass used to run every five minutes)
* Movement indicator (fork-original, best-effort): each rank cell shows an
  up/down arrow versus the previous daily snapshot (new nullable
  `prev_*_rank` columns; excluded players get a zeroed baseline)
* Military sub-highscores (built/destroyed/lost/honor) no longer show
  empty rows at the top: new players get placeholder subtype ranks again,
  and NULL-rank rows now sort to the bottom defensively
* Alliance info opens in the in-game overlay window (same dialog as
  diplomacy/galaxy) from the galaxy tooltip and from both highscore
  lists, instead of a new browser tab or popup window

Bots
----
* Farm doctrine: bots prefer AFK accounts (inactive 7+ days) as targets
* Far-hunt ring for aggressive raiders, with recycler debris escort
* Bots scout upward at wealthier players; spy drones pinned out of attack
  fleets
* Harvest missions may target coordinates without a debris field
* Victimization alliance founding path for repeatedly attacked bots
* War-AI bug review recorded in TODO.md (ACS join gating gap + cleared
  items)

Performance
-----------
* Messages: single GROUP BY unread counts, bulk mark-viewed, keyset
  pagination context, read-path reloadCache
* Highscore: 30-day snapshot window for stat timelines + 5-minute
  page-level cache
* Colonisation: occupancy probe per system instead of per position;
  chunked dark-matter regeneration
* planet_moves due-scan index; online-contacts badge counted in SQL

Documentation
-------------
* Quick-win perf items marked as shipped in TODO.md

0.17.3
===========
November 30, 2026

Features
--------
* Expedition finds now scale with time in deep space (fork-original rule):
  +10% per holding hour beyond the first, applied to resource and ship finds
  only. Server knob: `expedition_duration_bonus_per_hour` in admin server
  settings (set 0 for vanilla behavior)
* Recycler bot policy: intel-bound battlefield salvage, standing recycler
  corps, moon harbors, richest-first targeting, recyclers evacuate in
  fleet-save, humanized mistake dice
* Espionage humanization: intel-bound raid sims, probe-count lottery,
  intel TTL/scan drift, gamble dice
* 5% cross-galaxy colonisation dice for bot expansion
* Per-player leaderboard opt-out (users.hide_from_highscore); lists and
  graphs respect it for humans, bots and admins
* Top-menu Support link points at the GitHub issue tracker

Bug Fixes
---------
* Allow unsafe-eval in CSP so legacy eventbox timers work again
* Escape BBCode parser input and add baseline security headers
* Restore Cloudflare-forwarded scheme clobbered by the nginx hop
* Follow the served scheme everywhere (no mixed content)

Other
--------
* Highscore perf: indexed rank columns + unique highscores.player_id
* Introduce COMPLETED.md archive for fully shipped TODO portions
* Live demo linked from README (demo.erathia.org)
* Dependency updates: laravel/framework, fortify, vite, pao


0.17.2
===========
November 30, 2026

Features
--------
* Directives chapter IV: defense-structures missions
* Military highscore sub-categories: lost / built / destroyed / honor
* Daily score & ship-usage timeline charts on the highscore page
* Diplomacy layer (D-1..D-10): account-pair neutral/war states, war
  declared by victims after attacks, war-aware bot targeting, galaxy
  diplomacy icon + overlay window, attack blocking on alliance members,
  invitation system, bot alliance founding with themed identities, join
  gates and application auto-review, periodic leave rolls, ally garrisons
  and joint ACS raids
* Public universe chat on the overview page (scrollable 3-day window with
  timestamps, war/moon/expedition announcements)

Bug Fixes
---------
* Wrench icon no longer sticks after builds finish on inactive planets
* Outbound fleet event row shows destination coordinates again
* Stats timeline box placement fixes on overview and highscore pages
* Recycle queue worker every 2 minutes so deploys reach it (docker)
* Missing CSRF token returns a JSON rejection instead of HTTP 500
* Commanding Staff benefit icons reflect the 5/5 state
* Wire the Delete Alliance button and fix the vanilla JS this-binding
  that kept Delete/Pass-on from working in the browser

Other
--------
* Score-history snapshot refreshed hourly by the scheduler
* Diplomacy & bot alliance design plan documented
* Dependency updates: laravel/framework, php 8.6.0-fpm, reverb, tinker


0.17.1
===========
November 23, 2026

Features
--------
* Laser defense tower scaling documented in the laser technology tooltip
* Bots claim pending rewards on heartbeat like active players
* Admin: show all active fleet missions on the server administration page
* Bot population lifecycle: hiatuses, retirements and pool top-up

Bug Fixes
---------
* Free the Rust battle result after use, fixing a per-battle FFI leak
* Bots lead research priority with the vanilla expansion chain
* Reserve heartbeat appointments at dispatch to stop double play
* Bots raid with the smallest sufficient fleet, not the whole navy
* Bot fleet-save sees ACS attacks and attempts on a dice roll
* CSRF-guard the GET planet-move cancel route; drop request-dump logging

Other
--------
* Patch stack CVEs: PHP 8.5.13, MariaDB 11.4 LTS, pinned images
* Test runner dependency updates (pest/paratest/phpunit/collision)
* PHPStan baseline for 7 inherited Guzzle template-type errors
* Remove CODEOWNERS, code of conduct, contributing and agent instruction
  files


0.17.0
===========
November 19, 2026

Features
--------
* Directives quest system with chapters I & II (upstream #843), plus
  resource-collection missions for Directive I and Directive III, the
  science chapter
* Functional Starter Aid rewards on /rewards

Bug Fixes
---------
* Account for the colony-slot cap in colonise actions (#1516)
* Current planet selection stored per session (#1288)
* Character class shown in espionage reports (#1188)
* Allow tear-down when dependent objects are completed (#1624/#1625)
* Chat: Reverb config from cached config, reconnect + polling fallback,
  stop re-sending messages on NOT_AUTHORIZED reply (#1645/#1646/#1651)
* Fleet event tooltips labeled by ownership, not hardcoded "Own fleet"
  (#1216)
* Remove stale hardcoded data-raw mock metadata from battle reports (#1561)
* Auto-select Recycle mission when it is the only available one (#1514/#1541)
* Space Dock opens from the Facilities menu shortcut on planets (#1539/#1542)
* Class-page padding no longer leaks into the fleet event widget (#1004)
* Battle report loot and debris tooltips show (upstream #296)
* Incoming foreign fleet intel gated by espionage technology
* Building queue charges resources at queue time like vanilla OGame
* Keep planet power balance non-negative in the bot economy brain
* Directives overlay: dock the Claim All bar and keep completed progress
  sticky

Other
--------
* Issue audits logged against the TODO ledger (#307, #1168, #1513, #305,
  #1538 — no action needed)


0.16.0
===========
November 18, 2026

Features
--------
* First SpaceShelf release: OGameX base rebranded as SpaceShelf
* Autonomous bot players (phases 0-6): heartbeat scheduler, economy brain,
  Collector/General/Discoverer personalities, random human-looking planet
  names, fleet growth (transports, recycling, crawlers), war & spy AI,
  expedition loop, class-ship production with the Pathfinder expedition
  bonus, admin bots page and tuning report
* Bot defense depth: shield domes, missile silos and ABM stock; moon play
  with facility line, garrison and transport funding
* Bot humanization: build-loop habits, transport banks, fusion priority,
  standing fleet as a hull mix, interplanetary missile strikes for
  aggressive personalities
* Officer system: hire officers with Dark Matter from the premium page,
  hire buttons inside officer cards, colored top-bar icons when hired,
  profile-based officer upkeep for bots
* Engineer officer halves surviving defense losses
* Expedition rewards rebalanced with astrophysics research scaling
* Laser defense towers scale attack with laser technology research
* Ambient CSS motion for planets, moons and the overview header
* Mission event list shown expanded by default
* TODO.md tracking engine feature gaps and the bot AI roadmap

Bug Fixes
---------
* ACS: combat reports delivered to all union members, first-round-wipe
  dedupe, Reaper-collected debris split between members instead of
  dropped, docked ACS Defend ships counted for counter-espionage (#1639/#1640)
* ACS battle reports list each participating fleet separately
* Expedition battle reports hint Pathfinders instead of Recyclers for
  deep space debris
* Research and unit queue completion made atomic with DB transactions
* Fleet mission processing failures isolated with poison-pill quarantine
  (upstream #1641)
* Production factor applied as an exact ratio; fusion burn exempt
  (#1660/#1661)
* Wreck field lookup scoped to the owning player (#1537)
* Admin-role accounts protected from hostile targeting (#1203)
* Escape user-controlled names in messages, closing a stored XSS (#1648)
* Chat: alliance membership required for history paging (#1644), refAuthor
  typo fix (#1650), send endpoint throttled (#1647)
* WebSocket origins restricted to the game host (#1649)
* Espionage reports stay readable when the reported player was deleted
* Scheduler, queue and reverb PHP run as www-data (upstream #1642)

Other
--------
* Shop tab and skyscraper banner removed from the in-game layout
* Upstream deploy and PR preview workflows removed (fork has no such
  runners; deployments are manual)
* Player deletion bulk-deletes fleet missions
* Directives quest-system implementation plan documented


0.15.0
===========
October 22, 2026

Other
--------
* Upstream OGameX release, inherited at fork inception — see
  https://github.com/lanedirt/OGameX/releases for its release notes


0.14.0
===========
May 11, 2026

Other
--------
* Upstream OGameX release, inherited at fork inception


0.13.0
===========
December 22, 2025

Other
--------
* Upstream OGameX release, inherited at fork inception. Releases 0.1.0
  through 0.12.0 likewise predate the SpaceShelf fork; their history is
  preserved in this repository's tags
