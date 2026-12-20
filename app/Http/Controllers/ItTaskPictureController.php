<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Erp\ItTasks\ItDesk;
use App\Models\ItTasks\ItTaskFile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pictures on IT tasks: taking one in, and showing one.
 *
 * A picture is posted straight here (not through Livewire's temporary-upload
 * pipeline, which is unreliable on the host) and kept on the PRIVATE disk: a
 * screenshot of the ERP can show customer data, so nothing here gets a public
 * address. It is shown only to the people who may see its task; before the
 * task is sent, only to the person who uploaded it.
 */
final class ItTaskPictureController extends Controller
{
    public function store(Request $request, ItDesk $desk): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless(ItDesk::ready(), 404);

        $request->validate([
            // Pictures only. No SVG (it can carry script), no PDF. "dimensions"
            // opens the file as a picture, so a renamed file is refused, and
            // keeps out a picture so huge it would freeze the reader's browser.
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:min_width=1,min_height=1,max_width=12000,max_height=12000'],
        ], [
            'file.dimensions' => __('Only pictures can be added here: JPG, PNG or WebP.'),
            'file.required' => __('The picture did not arrive. Try again.'),
            'file.uploaded' => __('The picture did not arrive. Try again.'),
            'file.file' => __('The picture did not arrive. Try again.'),
            'file.mimes' => __('Only pictures can be added here: JPG, PNG or WebP.'),
            'file.max' => __('That picture is too big. Send a screenshot of it instead.'),
        ]);

        $file = $request->file('file');
        abort_if($file === null || is_array($file), 422);

        $record = $desk->storeUpload($user, $file);

        return response()->json(['id' => $record->id, 'url' => route('it_tasks.picture', ['file' => $record->id])]);
    }

    public function show(int $file, ItDesk $desk): StreamedResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless(ItDesk::ready(), 404);

        $record = ItTaskFile::query()->findOrFail($file);
        $task = $record->task;
        if ($task === null) {
            // Not sent yet: it is nobody's business but the person adding it.
            abort_unless($record->user_id > 0 && $record->user_id === $desk->idOf($user), 403);
        } else {
            abort_unless($desk->maySee($user, $task), 403);
        }
        abort_unless(Storage::disk(ItDesk::DISK)->exists($record->path), 404);

        return Storage::disk(ItDesk::DISK)->response($record->path, null, [
            'Content-Type' => $record->mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
