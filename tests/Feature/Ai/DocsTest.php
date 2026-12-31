<?php

use App\Ai\Docs;

it('finds the right page for a question', function (string $query, string $page) {
    $urls = array_column(app(Docs::class)->search($query), 'url');

    expect(implode(' ', $urls))->toContain($page);
})->with([
    ['add a domain to an app', 'domains/domains-and-https#adding-a-domain'],
    ['roll back deployment', 'apps/lifecycle#roll-back'],
    ['wildcard certificate', 'domains/domains-and-https#wildcard-domains'],
    ['environment variables', 'apps/environment-variables'],
    ['restore panel backup', 'operating/backups'],
    ['locked out allowed addresses', 'operating/panel-access'],
]);

it('gives every section an address on the documentation site and no picture or link', function () {
    foreach (app(Docs::class)->sections() as $section) {
        expect($section['url'])->toStartWith(Docs::SITE)->not->toContain('.md')
            ->and($section['text'])->not->toMatch('/\]\([^)]+\)/');
    }
});

it('finds nothing for nothing', function (string $query) {
    expect(app(Docs::class)->search($query))->toBe([]);
})->with(['', '   ', 'the and', 'zzqqxx', '%%% ---']);
