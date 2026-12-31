<?php

namespace App\Ai\Guide;

/** One place in the panel the assistant can point to. */
final readonly class Target
{
    /**
     * @param  string  $path  with `{app}`, `{server}`, `{domain}` or `{deployment}` where one is needed
     * @param  list<string>  $permissions  all of them are needed: the page's, and that of what is shown on it
     * @param  string  $about  what the model is told it is for
     * @param  string|null  $mark  the `data-guide` of the element, when it is not the name of the target
     */
    public function __construct(
        public string $path,
        public array $permissions,
        public string $about,
        public ?string $mark = null,
    ) {}
}
