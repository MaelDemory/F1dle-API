<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\HistoricalDriver;
use App\Models\SeasonRace;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class HigherLowerController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $revision = SeasonRace::selectRaw('COUNT(*) AS races, MAX(updated_at) AS latest')->first();
        $stats = Cache::remember("higher-lower:{$revision->races}:{$revision->latest}", 3600, fn () => $this->raceTotals());

        $drivers = [];
        foreach (HistoricalDriver::get(['driver_id', 'given_name', 'family_name', 'nationality', 'total_wins']) as $driver) {
            if (isset($stats[$driver->driver_id])) {
                $drivers[] = [
                    'driverId' => $driver->driver_id,
                    'givenName' => $driver->given_name,
                    'familyName' => $driver->family_name,
                    'nationality' => $driver->nationality,
                    'wins' => (int) $driver->total_wins,
                ] + $stats[$driver->driver_id];
            }
        }

        return response()->json($drivers);
    }

    private function raceTotals(): array
    {
        $totals = [];
        foreach (SeasonRace::select('id', 'year', 'results')->lazyById(50) as $race) {
            $year = (int) $race->year;
            $entries = [];
            foreach ($race->results as $result) {
                $id = $result['Driver']['driverId'];
                $position = (int) ($result['position'] ?? 0);
                $entries[$id] ??= ['podiums' => 0, 'poles' => 0];
                if ($position >= 1 && $position <= 3) {
                    $entries[$id]['podiums'] = 1;
                }
                if ((int) ($result['grid'] ?? 0) === 1) {
                    $entries[$id]['poles'] = 1;
                }
            }

            foreach ($entries as $id => $entry) {
                $totals[$id] ??= ['firstSeason' => $year, 'lastSeason' => $year, 'entries' => 0, 'podiums' => 0, 'poles' => 0];
                $totals[$id]['firstSeason'] = min($totals[$id]['firstSeason'], $year);
                $totals[$id]['lastSeason'] = max($totals[$id]['lastSeason'], $year);
                $totals[$id]['entries']++;
                $totals[$id]['podiums'] += $entry['podiums'];
                $totals[$id]['poles'] += $entry['poles'];
            }
        }

        return $totals;
    }
}
