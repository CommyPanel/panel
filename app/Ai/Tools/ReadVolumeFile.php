<?php

namespace App\Ai\Tools;

use App\Ai\Files\NeverRead;
use App\Models\App;
use App\Models\AppVolume;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ReadVolumeFile extends VolumeTool
{
    /** The agent gives larger files in no way. */
    private const BIGGEST = 25 * 1024 * 1024;

    public function name(): string
    {
        return 'read_volume_file';
    }

    public function description(): string
    {
        return 'A text file in a persistent volume of an app, such as a log or a settings file the app wrote. Of a log it gives the end. Files made to hold secrets are never given. The panel asks the person first when that is needed.';
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'file' => $schema->string()->description('The path in the volume, such as "logs/laravel.log".')->required(),
            'from_line' => $schema->integer()->description('Where to begin in a file that is not a log.'),
            'contains' => $schema->string()->description('Only the lines that contain this text.'),
        ];
    }

    protected function readVolume(App $app, AppVolume $volume, Request $request): array
    {
        $file = substr(trim((string) $request->string('file'), '/ '), 0, 1024);

        if (in_array('..', explode('/', $file), true) || NeverRead::has("{$volume->path}/{$file}", volume: true)) {
            return ['problem' => 'This file is made to hold secrets, so it is never read.'];
        }

        $start = $this->host->previewVolumeFile($app->slug, $volume->name, $file);

        if ($start->binary) {
            return ['problem' => 'This is not a text file.'];
        }

        if (preg_match('/\.log(?:[.-][\w.-]*)?$/iD', $file) === 1 || $request->filled('contains')) {
            if ($start->size > self::BIGGEST) {
                return ['problem' => 'This file is larger than 25 MB and cannot be read here.'];
            }

            $found = $this->text($start->truncated ? $this->host->readVolumeFile($app->slug, $volume->name, $file) : $start->content, $app, $request);
            $this->consent->gave($found['log']);
        } else {
            // Not up to the middle of a line: half a secret would not be recognised.
            $content = $start->truncated ? substr($start->content, 0, strrpos($start->content, "\n") ?: 0) : $start->content;
            $found = [...($start->truncated ? ['only_the_beginning' => true] : []), ...$this->lines($content, $app, $request->integer('from_line', 1), false)];
        }

        $this->wrote($app, $this->cut("{$volume->name}/{$file}", 300));

        return ['file' => $file, ...$found];
    }
}
