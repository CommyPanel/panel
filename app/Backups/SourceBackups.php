<?php

namespace App\Backups;

use App\Backups\Remote\RemoteBackups;
use App\Deploy\Source\UploadStorage;
use App\Enums\SourceType;
use App\Models\App;
use Illuminate\Support\Facades\Process;

/**
 * Copies of the projects people uploaded, which exist nowhere else on this server: one gzipped tar
 * for each upload in <data dir>/backups/sources/<app>/, readable by the panel user only. A project
 * from Git is not copied, because the repository has it.
 *
 * A copy can be uploaded again as it is, which is how it is put back.
 */
class SourceBackups
{
    private const NAME = '/^source-\d{8}-\d{6}\.tar\.gz$/D';

    private const SECONDS = 1800;

    public function __construct(private readonly UploadStorage $uploads) {}

    public function directory(App $app): string
    {
        return rtrim((string) config('commypanel.data_path'), '/').'/backups/sources/'.$app->slug;
    }

    /** Whether there is a project that has changed since the last copy. */
    public function needed(App $app): bool
    {
        if ($app->source_type !== SourceType::Upload || ! $this->uploads->has($app)) {
            return false;
        }

        $newest = $this->all($app)[0]['created'] ?? 0;
        clearstatcache();

        // In the same second either could have come first: rather one copy too many.
        return $newest <= (int) filemtime($this->uploads->path($app));
    }

    /**
     * @return array{name: string, size: int, created: int}
     *
     * @throws BackupFailed
     */
    public function create(App $app): array
    {
        $dir = $this->directory($app);

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new BackupFailed(__('The backup folder :dir could not be created.', ['dir' => $dir]));
        }

        $began = time();

        while (is_file($dir.'/source-'.date('Ymd-His', $began).'.tar.gz')) {
            $began++;
        }

        $name = 'source-'.date('Ymd-His', $began).'.tar.gz';
        $temporary = $dir.'/.new-'.bin2hex(random_bytes(4));

        try {
            touch($temporary);
            chmod($temporary, 0600);
            $source = $this->uploads->path($app);
            // Below one folder, which an upload takes away again.
            $made = Process::timeout(self::SECONDS)->env(['COPYFILE_DISABLE' => '1'])
                ->run(['tar', '-czf', $temporary, '-C', dirname($source), '--', basename($source)]);

            if (! $made->successful() || ! rename($temporary, $dir.'/'.$name)) {
                throw new BackupFailed("The uploaded project of {$app->name} could not be copied.");
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        // An upload that came while it was made is newer than this copy.
        touch($dir.'/'.$name, $began);
        $this->prune($app, (int) config('commypanel.backups.keep_sources'));
        app(RemoteBackups::class)->queue('sources/'.$app->slug, $dir.'/'.$name);

        return $this->describe($dir.'/'.$name);
    }

    /**
     * @return list<array{name: string, size: int, created: int}> newest first
     */
    public function all(App $app): array
    {
        $files = array_filter(glob($this->directory($app).'/source-*.tar.gz') ?: [], fn (string $f) => preg_match(self::NAME, basename($f)) === 1);
        rsort($files);

        return array_map($this->describe(...), $files);
    }

    /**
     * @throws BackupFailed
     */
    public function path(App $app, string $name): string
    {
        $path = $this->directory($app).'/'.$name;

        if (preg_match(self::NAME, $name) !== 1 || ! is_file($path)) {
            throw new BackupFailed(__('There is no such backup.'));
        }

        return $path;
    }

    /** Removes every copy of an app, when the app is deleted. */
    public function deleteAll(App $app): void
    {
        foreach (glob($this->directory($app).'/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory($app));
    }

    private function prune(App $app, int $keep): void
    {
        foreach ($keep < 1 ? [] : array_slice($this->all($app), $keep) as $old) {
            @unlink($this->directory($app).'/'.$old['name']);
        }
    }

    /** @return array{name: string, size: int, created: int} */
    private function describe(string $path): array
    {
        clearstatcache(true, $path);

        return ['name' => basename($path), 'size' => (int) filesize($path), 'created' => (int) filemtime($path)];
    }
}
