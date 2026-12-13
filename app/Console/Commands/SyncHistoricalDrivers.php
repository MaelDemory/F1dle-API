<?php

namespace App\Console\Commands;

use App\Models\HistoricalDriver;
use App\Models\SeasonChampion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

class SyncHistoricalDrivers extends Command
{
    protected $signature = 'historical-drivers:sync {--fresh : Truncate the table before syncing}';
    protected $description = 'Fetch all historical F1 drivers from Jolpica API and store aggregated stats in database';

    private const BASE_URL = 'https://api.jolpi.ca/ergast/f1';
    private const MAX_RETRIES = 5;
    private const FIRST_SEASON = 1950;

    private int $requestCount = 0;
    private int $delayMs = 2_000_000;

    public function handle(): int
    {
        $currentYear = now('Europe/Paris')->year;
        $this->info('Syncing historical F1 drivers from Jolpica API...');
        $this->info('Rate limit: ~500 req/h. Delay adapts automatically on 429.');
        $this->newLine();

        // 1. Fetch all drivers
        $this->info('1/3 Fetching all drivers...');
        $drivers = $this->fetchAllDrivers();
        if ($drivers === null) {
            $this->error('Failed to fetch drivers list.');
            return self::FAILURE;
        }
        $this->info(count($drivers) . ' drivers fetched.');
        $this->newLine();

        // 2. Fetch all season standings
        $this->info('2/3 Fetching season standings (1950-' . $currentYear . ')...');
        $history = $this->fetchAndAggregateStandings($currentYear, $drivers);
        if ($history === null) {
            return self::FAILURE;
        }
        [$statsMap, $champions] = $history;
        $this->newLine();

        // 3. Upsert into database
        $this->info('3/3 Saving to database...');
        if ($this->option('fresh')) {
            HistoricalDriver::truncate();
            $this->info('Table truncated.');
        }
        foreach ($champions as $year => $champion) {
            SeasonChampion::updateOrCreate(['year' => $year], $champion);
        }

        $bar = $this->output->createProgressBar(count($drivers));
        $bar->start();

        $saved = 0;
        foreach ($drivers as $driver) {
            $driverId = $driver['driverId'];
            $stats = $statsMap[$driverId] ?? null;
            $data = [
                'given_name'       => $driver['givenName'] ?? '',
                'family_name'      => $driver['familyName'] ?? '',
                'date_of_birth'    => $driver['dateOfBirth'] ?? null,
                'nationality'      => $driver['nationality'] ?? '',
                'permanent_number' => $driver['permanentNumber'] ?? null,
                'code'             => $driver['code'] ?? null,
                'total_wins'       => $stats['totalWins'] ?? 0,
                'total_points'     => round($stats['totalPoints'] ?? 0, 2),
                'championships'    => $stats['championships'] ?? 0,
                'seasons_active'   => $stats['seasons'] ?? 0,
                'first_season'     => $stats['firstSeason'] ?? 0,
                'last_season'      => $stats['lastSeason'] ?? 0,
                'last_team'        => $stats['lastTeam'] ?? null,
                'teams_history'    => $stats['teams'] ?? [],
            ];

            HistoricalDriver::updateOrCreate(
                ['driver_id' => $driverId],
                $data
            );

            $saved++;
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);
        $this->info("Done! {$saved} drivers synced ({$this->requestCount} API calls).");

        return self::SUCCESS;
    }

    private function fetchAllDrivers(): ?array
    {
        $drivers = [];
        $total = null;
        do {
            $offset = count($drivers);
            $page = $this->apiGet(self::BASE_URL . "/drivers.json?limit=100&offset={$offset}")['MRData'] ?? [];
            $total ??= (int) ($page['total'] ?? 0);
            $rows = $page['DriverTable']['Drivers'] ?? null;
            if ($total < 1 || ! $this->validPage($page, $rows, $offset, $total)) {
                return null;
            }
            foreach ($rows as $driver) {
                $id = $driver['driverId'] ?? null;
                if (! is_string($id) || $id === '' || isset($drivers[$id])
                    || ! isset($driver['givenName'], $driver['familyName'])) {
                    return null;
                }
                $drivers[$id] = $driver;
            }
            $this->line('  Fetched ' . count($drivers) . "/{$total} drivers...");
        } while (count($drivers) < $total);

        return $drivers;
    }

    private function validPage(array $page, mixed $rows, int $offset, int $total): bool
    {
        return is_array($rows) && array_is_list($rows)
            && (string) ($page['total'] ?? '') === (string) $total
            && (int) ($page['offset'] ?? $offset) === $offset
            && count($rows) === min(100, $total - $offset);
    }

    private function fetchStandings(int $year): ?array
    {
        $entries = [];
        $total = null;
        $round = null;
        do {
            $offset = count($entries);
            $url = self::BASE_URL . "/{$year}/driverStandings.json?limit=100" . ($offset ? "&offset={$offset}" : '');
            $page = $this->apiGet($url)['MRData'] ?? [];
            $total ??= (int) ($page['total'] ?? -1);
            $lists = $page['StandingsTable']['StandingsLists'] ?? null;
            $list = $lists[0] ?? [];
            $rows = $lists === [] ? [] : ($list['DriverStandings'] ?? null);
            $round ??= (int) ($list['round'] ?? 0);
            if (! $this->validPage($page, $rows, $offset, $total)
                || (int) ($list['season'] ?? $year) !== $year
                || (int) ($list['round'] ?? 0) !== $round) {
                return null;
            }

            foreach ($rows as $entry) {
                $id = $entry['Driver']['driverId'] ?? null;
                if (! is_string($id) || $id === '' || isset($entries[$id])
                    || ! is_numeric($entry['wins'] ?? null)
                    || ! is_numeric($entry['points'] ?? null) || ! is_array($entry['Constructors'] ?? null)) {
                    return null;
                }
                $entries[$id] = $entry;
            }
        } while (count($entries) < $total);

        return [$round, $entries];
    }

