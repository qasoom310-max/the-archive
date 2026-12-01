<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A reviewer's comment on one of Abdullah's website chats, which he follows
 * from then on while active. Lessons never override prices or the owner's
 * rules (the prompt says so, and prices only come from code anyway).
 *
 * @property int $id
 * @property int|null $chat_id
 * @property string $lesson
 * @property int|null $author_id
 * @property bool $active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class AbdullahWebLesson extends Model
{
    /** How many lessons go into a chat — keeps each reply quick and cheap. */
    public const MAX_IN_PROMPT = 60;

    protected $table = 'abdullah_web_lessons';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['chat_id' => 'integer', 'author_id' => 'integer', 'active' => 'boolean'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** The active lessons, newest first, as Abdullah reads them. */
    public static function knowledge(): string
    {
        $lines = [];
        foreach (self::query()->where('active', true)->latest('id')->limit(self::MAX_IN_PROMPT)->get() as $l) {
            $lines[] = '- ' . mb_substr(trim($l->lesson), 0, 600);
        }

        return implode("\n", $lines);
    }
}
