<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A chat with the assistant. Only the person who had it can open it.
 *
 * @property string $id
 * @property int $user_id
 * @property string $title
 * @property list<array{kind: string, app_id: int, app: string, number: int|null}>|null $allowed
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiConversation extends Model
{
    use HasUlids;

    protected $connection = 'ai';

    protected $table = 'conversations';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['title' => 'encrypted', 'user_id' => 'integer', 'allowed' => 'array'];
    }

    /** @return HasMany<AiMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(AiMessage::class, 'conversation_id');
    }
}
