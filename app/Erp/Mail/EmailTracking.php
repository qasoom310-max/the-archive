<?php

declare(strict_types=1);

namespace App\Erp\Mail;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\CustomerEmailTrack;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Throwable;
use WeakMap;

/**
 * Says whether a customer opened an email, and whether they pressed its button.
 *
 * Every email that is drawn by the customer layout AND knows which record it
 * is about ({@see CustomerDocument::about()}) gets, at the moment it is handed
 * to the mail server:
 *
 * - a hidden 1×1 picture served by the ERP: a mail program that shows pictures
 *   asks for it when the email is opened;
 * - its button pointed at the ERP, which counts the press and then sends the
 *   customer on to where the button really goes.
 *
 * "Opened" is a hint, never proof. Some mail programs fetch pictures by
 * themselves (iPhone Mail) and some never do (Outlook, until the reader allows
 * it), so an email with no open is "not seen yet", not "ignored". A pressed
 * link is the stronger sign. Emails to staff, tests and previews carry no
 * record and are left exactly as they were.
 *
 * Nothing here may ever stop or change the sending itself: every step is
 * guarded, and a failure only means that one email is not followed.
 */
final class EmailTracking
{
    /**
     * A mail filter opens every picture and link the second an email lands.
     * Anything this soon after sending is a machine, not the customer.
     */
    public const QUIET_SECONDS = 10;

    /** @var WeakMap<CustomerDocument, int> emails handed over but not yet confirmed sent */
    private WeakMap $pending;

    /** @var array<string, bool> */
    private array $ready = [];

    public function __construct(
        private readonly WorkspaceManager $workspaces,
        private readonly ActivityLogger $activity,
    ) {
        $this->pending = new WeakMap();
    }

