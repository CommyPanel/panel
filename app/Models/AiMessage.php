<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $conversation_id
 * @property 'user'|'assistant' $role
 * @property string $content
 * @property list<array{tool: string, about: string, step?: array{target: string, url: string, label: string, note: string}, ask?: array{kind: string, app_id: int, app: string, number: int|null}}>|null $looked_at
 * @property string|null $model
 * @property bool $cut_short
 */
class AiMessage extends Model
{
    protected $connection = 'ai';

    protected $table = 'messages';

    protected $guarded = [];

    /** @var list<string> */
    protected $touches = ['conversation'];

    protected function casts(): array
    {
        return ['content' => 'encrypted', 'looked_at' => 'encrypted:array', 'cut_short' => 'boolean'];
    }

    /**
     * What the assistant asked to read at the end of this message.
     *
     * @return array{kind: string, app_id: int, app: string, number: int|null}|null
     */
    public function ask(): ?array
    {
        return array_column($this->looked_at ?? [], 'ask')[0] ?? null;
    }

    /** @return BelongsTo<AiConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }
}
