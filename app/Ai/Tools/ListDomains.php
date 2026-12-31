<?php

namespace App\Ai\Tools;

use App\Auth\Permissions;
use App\Dns\PanelDomain;
use App\Dns\ServerAddress;
use App\Models\Certificate;
use App\Models\Domain;
use App\Models\User;
use App\Presenters\AppPresenter;
use App\Tls\HttpsSettings;
use Laravel\Ai\Tools\Request;

class ListDomains extends PanelTool
{
    private const MOST = 100;

    public function __construct(
        User $user,
        private readonly ServerAddress $server,
        private readonly PanelDomain $panel,
        private readonly HttpsSettings $https,
    ) {
        parent::__construct($user);
    }

    public static function permission(): string
    {
        return Permissions::DOMAINS_VIEW;
    }

    public function name(): string
    {
        return 'list_domains';
    }

    public function description(): string
    {
        return 'Whether automatic HTTPS is switched on, and every domain with its app, what DNS says about it, its problems and its HTTPS certificate, with the public addresses its A and AAAA records must point to.';
    }

    protected function read(Request $request): array
    {
        return [
            'server_ipv4' => $this->server->ipv4(),
            'server_ipv6' => $this->server->ipv6(),
            'automatic_https_switched_on' => $this->https->enabled(),
            'panel_domain' => $this->panel->name() === null ? null : [
                'name' => $this->panel->name(),
                'dns' => $this->panel->dns()['status'] ?? null,
                'certificate' => $this->panel->certificateStatus(),
                'certificate_error' => $this->short($this->panel->certificateError()),
                'certificate_expires_at' => $this->time($this->panel->certificateExpiresAt()),
            ],
            'total' => Domain::query()->count(),
            'domains' => Domain::query()->with('app.certificate')->orderBy('name')->limit(self::MOST)->get()->map(function (Domain $domain) {
                $d = AppPresenter::domain($domain);

                return [
                    'name' => $d['name'],
                    'app' => $d['app'],
                    'dns' => $d['status'],
                    'found_records' => $d['found'],
                    'problems' => $d['problems'],
                    'last_checked_at' => $d['last_checked_at'],
                    'redirects_to' => $d['redirect_to'],
                    'https' => $d['tls'],
                    'certificate' => $this->certificate($domain->app?->certificate),
                ];
            })->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function certificate(?Certificate $certificate): ?array
    {
        return $certificate === null ? null : [
            'status' => $certificate->status->value,
            'expires_at' => $this->time($certificate->expires_at),
            'error' => $this->short($certificate->last_error),
            'waits_for_txt_records' => AppPresenter::dnsPending($certificate)['records'] ?? [],
        ];
    }
}
