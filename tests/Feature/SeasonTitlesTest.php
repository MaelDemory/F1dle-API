<?php

namespace Tests\Feature;

use App\Models\HistoricalDriver;
use App\Models\SeasonChampion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SeasonTitlesTest extends TestCase
{
    public static function rounds(): array
    {
        return [[1, 0], [2, 1]];
    }

    #[DataProvider('rounds')]
    public function test_only_final_standings_award_a_title(int $round, int $titles): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        foreach (['historical_drivers', 'season_champions'] as $table) {
            (require glob(database_path("migrations/*create_{$table}_table.php"))[0])->up();
        }
        $this->travelTo(Carbon::parse('1950-09-10'));
        Sleep::fake();
        $driver = ['driverId' => 'one', 'givenName' => 'Test', 'familyName' => 'Driver', 'nationality' => 'Italian'];
        $leader = ['Driver' => $driver, 'wins' => 1, 'points' => 8, 'position' => 1, 'Constructors' => [['name' => 'A'], ['name' => 'B']]];
        $unranked = ['Driver' => ['driverId' => 'two'] + $driver, 'wins' => 0, 'points' => 0, 'positionText' => '-', 'Constructors' => [['name' => 'B']]];
        $reserve = ['driverId' => 'three', 'givenName' => 'Test', 'familyName' => 'Reserve'];
        Http::preventStrayRequests();
        Http::fake([
            '*/drivers.json*' => Http::response(['MRData' => ['total' => 3, 'DriverTable' => ['Drivers' => [$driver, $unranked['Driver'], $reserve]]]]),
            '*/1950.json*' => Http::response(['MRData' => ['total' => 2, 'RaceTable' => ['Races' => [['round' => 1], ['round' => 2]]]]]),
            '*/1950/driverStandings.json*' => Http::response(['MRData' => ['total' => 2, 'StandingsTable' => ['StandingsLists' => [
                ['round' => $round, 'DriverStandings' => [$leader, $unranked]],
            ]]]]),
        ]);

        $this->artisan('historical-drivers:sync')->assertSuccessful();
        $this->assertSame($titles, SeasonChampion::count());
        $this->assertSame($titles, HistoricalDriver::where('driver_id', 'one')->value('championships'));
        $this->assertSame(3, HistoricalDriver::count());
        $this->assertSame(['A', 'B'], HistoricalDriver::where('driver_id', 'one')->first()->teams_history);
    }
}
