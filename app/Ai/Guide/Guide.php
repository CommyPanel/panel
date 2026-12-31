<?php

namespace App\Ai\Guide;

/** The places pointed to while one answer is written, on their way to the browser. */
class Guide
{
    /** More at once is a manual, not a hint. */
    public const MOST = 8;

    /** @var list<array{target: string, url: string, label: string, note: string}> */
    private array $waiting = [];

    private int $shown = 0;

    /** @param array{target: string, url: string, label: string, note: string} $step */
    public function add(array $step): bool
    {
        if ($this->shown >= self::MOST) {
            return false;
        }

        $this->waiting[] = $step;
        $this->shown++;

        return true;
    }

    /** @return list<array{target: string, url: string, label: string, note: string}> */
    public function take(): array
    {
        [$steps, $this->waiting] = [$this->waiting, []];

        return $steps;
    }
}
