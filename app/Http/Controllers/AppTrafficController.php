<?php

namespace App\Http\Controllers;

use App\Models\App;
use App\Traffic\TrafficMonitor;
use Illuminate\Http\JsonResponse;

/**
 * How the app's releases have been doing over the last half hour, from the requests nginx
 * proxied: the Traffic card on the Usage tab. Read-only.
 */
class AppTrafficController extends Controller
{
    public const WINDOW_SECONDS = 1800;

    public const STEP_SECONDS = 30;

    public function show(App $app, TrafficMonitor $monitor): JsonResponse
    {
        abort_unless($app->setup_step === null, 404);

        $to = (int) now()->timestamp;
        $from = $to - self::WINDOW_SECONDS;

        return response()->json(['from' => $from, 'to' => $to, 'step' => self::STEP_SECONDS, 'releases' => $monitor->releases($app, $from, $to, self::STEP_SECONDS)]);
    }
}
