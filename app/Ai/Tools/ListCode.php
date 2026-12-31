<?php

namespace App\Ai\Tools;

use App\Ai\Files\CodeFolder;
use App\Models\App;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ListCode extends CodeTool
{
    /** More than this, and the folders are given with how much is in them. */
    private const MOST = 400;

    public function name(): string
    {
        return 'list_code';
    }

    public function description(): string
    {
        return 'The names of the files in the code of an app, or in one folder of it. Installed packages are left out. The panel asks the person first when that is needed.';
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'folder' => $schema->string()->description('Such as "src/api". Everything without it.')];
    }

    protected function readCode(App $app, CodeFolder $code, Request $request): array
    {
        $folder = trim((string) $request->string('folder'), './ ');
        $files = $code->files($folder);
        $names = $files;

        if (count($files) > self::MOST) {
            $names = [];
            $start = $folder === '' ? 0 : strlen($folder) + 1;

            foreach ($files as $file) {
                $slash = strpos($file, '/', $start);
                $name = $slash === false ? $file : substr($file, 0, $slash + 1);
                $names[$name] = ($names[$name] ?? 0) + 1;
            }

            $names = array_map(fn (string $name, int $count) => str_ends_with($name, '/') ? "{$name} ({$count} files)" : $name, array_map(strval(...), array_keys($names)), $names);
        }

        $given = array_slice($names, 0, self::MOST);
        $this->wrote($app);

        return [
            'files_in_all' => count($files),
            ...(count($names) > self::MOST ? ['not_shown' => count($names) - self::MOST] : []),
            'files' => $this->consent->gave($this->redactor->clean(mb_scrub(implode("\n", $given), 'UTF-8'), $app, true)),
        ];
    }
}
