<?php

namespace App\Http\Controllers;

use App\Host\HostUpdates;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Which updates of nginx, PHP and Docker are waiting, and which services still run a replaced
 * program. The page only reads the last answer (a queued job refreshes it every hour, or on
 * request); CommyPanel never installs an update or restarts a service for anyone.
 */
class ServerUpdatesController extends Controller
{
    public function index(HostUpdates $updates): Response
    {
        $page = $updates->forPage();

        return Inertia::render('server/updates', [
            'error' => null,
            'snapshot' => $page['snapshot'],
            'checking' => $page['checking'],
        ]);
    }

    public function check(HostUpdates $updates): RedirectResponse
    {
        $updates->checkSoon();

        return back()->with('status', __('Checking now. This page shows the answer in a moment.'));
    }
}
