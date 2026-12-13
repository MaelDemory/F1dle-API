<?php

namespace Tests\Feature;

use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WeeklyRaceSyncTest extends TestCase
{
    private array $calls = [];
    private bool $failSeed = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
        ]);
        Http::preventStrayRequests();
        DB::statement('CREATE TABLE season_races (year INTEGER)');
        $calls = &$this->calls;
        $failSeed = &$this->failSeed;

        Artisan::registerCommand(new ClosureCommand('season-races:sync {--year=}', function () use (&$calls) {
            $calls[] = 'races:'.$this->option('year');
            DB::table('season_races')->insert(['year' => $this->option('year')]);
        }));
        Artisan::registerCommand(new ClosureCommand('historical-drivers:sync', function () use (&$calls) {
            $calls[] = 'history';
        }));
        Artisan::registerCommand(new ClosureCommand('drivers:seed-from-api {season?} {--from-history}', function () use (&$calls, &$failSeed) {
            $calls[] = $this->option('from-history') ? 'seed:history' : 'seed:api';

            return $failSeed ? 1 : 0;
        }));
    }

    public function test_weekly_sync_catches_up_once_and_resets_at_seven_on_tuesday_in_paris(): void
    {
        $run = ['races:2026', 'history', 'seed:history'];
        $this->travelTo(Carbon::parse('2026-06-09 06:59', 'Europe/Paris'));
        $this->artisan('app:sync-weekly')->assertSuccessful();
        $this->assertSame($run, $this->calls);
        $this->artisan('app:sync-weekly')->assertSuccessful();
        $this->assertSame($run, $this->calls);

        $this->travelTo(Carbon::parse('2026-06-09 07:00', 'Europe/Paris'));
        $this->artisan('app:sync-weekly')->assertSuccessful();
        $this->assertSame([...$run, ...$run], $this->calls);

        $this->travelTo(Carbon::parse('2026-06-10 07:00', 'Europe/Paris'));
        $this->artisan('app:sync-weekly')->assertSuccessful();
        $this->assertSame([...$run, ...$run], $this->calls);
    }

    public function test_before_the_first_race_the_previous_grid_is_preserved(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05 07:15', 'Europe/Paris'));
        $calls = &$this->calls;
        Artisan::registerCommand(new ClosureCommand('season-races:sync {--year=}', function () use (&$calls) {
            $calls[] = 'races:'.$this->option('year');
        }));

        $this->artisan('app:sync-weekly')->assertSuccessful();
        $this->assertSame(['races:2027'], $this->calls);
        $this->assertSame('2027-01-05', Cache::get('app:last-weekly-sync'));
    }

    public function test_failure_rolls_back_and_allows_retry(): void
    {
        $this->failSeed = true;
        $this->artisan('app:sync-weekly')->assertFailed();
        $this->assertDatabaseCount('season_races', 0);
        $this->assertFalse(Cache::has('app:last-weekly-sync'));

        $this->failSeed = false;
        $this->artisan('app:sync-weekly')->assertSuccessful();
        $this->assertDatabaseCount('season_races', 1);
        $this->assertTrue(Cache::has('app:last-weekly-sync'));
    }

    public function test_another_sync_in_progress_is_skipped(): void
    {
        $lock = Cache::lock('app:weekly-sync', 3600);
        $this->assertTrue($lock->get());
        $this->artisan('app:sync-weekly')->assertSuccessful();
        $this->assertSame([], $this->calls);
        $this->assertFalse(Cache::has('app:last-weekly-sync'));
        $lock->release();
    }
}
