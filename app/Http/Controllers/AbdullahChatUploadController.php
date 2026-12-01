<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Erp\Activity\ActivityLogger;
use App\Models\AbdullahChatSource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Receives a chat history file in small pieces (1.5 MB each), so a big
 * WhatsApp export gets past the server's upload size limit. The last piece
 * joins them into one file on the private disk. Owner only.
 */
final class AbdullahChatUploadController
{
    /** Each piece the browser sends, in bytes. Below PHP's 2 MB default. */
    public const CHUNK_BYTES = 1536 * 1024;

    public function __invoke(Request $request, ActivityLogger $activity): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->isSuperAdmin(), 403);

        $maxPieces = (int) ceil(AbdullahChatSource::MAX_BYTES / self::CHUNK_BYTES);
        $data = $request->validate([
            'upload' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0'],
            'total' => ['required', 'integer', 'min:1', 'max:'.$maxPieces],
            'name' => ['required', 'string', 'max:200'],
            'chunk' => ['required', 'file', 'max:'.(int) ceil(self::CHUNK_BYTES / 1024 + 1)],
        ]);

        $ext = strtolower(pathinfo((string) $data['name'], PATHINFO_EXTENSION));
        if (! in_array($ext, AbdullahChatSource::EXTENSIONS, true)) {
            return response()->json(['message' => __('Only a chat export (.json, .txt, .zip or .csv) can be uploaded.')], 422);
        }

        $index = (int) $data['index'];
        $total = (int) $data['total'];
        if ($index >= $total) {
            return response()->json(['message' => __('The upload went wrong. Please try again.')], 422);
        }

        $disk = Storage::disk('local');
        $dir = AbdullahChatSource::FOLDER.'/tmp/'.$data['upload'];
        $disk->putFileAs($dir, $data['chunk'], (string) $index);

        if ($index < $total - 1) {
            return response()->json(['ok' => true]);
        }

        // Last piece: every piece must be there, then join them in order.
        for ($i = 0; $i < $total; $i++) {
            if (! $disk->exists($dir.'/'.$i)) {
                $disk->deleteDirectory($dir);

                return response()->json(['message' => __('The upload went wrong. Please try again.')], 422);
            }
        }

        $final = AbdullahChatSource::FOLDER.'/'.Str::random(40).'.'.$ext;
        $out = fopen($disk->path($final), 'wb');
        $size = 0;
        if ($out !== false) {
            for ($i = 0; $i < $total; $i++) {
                $in = fopen($disk->path($dir.'/'.$i), 'rb');
                if ($in !== false) {
                    $size += (int) stream_copy_to_stream($in, $out);
                    fclose($in);
                }
            }
            fclose($out);
        }
        $disk->deleteDirectory($dir);

        // Only the start of the file is read: it can be hundreds of MB.
        $fh = fopen($disk->path($final), 'rb');
        $head = $fh !== false ? (string) fread($fh, 8192) : '';
        if ($fh !== false) {
            fclose($fh);
        }
        $looksRight = $size > 0 && $size <= AbdullahChatSource::MAX_BYTES
            && match ($ext) {
                'zip' => str_starts_with($head, 'PK'),
                // A JSON export starts with [ or { (after an optional BOM / spaces).
                'json' => in_array(substr(ltrim($head, "\xEF\xBB\xBF \t\r\n"), 0, 1), ['[', '{'], true),
                default => ! str_contains($head, "\0"),
            };
        if (! $looksRight) {
            $disk->delete($final);

            return response()->json(['message' => __('This file is not a chat export (.json, .txt, .zip or .csv), or it is too big.')], 422);
        }

        AbdullahChatSource::query()->create([
            'original_name' => Str::limit(basename((string) $data['name']), 190, ''),
            'path' => $final,
            'size' => $size,
            'uploaded_by' => $user->id,
        ]);
        $activity->log('settings_updated', __('Abdullah'), __('Chat history uploaded: :name', ['name' => basename((string) $data['name'])]));

        return response()->json(['ok' => true, 'done' => true]);
    }
}
