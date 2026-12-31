<?php

namespace App\Ai\Tools;

use App\Ai\Docs;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** The documentation of this release. It is public, so there is nothing to check. */
class SearchDocs implements Tool
{
    public function __construct(private readonly Docs $docs) {}

    public function name(): string
    {
        return 'search_docs';
    }

    public function description(): string
    {
        return 'Search the CommyPanel documentation: how things work and what is usual. It knows nothing about this server, so it never tells whether something is open, on or running here; the other tools do. It is in English, so search in English, with a few plain keywords such as "wildcard domain certificate". Returns the best matching sections with the address of each. Search again with other words when nothing fits.';
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['query' => $schema->string()->description('Keywords, in English.')->required()];
    }

    public function handle(Request $request): string
    {
        $found = $this->docs->search(mb_substr((string) $request->string('query'), 0, 200));

        if ($found === []) {
            return 'Nothing found. Try other or fewer keywords.';
        }

        return implode("\n\n---\n\n", array_map(
            fn (array $s) => "{$s['title']} > {$s['heading']}\n{$s['url']}\n\n{$s['text']}",
            $found,
        ));
    }
}
