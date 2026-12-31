<?php

namespace App\Deploy\Source;

use App\Deploy\DeploymentFailed;
use App\Enums\SourceType;
use App\GitHub\GitHubFailed;
use App\Models\App;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;

class GitSourceFetcher implements SourceFetcher
{
    /** Someone is waiting for an answer meanwhile. */
    private const READ_SECONDS = 40;

    private ?string $message = null;

    public function __construct(private readonly GitRunner $git) {}

    public function lastCommitMessage(): ?string
    {
        return $this->message;
    }

    public function fetch(App $app, string $destination): string
    {
        if ($app->source_type !== SourceType::Git) {
            throw new DeploymentFailed('Only Git sources can be deployed at the moment.');
        }

        $this->message = null;
        [$url, $credentials] = $this->remote($app);

        $result = $this->git->run(
            ['clone', '--depth', '1', '--single-branch', '--branch', $app->git_branch, '--', $url, $destination],
            $credentials,
        );

        if ($result->failed()) {
            throw new DeploymentFailed('Could not fetch the repository: '.$this->summarise($result->errorOutput()));
        }

        $sha = $this->git->run(['rev-parse', 'HEAD'], cwd: $destination);
        $subject = $this->git->run(['log', '-1', '--format=%s'], cwd: $destination);
        $this->message = $subject->successful() ? (mb_substr(trim($subject->output()), 0, 255) ?: null) : null;

        // The history is not needed to build and must not end up in an image.
        File::deleteDirectory($destination.'/.git');

        return $sha->successful() ? trim($sha->output()) : 'unknown';
    }

    /**
     * One commit, or the newest one of the branch, to be read and never built. Links become plain
     * files, and nothing in the repository can make git run a program.
     *
     * @return bool whether it could be fetched
     *
     * @throws DeploymentFailed when the app's Git settings cannot be used
     */
    public function fetchCommit(App $app, ?string $commit, string $destination): bool
    {
        [$url, $credentials] = $this->remote($app);
        $safe = ['-c', 'core.symlinks=false', '-c', 'core.hooksPath=/dev/null', '-c', 'filter.lfs.smudge=', '-c', 'filter.lfs.process=', '-c', 'filter.lfs.required=false'];

        try {
            $done = $this->git->run(['init', '--quiet', '--', $destination])->successful()
                && $this->git->run(['fetch', '--quiet', '--depth', '1', '--no-tags', '--', $url, $commit ?? "refs/heads/{$app->git_branch}"], $credentials, $destination, self::READ_SECONDS)->successful()
                && $this->git->run([...$safe, 'checkout', '--quiet', '--detach', 'FETCH_HEAD'], cwd: $destination, timeout: self::READ_SECONDS)->successful();
        } catch (ProcessTimedOutException) {
            return false;
        }

        File::deleteDirectory($destination.'/.git');

        return $done;
    }

    /**
     * The address and the credentials to fetch an app's repository with.
     *
     * @return array{string, GitCredentials|null}
     *
     * @throws DeploymentFailed
     */
    private function remote(App $app): array
    {
        $url = (string) $app->git_url;

        if (! GitUrl::isValid($url, (bool) config('commypanel.deploy.git_allow_local'))) {
            throw new DeploymentFailed('The Git URL is not valid. Use an https:// or ssh URL.');
        }

        if (! GitUrl::isValidBranch($app->git_branch)) {
            throw new DeploymentFailed('The Git branch name is not valid.');
        }

        try {
            $credentials = GitCredentials::forApp($app);
        } catch (GitHubFailed $e) {
            throw new DeploymentFailed($e->getMessage(), 0, $e);
        }

        if ($credentials?->isToken()) {
            $url = $credentials->remote($url) ?? throw new DeploymentFailed('Access tokens work over https://, and this Git address cannot be turned into one.');
        }

        return [$url, $credentials];
    }

    private function summarise(string $output): string
    {
        $lines = array_filter(array_map('trim', explode("\n", $output)));

        return mb_substr((string) end($lines), 0, 300);
    }
}
