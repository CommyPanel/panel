<?php

namespace App\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A log of an app. */
abstract class LogTool extends AskingTool
{
    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'contains' => $schema->string()->description('Only the lines that contain this text. Leave it out to get the end of the log.'),
        ];
    }
}
