<?php

namespace App\Models;

use App\Ai\AiProviderKind;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * An AI service the assistant may use, with its key: encrypted, hidden, and never handed to a page.
 *
 * @property int $id
 * @property string $name
 * @property AiProviderKind $kind
 * @property string|null $url
 * @property string|null $key
 * @property list<array{id: string, label: string}> $models
 * @property list<string> $offered
 * @property Carbon|null $checked_at
 */
class AiProvider extends Model
{
    public const MAX = 10;

    protected $guarded = [];

    protected $hidden = ['key'];

    protected function casts(): array
    {
        return [
            'kind' => AiProviderKind::class,
            'key' => 'encrypted',
            'models' => 'array',
            'offered' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    public function address(): string
    {
        return $this->kind->url() ?? (string) $this->url;
    }

    public function hasKey(): bool
    {
        return (string) ($this->getAttributes()['key'] ?? '') !== '';
    }

    /** The key, or null when there is none or it cannot be read (the APP_KEY changed since it was saved). */
    public function secret(): ?string
    {
        try {
            return $this->hasKey() ? Crypt::decryptString((string) $this->getAttributes()['key']) : null;
        } catch (DecryptException) {
            return null;
        }
    }
}
