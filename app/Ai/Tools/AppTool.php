<?php

namespace App\Ai\Tools;

use App\Auth\Permissions;
use App\Models\App;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

/** A look at one app. */
abstract class AppTool extends PanelTool
{
    public static function permission(): string
    {
        return Permissions::APPS_VIEW;
    }

    /** @return array<string, mixed> */
    abstract protected function readApp(App $app): array;

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['app' => $schema->string()->description('The slug of the app, as list_apps gives it.')->required()];
    }

    protected function read(Request $request): array
    {
        $wanted = mb_strtolower(trim((string) $request->string('app')));
        $app = App::query()->where('slug', $wanted)->first()
            ?? App::query()->get(['id', 'name'])->first(fn (App $a) => mb_strtolower($a->name) === $wanted)?->refresh();

        return $app === null ? ['problem' => 'There is no such app. Use list_apps to see which there are.'] : $this->readApp($app);
    }
}
