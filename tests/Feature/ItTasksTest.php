<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\ItTasks\ItDesk;
use App\Erp\ItTasks\ItTaskBell;
use App\Erp\Notifications\NotificationCenter;
use App\Erp\Notifications\NotificationItem;
use App\Livewire\ItTasks\ItTaskList;
use App\Livewire\ItTasks\ItTaskPage;
use App\Livewire\Pages\Dashboard;
use App\Models\ItTasks\ItTask;
use App\Models\ItTasks\ItTaskFile;
use App\Models\ItTasks\ItTaskMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * IT Department tasks: the team sends IT what it needs, with pictures; the
 * people chosen as IT and the owner work through the rows. Everybody else
 * sees only the tasks they sent.
 */
final class ItTasksTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $it;

    private User $manager;

    private User $desk;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ItDesk::DISK);

        $this->owner = User::factory()->create(['name' => 'Owner', 'is_admin' => true, 'is_super_admin' => true]);
        $this->it = User::factory()->create(['name' => 'IT Person']);
        $this->manager = User::factory()->create(['name' => 'Manager', 'is_admin' => true]);
        $this->desk = User::factory()->create(['name' => 'Desk One']);
        $this->other = User::factory()->create(['name' => 'Desk Two']);

        app(ItDesk::class)->addHandler($this->it);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function upload(User $by, ?UploadedFile $file = null): int
    {
        $response = $this->actingAs($by)->postJson(route('it_tasks.picture.store'), [
            'file' => $file ?? UploadedFile::fake()->image('screen.png', 640, 480),
        ]);
        $response->assertOk();

        return (int) $response->json('id');
    }

    /** @param  list<int>  $pictures */
    private function task(User $by, string $text = 'The front desk printer shows a red light.', array $pictures = []): ItTask
    {
        return app(ItDesk::class)->create($by, $text, $pictures);
    }

    /** @return list<string> */
    private function bell(User $user): array
    {
        return array_map(static fn (NotificationItem $item): string => $item->title, ItTaskBell::for($user));
    }

    // ---- sending ---------------------------------------------------------------

    public function test_anybody_signed_in_sends_a_task_with_pictures(): void
    {
        $first = $this->upload($this->desk);
        $second = $this->upload($this->desk, UploadedFile::fake()->image('photo.jpg', 1200, 900));

        Livewire::actingAs($this->desk)->test(ItTaskList::class)
            ->call('compose')
            ->assertSeeHtml('data-task-form')
            ->set('description', '  The front desk printer shows a red light.  ')
            ->call('send', [$first, $second])
            ->assertHasNoErrors()
            ->assertDontSeeHtml('data-task-form')
            ->assertSeeHtml('data-it-notice')
            ->assertSee('The front desk printer shows a red light.');

        $task = ItTask::query()->sole();
        $this->assertSame($this->desk->id, $task->user_id);
        $this->assertSame('The front desk printer shows a red light.', $task->description);
        $this->assertSame(ItTask::NEW, $task->status);
        $this->assertSame([$first, $second], $task->files->modelKeys());
        foreach ($task->files as $file) {
            Storage::disk(ItDesk::DISK)->assertExists($file->path);
            $this->assertStringStartsWith(ItDesk::FOLDER . '/', $file->path);
        }
    }

    public function test_a_task_needs_its_description(): void
    {
        Livewire::actingAs($this->desk)->test(ItTaskList::class)
            ->call('compose')
            ->set('description', '   ')
            ->call('send', [])
            ->assertHasErrors('description')
            ->assertSeeHtml('data-task-error');

        $this->assertSame(0, ItTask::query()->count());
    }

    public function test_the_dashboard_button_opens_the_form_straight_away(): void
    {
        $this->actingAs($this->desk)->get(route('it_tasks.index', ['new' => 1]))
            ->assertOk()
            ->assertSee('IT Department tasks')
            ->assertSee('data-task-form', false);

        $this->actingAs($this->desk)->get(route('it_tasks.index'))
            ->assertOk()
            ->assertDontSee('data-task-form', false);
    }

    // ---- who sees what ---------------------------------------------------------

    public function test_a_person_sees_only_the_tasks_they_sent(): void
    {
        $mine = $this->task($this->desk, 'My screen is cracked.');
        $theirs = $this->task($this->other, 'Please reset the wifi.');

        Livewire::actingAs($this->desk)->test(ItTaskList::class)
            ->assertSee('My screen is cracked.')
            ->assertDontSee('Please reset the wifi.')
            // No sender column and no IT buttons on a person's own list.
            ->assertDontSeeHtml('data-task-sender')
            ->assertDontSeeHtml('data-start-task');

        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $mine->id])->assertOk();
        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $theirs->id])->assertForbidden();
        $this->actingAs($this->desk)->get(route('it_tasks.show', ['task' => $theirs->id]))->assertForbidden();
    }

    public function test_it_and_the_owner_see_every_task_but_another_admin_does_not(): void
    {
        $task = $this->task($this->desk, 'My screen is cracked.');

        foreach ([$this->it, $this->owner] as $user) {
            Livewire::actingAs($user)->test(ItTaskList::class)
                ->assertSee('My screen is cracked.')
                ->assertSee('Desk One')
                ->assertSeeHtml('data-start-task')
                // One company database only: no need to say which company a task is from.
                ->assertDontSeeHtml('data-task-company');
            Livewire::actingAs($user)->test(ItTaskPage::class, ['task' => $task->id])
                ->assertOk()
                ->assertSeeHtml('data-task-actions');
        }

        // Being an admin is not being IT: the owner chose who sees the tasks.
        Livewire::actingAs($this->manager)->test(ItTaskList::class)->assertDontSee('My screen is cracked.');
        Livewire::actingAs($this->manager)->test(ItTaskPage::class, ['task' => $task->id])->assertForbidden();
    }

    public function test_a_person_taken_off_it_sees_only_their_own_tasks_again(): void
    {
        $task = $this->task($this->desk);
        app(ItDesk::class)->removeHandler($this->it->id);

        Livewire::actingAs($this->it)->test(ItTaskPage::class, ['task' => $task->id])->assertForbidden();
        Livewire::actingAs($this->it)->test(ItTaskList::class)->call('start', $task->id)->assertForbidden();
    }

    // ---- the buttons -----------------------------------------------------------

    public function test_only_it_and_the_owner_change_a_task(): void
    {
        $task = $this->task($this->desk);

        foreach ([$this->desk, $this->other, $this->manager] as $user) {
            foreach (['start', 'finish', 'reopen', 'askReject'] as $action) {
                Livewire::actingAs($user)->test(ItTaskList::class)->call($action, $task->id)->assertForbidden();
            }
            Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $task->id])->call('finish', $task->id)->assertForbidden();
        }
        $this->assertSame(ItTask::NEW, $task->fresh()?->status);
        $this->assertSame(0, ItTaskMessage::query()->count());
    }

    public function test_it_starts_a_task_then_marks_it_done_and_can_open_it_again(): void
    {
        $task = $this->task($this->desk);

        $list = Livewire::actingAs($this->it)->test(ItTaskList::class);
        $list->assertSeeHtml('data-start-task')
            ->call('start', $task->id)
            ->assertSeeHtml('data-task-status="active"')
            ->assertSeeHtml('data-finish-task')
            ->assertDontSeeHtml('data-start-task');

        $task->refresh();
        $this->assertSame(ItTask::ACTIVE, $task->status);
        $this->assertSame($this->it->id, $task->handled_by_user_id);
        $this->assertNotNull($task->started_at);

        $list->call('finish', $task->id);
        $task->refresh();
        $this->assertSame(ItTask::DONE, $task->status);
        $this->assertNotNull($task->done_at);
        // Finished and seen by IT: it has left the Open tab and sits under Done.
        $list->assertDontSeeHtml('data-task-row="' . $task->id . '"')
            ->call('show', 'done')
            ->assertSeeHtml('data-task-row="' . $task->id . '"')
            ->assertSeeHtml('data-reopen-task');

        $list->call('reopen', $task->id);
        $task->refresh();
        $this->assertSame(ItTask::ACTIVE, $task->status);
        $this->assertNull($task->done_at);

        $this->assertSame(['active', 'done', 'reopened'], ItTaskMessage::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame([ItTaskMessage::STATUS], ItTaskMessage::query()->distinct()->pluck('kind')->all());
    }

    public function test_a_new_task_can_be_marked_done_without_starting_it(): void
    {
        $task = $this->task($this->desk);

        Livewire::actingAs($this->owner)->test(ItTaskPage::class, ['task' => $task->id])
            ->call('finish', $task->id)
            ->assertSeeHtml('data-task-status="done"')
            ->assertSee('You marked it Done');

        $task->refresh();
        $this->assertSame(ItTask::DONE, $task->status);
        $this->assertNotNull($task->started_at);
        $this->assertSame($this->owner->id, $task->handled_by_user_id);
    }

    public function test_rejecting_asks_why_and_the_sender_reads_the_reason(): void
    {
        $task = $this->task($this->desk);

        $page = Livewire::actingAs($this->it)->test(ItTaskPage::class, ['task' => $task->id])
            ->call('askReject', $task->id)
            ->assertSeeHtml('data-reject-dialog')
            ->set('rejectReason', ' ')
            ->call('reject')
            ->assertHasErrors('rejectReason')
            ->assertSeeHtml('data-reject-dialog');
        $this->assertSame(ItTask::NEW, $task->fresh()?->status);

        $page->set('rejectReason', 'We do not buy new screens this year.')
            ->call('reject')
            ->assertHasNoErrors()
            ->assertDontSeeHtml('data-reject-dialog')
            ->assertSeeHtml('data-task-status="rejected"');

        $task->refresh();
        $this->assertSame(ItTask::REJECTED, $task->status);
        $this->assertSame('We do not buy new screens this year.', $task->reject_reason);

        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $task->id])
            ->assertSeeHtml('data-reject-reason-shown')
            ->assertSee('We do not buy new screens this year.')
            ->assertSee('IT Person rejected it')
            // The sender has no buttons, only the reply box.
            ->assertDontSeeHtml('data-task-actions')
            ->assertSeeHtml('data-reply-form');
    }

    public function test_the_reject_dialog_cannot_be_pointed_at_another_task_from_the_browser(): void
    {
        $task = $this->task($this->desk);

        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        Livewire::actingAs($this->it)->test(ItTaskList::class)->set('rejectingId', $task->id);
    }

    public function test_a_change_somebody_already_made_is_not_made_twice(): void
    {
        $task = $this->task($this->desk);
        $desk = app(ItDesk::class);

        $stale = ItTask::query()->findOrFail($task->id);
        $this->assertTrue($desk->start($this->it, $task));
        // The owner still had the "New" row on screen and presses Start too.
        $this->assertFalse($desk->start($this->owner, $stale));
        $this->assertFalse($desk->reopen($this->owner, ItTask::query()->findOrFail($task->id)));

        Livewire::actingAs($this->owner)->test(ItTaskList::class)
            ->call('start', $task->id)
            // A press that changed nothing says how the task stands, not that it worked.
            ->assertSee('was already changed: it is "Active" now.')
            ->assertDontSee('is Active now.');

        $this->assertSame(1, ItTaskMessage::query()->count());
        $this->assertSame($this->it->id, $task->fresh()?->handled_by_user_id);
    }

    // ---- replies ---------------------------------------------------------------

    public function test_replies_go_both_ways_with_words_or_a_picture(): void
    {
        $task = $this->task($this->desk);

        Livewire::actingAs($this->it)->test(ItTaskPage::class, ['task' => $task->id])
            ->set('reply', 'Which printer, the black one?')
            ->call('sendReply', [])
            ->assertHasNoErrors()
            ->assertSet('reply', '')
            ->assertDispatched('it-pictures-reset')
            ->assertSee('Which printer, the black one?');

        $picture = $this->upload($this->desk);
        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $task->id])
            ->assertSee('Which printer, the black one?')
            ->assertSee('IT Person')
            // A picture alone is a reply too.
            ->call('sendReply', [$picture])
            ->assertHasNoErrors();

        $replies = ItTaskMessage::query()->where('kind', ItTaskMessage::REPLY)->orderBy('id')->get();
        $this->assertSame([$this->it->id, $this->desk->id], $replies->pluck('user_id')->all());
        $this->assertNull($replies[1]->body);
        $this->assertSame([$picture], $replies[1]->files->modelKeys());
        // A reply's picture is the reply's, not one of the task's own.
        $this->assertSame([], $task->fresh()?->files->modelKeys());
    }

    public function test_an_empty_reply_is_not_sent(): void
    {
        $task = $this->task($this->desk);
        $notMine = $this->upload($this->other);

        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $task->id])
            ->set('reply', '   ')
            ->call('sendReply', [])
            ->assertHasErrors('reply')
            // Somebody else's picture does not make it a reply either.
            ->call('sendReply', [$notMine])
            ->assertHasErrors('reply');

        $this->assertSame(0, ItTaskMessage::query()->count());
    }

    public function test_a_reply_is_still_possible_on_a_finished_task(): void
    {
        $task = $this->task($this->desk);
        app(ItDesk::class)->finish($this->it, $task);

        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $task->id])
            ->set('reply', 'It stopped working again.')
            ->call('sendReply', [])
            ->assertHasNoErrors();

        // It stays Done, and comes back to IT's first tab flagged as new.
        $this->assertSame(ItTask::DONE, $task->fresh()?->status);
        Livewire::actingAs($this->it)->test(ItTaskList::class)
            ->assertSeeHtml('data-task-row="' . $task->id . '"')
            ->assertSeeHtml('data-task-news');
    }

    // ---- pictures --------------------------------------------------------------

    public function test_only_pictures_are_taken_in(): void
    {
        $bad = [
            UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf'),
            UploadedFile::fake()->createWithContent('drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->createWithContent('page.png', '<html><body>not a picture</body></html>'),
        ];
        foreach ($bad as $file) {
            $this->actingAs($this->desk)->postJson(route('it_tasks.picture.store'), ['file' => $file])
                ->assertStatus(422)
                ->assertJsonValidationErrors('file');
        }
        $this->actingAs($this->desk)->postJson(route('it_tasks.picture.store'), [])->assertStatus(422);

        $this->assertSame(0, ItTaskFile::query()->count());
        $this->assertSame([], Storage::disk(ItDesk::DISK)->allFiles());
    }

    public function test_a_guest_cannot_upload_or_look(): void
    {
        $picture = $this->upload($this->desk);
        auth()->logout();

        $this->postJson(route('it_tasks.picture.store'), ['file' => UploadedFile::fake()->image('a.png')])->assertUnauthorized();
        $this->get(route('it_tasks.picture', ['file' => $picture]))->assertRedirect(route('login'));
        $this->get(route('it_tasks.index'))->assertRedirect(route('login'));
    }

    public function test_a_picture_is_joined_only_by_the_person_who_uploaded_it_and_only_once(): void
    {
        $mine = $this->upload($this->desk);
        $theirs = $this->upload($this->other);
        $desk = app(ItDesk::class);

        $first = $desk->create($this->desk, 'First task.', [$mine, $theirs, 999999]);
        $this->assertSame([$mine], $first->files->modelKeys());
        $this->assertNull(ItTaskFile::query()->findOrFail($theirs)->it_task_id);

        // Already on a task: it cannot be carried over to another one.
        $second = $desk->create($this->desk, 'Second task.', [$mine]);
        $this->assertSame([], $second->files->modelKeys());
        $this->assertSame($first->id, ItTaskFile::query()->findOrFail($mine)->it_task_id);
    }

    public function test_a_task_carries_six_pictures_at_most(): void
    {
        $ids = [];
        for ($i = 0; $i < ItDesk::MAX_PICTURES + 2; $i++) {
            $ids[] = $this->upload($this->desk);
        }

        Livewire::actingAs($this->desk)->test(ItTaskList::class)
            ->set('description', 'Many pictures.')
            ->call('send', $ids)
            ->assertHasNoErrors();

        $this->assertSame(array_slice($ids, 0, ItDesk::MAX_PICTURES), ItTask::query()->sole()->files->modelKeys());
    }

    public function test_picture_numbers_from_the_browser_are_cleaned(): void
    {
        $this->assertSame([3, 7], ItDesk::pictureIds([3, '7', 3, '7', 'x', -1, 2.5, null, [4], '08a']));
        $this->assertSame([], ItDesk::pictureIds([]));
        $this->assertCount(ItDesk::MAX_PICTURES, ItDesk::pictureIds(range(1, 40)));
    }

    public function test_a_picture_is_shown_only_to_those_who_may_see_its_task(): void
    {
        $picture = $this->upload($this->desk);
        $url = route('it_tasks.picture', ['file' => $picture]);

        // Not sent yet: nobody's business but the person adding it, not even IT's.
        $this->actingAs($this->desk)->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        foreach ([$this->other, $this->it, $this->owner] as $user) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }

        $this->task($this->desk, 'With a picture.', [$picture]);

        foreach ([$this->desk, $this->it, $this->owner] as $user) {
            $response = $this->actingAs($user)->get($url)->assertOk();
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        }
        foreach ([$this->other, $this->manager] as $user) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
        $this->actingAs($this->desk)->get(route('it_tasks.picture', ['file' => 999999]))->assertNotFound();
    }

    public function test_a_picture_that_was_never_sent_is_cleared_after_a_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00'));
        $forgotten = $this->upload($this->desk);
        $sent = $this->upload($this->desk);
        $someoneElses = $this->upload($this->other);
        $this->task($this->desk, 'Kept.', [$sent]);
        $path = ItTaskFile::query()->findOrFail($forgotten)->path;

        // The same day: nothing is touched.
        Carbon::setTestNow(Carbon::parse('2026-12-20 20:00:00'));
        $this->upload($this->desk);
        $this->assertNotNull(ItTaskFile::query()->find($forgotten));

        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00'));
        $this->upload($this->desk);

        $this->assertNull(ItTaskFile::query()->find($forgotten));
        Storage::disk(ItDesk::DISK)->assertMissing($path);
        // A picture on a task stays for good, and nobody clears another person's.
        $this->assertNotNull(ItTaskFile::query()->find($sent));
        Storage::disk(ItDesk::DISK)->assertExists(ItTaskFile::query()->findOrFail($sent)->path);
        $this->assertNotNull(ItTaskFile::query()->find($someoneElses));
    }

    // ---- the bell --------------------------------------------------------------

    public function test_the_bell_tells_it_about_a_new_task_and_the_sender_about_the_answer(): void
    {
        $this->assertSame([], $this->bell($this->it));

        $task = $this->task($this->desk);

        $this->assertSame(['IT tasks are waiting'], $this->bell($this->it));
        // IT is chosen, so the owner is left in peace; so is everybody else.
        $this->assertSame([], $this->bell($this->owner));
        $this->assertSame([], $this->bell($this->desk));
        $this->assertSame([], $this->bell($this->other));

        app(ItDesk::class)->start($this->it, $task);

        $this->assertSame([], $this->bell($this->it));
        $this->assertSame(['IT answered you'], $this->bell($this->desk));
        $this->assertSame([], $this->bell($this->other));

        // Opening the task is what clears it.
        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $task->id])->assertOk();
        $this->assertSame([], $this->bell($this->desk));

        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $task->id])
            ->set('reply', 'Thank you, it is the black one.')
            ->call('sendReply', []);
        $this->assertSame(['Something new on IT tasks'], $this->bell($this->it));
        $this->assertSame([], $this->bell($this->desk));

        Livewire::actingAs($this->it)->test(ItTaskPage::class, ['task' => $task->id])->assertOk();
        $this->assertSame([], $this->bell($this->it));
    }

    public function test_the_owner_looking_at_a_task_does_not_clear_it_for_it(): void
    {
        $task = $this->task($this->desk);
        app(ItDesk::class)->start($this->it, $task);
        app(ItDesk::class)->reply($this->desk, $task, 'Any news?');

        Livewire::actingAs($this->owner)->test(ItTaskPage::class, ['task' => $task->id])->assertOk();

        $this->assertSame(['Something new on IT tasks'], $this->bell($this->it));
        // And the owner is not nagged about tasks that are not theirs.
        $this->assertSame([], $this->bell($this->owner));
    }

    public function test_the_owners_reply_reaches_both_it_and_the_sender(): void
    {
        $task = $this->task($this->desk);
        app(ItDesk::class)->start($this->it, $task);
        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $task->id])->assertOk();

        app(ItDesk::class)->reply($this->owner, $task, 'Do this one first, please.');

        $this->assertSame(['Something new on IT tasks'], $this->bell($this->it));
        $this->assertSame(['IT answered you'], $this->bell($this->desk));
    }

    public function test_the_bell_counts_sit_in_the_description_so_a_pop_up_follows_the_number(): void
    {
        $this->task($this->desk);
        $this->task($this->other);

        $items = app(NotificationCenter::class)->forUser($this->it);
        $waiting = collect($items)->first(static fn (NotificationItem $item): bool => $item->title === 'IT tasks are waiting');

        $this->assertInstanceOf(NotificationItem::class, $waiting);
        $this->assertStringContainsString('2', $waiting->description);
        $this->assertStringEndsWith('/it-tasks', $waiting->url);
        foreach (ItTaskBell::for($this->it) as $item) {
            $this->assertDoesNotMatchRegularExpression('/\d/', $item->title);
        }
    }

    // ---- who works as IT -------------------------------------------------------

    public function test_with_nobody_chosen_new_tasks_come_to_the_owner_who_is_asked_to_choose(): void
    {
        app(ItDesk::class)->removeHandler($this->it->id);
        $this->task($this->desk);

        $this->assertSame(['IT tasks are waiting'], $this->bell($this->owner));
        $this->assertSame([], $this->bell($this->it));

        Livewire::actingAs($this->owner)->test(ItTaskList::class)
            ->assertSeeHtml('data-it-handlers')
            ->assertSee('Nobody is chosen yet')
            ->set('newHandler', (string) $this->it->id)
            ->call('addHandler')
            ->assertHasNoErrors()
            ->assertDontSeeHtml('data-it-handlers"')
            ->assertSeeHtml('data-it-handlers-line')
            ->assertSee('IT Person');

        $this->assertTrue(app(ItDesk::class)->isHandler($this->it));
        $this->assertSame([], $this->bell($this->owner));
        $this->assertSame(['IT tasks are waiting'], $this->bell($this->it));
    }

    public function test_only_the_owner_chooses_who_handles_it_tasks(): void
    {
        foreach ([$this->desk, $this->manager, $this->it] as $user) {
            Livewire::actingAs($user)->test(ItTaskList::class)
                ->assertDontSeeHtml('data-it-handlers')
                ->set('newHandler', (string) $this->desk->id)
                ->call('addHandler')
                ->assertForbidden();
            Livewire::actingAs($user)->test(ItTaskList::class)->call('removeHandler', $this->it->id)->assertForbidden();
        }
        $this->assertFalse(app(ItDesk::class)->isHandler($this->desk));
        $this->assertTrue(app(ItDesk::class)->isHandler($this->it));

        Livewire::actingAs($this->owner)->test(ItTaskList::class)
            ->set('choosingHandlers', true)
            ->assertSeeHtml('data-remove-handler')
            ->set('newHandler', '')
            ->call('addHandler')
            ->assertHasErrors('newHandler')
            ->call('removeHandler', $this->it->id);
        $this->assertFalse(app(ItDesk::class)->isHandler($this->it));
    }

    public function test_a_paused_account_cannot_be_chosen_and_stops_counting_as_it(): void
    {
        $paused = User::factory()->create(['name' => 'Left Us', 'is_paused' => true]);

        Livewire::actingAs($this->owner)->test(ItTaskList::class)
            ->set('choosingHandlers', true)
            ->assertDontSee('Left Us')
            ->set('newHandler', (string) $paused->id)
            ->call('addHandler')
            ->assertHasErrors('newHandler');

        // IT's own account is paused later: tasks must not wait where nobody looks.
        $this->it->forceFill(['is_paused' => true])->save();
        $this->task($this->desk);
        $this->assertFalse(app(ItDesk::class)->isHandler($this->it->refresh()));
        $this->assertSame(['IT tasks are waiting'], $this->bell($this->owner));
    }

    // ---- the list --------------------------------------------------------------

    public function test_a_finished_task_stays_in_the_senders_first_tab_until_the_answer_is_opened(): void
    {
        $task = $this->task($this->desk);
        app(ItDesk::class)->finish($this->it, $task);
        $row = 'data-task-row="' . $task->id . '"';

        Livewire::actingAs($this->desk)->test(ItTaskList::class)
            ->assertSeeHtml($row)
            ->assertSeeHtml('data-task-news')
            ->assertSee('New answer');

        Livewire::actingAs($this->desk)->test(ItTaskPage::class, ['task' => $task->id])->assertOk();

        Livewire::actingAs($this->desk)->test(ItTaskList::class)
            ->assertDontSeeHtml($row)
            ->call('show', 'done')
            ->assertSeeHtml($row)
            ->assertDontSeeHtml('data-task-news');
    }

    public function test_an_unknown_tab_falls_back_to_the_open_one(): void
    {
        $this->task($this->desk);

        Livewire::actingAs($this->desk)->withQueryParams(['tab' => 'everything'])->test(ItTaskList::class)
            ->assertSet('tab', 'open')
            ->call('show', 'rejected')
            ->assertSet('tab', 'rejected')
            ->assertSeeHtml('data-no-tasks')
            ->call('show', 'nonsense')
            ->assertSet('tab', 'open');
    }

    // ---- the dashboard ---------------------------------------------------------

    public function test_the_dashboard_has_the_button_for_everybody_with_what_waits(): void
    {
        Livewire::actingAs($this->desk)->test(Dashboard::class)
            ->assertSeeHtml('data-dashboard-it-tasks')
            ->assertSeeHtml('data-dashboard-it-new')
            ->assertSee('IT Department tasks')
            ->assertDontSeeHtml('data-dashboard-it-badge');

        $task = $this->task($this->desk);
        $this->task($this->other);

        Livewire::actingAs($this->it)->test(Dashboard::class)
            ->assertSeeHtml('data-dashboard-it-badge')
            ->assertSee('2 waiting');

        app(ItDesk::class)->start($this->it, $task);
        Livewire::actingAs($this->desk)->test(Dashboard::class)
            ->assertSeeHtml('data-dashboard-it-badge')
            ->assertSee('1 new answer');
    }
}
