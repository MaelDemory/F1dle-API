<?php

namespace App\Console\Commands;

use App\Models\SeasonRace;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SyncWeekly extends Command
{
    protected $signature = 'app:sync-weekly';
    protected $description = 'Refresh races, driver careers, world champions and the current grid once per week';

    public function handle(): int
    {
        $now = now('Europe/Paris');
        $due = $now->copy()->startOfWeek(Carbon::TUESDAY)->setTime(7, 0);
        if ($due->gt($now)) {
            $due->subWeek();
        }

        $lock = Cache::lock('app:weekly-sync', 3600);
        if (! $lock->get()) {
            return self::SUCCESS;
        }

        try {
            if (Cache::get('app:last-weekly-sync') === $due->toDateString()) {
                return self::SUCCESS;
            }

            DB::transaction(function () use ($due) {
                $year = $due->year;
                $this->runStep('season-races:sync', ['--year' => $year]);
                if (SeasonRace::where('year', $year)->exists()) {
                    $this->runStep('historical-drivers:sync');
                    $this->runStep('drivers:seed-from-api', ['season' => $year, '--from-history' => true]);
                }

                if (! Cache::forever('app:last-weekly-sync', $due->toDateString())) {
                    throw new RuntimeException('Failed to record weekly sync.');
                }
            });
            $this->info("Weekly sync completed for {$due->toDateString()}.");
            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function runStep(string $name, array $arguments = []): void
    {
        if ($this->call($name, $arguments) !== self::SUCCESS) {
            throw new RuntimeException("Weekly sync rolled back after {$name} failed.");
        }
    }
}
