<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A question Abdullah could not answer a website customer. The owner answers
 * it on Settings → Abdullah → On the website; an active answer is given to
 * Abdullah in every chat after that. Answers never override prices or the
 * owner's rules — they are background knowledge.
 *
 * @property int $id
 * @property int|null $chat_id
 * @property string $question
 * @property string|null $answer
 * @property int|null $answered_by
 * @property Carbon|null $answered_at
 * @property bool $active
 * @property Carbon|null $created_at
 */
final class AbdullahWebQuestion extends Model
{
    /** How many answers go into a chat — keeps every reply quick and cheap. */
    public const MAX_IN_PROMPT = 60;

    protected $table = 'abdullah_web_questions';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['chat_id' => 'integer', 'answered_by' => 'integer', 'answered_at' => 'datetime', 'active' => 'boolean'];
    }

    /** The owner's answers, as Abdullah reads them. */
    public static function knowledge(): string
    {
        $lines = [];
        foreach (self::query()->where('active', true)->whereNotNull('answer')->latest('answered_at')->limit(self::MAX_IN_PROMPT)->get() as $q) {
            $lines[] = '- Q: ' . mb_substr(trim($q->question), 0, 300) . "\n  A: " . mb_substr(trim((string) $q->answer), 0, 600);
        }

        return implode("\n", $lines);
    }
}
