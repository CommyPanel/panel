<?php

namespace App\Http\Controllers;

use App\Audit\AuditLogger;
use App\Auth\Permissions;
use App\Dns\Cloudflare;
use App\Dns\PanelDomain;
use App\Host\Exceptions\HostOperationFailed;
use App\Host\HostDriver;
use App\Tls\PanelAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ServerNginxController extends Controller
{
    public function index(Request $request, HostDriver $host, PanelAccess $access, PanelDomain $panel): Response
    {
        try {
            $status = $host->nginxStatus();
            $error = null;
        } catch (HostOperationFailed $e) {
            $status = null;
            $error = $e->getMessage();
        }

        // The allowed addresses and the user name are for the people who may change them.
        $manage = (bool) $request->user()?->can(Permissions::SERVER_MANAGE);

        return Inertia::render('server/nginx', [
            'error' => $error,
            'access' => $manage ? [
                'domain' => $panel->name(),
                'username' => $access->username(),
                'addresses' => $access->addresses(),
                'your_address' => (string) $request->ip(),
                'through_cloudflare' => Cloudflare::owns((string) $request->ip()),
            ] : null,
            'nginx' => $status === null ? null : [
                'available' => $status->available,
                'running' => $status->running,
                'version' => $status->version,
                'config_ok' => $status->configOk,
                'config_output' => $status->configOutput,
                'sites' => $status->sites,
            ],
        ]);
    }

    public function test(HostDriver $host): RedirectResponse
    {
        try {
            $result = $host->testNginx();
        } catch (HostOperationFailed $e) {
            return back()->withErrors(['nginx' => $e->getMessage()]);
        }

        return $result->ok
            ? back()->with('status', __('The nginx configuration is valid.'))
            : back()->withErrors(['nginx' => __('The nginx configuration has a problem: :output', ['output' => $result->output])]);
    }

    public function reload(HostDriver $host, AuditLogger $audit): RedirectResponse
    {
        try {
            $host->reloadNginx();
        } catch (HostOperationFailed $e) {
            return back()->withErrors(['nginx' => $e->getMessage()]);
        }

        $audit->record('nginx.reloaded');

        return back()->with('status', __('nginx was reloaded. Connections in progress were not dropped.'));
    }
}
