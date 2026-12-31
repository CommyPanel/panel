<?php

namespace App\Ai\Tools;

use App\Ai\Files\CodeFolder;
use App\Models\App;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ReadCode extends CodeTool
{
    public function name(): string
    {
        return 'read_code';
    }

    public function description(): string
    {
        return 'One text file from the code of an app, or a part of a long one. Files made to hold secrets are never given. The panel asks the person first when that is needed.';
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'file' => $schema->string()->description('The path, as list_code or search_code gives it.')->required(),
            'from_line' => $schema->integer()->description('Where to begin. The first line without it.'),
        ];
    }

    protected function readCode(App $app, CodeFolder $code, Request $request): array
    {
        $file = trim((string) $request->string('file'));
        $found = $this->lines($code->read($file), $app, $request->integer('from_line', 1), $this->isProgram($file));
        $this->wrote($app, $this->short($file, 300));

        return ['file' => $file, ...$found];
    }
}
