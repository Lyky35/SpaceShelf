# 🚀 SpaceShelf

**SpaceShelf** is a browser-based space strategy MMO — a clone of [OGame](https://ogame.org) — built on the codebase of [OGameX](https://github.com/lanedirt/OGameX), an open-source OGame redesign powered by Laravel.

Colonize planets, build economies, research technologies, construct fleets, and battle rivals across the galaxy.

> ### 🌐 Current state demo
> !!! PLEASE DO NOT CREATE ACCOUNTS WITH CREDENTIALS THAT YOU USE ANYWHERE ELSE !!! 
>
> **https://demo.erathia.org** — play the latest build live.

## 📦 Based on OGameX


This project started as a direct clone of [`lanedirt/OGameX`](https://github.com/lanedirt/OGameX) (MIT-licensed), rebranded as **SpaceShelf**. Thanks to the OGameX team for the excellent foundation:

- Full game engine: planets, buildings, research, shipyard, defense, galaxy view, highscores, messages, chat
- Fleet missions (transport, colonization, espionage, attack, recycling, moon destruction, ACS)
- Battle engine with a high-performance Rust implementation (PHP FFI, ~200x faster than pure PHP)
- Moons, debris fields, wreck fields, space dock, expeditions, alliances, admin panel

The upstream is tracked as the `upstream` git remote to allow pulling future improvements.

## 🖥️ Setup guide

### Requirements

- **Docker** with the Compose plugin (`docker compose`) — the only hard requirement
- ~4 GB free disk for images/volumes (the Rust battle engine compiles on first build)
- Free ports: `80`/`443` (game), `8080` (phpMyAdmin), `3306` (database) — all changeable in `.env`

No PHP, Composer or Node.js installation needed on the host: everything runs inside the containers (PHP 8.6 FPM, MariaDB 11.4, nginx, queue worker, scheduler and a Reverb websocket server).

### 1. Get the code and configure the environment

```bash
git clone git@github.com:Lyky35/SpaceShelf.git spaceshelf
cd spaceshelf
cp .env.example .env
```

Open `.env` and adjust if needed:

| Setting | Default | Purpose |
|---|---|---|
| `HTTP_PORT` / `HTTPS_PORT` | `80` / `443` | Game web ports (host mapping) |
| `PHPMYADMIN_PORT` | `8080` | Database admin UI |
| `DB_EXTERNAL_PORT` | `3306` | MariaDB exposed on localhost |
| `APP_URL` | `http://localhost` | Canonical URL — set to the address players actually use |
| `FORCE_HTTPS` | `false` | Pin https regardless of incoming scheme |

If 80/443/3306 are taken on your machine, uncomment and change these before the first start.

### 2. Start everything

```bash
docker compose up -d --build
```

The first run can take **up to 10 minutes** (composer install + Rust battle engine compilation). Be patient. Subsequent starts take seconds; the container entrypoint automatically re-runs migrations and rebuilds caches on startup.

| Service | URL |
|---|---|
| Game | http://localhost (or your `HTTP_PORT`) |
| phpMyAdmin | http://localhost:8080 |

### 3. Create your account

Register at the game URL — the **first registered account becomes admin**. Manage roles from inside the app container:

```bash
docker compose exec spaceshelf-app php artisan spaceshelf:admin:assign-role {username}
docker compose exec spaceshelf-app php artisan spaceshelf:admin:remove-role {username}
```

### 4. (Optional) Add bot players

SpaceShelf ships an AI bot population: human-like brains with economy, research, colonisation, fleet, espionage and war policies, plus mistake dice so they play imperfectly. Seed some with:

```bash
# One bot; profile: collector | general | discoverer | mixed (default)
docker compose exec spaceshelf-app php artisan spaceshelf:bot:create --count=10 --profile=mixed
```

Bots act on their own once the scheduler is running: heartbeats tick every minute (each bot reschedules itself with randomized gaps), the population lifecycle runs daily at 04:00, and bot diplomacy every six hours. Tune behaviour in `config/bots.php`.

### Useful commands

Run artisan commands inside the app container:

```bash
# Reset DB and seed fresh (destroys all game data)
docker compose exec spaceshelf-app php artisan migrate:fresh --seed

# Run the test suite
docker compose exec spaceshelf-app php artisan test

# Static analysis / code style
docker compose exec spaceshelf-app ./vendor/bin/phpstan
docker compose exec spaceshelf-app ./vendor/bin/pint
```

### Development notes

- PHP files reload instantly in the app container; re-run `npm run build` (or let Vite rebuild assets) after frontend changes.
- Tests: `docker compose exec spaceshelf-app php artisan test`
- Static analysis: `docker compose exec spaceshelf-app ./vendor/bin/phpstan`

## 🔄 Upgrading from upstream

```bash
git fetch --unshallow upstream   # if cloned shallow, first fetch full history
git merge upstream/main          # resolve conflicts as needed
docker compose up -d --build --force-recreate --remove-orphans
```

The container entrypoint automatically re-runs migrations and rebuilds caches on startup.

## ⚠️ Disclaimer

This project is a non-commercial, fan-based learning project. All rights and concepts related to OGame are owned by **GameForge GmbH** — please support them by playing the official game at [ogame.org](https://ogame.org). SpaceShelf contains no OGame artwork or proprietary content from GameForge beyond what is present in the upstream OGameX project.

The SpaceShelf source code (OGameX-derived) is licensed under the MIT license — see [LICENSE](LICENSE).
