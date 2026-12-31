<?php

namespace App\Ai;

use App\Models\User;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * An answer keeps a PHP worker busy until it is finished, and the panel has a dozen of them. So only
 * a few run at once, one for each person, and the rest of the panel stays quick.
 *
 * A new question takes the place of the person's earlier answer: that one was stopped, lost with a
 * closed tab or died with its process, and none of these can say so while the model is silent.
 */
class AnswerSlots
{
    public const AT_ONCE = 3;

    /** Longer than any answer takes; frees the place of one that died. */
    private const SECONDS = 240;

    /** An answer that was replaced can hold its worker until the model speaks, so not without end. */
    private const REPLACE = 3;

    private const REPLACE_WITHIN = 120;

    /** @var list<Lock> */
    private array $held = [];

    private ?int $person = null;

    /** Why there is no place, or null when one was taken. */
    public function take(User $user): ?string
    {
        $mine = Cache::lock("ai:person:{$user->id}", self::SECONDS);

        if (! $mine->get() && ! $this->replace($user, $mine)) {
            return __('Your previous answer is still being written. Try again in a moment.');
        }

        $this->held[] = $mine;

        for ($slot = 0; $slot < self::AT_ONCE; $slot++) {
            $lock = Cache::lock("ai:slot:{$slot}", self::SECONDS);

            if ($lock->get()) {
                $this->held[] = $lock;
                $this->person = $user->id;
                Cache::put("ai:person:{$user->id}:slot", $slot, self::SECONDS);

                return null;
            }
        }

        $this->release();

        return __('The assistant is busy with other questions. Try again in a moment.');
    }

    /** Whether a newer question of the same person has taken this place. */
    public function lost(): bool
    {
        $mine = $this->held[0] ?? null;

        return $mine instanceof CacheLock && ! $mine->isOwnedByCurrentProcess();
    }

    private function replace(User $user, Lock $mine): bool
    {
        if (! RateLimiter::attempt("ai:replace:{$user->id}", self::REPLACE, fn () => true, self::REPLACE_WITHIN)) {
            return false;
        }

        $slot = Cache::pull("ai:person:{$user->id}:slot");

        if (is_numeric($slot)) {
            Cache::lock("ai:slot:{$slot}")->forceRelease();
        }

        $mine->forceRelease();

        return (bool) $mine->get();
    }

    public function release(): void
    {
        if ($this->person !== null && ! $this->lost()) {
            Cache::forget("ai:person:{$this->person}:slot");
        }

        foreach ($this->held as $lock) {
            $lock->release();
        }

        $this->held = [];
    }
}
