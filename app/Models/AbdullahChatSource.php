<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One chat history file (a WhatsApp export: .json, .txt, .zip or .csv) the owner uploaded
 * for Abdullah to learn from. Kept on the private disk, never public: it holds
 * customers' names and numbers.
 *
 * @property int $id
 * @property string $original_name
 * @property string $path
 * @property int $size
 * @property int|null $uploaded_by
 * @property Carbon|null $created_at
 * @property-read User|null $uploader
 */
final class AbdullahChatSource extends Model
{
    /** Folder on the private (local) disk. */
    public const FOLDER = 'abdullah-chats';

    /** Biggest file accepted, in bytes (export "without media" is far smaller). */
    public const MAX_BYTES = 1024 * 1024 * 1024;

    /** @var list<string> */
    public const EXTENSIONS = ['json', 'txt', 'zip', 'csv'];

    protected $table = 'abdullah_chat_sources';

    /** @var list<string> */
    protected $fillable = ['original_name', 'path', 'size', 'uploaded_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['size' => 'integer', 'uploaded_by' => 'integer'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    protected static function booted(): void
    {
        static::deleted(static function (AbdullahChatSource $source): void {
            Storage::disk('local')->delete($source->path);
        });
    }
}
