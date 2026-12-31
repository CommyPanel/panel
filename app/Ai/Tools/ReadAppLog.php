<?php

namespace App\Ai\Tools;

use App\Ai\Consent;
use App\Ai\Redactor;
use App\Auth\Permissions;
use App\Deploy\ReleaseProcesses;
use App\Host\HostDriver;
use App\Models\App;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ReadAppLog extends LogTool
{
    private const LINES = 2000;

    public function __construct(User $user, Consent $consent, Redactor $redactor, private readonly HostDriver $host, private readonly ReleaseProcesses $processes)
    {
        parent::__construct($user, $consent, $redactor);
    }

    public function name(): string
    {
        return 'read_app_log';
    }

    public static function permission(): string
    {
        return Permissions::APPS_LOGS;
    }

    public function description(): string
    {
        return 'What the live version of an app printed lately, at most '.self::LINES.' lines. Read it when an app answers with errors, restarts or does not do what it should. The panel asks the person first when that is needed.';
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'process' => $schema->string()->description('The process, as app_health names it, such as "web" (when left out) or a worker.')];
    }

    protected function readAllowed(App $app, Request $request): array
    {
        $live = $this->processes->lookable($app->activeDeployment()->first());
        $wanted = trim((string) $request->string('process')) ?: 'web';
        $container = collect($live)->firstWhere('label', $wanted) ?? collect($live)->firstWhere('process', $wanted);

        if ($container === null) {
            return ['problem' => $live === [] ? 'No version is live, so there is no log. A deployment that failed has a build log.' : 'There is no such process.', 'processes' => array_column($live, 'label')];
        }

        $ask = Consent::about(Consent::APP_LOG, $app);

        if (($stopped = $this->stopped($ask)) !== null) {
            return $stopped;
        }

        $found = ['app' => $app->slug, 'process' => $container['label'], ...$this->text($this->host->containerLogs($container['container'], self::LINES), $app, $request)];
        $this->consent->read($this->user, $this->name(), $ask, $app);

        return $found;
    }
}
