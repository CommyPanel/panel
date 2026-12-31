<?php

namespace App\Ai\Tools;

use App\Auth\Permissions;
use App\Databases\AppLinks;
use App\Models\App;
use App\Models\User;

/** Names only. The values are not read into the answer at all, so nothing has to be masked. */
class VariableNames extends AppTool
{
    public function __construct(User $user, private readonly AppLinks $links)
    {
        parent::__construct($user);
    }

    public static function permission(): string
    {
        return Permissions::ENV_MANAGE;
    }

    public function name(): string
    {
        return 'variable_names';
    }

    public function description(): string
    {
        return 'The names of an app\'s environment variables, never their values. Useful to see whether one is missing or misspelled.';
    }

    protected function readApp(App $app): array
    {
        return [
            'slug' => $app->slug,
            'set_by_people' => $app->envVars()->orderBy('key')->pluck('key')->all(),
            'added_by_links' => array_keys($this->links->environment($app)),
            'always_there' => ['PORT'],
        ];
    }
}
