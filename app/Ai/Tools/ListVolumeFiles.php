<?php

namespace App\Ai\Tools;

use App\Host\Data\VolumeEntry;
use App\Models\App;
use App\Models\AppVolume;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ListVolumeFiles extends VolumeTool
{
    private const MOST = 300;

    public function name(): string
    {
        return 'list_volume_files';
    }

    public function description(): string
    {
        return 'The files and folders in a persistent volume of an app, one folder at a time, with their size and when they changed. The panel asks the person first when that is needed.';
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'folder' => $schema->string()->description('A folder in the volume. Its top without it.')];
    }

    protected function readVolume(App $app, AppVolume $volume, Request $request): array
    {
        $listing = $this->host->browseVolume($app->slug, $volume->name, substr(trim((string) $request->string('folder'), '/ '), 0, 1024));
        $lines = array_map(
            fn (VolumeEntry $e) => $e->name.($e->kind === 'dir' ? '/' : ($e->kind === 'file' ? ' ('.$this->size($e->size).')' : " ({$e->kind})")).($e->modified === 0 ? '' : ', '.date('Y-m-d H:i', $e->modified)),
            array_slice($listing->entries, 0, self::MOST),
        );
        $this->wrote($app);

        return [
            ...($listing->truncated || count($listing->entries) > self::MOST ? ['more_than_shown' => true] : []),
            'entries' => $this->consent->gave($this->redactor->clean(mb_scrub(implode("\n", $lines), 'UTF-8'), $app)),
        ];
    }
}
