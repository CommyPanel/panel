<?php

namespace App\Console\Commands;

use App\Audit\AuditLogger;
use App\Host\Exceptions\HostOperationFailed;
use App\Tls\PanelAccess;
use App\Tls\PanelRouting;
use Illuminate\Console\Command;

class ResetAccessCommand extends Command
{
    protected $signature = 'commypanel:reset-access {what=all : all, password or addresses}';

    protected $description = "Lift the limits on the panel's own domain: its nginx password and its list of allowed addresses";

    public function handle(PanelAccess $access, PanelRouting $routing, AuditLogger $audit): int
    {
        $what = $this->argument('what');

        if (! in_array($what, ['all', 'password', 'addresses'], true)) {
            $this->components->error('Say what to reset: all, password or addresses.');

            return self::FAILURE;
        }

        if ($what !== 'addresses') {
            $access->removeLogin();
        }

        if ($what !== 'password') {
            $access->setAddresses([]);
        }

        $audit->record('panel.access_reset', metadata: ['source' => 'cli', 'reset' => $what]);

        try {
            $routing->sync();
        } catch (HostOperationFailed $e) {
            $this->components->error('The setting was reset, but nginx could not be updated: '.$e->getMessage());
            $this->line('Fix that and run this command again.');

            return self::FAILURE;
        }

        $this->components->info(match ($what) {
            'password' => "The panel's domain no longer asks for an nginx password.",
            'addresses' => "The panel's domain can be reached from any address.",
            default => "The panel's domain has no nginx password and can be reached from any address.",
        });

        return self::SUCCESS;
    }
}
