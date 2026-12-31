<?php

namespace App\Ai;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Counts the tokens used in a calendar month against the limits in the settings. */
class TokenUsage
{
    public function __construct(private readonly AiSettings $settings) {}

    public function add(User $user, int $tokens): void
    {
        if ($tokens <= 0) {
            return;
        }

        $this->table()->insertOrIgnore(['month' => $this->month(), 'user_id' => $user->id, 'tokens' => 0]);
        $this->table()->where(['month' => $this->month(), 'user_id' => $user->id])->increment('tokens', $tokens);
    }

    public function thisMonth(?User $user = null): int
    {
        return (int) $this->table()->where('month', $this->month())
            ->when($user !== null, fn (Builder $q) => $q->where('user_id', $user?->id))
            ->sum('tokens');
    }

    /** Why this person cannot ask anything more this month, or null when they can. */
    public function problem(User $user): ?string
    {
        $limits = $this->settings->toArray();

        if ($limits['person_tokens'] !== null && $this->thisMonth($user) >= $limits['person_tokens']) {
            return __('You have used your share of the assistant for this month.');
        }

        if ($limits['panel_tokens'] !== null && $this->thisMonth() >= $limits['panel_tokens']) {
            return __('The assistant\'s limit for this month is used up.');
        }

        return null;
    }

    private function table(): Builder
    {
        return DB::connection('ai')->table('token_usage');
    }

    private function month(): string
    {
        return now()->format('Y-m');
    }
}
