<?php

namespace App\Ai;

use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * An answer keeps a PHP worker busy until it is finished, and the panel has a dozen of them. So only
 * a few run at once, one for each person, and the rest of the panel stays quick.
 */
class AnswerSlots
{
    public const AT_ONCE = 3;

    /** Longer than any answer takes; frees the place of one that died. */
    private const SECONDS = 240;

    /** @var list<Lock> */
    private array $held = [];

    /** Why there is no place, or null when one was taken. */
    public function take(User $user): ?string
    {
        $mine = Cache::lock("ai:person:{$user->id}", self::SECONDS);

        if (! $mine->get()) {
            return __('Your previous answer is still being written. Try again in a moment.');
        }

        $this->held[] = $mine;

        for ($slot = 0; $slot < self::AT_ONCE; $slot++) {
            $lock = Cache::lock("ai:slot:{$slot}", self::SECONDS);

            if ($lock->get()) {
                $this->held[] = $lock;

                return null;
            }
        }

        $this->release();

        return __('The assistant is busy with other questions. Try again in a moment.');
    }

    public function release(): void
    {
        foreach ($this->held as $lock) {
            $lock->release();
        }

        $this->held = [];
    }
}
