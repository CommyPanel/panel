<?php

namespace App\Ai;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Searches the documentation that ships with the release (resources/assistant/docs, copied there by
 * scripts/sync-docs.sh), so an answer fits the version that is running and nothing is fetched.
 */
class Docs
{
    public const SITE = 'https://commypanel.github.io/docs/';

    private const COMMON = ['the', 'and', 'for', 'how', 'can', 'does', 'what', 'where', 'when', 'with', 'from', 'this', 'that', 'not', 'are', 'you', 'into', 'commypanel', 'panel'];

    /** @var list<array{title: string, heading: string, url: string, text: string}>|null */
    private ?array $sections = null;

    /**
     * @return list<array{title: string, heading: string, url: string, text: string}>
     */
    public function search(string $query, int $limit = 5): array
    {
        $words = array_slice(array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)) ?: [],
            fn (string $w) => mb_strlen($w) > 2 && ! in_array($w, self::COMMON, true),
        ))), 0, 12);

        if ($words === []) {
            return [];
        }

        $sections = $this->sections();
        $points = [];

        foreach ($words as $word) {
            // "deploying" finds "deploy", "certificates" finds "certificate".
            $stem = mb_strlen($word) > 5 ? (string) preg_replace('/(ing|ies|es|ed|s)$/u', '', $word) : $word;
            $in = [];

            foreach ($sections as $i => $section) {
                $p = min(4, mb_substr_count(mb_strtolower($section['text']), $stem))
                    + (str_contains(mb_strtolower($section['heading']), $stem) ? 6 : 0)
                    + (str_contains(mb_strtolower($section['title']), $stem) ? 4 : 0);

                if ($p > 0) {
                    $in[$i] = $p;
                }
            }

            // A word that is on every page says little about which one is meant.
            foreach ($in as $i => $p) {
                $points[$i][] = $p * log(1 + count($sections) / count($in));
            }
        }

        $scored = array_map(fn (array $p) => array_sum($p) * count($p), $points);
        arsort($scored);

        return array_map(fn (int $i) => $sections[$i], array_slice(array_keys($scored), 0, $limit));
    }

    /**
     * @return list<array{title: string, heading: string, url: string, text: string}>
     */
    public function sections(): array
    {
        if ($this->sections !== null) {
            return $this->sections;
        }

        $root = resource_path('assistant/docs');
        $sections = [];

        foreach (File::isDirectory($root) ? File::allFiles($root) : [] as $file) {
            if ($file->getExtension() === 'md') {
                array_push($sections, ...$this->split(str_replace('\\', '/', $file->getRelativePathname()), $file->getContents()));
            }
        }

        return $this->sections = $sections;
    }

    /**
     * @return list<array{title: string, heading: string, url: string, text: string}>
     */
    private function split(string $path, string $markdown): array
    {
        $title = Str::headline(basename($path, '.md'));
        $address = (string) preg_replace('#(^|/)index$#', '', substr($path, 0, -3));

        if (preg_match('/\A---\n(.*?)\n---\n/s', $markdown, $front) === 1) {
            $markdown = substr($markdown, strlen($front[0]));
            $title = preg_match('/^title:\s*"?(.+?)"?\s*$/m', $front[1], $m) === 1 ? $m[1] : $title;
            $address = preg_match('/^slug:\s*(\S+)/m', $front[1], $m) === 1 ? ltrim($m[1], '/') : $address;
        }

        // Links between pages are of no use outside of them; what they say is.
        $markdown = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $markdown);
        $sections = [];
        $heading = $title;
        $anchor = '';
        $lines = [];
        $code = false;

        $finish = function () use (&$sections, &$heading, &$anchor, &$lines, $title, $address): void {
            $text = trim(implode("\n", $lines));

            if ($text !== '') {
                $sections[] = ['title' => $title, 'heading' => $heading, 'url' => self::SITE.$address.$anchor, 'text' => Str::limit($text, 3000)];
            }

            $lines = [];
        };

        foreach (explode("\n", $markdown) as $line) {
            $code = str_starts_with(ltrim($line), '```') ? ! $code : $code;

            if (! $code && preg_match('/^(#{1,4})\s+(.+?)\s*(?:\{#([\w-]+)\})?$/', $line, $m) === 1) {
                $finish();
                $heading = str_replace('`', '', $m[2]);
                $anchor = strlen($m[1]) === 1 ? '' : '#'.($m[3] ?? $this->anchor($heading));
            } else {
                $lines[] = $line;
            }
        }

        $finish();

        return $sections;
    }

    /** As the documentation site makes them. */
    private function anchor(string $heading): string
    {
        return str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N}\s_-]/u', '', mb_strtolower($heading)));
    }
}
