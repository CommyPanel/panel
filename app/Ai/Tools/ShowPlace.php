<?php

namespace App\Ai\Tools;

use App\Ai\Guide\Guide;
use App\Ai\Guide\Target;
use App\Ai\Guide\Targets;
use App\Auth\Permissions;
use App\Deploy\AppEnvironment;
use App\Deploy\AppProcesses;
use App\Deploy\ReleaseScripts;
use App\Enums\AppStatus;
use App\Enums\DatabaseServerStatus;
use App\Enums\SourceType;
use App\FastApps\FastApps;
use App\Models\App;
use App\Models\DatabaseServer;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

/**
 * Takes the person to a place in the panel and points at it. The address is made here from a fixed
 * list and things that exist; the browser only opens it. Nothing is pressed or filled in.
 */
class ShowPlace extends PanelTool
{
    public function __construct(User $user, private readonly Guide $guide)
    {
        parent::__construct($user);
    }

    public function name(): string
    {
        return 'show';
    }

    /** Every place has permissions of its own, checked below. */
    public static function permission(): string
    {
        return Permissions::AI_USE;
    }

    public function description(): string
    {
        $places = implode("\n", array_map(
            fn (string $name, Target $target) => "- {$name}: {$target->about}",
            array_keys(Targets::all()),
            Targets::all(),
        ));

        return <<<TEXT
            Opens a page of the panel for the person and puts a ring around one place on it, with your note beside it. It presses nothing and fills in nothing. For several steps call it once for each, in order: the person sees them one at a time.

            Places:
            {$places}
            TEXT;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'place' => $schema->string()->enum(array_keys(Targets::all()))->description('The place that is about exactly what the person asked. Show nothing when there is none.')->required(),
            'note' => $schema->string()->description('One short sentence, in the language of the conversation: what to do there. Plain text.')->required(),
            'item' => $schema->string()->description('For a place whose name starts with "app": the slug of the app. With "database" or "database.": the slug of the database server. With "domain.": the domain name. Leave it out otherwise.'),
            'deployment' => $schema->integer()->description('Only for app.deployment_log: the number of the deployment.'),
        ];
    }

    protected function read(Request $request): array
    {
        $name = (string) $request->string('place');
        $target = Targets::all()[$name] ?? null;

        if ($target === null) {
            return ['shown' => false, 'problem' => 'There is no such place.'];
        }

        // Before anything is looked up: what exists is not told to people who may not see it.
        $missing = array_filter($target->permissions, fn (string $permission) => ! $this->user->can($permission));

        if ($missing !== []) {
            $labels = array_map(fn (string $permission) => Permissions::definitions()[$permission]['label'], array_values($missing));

            return ['shown' => false, 'problem' => 'The person may not use this. They lack the permission: '.implode(', ', $labels).'.'];
        }

        $found = $this->resolve($name, $target, mb_strtolower(trim((string) $request->string('item'))), $request->integer('deployment'));

        if (isset($found['problem'])) {
            return ['shown' => false, 'problem' => $found['problem']];
        }

        $added = $this->guide->add([
            'target' => $target->mark ?? $name,
            'url' => $found['url'],
            'label' => $found['label'] ?? Targets::label($name),
            'note' => $this->cut(trim((string) preg_replace('/\s+/u', ' ', (string) $request->string('note'))), 300),
        ]);

        return $added ? ['shown' => true, 'page' => $found['url'], 'about_this' => 'The page is open now. This says nothing about how things are set there: look with another tool before you say so.'] : ['shown' => false, 'problem' => 'That is enough for one answer. Describe the rest in words.'];
    }

    /** @return array{url: string, label?: string}|array{problem: string} */
    private function resolve(string $name, Target $target, string $item, int $number): array
    {
        if (str_contains($target->path, '{app}')) {
            $app = App::query()->where('slug', $item)->first();

            if ($app === null) {
                return ['problem' => 'There is no such app. Give its slug as "item"; list_apps has them.'];
            }

            if (($problem = $this->problem($name, $app)) !== null) {
                return ['problem' => $problem];
            }

            $deployment = '';

            if (str_contains($target->path, '{deployment}')) {
                $deployment = (string) $app->deployments()->when($number > 0, fn ($q) => $q->where('number', $number))->max('number');

                if ($deployment === '') {
                    return ['problem' => 'There is no such deployment.'];
                }
            }

            return ['url' => str_replace(['{app}', '{deployment}'], [$app->slug, $deployment], $target->path), ...($name === 'app' ? ['label' => $app->name] : [])];
        }

        if (str_contains($target->path, '{server}')) {
            $server = DatabaseServer::query()->where('slug', $item)->first();

            if ($server === null) {
                return ['problem' => 'There is no such database server. Give its slug as "item"; list_databases has them.'];
            }

            if ($name === 'database.add' && ! $server->isRunning()) {
                return ['problem' => 'This database server is not running, so no database can be added.'];
            }

            if ($name === 'database.remote' && in_array($server->status, [DatabaseServerStatus::Provisioning, DatabaseServerStatus::Failed], true)) {
                return ['problem' => 'This database server was not set up completely, so it has no remote access.'];
            }

            return ['url' => str_replace('{server}', $server->slug, $target->path), ...($name === 'database' ? ['label' => $server->name] : [])];
        }

        if (str_contains($target->path, '{domain}')) {
            $domain = Domain::query()->where('name', $item)->first();

            return $domain === null
                ? ['problem' => 'There is no such domain. Give its name as "item"; list_domains has them.']
                : ['url' => str_replace('{domain}', (string) $domain->id, $target->path)];
        }

        return ['url' => $target->path];
    }

    /** Why this app does not have the place, or null when it does. */
    private function problem(string $name, App $app): ?string
    {
        if ($app->setup_step !== null) {
            return "The setup of this app is not finished, so it has no page yet. It goes on at /apps/{$app->slug}/setup.";
        }

        return match (true) {
            $name === 'app.power' && ! in_array($app->status(), [AppStatus::Running, AppStatus::Stopped], true) => 'The app has no running or stopped container now.',
            $name === 'app.apply_changes' && ! $app->hasPendingChanges() => 'There are no changes waiting to be applied.',
            in_array($name, ['app.domains.add', 'app.certificate'], true) && FastApps::find($app->template)?->private() === true => 'This app has no web interface, so it takes no domain.',
            $name === 'app.env.import' && AppEnvironment::usesText($app) => 'The variables of this app are one .env file. Use app.env.add.',
            $name === 'app.volumes.backups' && $app->volumes()->doesntExist() => 'This app has no volumes.',
            $name === 'app.services' && ! AppProcesses::isLaravel($app) => 'Only Laravel apps have services.',
            $name === 'app.script' && ! ReleaseScripts::supports($app->stack ?? $app->stack_hint) => 'This kind of app has no deployment script. It can have a release command, in app.runtime.',
            $name === 'app.deploy_on_push' && $app->source_type !== SourceType::Git => 'This app does not come from a Git repository.',
            $name === 'app.source' && $app->source_type === SourceType::Template => 'This is a ready-made app, so it has no source.',
            default => null,
        };
    }
}