    private function fetchAndAggregateStandings(int $currentYear, array &$drivers): ?array
    {
        $calendar = $this->apiGet(self::BASE_URL . "/{$currentYear}.json?limit=100")['MRData'] ?? [];
        $races = $calendar['RaceTable']['Races'] ?? null;
        if (! is_array($races) || ! $this->validPage($calendar, $races, 0, count($races))) {
            $this->error('Incomplete race calendar.');
            return null;
        }
        $rounds = [];
        foreach ($races as $race) {
            $round = (int) ($race['round'] ?? 0);
            if ($round < 1 || isset($rounds[$round]) || (int) ($race['season'] ?? $currentYear) !== $currentYear) {
                $this->error('Invalid calendar round.');
                return null;
            }
            $rounds[$round] = $race;
        }

        $bar = $this->output->createProgressBar($currentYear - self::FIRST_SEASON + 1);
        $bar->start();
        $statsMap = [];
        $champions = [];

        for ($year = self::FIRST_SEASON; $year <= $currentYear; $year++) {
            $standings = $this->fetchStandings($year);
            if ($standings === null) {
                $this->error("Incomplete standings for {$year}.");
                return null;
            }
            [$round, $entries] = $standings;
            if ($year === $currentYear) {
                if (! $entries && (! $rounds || ($rounds[min(array_keys($rounds))]['date'] ?? '') >= now('Europe/Paris')->toDateString())) {
                    $bar->advance();
                    continue;
                }
                if (! isset($rounds[$round])) {
                    $this->error("Unexpected standings round for {$year}.");
                    return null;
                }
            }
            $complete = $year < $currentYear || $round === max(array_keys($rounds));

            foreach ($entries as $id => $entry) {
                $drivers[$id] ??= $entry['Driver'];
                $driver = $drivers[$id];
                if (! isset($driver['givenName'], $driver['familyName'], $driver['nationality'])) {
                    $this->error("Missing driver details for {$id}.");
                    return null;
                }
                $stats = $statsMap[$id] ?? [
                    'totalWins' => 0, 'totalPoints' => 0.0, 'championships' => 0,
                    'seasons' => 0, 'firstSeason' => $year, 'teams' => [],
                ];
                $stats['totalWins'] += (int) $entry['wins'];
                $stats['totalPoints'] += (float) $entry['points'];
                $stats['seasons']++;
                $stats['lastSeason'] = $year;
                foreach ($entry['Constructors'] as $team) {
                    if (empty($team['name'])) {
                        $this->error("Missing constructor for {$id} in {$year}.");
                        return null;
                    }
                    $stats['lastTeam'] = $team['name'];
                    if (! in_array($team['name'], $stats['teams'], true)) {
                        $stats['teams'][] = $team['name'];
                    }
                }
                if ($complete && (int) ($entry['position'] ?? 0) === 1) {
                    if (isset($champions[$year]) || empty($entry['Constructors'][0]['name'])) {
                        $this->error("Invalid champion for {$year}.");
                        return null;
                    }
                    $stats['championships']++;
                    $champions[$year] = [
                        'driver_id' => $id,
                        'given_name' => $driver['givenName'],
                        'family_name' => $driver['familyName'],
                        'nationality' => $driver['nationality'],
                        'constructor' => $entry['Constructors'][0]['name'],
                        'wins' => (int) $entry['wins'],
                        'points' => (float) $entry['points'],
                    ];
                }
                $statsMap[$id] = $stats;
            }

            if (! $entries || ($complete && ! isset($champions[$year]))) {
                $this->error("Missing standings or champion for {$year}.");
                return null;
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();

        return [$statsMap, $champions];
    }

    private function apiGet(string $url): ?array
    {
        Sleep::usleep($this->delayMs);

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            try {
                $this->requestCount++;
                $response = Http::timeout(30)->get($url);

                if ($response->successful()) {
                    $payload = $response->json();
                    return is_array($payload) ? $payload : null;
                }

                if ($response->status() === 429) {
                    $retryAfter = $response->header('Retry-After');
                    $waitSeconds = $retryAfter ? (int) $retryAfter : min(15 * $attempt, 60);
                    $this->delayMs = min($this->delayMs + 1_000_000, 10_000_000);

                    $this->newLine();
                    $this->warn("  429 Rate limited. Waiting {$waitSeconds}s, delay now " . ($this->delayMs / 1_000_000) . "s (attempt {$attempt}/" . self::MAX_RETRIES . ")");
                    sleep($waitSeconds);
                    continue;
                }

                $this->newLine();
                $this->warn("  HTTP {$response->status()} for: {$url}");
                return null;
            } catch (\Exception $e) {
                if ($attempt < self::MAX_RETRIES) {
                    $this->newLine();
                    $this->warn("  Request error: {$e->getMessage()} — retrying in 10s...");
                    sleep(10);
                    continue;
                }
                $this->newLine();
                $this->warn("  Request failed: {$e->getMessage()}");
                return null;
            }
        }

        $this->newLine();
        $this->error("  Max retries exceeded for: {$url}");
        return null;
    }
}
