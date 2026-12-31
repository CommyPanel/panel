<?php

namespace App\Ai\Files;

use App\Deploy\DeploymentFailed;
use App\Deploy\Source\GitSourceFetcher;
use App\Deploy\Source\UploadStorage;
use App\Enums\SourceType;
use App\Models\App;
use App\Models\Deployment;
use Illuminate\Support\Facades\File;

/**
 * Where the assistant reads an app's code. The panel keeps no copy of a repository after a build,
 * so the commit is fetched when it is needed, and the copy is deleted when nobody has looked at it
 * for a while. An uploaded project is read where it is.
 */
class AppCode
{
    /** How long a copy stays after the last look. */
    private const QUIET_MINUTES = 15;

    public function __construct(private readonly GitSourceFetcher $git, private readonly UploadStorage $uploads) {}

    /** Why there is no code to read, known before the person is asked. */
    public function problem(App $app): ?string
    {
        return match (true) {
            $app->source_type === SourceType::Template => 'This is a ready-made app. It has no code of its own.',
            $app->source_type === SourceType::Upload && ! $this->uploads->has($app) => 'No project was uploaded yet.',
            default => null,
        };
    }

    /** The code of one deployment, or of the live one. */
    public function of(App $app, ?int $number = null): CodeFolder
    {
        if (($problem = $this->problem($app)) !== null) {
            throw new FilesProblem($problem);
        }

        if ($app->source_type === SourceType::Upload) {
            return new CodeFolder($this->uploads->path($app), 'The project as it was uploaded last. It may not be deployed yet.');
        }

        $deployment = $this->deployment($app, $number);
        $commit = $deployment?->commit_sha;

        if (! is_string($commit) || preg_match('/^[0-9a-f]{40,64}$/D', $commit) !== 1) {
            $commit = null;
        }

        $folder = $this->base()."/{$app->id}-".($commit ?? 'newest');

        if (is_dir($folder)) {
            touch($folder);
        } else {
            $commit = $this->fetch($app, $commit, $folder);
        }

        return new CodeFolder($folder, $commit === null
            ? "The newest commit of the branch {$app->git_branch}, because the commit of the deployment is not known or cannot be fetched any more. It may differ from what runs."
            : "Commit {$commit}, deployment {$deployment?->number}".($deployment?->id === $app->active_deployment_id ? ', which is live.' : ', which is not the live one.'));
    }

    /** Deletes the copies nobody looked at lately. */
    public function prune(): int
    {
        $deleted = 0;

        foreach (is_dir($this->base()) ? File::directories($this->base()) : [] as $folder) {
            if (filemtime($folder) < now()->subMinutes(self::QUIET_MINUTES)->getTimestamp()) {
                File::deleteDirectory($folder);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function forget(App $app): void
    {
        foreach (is_dir($this->base()) ? File::directories($this->base()) : [] as $folder) {
            if (str_starts_with(basename($folder), "{$app->id}-")) {
                File::deleteDirectory($folder);
            }
        }
    }

    private function deployment(App $app, ?int $number): ?Deployment
    {
        if ($number !== null) {
            return $app->deployments()->where('number', $number)->first() ?? throw new FilesProblem('There is no such deployment.');
        }

        return $app->activeDeployment()->first() ?? $app->deployments()->whereNotNull('commit_sha')->latest('number')->first();
    }

    /** @return string|null the commit, or null when it is the newest one instead */
    private function fetch(App $app, ?string $commit, string &$folder): ?string
    {
        File::ensureDirectoryExists($this->base(), 0700);
        $new = $this->base().'/new-'.bin2hex(random_bytes(8));

        try {
            if ($commit === null || ! $this->git->fetchCommit($app, $commit, $new)) {
                File::deleteDirectory($new);
                $commit = null;
                $folder = $this->base()."/{$app->id}-newest";
                $this->git->fetchCommit($app, null, $new) ?: throw new FilesProblem('The code could not be fetched from the repository. The settings of the app show whether the panel can still read it.');
            }

            touch($new);
            File::deleteDirectory($folder);

            // Someone else can have fetched the same one meanwhile.
            if (! @rename($new, $folder) && ! is_dir($folder)) {
                throw new FilesProblem('The code could not be stored on this server.');
            }
        } catch (DeploymentFailed $e) {
            throw new FilesProblem($e->getMessage(), 0, $e);
        } finally {
            File::deleteDirectory($new);
        }

        return $commit;
    }

    private function base(): string
    {
        return rtrim((string) config('commypanel.data_path'), '/').'/tmp/code';
    }
}
