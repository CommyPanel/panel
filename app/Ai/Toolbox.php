<?php

namespace App\Ai;

use App\Ai\Guide\Guide;
use App\Ai\Tools\AppHealth;
use App\Ai\Tools\ListApps;
use App\Ai\Tools\ListBackups;
use App\Ai\Tools\ListCode;
use App\Ai\Tools\ListDatabases;
use App\Ai\Tools\ListDomains;
use App\Ai\Tools\ListVolumeFiles;
use App\Ai\Tools\PanelTool;
use App\Ai\Tools\ReadAppLog;
use App\Ai\Tools\ReadBuildLog;
use App\Ai\Tools\ReadCode;
use App\Ai\Tools\ReadVolumeFile;
use App\Ai\Tools\SearchCode;
use App\Ai\Tools\SearchDocs;
use App\Ai\Tools\ServerState;
use App\Ai\Tools\ShowApp;
use App\Ai\Tools\ShowPlace;
use App\Ai\Tools\VariableNames;
use App\Auth\Permissions;
use App\Models\User;
use Laravel\Ai\Contracts\Tool;

/** Which tools the assistant gets for a person: those whose permission the person holds. */
class Toolbox
{
    /** @var list<class-string<PanelTool>> */
    public const PANEL = [
        ListApps::class, ShowApp::class, AppHealth::class, VariableNames::class,
        ListDomains::class, ListDatabases::class, ServerState::class, ListBackups::class,
        ReadBuildLog::class, ReadAppLog::class,
        ListCode::class, SearchCode::class, ReadCode::class, ListVolumeFiles::class, ReadVolumeFile::class,
    ];

    /** What these did is told once it is done: they can be refused, or ask first. */
    public const TOLD_AFTER = ['show', 'read_build_log', 'read_app_log', 'list_code', 'search_code', 'read_code', 'list_volume_files', 'read_volume_file'];

    /**
     * @param  Guide  $guide  takes the places the assistant points to
     * @param  Consent  $consent  knows what it may read
     */
    public function __construct(private readonly Guide $guide = new Guide, private readonly Consent $consent = new Consent) {}

    /** @return list<Tool> */
    public function for(User $user): array
    {
        $tools = [app(SearchDocs::class), new ShowPlace($user, $this->guide)];

        foreach (self::PANEL as $tool) {
            if ($user->can($tool::permission())) {
                $tools[] = app()->make($tool, ['user' => $user, 'consent' => $this->consent]);
            }
        }

        return $tools;
    }

    /**
     * The permissions that would show the assistant more, as people see them named.
     *
     * @return list<string>
     */
    public function missing(User $user): array
    {
        $missing = array_unique(array_filter(
            array_map(fn (string $tool) => $tool::permission(), self::PANEL),
            fn (string $permission) => ! $user->can($permission),
        ));

        return array_values(array_map(fn (string $permission) => Permissions::definitions()[$permission]['label'], $missing));
    }
}
