<?php

namespace App\Ai\Tools;

use App\Ai\Consent;
use App\Ai\Redactor;
use App\Auth\Permissions;
use App\Host\HostDriver;
use App\Models\App;
use App\Models\AppVolume;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

/** Looks into the volumes of an app, once the person allowed it. */
abstract class VolumeTool extends AskingTool
{
    public function __construct(User $user, Consent $consent, Redactor $redactor, protected readonly HostDriver $host)
    {
        parent::__construct($user, $consent, $redactor);
    }

    public static function permission(): string
    {
        return Permissions::APPS_VOLUMES;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'volume' => $schema->string()->description('The name of the volume. Not needed when the app has only one.')];
    }

    /** @return array<string, mixed> */
    abstract protected function readVolume(App $app, AppVolume $volume, Request $request): array;

    protected function readAllowed(App $app, Request $request): array
    {
        $volumes = $app->volumes()->orderBy('id')->get();
        $wanted = trim((string) $request->string('volume'));
        $volume = $wanted === '' && $volumes->count() === 1 ? $volumes->first() : $volumes->firstWhere('name', $wanted);

        if ($volume === null) {
            return [
                'problem' => $volumes->isEmpty() ? 'This app has no volumes. What it writes is gone with the next deployment.' : 'Say which volume.',
                'volumes' => $volumes->map(fn (AppVolume $v) => ['name' => $v->name, 'path_in_the_app' => $v->path])->all(),
            ];
        }

        return $this->stopped(Consent::about(Consent::VOLUME_FILES, $app)) ?? $this->full()
            ?? ['app' => $app->slug, 'volume' => $volume->name, 'path_in_the_app' => $volume->path, ...$this->readVolume($app, $volume, $request)];
    }

    protected function wrote(App $app, ?string $file = null): void
    {
        $this->consent->read($this->user, $this->name(), Consent::about(Consent::VOLUME_FILES, $app), $app, $file);
    }
}
