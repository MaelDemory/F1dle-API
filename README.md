# F1dle — API

Laravel API for **F1dle**, a Formula 1 guessing game inspired by Wordle. It
serves drivers, teams, world champions and race results out of MySQL.

This repository holds the API only. The React frontend lives in a separate
repository: **[MaelDemory/F1dle](https://github.com/MaelDemory/F1dle)** — that
is the publicly exposed app, and it proxies `/api/` through to here.

## Stack

Laravel 11 · PHP 8.2 · Eloquent · MySQL 8 · php-fpm + nginx

## Endpoints

| Route | Description |
|---|---|
| `GET /api/drivers` | Current-grid drivers |
| `GET /api/random` | Random driver from the current grid |
| `GET /api/historical-drivers` | Every driver since 1950 |
| `GET /api/random-historical-driver` | Random historical driver, no threshold |
| `GET /api/random-historical-winner` | Random historical driver with at least one win |
| `GET /api/teams` | Teams with logos |
| `GET /api/season-champions` | World champion per season |
| `GET /api/season-races/{year}` | Results for that season |
| `GET /metrics` | Prometheus metrics |
| `GET /up` | Health check |

**The controllers only ever read the database.** There is no fallback to the
Jolpica API at request time: an empty table returns an empty response. Seeding
is an explicit act.

## Example request

The frontend proxies API requests. This command selects three fields from the first driver in the response.

```sh
curl -fsS https://f1dle-md.fly.dev/api/drivers | jq '.[0] | {id_driver, name, team}'
```

Example output (the grid changes each season)

```json
{"id_driver": 1, "name": "Antonelli", "team": "Mercedes"}
```

## Getting started

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve           # http://localhost:8000
```

## Seeding

```bash
php artisan app:seed --with-stats     # drivers, historical drivers, champions
php artisan season-races:sync         # race results (~1 h)
```

> `--with-stats` is not optional in practice. Without it, `entries`, `pole`,
> `podium` and `fastest_laps` stay at 0 for the whole grid, and the game shows
> "0 entries" for every driver.
>
> The Jolpica API is capped at roughly 500 requests per hour. **Never run two
> seed commands at once**: the resulting 429s leave drivers at 0 with nothing
> more than a warning. `season-races:sync` writes with `updateOrCreate` and
> accepts `--year=`, so interrupting it is safe and a targeted re-run is
> possible.

Data comes from [the Jolpica/Ergast API](https://api.jolpi.ca/ergast/f1).

## Full documentation

Project-wide documentation lives in the frontend repository, under
[`docs/`](https://github.com/MaelDemory/F1dle/tree/main/docs) — it covers both
repositories, and is written in French:

- **[PROJECT.md](https://github.com/MaelDemory/F1dle/blob/main/docs/PROJECT.md)**
  — features, architecture, API, seeding, deployment
- **[DEPLOY.md](https://github.com/MaelDemory/F1dle/blob/main/docs/DEPLOY.md)**
  — Fly.io procedure, secrets, known pitfalls

That repository also carries the `docker-compose.yml` that brings up the whole
stack, and it expects this repository checked out as a sibling directory named
`F1dle-API`.

## Weekly data refresh

After the initial seed, `php artisan app:sync-weekly` refreshes the current
season's results, historical driver careers, completed driver championships,
teams and current driver statistics. Before the first race, the previous
grid stays available. A database lock prevents concurrent runs. A failed
step rolls back the changes and leaves the week eligible for retry.

Local Docker Compose sets `WEEKLY_DATA_SYNC=true` and `CACHE_STORE=database`.
At startup and hourly, the job checks whether the most recent Tuesday at
07:00 Europe/Paris has been processed. The marker survives restarts.
To repair a past season independently, run
`docker compose exec api php artisan season-races:sync --year=2025`.

### Fly.io

The independent `f1dle-weekly` Machine in `f1dle-api-md` uses the API image
with command `weekly`, no services, hourly schedule, restart policy `no`,
the API's database environment and `CACHE_STORE=database`. It exits before
connecting to MySQL outside Tuesday 07:00–09:59 Paris time. The 08:00 and
09:00 hours allow retries. The first successful run records the week.

After deploying changes to sync code, update the standalone Machine with the
same image as the API. Check the image tag and Machine ID with `fly status`.

```bash
fly status -a f1dle-api-md
fly machine update 832e3ef7d3e418 -a f1dle-api-md --image "registry.fly.io/f1dle-api-md:deployment-${TAG:?set TAG first}" --yes
fly logs -a f1dle-api-md --machine 832e3ef7d3e418 --no-tail
```