    /** The email is about to go: remember it, add the picture, point the button here. */
    public function sending(MessageSending $event): void
    {
        try {
            $document = $event->data['document'] ?? null;
            $message = $event->message;

            if (! $document instanceof CustomerDocument || $document->recordType === null || $document->recordId === null) {
                return;
            }

            $html = $message->getHtmlBody();
            $to = $message->getTo()[0] ?? null;
            if (! is_string($html) || $html === '' || $to === null || ! $this->ready()) {
                return;
            }

            $token = Str::random(40);
            $base = url('/api/mail/' . ($this->workspaces->activeWorkspaceId() ?? 0) . '/' . $token);
            $link = $document->button['url'] ?? null;

            // The button only (its first appearance). The same address written
            // out under it stays as it is: a link whose text is one address and
            // whose target is another is what a mail filter calls phishing, and
            // it must keep working if the ERP is ever unreachable.
            if (is_string($link) && $link !== '') {
                $needle = 'href="' . e($link) . '"';
                $at = strpos($html, $needle);
                if ($at === false) {
                    $link = null;
                } else {
                    $html = substr_replace($html, 'href="' . e($base . '/go') . '"', $at, strlen($needle));
                }
            } else {
                $link = null;
            }

            $picture = '<img src="' . e($base . '/seen.gif') . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;">';
            $end = strripos($html, '</body>');
            $html = $end === false ? $html . $picture : substr_replace($html, $picture, $end, 0);

            $track = CustomerEmailTrack::query()->create([
                'token' => $token,
                'record_type' => $document->recordType,
                'record_id' => $document->recordId,
                'label' => Str::limit($document->label, 180, ''),
                'subject' => Str::limit($document->subject, 250, ''),
                'to_address' => Str::limit($to->getAddress(), 190, ''),
                'link_url' => $link,
            ]);

            $message->html($html, $message->getHtmlCharset() ?? 'utf-8');
            $this->pending[$document] = (int) $track->id;
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The mail server took it. An email that failed keeps no sent time and is never shown. */
    public function sent(MessageSent $event): void
    {
        try {
            $document = $event->data['document'] ?? null;
            if (! $document instanceof CustomerDocument || ! isset($this->pending[$document])) {
                return;
            }

            CustomerEmailTrack::query()->whereKey($this->pending[$document])->update(['sent_at' => Carbon::now()]);
            unset($this->pending[$document]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A mail program asked for the hidden picture. */
    public function opened(int $workspaceId, string $token): void
    {
        $this->workspaces->runFor($workspaceId > 0 ? $workspaceId : null, function () use ($token): void {
            $track = $this->find($token);
            if ($track === null || $this->tooSoon($track)) {
                return;
            }

            $now = Carbon::now();
            $first = $track->first_opened_at === null;

            $track->forceFill([
                'first_opened_at' => $track->first_opened_at ?? $now,
                'last_opened_at' => $now,
                'open_count' => $track->open_count + 1,
            ])->save();

            if ($first) {
                $this->history($track, 'email_opened', 'opened by');
            }
        });
    }

    /**
     * The customer pressed the button. Returns where to send them, or null
     * when this is not an email of ours.
     */
    public function pressed(int $workspaceId, string $token, bool $count = true): ?string
    {
        return $this->workspaces->runFor($workspaceId > 0 ? $workspaceId : null, function () use ($token, $count): ?string {
            $track = $this->find($token);
            if ($track === null || ! is_string($track->link_url) || $track->link_url === '') {
                return null;
            }

            if ($count && ! $this->tooSoon($track)) {
                $now = Carbon::now();
                $first = $track->first_pressed_at === null;

                // Whoever pressed the button has the email open, even when
                // their mail program never asked for the picture.
                $track->forceFill([
                    'first_pressed_at' => $track->first_pressed_at ?? $now,
                    'last_pressed_at' => $now,
                    'press_count' => $track->press_count + 1,
                    'first_opened_at' => $track->first_opened_at ?? $now,
                    'last_opened_at' => $track->last_opened_at ?? $now,
                ])->save();

                if ($first) {
                    $this->history($track, 'email_link', 'link pressed by');
                }
            }

            return $track->link_url;
        });
    }

    /**
     * What is known about the emails sent for each of these records, for the
     * small mark beside a reference on a list. One query for the whole page.
     *
     * @param  iterable<Model>  $records  all of one kind
     * @return array<int, array{state: string, to: string, emails: int, sent_at: Carbon, opened_at: Carbon|null, opens: int, pressed_at: Carbon|null}>
     */
    public function marksFor(iterable $records): array
    {
        $type = null;
        $ids = [];
        foreach ($records as $record) {
            $type ??= $record->getMorphClass();
            $ids[] = (int) $record->getKey();
        }

        return $type === null ? [] : $this->marks($type, $ids);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{state: string, to: string, emails: int, sent_at: Carbon, opened_at: Carbon|null, opens: int, pressed_at: Carbon|null}>
     */
    public function marks(string $recordType, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        try {
            if ($ids === [] || ! $this->ready()) {
                return [];
            }

            $marks = [];
            $tracks = CustomerEmailTrack::query()
                ->where('record_type', $recordType)
                ->whereIn('record_id', $ids)
                ->whereNotNull('sent_at')
                ->orderBy('id')
                ->get();

            foreach ($tracks as $track) {
                if ($track->sent_at === null) {
                    continue;
                }

                $mark = $marks[$track->record_id] ?? [
                    'state' => 'sent', 'to' => '', 'emails' => 0, 'sent_at' => $track->sent_at,
                    'opened_at' => null, 'opens' => 0, 'pressed_at' => null,
                ];

                // The newest email names the address and the day; an open or a
                // press of ANY of them counts for the record.
                $mark['to'] = $track->to_address;
                $mark['sent_at'] = $track->sent_at;
                $mark['emails']++;
                $mark['opens'] += $track->open_count;
                if ($track->last_opened_at !== null && ($mark['opened_at'] === null || $track->last_opened_at->gt($mark['opened_at']))) {
                    $mark['opened_at'] = $track->last_opened_at;
                }
                if ($track->last_pressed_at !== null && ($mark['pressed_at'] === null || $track->last_pressed_at->gt($mark['pressed_at']))) {
                    $mark['pressed_at'] = $track->last_pressed_at;
                }
                $mark['state'] = $mark['pressed_at'] !== null ? 'pressed' : ($mark['opened_at'] !== null ? 'opened' : 'sent');

                $marks[$track->record_id] = $mark;
            }

            return $marks;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    private function find(string $token): ?CustomerEmailTrack
    {
        if (! $this->ready()) {
            return null;
        }

        return CustomerEmailTrack::query()->where('token', $token)->whereNotNull('sent_at')->first();
    }

    private function tooSoon(CustomerEmailTrack $track): bool
    {
        return $track->sent_at !== null && $track->sent_at->diffInSeconds(Carbon::now(), true) < self::QUIET_SECONDS;
    }

    /** Once per email, on the record's own history when the record is still there. */
    private function history(CustomerEmailTrack $track, string $action, string $verb): void
    {
        $text = trim((string) $track->label) . ': ' . $verb . ' ' . $track->to_address;

        $class = Relation::getMorphedModel($track->record_type) ?? $track->record_type;
        $record = class_exists($class) && is_subclass_of($class, Model::class)
            ? $class::query()->find($track->record_id)
            : null;

        $record instanceof Model
            ? $this->activity->logFor($record, $action, $text)
            : $this->activity->log($action, $track->label, $text);
    }

    /** False in a database that has not been given the table yet (mid-deploy). */
    private function ready(): bool
    {
        $key = DB::getDefaultConnection() . '|' . (string) DB::connection()->getDatabaseName();

        // Only a yes is remembered: a no may turn into a yes at any moment.
        return ($this->ready[$key] ?? false) || ($this->ready[$key] = Schema::hasTable('customer_email_tracks'));
    }
}
