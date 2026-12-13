<?php

namespace Tests\Feature;

use App\Models\HistoricalDriver;
use App\Models\SeasonRace;
use Tests\TestCase;

class HigherLowerTest extends TestCase
{
    public function test_career_stats_count_distinct_grands_prix_and_refresh_after_sync(): void
    {
        config([
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
        ]);
        foreach (['historical_drivers', 'season_races'] as $table) {
            (require glob(database_path("migrations/*create_{$table}_table.php"))[0])->up();
        }

        $profile = ['given_name' => 'A', 'family_name' => 'Driver', 'nationality' => 'French'];
        $driver = HistoricalDriver::create(['driver_id' => 'a', 'total_wins' => 1] + $profile);
        HistoricalDriver::create(['driver_id' => 'reserve'] + $profile);

        $race = ['round' => 1, 'race_name' => 'GP', 'circuit_name' => 'Circuit', 'circuit_id' => 'test'];
        $result = ['Driver' => ['driverId' => 'a'], 'grid' => '1', 'position' => '3'];
        SeasonRace::create(['year' => 2025, 'date' => '2025-03-01', 'results' => [$result, $result]] + $race);

        $this->getJson('/api/higher-lower')->assertOk()->assertExactJson([[
            'driverId' => 'a', 'givenName' => 'A', 'familyName' => 'Driver', 'nationality' => 'French',
            'firstSeason' => 2025, 'lastSeason' => 2025, 'wins' => 1, 'entries' => 1, 'podiums' => 1, 'poles' => 1,
        ]]);

        $driver->update(['total_wins' => 2]);
        $this->getJson('/api/higher-lower')->assertJsonPath('0.wins', 2);

        $result['grid'] = '2';
        $result['position'] = '4';
        SeasonRace::create(['year' => 1999, 'date' => '1999-03-01', 'results' => [$result]] + $race);
        $this->getJson('/api/higher-lower')->assertJsonPath('0.entries', 2)
            ->assertJsonPath('0.firstSeason', 1999)->assertJsonPath('0.lastSeason', 2025)
            ->assertJsonPath('0.podiums', 1)->assertJsonPath('0.poles', 1);
    }
}
