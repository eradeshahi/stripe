<?php

namespace App\Http\Controllers;

use App\Billing\Support\HealthCheck;
use Illuminate\Http\JsonResponse;

/** Public probe: pass/fail per check only; counts stay behind `billing:health`. */
class HealthController
{
    public function __invoke(HealthCheck $health): JsonResponse
    {
        $report = $health->report();
        $report['checks'] = array_map(fn (array $check) => $check['ok'], $report['checks']);

        return response()->json($report, $report['status'] === 'ok' ? 200 : 503);
    }
}
