<?php

use Symfony\Component\Process\Process;

/** What resources/js/lib/markdown.ts makes of a text. */
function markdown(string $text): array
{
    $module = json_encode('file://'.dirname(__DIR__, 2).'/resources/js/lib/markdown.ts');
    $process = new Process(['node', '--experimental-strip-types', '--no-warnings', '--input-type=module', '-e',
        "import { parseMarkdown } from {$module}; let t=''; for await (const c of process.stdin) t+=c; console.log(JSON.stringify(parseMarkdown(t)))",
    ]);
    $process->setInput($text)->mustRun();

    return json_decode($process->getOutput(), true);
}

it('only makes links to the panel and its documentation', function () {
    $links = [
        '[a](/apps/shop#logs)' => '/apps/shop#logs',
        '[a](https://commypanel.github.io/docs/apps/lifecycle#roll-back)' => 'https://commypanel.github.io/docs/apps/lifecycle#roll-back',
        '[a](https://evil.example.com/?data=secret)' => null,
        '[a](//evil.example.com/x)' => null,
        '[a](/\\evil.example.com)' => null,
        '[a](/apps/../../x)' => null,
        '[a](/apps?delete=1)' => null,
        '[a](javascript:alert(1))' => null,
        '[a](data:text/html,x)' => null,
        '[a](https://commypanel.github.io/docs/x?data=secret)' => null,
        '[a](https://commypanel.github.io/docs/../evil)' => null,
        '[a](https://commypanel.github.io.evil.example.com/docs/)' => null,
        '![a](https://evil.example.com/pixel.png?data=secret)' => null,
        '![a](/apps/shop)' => null,
        'https://evil.example.com/?data=secret' => null,
        '[/databases](https://panel.local/databases)' => '/databases',
        '[/apps/shop](/apps/shop)' => '/apps/shop',
        '![/apps](https://evil.example.com/x)' => null,
        '/apps/shop.' => '/apps/shop',
        '/etc/passwd' => null,
        '/settings/../x' => null,
        'https://evil.example.com/apps' => null,
        '[a](/apps/shop?tab=settings)' => '/apps/shop?tab=settings',
        'see /apps/shop?tab=settings.' => '/apps/shop?tab=settings',
        '[a](/apps/shop?tab=x&y=secret)' => null,
        '[a](/apps/shop/deployments/5)' => '/apps/shop/deployments/5',
        // Not a page: the one above it, and nothing that only downloads.
        '[a](/apps/shop/env)' => '/apps/shop',
        '[a](/apps/shop/deployments)' => '/apps/shop',
        '[a](/apps/shop/env/download)' => '/apps/shop',
        '[a](/domains.https)' => '/domains',
        '[a](/databases/main/remote#x)' => '/databases/main',
        '[a](/logout)' => null,
    ];
    $blocks = markdown(implode("\n\n", array_keys($links)));

    foreach (array_values($links) as $i => $expected) {
        $made = array_values(array_filter($blocks[$i]['children'], fn (array $p) => $p['type'] === 'link'));
        expect($made[0]['href'] ?? null)->toBe($expected, array_keys($links)[$i]);
    }

    // An address that is not a link is still shown, so nobody is misled about where it goes.
    expect($blocks[2]['children'][0]['text'])->toBe('a (https://evil.example.com/?data=secret)');
});

it('never puts a link inside a link', function () {
    expect(markdown('[**/apps**](/apps/shop)')[0]['children'][0]['children'][0]['children'][0])->toBe(['type' => 'text', 'text' => '/apps']);
});

it('leaves HTML as text', function () {
    expect(markdown('<img src=x onerror=alert(1)> **b**')[0]['children'][0])
        ->toBe(['type' => 'text', 'text' => '<img src=x onerror=alert(1)> ']);
});

it('reads lists, code and tables', function () {
    $blocks = markdown("Intro:\n1. First\n   ```bash\n   sudo x\n   ```\n2. Second\n   - inner **bold**\n\n| A | B |\n|---|---|\n| `1` | 2 |\n\n```\nunfinished");

    expect(array_column($blocks, 'type'))->toBe(['paragraph', 'list', 'table', 'code'])
        ->and($blocks[1]['ordered'])->toBeTrue()
        ->and($blocks[1]['items'])->toHaveCount(2)
        ->and($blocks[1]['items'][0][1])->toBe(['type' => 'code', 'text' => 'sudo x'])
        ->and($blocks[1]['items'][1][1]['type'])->toBe('list')
        ->and($blocks[2]['rows'][0][0][0])->toBe(['type' => 'code', 'text' => '1'])
        ->and($blocks[3]['text'])->toBe('unfinished');
});

it('ends for any text, quickly', function () {
    $start = microtime(true);

    foreach ([str_repeat('*', 5000), str_repeat('[a](', 3000), str_repeat('- ', 3000), str_repeat("> \n", 2000), str_repeat('`', 4001), str_repeat("  - x\n - y\n", 1000), str_repeat('**a', 3000), str_repeat('_a ', 3000)] as $text) {
        markdown($text);
    }

    expect(microtime(true) - $start)->toBeLessThan(15);
});
