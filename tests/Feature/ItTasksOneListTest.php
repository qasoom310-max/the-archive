<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Admin\StaffRole;
use App\Erp\Admin\UserProvisioner;
use App\Erp\ItTasks\ItDesk;
use App\Erp\ItTasks\ItTaskBell;
use App\Erp\Notifications\NotificationCenter;
use App\Erp\Notifications\NotificationItem;
use App\Erp\Push\PushAlerts;
use App\Erp\Push\PushSender;
use App\Erp\Settings\CompanyTimezone;
use App\Erp\Settings\Setting;
use App\Erp\Tenancy\EachDatabase;
use App\Erp\Tenancy\WorkspaceManager;
use App\Livewire\ItTasks\ItTaskList;
use App\Livewire\ItTasks\ItTaskPage;
use App\Models\ItTasks\ItTask;
use App\Models\ItTasks\ItTaskFile;
use App\Models\ItTasks\ItTaskHandler;
use App\Models\ItTasks\ItTaskMessage;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * IT Department tasks are ONE list for every company database: a task sent
 * inside any database is kept on Main, people are known by their account on
 * Main, and the person picked as IT works through every company's tasks from
 * wherever they are. A company's own top manager still sees that company only.
 */
final class ItTasksOneListTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'migrations/2026_12_20_100002_it_tasks_one_list_for_all.php';

    private string $main;

    private User $owner;

    private User $it;

    private User $desk;

    private Workspace $shop;

    /** Somebody who works only in the second company: this is their sign-in on Main. */
    private User $shopDesk;

    /** The second company's own top manager: their sign-in on Main. */
    private User $shopBoss;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ItDesk::DISK);
        $this->main = DB::getDefaultConnection();

        // On Main: the owner of everything, the person who works as IT, one of the team.
        $this->owner = User::factory()->create(['name' => 'Owner', 'email' => 'owner@erp.test', 'is_admin' => true, 'is_super_admin' => true]);
        $this->it = User::factory()->create(['name' => 'IT Person', 'email' => 'it@erp.test']);
        $this->desk = User::factory()->create(['name' => 'Main Desk', 'email' => 'desk@erp.test']);
        // More people on Main than in the shop, so a person's number is never the same in both.
        User::factory()->count(4)->create();
        app(ItDesk::class)->addHandler($this->it);

        // A second company database, with one of its team and its own top manager.
        $this->shop = app(WorkspaceManager::class)->provision('Second shop', $this->owner, []);
        $people = app(UserProvisioner::class);
        $this->shopDesk = $people->provisionLocked('Shop Desk', 'desk@shop.test', 'password123', $this->shop->id, StaffRole::Staff);
        $this->shopBoss = $people->provisionLocked('Shop Boss', 'boss@shop.test', 'password123', $this->shop->id, StaffRole::SuperAdmin);
    }

    protected function tearDown(): void
    {
        $this->backOnMain();
        Carbon::setTestNow();
        CompanyTimezone::restore('UTC');

        $file = $this->shop->databasePath();
        if ($file !== null && is_file($file)) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /**
     * Runs the work inside the second company's database, as a request there does.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function inShop(Closure $work): mixed
    {
        return app(WorkspaceManager::class)->withTenant((string) $this->shop->databasePath(), $work);
    }

    /** The shop's own copy of a person, found the way the sign-in finds it. Only inside inShop(). */
    private function shopCopy(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    /** A real request that entered the shop leaves the test there: come back, as the next request would. */
    private function backOnMain(): void
    {
        config(['database.default' => $this->main]);
        DB::setDefaultConnection($this->main);
        DB::purge('tenant');
    }

    private function shopTask(string $text = 'The shop till printer is jammed.'): ItTask
    {
        return $this->inShop(fn (): ItTask => app(ItDesk::class)->create($this->shopCopy('desk@shop.test'), $text));
    }

    /** @return list<string> */
    private function bell(User $user): array
    {
        return array_map(static fn (NotificationItem $item): string => $item->title, ItTaskBell::for($user));
    }

    // ---- one list ----------------------------------------------------------------

    public function test_a_task_sent_inside_a_company_database_lands_in_the_one_list(): void
    {
        $leftInTheShop = $this->inShop(function (): int {
            $me = $this->shopCopy('desk@shop.test');
            // The shop numbers its people by itself: not the number Main knows this person by.
            $this->assertNotSame($this->shopDesk->id, $me->id);

            Livewire::actingAs($me)->test(ItTaskList::class)
                ->call('compose')
                ->set('description', 'The shop till printer is jammed.')
                ->call('send', [])
                ->assertHasNoErrors()
                ->assertSee('The shop till printer is jammed.')
                // Somebody who sees only their own tasks needs no company on the row.
                ->assertDontSeeHtml('data-task-company');

            return DB::table('it_tasks')->count();
        });

        // Nothing is kept in the shop's own tables any more: the task is on Main.
        $this->assertSame(0, $leftInTheShop);
        $task = ItTask::query()->sole();
        $this->assertSame($this->shopDesk->id, $task->user_id);
        $this->assertSame($this->shop->id, $task->workspace_id);
        $this->assertSame('Second shop', $task->workspace_name);

        // The person who works as IT, on Main, sees it with who sent it and from which company.
        Livewire::actingAs($this->it)->test(ItTaskList::class)
            ->assertSee('The shop till printer is jammed.')
            ->assertSee('Shop Desk')
            ->assertSeeHtml('data-task-company')
            ->assertSee('Second shop')
            ->assertSeeHtml('data-start-task');
        Livewire::actingAs($this->it)->test(ItTaskPage::class, ['task' => $task->id])
            ->assertOk()
            ->assertSee('Shop Desk')
            ->assertSeeHtml('data-task-company');

        // A task sent on Main carries Main's own name.
        $onMain = app(ItDesk::class)->create($this->desk, 'Main office wifi is slow.');
        $this->assertSame(app(WorkspaceManager::class)->ensureMain()->id, $onMain->workspace_id);
        $this->assertSame('Main', $onMain->workspace_name);
    }

    public function test_it_handles_every_companys_tasks_from_inside_any_database(): void
    {
        $mainTask = app(ItDesk::class)->create($this->desk, 'Main office wifi is slow.');
        $shopTask = $this->shopTask();

        $this->inShop(function () use ($mainTask, $shopTask): void {
            // The person picked once as IT has an account in the shop as well.
            $it = User::factory()->create(['name' => 'IT Person', 'email' => 'it@erp.test']);
            $this->assertNotSame($this->it->id, $it->id);

            Livewire::actingAs($it)->test(ItTaskList::class)
                ->assertSee('The shop till printer is jammed.')
                ->assertSee('Main office wifi is slow.')
                ->assertSee('Main Desk') // somebody the shop's own database has never heard of
                ->assertSeeHtml('data-task-company')
                ->call('start', $mainTask->id)
                ->assertHasNoErrors();

            Livewire::actingAs($it)->test(ItTaskPage::class, ['task' => $shopTask->id])
                ->assertOk()
                ->assertSeeHtml('data-task-actions')
                ->set('reply', 'Open the lid and pull the paper out.')
                ->call('sendReply', [])
                ->assertHasNoErrors();
        });

        // What IT did is kept under the number Main knows them by.
        $mainTask->refresh();
        $this->assertSame(ItTask::ACTIVE, $mainTask->status);
        $this->assertSame($this->it->id, $mainTask->handled_by_user_id);
        $reply = ItTaskMessage::query()->where('it_task_id', $shopTask->id)->where('kind', ItTaskMessage::REPLY)->sole();
        $this->assertSame($this->it->id, $reply->user_id);

        // The sender, in the shop, is told, reads the answer and who wrote it.
        $this->inShop(function () use ($mainTask, $shopTask): void {
            $me = $this->shopCopy('desk@shop.test');
            $this->assertSame(['IT answered you'], $this->bell($me));

            Livewire::actingAs($me)->test(ItTaskPage::class, ['task' => $shopTask->id])
                ->assertOk()
                ->assertSee('Open the lid and pull the paper out.')
                ->assertSee('IT Person')
                ->assertDontSeeHtml('data-task-actions');
            $this->assertSame([], $this->bell($me));

            // Still only their own: not a task from another company.
            Livewire::actingAs($me)->test(ItTaskList::class)->assertDontSee('Main office wifi is slow.');
            Livewire::actingAs($me)->test(ItTaskPage::class, ['task' => $mainTask->id])->assertForbidden();
        });
    }

    // ---- a company's own top manager ---------------------------------------------

    public function test_a_companys_own_top_manager_sees_and_changes_only_that_companys_tasks(): void
    {
        $mainTask = app(ItDesk::class)->create($this->desk, 'Main office wifi is slow.');
        $shopTask = $this->shopTask();

        $this->inShop(function () use ($mainTask, $shopTask): void {
            $boss = $this->shopCopy('boss@shop.test');
            $this->assertTrue($boss->isSuperAdmin());

            Livewire::actingAs($boss)->test(ItTaskList::class)
                ->assertSee('The shop till printer is jammed.')
                ->assertSee('Shop Desk')
                ->assertSeeHtml('data-start-task')
                ->assertDontSee('Main office wifi is slow.')
                // One company only, so no company on the row.
                ->assertDontSeeHtml('data-task-company')
                // Not the owner of everything: does not choose who works as IT.
                ->assertDontSeeHtml('data-it-handlers')
                ->assertDontSeeHtml('data-it-handlers-line');

            foreach (['start', 'finish', 'reopen', 'askReject'] as $action) {
                Livewire::actingAs($boss)->test(ItTaskList::class)->call($action, $mainTask->id)->assertForbidden();
            }
            Livewire::actingAs($boss)->test(ItTaskPage::class, ['task' => $mainTask->id])->assertForbidden();
            Livewire::actingAs($boss)->test(ItTaskList::class)
                ->set('newHandler', (string) $this->shopBoss->id)->call('addHandler')->assertForbidden();
            Livewire::actingAs($boss)->test(ItTaskList::class)->call('removeHandler', $this->it->id)->assertForbidden();

            Livewire::actingAs($boss)->test(ItTaskList::class)->call('start', $shopTask->id)->assertHasNoErrors();
        });

        $this->assertSame(ItTask::NEW, $mainTask->fresh()?->status);
        $this->assertSame(ItTask::ACTIVE, $shopTask->fresh()?->status);
        $this->assertSame($this->shopBoss->id, $shopTask->fresh()?->handled_by_user_id);
        $this->assertSame([$this->it->id], ItTaskHandler::query()->pluck('user_id')->all());
    }

    public function test_a_picture_is_never_shown_to_somebody_from_another_company(): void
    {
        // Real requests: the sign-in is on Main, and somebody tied to the shop is taken into it.
        $upload = $this->actingAs($this->shopDesk)->postJson(route('it_tasks.picture.store'), [
            'file' => UploadedFile::fake()->image('till.png', 640, 480),
        ]);
        $upload->assertOk();
        $shopPicture = (int) $upload->json('id');
        $this->backOnMain();
        $this->assertSame($this->shopDesk->id, ItTaskFile::query()->findOrFail($shopPicture)->user_id);

        $shopTask = $this->inShop(fn (): ItTask => app(ItDesk::class)
            ->create($this->shopCopy('desk@shop.test'), 'The shop till printer is jammed.', [$shopPicture]));
        $this->assertSame([$shopPicture], $shopTask->files->modelKeys());

        $upload = $this->actingAs($this->desk)->postJson(route('it_tasks.picture.store'), [
            'file' => UploadedFile::fake()->image('wifi.png', 640, 480),
        ]);
        $upload->assertOk();
        $mainPicture = (int) $upload->json('id');
        $mainTask = app(ItDesk::class)->create($this->desk, 'Main office wifi is slow.', [$mainPicture]);

        // The shop's top manager: the shop's picture, never Main's.
        $this->actingAs($this->shopBoss)->get(route('it_tasks.picture', ['file' => $shopPicture]))->assertOk();
        $this->backOnMain();
        $this->actingAs($this->shopBoss)->get(route('it_tasks.picture', ['file' => $mainPicture]))->assertForbidden();
        $this->backOnMain();
        $this->actingAs($this->shopBoss)->get(route('it_tasks.show', ['task' => $mainTask->id]))->assertForbidden();
        $this->backOnMain();

        // Somebody of the shop's team: their own, never another company's.
        $this->actingAs($this->shopDesk)->get(route('it_tasks.picture', ['file' => $shopPicture]))->assertOk();
        $this->backOnMain();
        $this->actingAs($this->shopDesk)->get(route('it_tasks.picture', ['file' => $mainPicture]))->assertForbidden();
        $this->backOnMain();

        // Somebody of Main's team: never the shop's.
        $this->actingAs($this->desk)->get(route('it_tasks.picture', ['file' => $shopPicture]))->assertForbidden();

        // The person who works as IT: both.
        $this->actingAs($this->it)->get(route('it_tasks.picture', ['file' => $shopPicture]))->assertOk();
        $this->actingAs($this->it)->get(route('it_tasks.picture', ['file' => $mainPicture]))->assertOk();
    }

    // ---- who works as IT ------------------------------------------------------------

    public function test_only_the_owner_of_everything_picks_who_works_as_it_from_any_database(): void
    {
        app(ItDesk::class)->removeHandler($this->it->id);

        $this->inShop(function (): void {
            // The owner is the owner because of the account on Main, whatever the copy here says.
            $owner = $this->shopCopy('owner@erp.test');

            Livewire::actingAs($owner)->test(ItTaskList::class)
                ->assertSeeHtml('data-it-handlers')
                // Everybody who signs in can be picked, from every company.
                ->assertSee('Shop Desk')
                ->assertSee('Main Desk')
                ->set('newHandler', (string) $this->it->id)
                ->call('addHandler')
                ->assertHasNoErrors()
                ->assertSeeHtml('data-it-handlers-line')
                ->assertSee('IT Person');
        });

        $this->assertSame([$this->it->id], ItTaskHandler::query()->pluck('user_id')->all());
        $this->assertTrue(app(ItDesk::class)->isHandler($this->it));

        // The same rank on Main, but tied to one company: not the owner of everything.
        $tied = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'home_workspace_id' => $this->shop->id]);
        $desk = app(ItDesk::class);
        $this->assertTrue($desk->isOwner($this->owner));
        $this->assertFalse($desk->isOwner($tied));
        $this->assertFalse($desk->seesAll($tied));
        $this->assertNull($desk->companyManagedBy($tied), 'and no company on Main to manage either');
        Livewire::actingAs($tied)->test(ItTaskList::class)
            ->set('newHandler', (string) $this->desk->id)->call('addHandler')->assertForbidden();
    }

    // ---- the bell and the phone -------------------------------------------------------

    public function test_the_bell_counts_every_company_for_it_and_one_company_for_its_manager(): void
    {
        $this->shopTask();

        // The person who works as IT is told on Main about the shop's task.
        $this->assertSame(['IT tasks are waiting'], $this->bell($this->it));
        // While somebody is picked, nobody else is nagged.
        $this->assertSame([], $this->bell($this->owner));
        $this->inShop(function (): void {
            $this->assertSame([], $this->bell($this->shopCopy('boss@shop.test')));
        });

        // Nobody picked: the owner hears about every company, the shop's manager about the shop.
        app(ItDesk::class)->removeHandler($this->it->id);
        app(ItDesk::class)->create($this->desk, 'Main office wifi is slow.');

        $this->assertSame(2, app(ItDesk::class)->countsFor($this->owner)['waiting']);
        $this->assertSame(0, app(ItDesk::class)->countsFor($this->it)['waiting']);
        $this->inShop(function (): void {
            $desk = app(ItDesk::class);
            $this->assertSame(1, $desk->countsFor($this->shopCopy('boss@shop.test'))['waiting']);
            $this->assertSame(0, $desk->countsFor($this->shopCopy('desk@shop.test'))['waiting']);
            // The owner, inside the shop, still hears about both companies.
            $this->assertSame(2, $desk->countsFor($this->shopCopy('owner@erp.test'))['waiting']);
        });
    }

    public function test_one_it_alert_reaches_a_phone_once_and_names_no_database(): void
    {
        $sender = new ItTasksFakePushSender();
        $this->app->instance(PushSender::class, $sender);

        /** @var list<NotificationItem> $other alerts that belong to one database, as most do */
        $other = [];
        app(NotificationCenter::class)->register(static function (Authenticatable $user) use (&$other): array {
            return $other;
        });

        // The same phone has pop-ups on in both databases.
        $endpoint = 'https://fcm.googleapis.com/fcm/send/it-phone';
        $phone = ['endpoint' => $endpoint, 'endpoint_hash' => PushSubscription::hashOf($endpoint), 'public_key' => 'BPublicKeyForTests', 'auth_token' => 'authForTests'];
        PushSubscription::query()->create($phone + ['user_id' => $this->it->id]);
        $this->inShop(function () use ($phone): void {
            $it = User::factory()->create(['name' => 'IT Person', 'email' => 'it@erp.test']);
            PushSubscription::query()->create($phone + ['user_id' => $it->id]);
        });

        // One pass of the every-minute job: Main, then each company database.
        $pass = static fn (): int => EachDatabase::run(static function (): void {
            app(PushAlerts::class)->run();
        });
        $titles = static fn (): array => array_map(static fn (array $message): string => (string) $message['payload']['title'], $sender->sent);

        $this->assertSame(2, $pass(), 'both databases ran');
        $this->assertSame([], $sender->sent, 'the first look is never news');

        // A task from the shop: one pop-up, not one per database, and no database in its title.
        $this->shopTask();
        $pass();
        $this->assertSame(['IT tasks are waiting'], $titles());

        $pass();
        $this->assertCount(1, $sender->sent, 'nothing changed, nothing sent');

        // The number rises: told again, and again only once.
        app(ItDesk::class)->create($this->desk, 'Main office wifi is slow.');
        $pass();
        $this->assertSame(['IT tasks are waiting', 'IT tasks are waiting'], $titles());

        // An alert that belongs to one database still comes from each, under its name.
        $other = [new NotificationItem('Car papers expiring', '', '/app/rental')];
        $pass();
        $this->assertSame(
            ['IT tasks are waiting', 'IT tasks are waiting', 'Main · Car papers expiring', 'Second shop · Car papers expiring'],
            $titles(),
        );
    }

    // ---- one clock ------------------------------------------------------------------------

    public function test_a_time_is_the_same_moment_on_every_companys_clock(): void
    {
        // Main runs on UTC here; the shop on Bahrain's clock, three hours ahead.
        $this->inShop(static function (): void {
            Setting::set('company.timezone', 'Asia/Bahrain');
        });
        Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00', 'UTC'));

        $task = $this->shopTask();

        // Kept in UTC, whichever clock the sender's database runs on.
        $this->assertSame('2026-12-20 09:00:00', DB::table('it_tasks')->where('id', $task->id)->value('created_at'));
        $this->assertSame('2026-12-20 09:00:00', DB::table('it_tasks')->where('id', $task->id)->value('last_activity_at'));

        // Main reads 09:00 and the shop 12:00: one moment, "just now" for both.
        $onMain = ItTask::query()->findOrFail($task->id);
        $this->assertSame('09:00', $onMain->created_at?->format('H:i'));
        $this->assertTrue($onMain->created_at?->equalTo(now()));
        $this->inShop(function () use ($task): void {
            $inShop = ItTask::query()->findOrFail($task->id);
            $this->assertSame('12:00', $inShop->created_at?->format('H:i'));
            $this->assertTrue($inShop->created_at?->equalTo(now()));
        });

        // IT starts it on Main an hour later, then finishes it from inside the shop.
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $this->assertTrue(app(ItDesk::class)->start($this->it, $onMain));
        $this->assertSame('2026-12-20 10:00:00', DB::table('it_tasks')->where('id', $task->id)->value('started_at'));

        Carbon::setTestNow(Carbon::parse('2026-12-20 10:30:00', 'UTC'));
        $this->inShop(function () use ($task): void {
            $it = User::factory()->create(['name' => 'IT Person', 'email' => 'it@erp.test']);
            $inShop = ItTask::query()->findOrFail($task->id);
            $this->assertSame('13:00', $inShop->started_at?->format('H:i'));
            $this->assertTrue(app(ItDesk::class)->finish($it, $inShop));
        });

        $row = DB::table('it_tasks')->where('id', $task->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('2026-12-20 10:00:00', $row->started_at, 'the start time was not moved by finishing');
        $this->assertSame('2026-12-20 10:30:00', $row->done_at);
        $this->assertSame(
            ['2026-12-20 10:00:00', '2026-12-20 10:30:00'],
            DB::table('it_task_messages')->where('it_task_id', $task->id)->orderBy('id')->pluck('created_at')->all(),
        );
    }

    // ---- what was sent before the change -----------------------------------------------

    public function test_tasks_sent_before_the_change_are_copied_to_the_one_list_once(): void
    {
        $picture = UploadedFile::fake()->image('till.png', 320, 240);
        Storage::disk(ItDesk::DISK)->put(ItDesk::FOLDER . '/old-till.png', (string) file_get_contents((string) $picture->getRealPath()));

        // The shop wrote its times on Bahrain's clock; Main runs on UTC here.
        $this->inShop(static function (): void {
            Setting::set('company.timezone', 'Asia/Bahrain');
        });
        $migration = require database_path(self::MIGRATION);

        [$oldId, $runs] = $this->inShop(function () use ($migration): array {
            $desk = $this->shopCopy('desk@shop.test');
            $boss = $this->shopCopy('boss@shop.test');
            $left = User::factory()->create(['name' => 'Left The Shop', 'email' => 'left@shop.test']); // no sign-in on Main

            // Rows as the first version of the page wrote them: in the shop, with the shop's own numbers.
            $taskId = (int) DB::table('it_tasks')->insertGetId([
                'user_id' => $desk->id, 'description' => 'The shop till printer is jammed.', 'status' => 'active',
                'handled_by_user_id' => $boss->id, 'started_at' => '2026-12-20 12:30:00', 'last_activity_at' => '2026-12-20 12:45:00',
                'created_at' => '2026-12-20 12:00:00', 'updated_at' => '2026-12-20 12:45:00',
            ]);
            DB::table('it_task_messages')->insert([
                'it_task_id' => $taskId, 'user_id' => $boss->id, 'kind' => 'status', 'status' => 'active', 'body' => null,
                'created_at' => '2026-12-20 12:30:00', 'updated_at' => '2026-12-20 12:30:00',
            ]);
            $replyId = (int) DB::table('it_task_messages')->insertGetId([
                'it_task_id' => $taskId, 'user_id' => $left->id, 'kind' => 'reply', 'status' => null, 'body' => 'Tried that already.',
                'created_at' => '2026-12-20 12:45:00', 'updated_at' => '2026-12-20 12:45:00',
            ]);
            DB::table('it_task_files')->insert([
                ['it_task_id' => $taskId, 'it_task_message_id' => null, 'user_id' => $desk->id, 'path' => ItDesk::FOLDER . '/old-till.png', 'mime' => 'image/png', 'size' => 120, 'created_at' => '2026-12-20 12:00:00', 'updated_at' => '2026-12-20 12:00:00'],
                ['it_task_id' => $taskId, 'it_task_message_id' => $replyId, 'user_id' => $left->id, 'path' => ItDesk::FOLDER . '/old-reply.png', 'mime' => 'image/png', 'size' => 90, 'created_at' => '2026-12-20 12:45:00', 'updated_at' => '2026-12-20 12:45:00'],
            ]);
            DB::table('it_task_reads')->insert([
                ['it_task_id' => $taskId, 'user_id' => $boss->id, 'seen_at' => '2026-12-20 12:50:00'],
                ['it_task_id' => $taskId, 'user_id' => $left->id, 'seen_at' => '2026-12-20 12:46:00'],
            ]);
            DB::table('it_tasks')->insert([
                'user_id' => $left->id, 'description' => 'An old request.', 'status' => 'done', 'done_at' => '2026-12-20 11:00:00',
                'last_activity_at' => '2026-12-20 11:00:00', 'created_at' => '2026-12-20 10:00:00', 'updated_at' => '2026-12-20 11:00:00',
            ]);

            $runs = [$migration->copyToMain(), $migration->copyToMain()];

            // Nothing is taken out of the shop's own tables.
            $this->assertSame(2, DB::table('it_tasks')->count());
            $this->assertSame(2, DB::table('it_task_messages')->count());

            return [$taskId, $runs];
        });

        $this->assertSame([2, 0], $runs, 'copied once, and nothing the second time');
        $this->assertSame(2, ItTask::query()->count());

        $task = ItTask::query()->where('origin_id', $oldId)->sole();
        $this->assertSame($this->shop->id, $task->workspace_id);
        $this->assertSame('Second shop', $task->workspace_name);
        $this->assertSame(ItTask::ACTIVE, $task->status);
        // People are known by their number on Main.
        $this->assertSame($this->shopDesk->id, $task->user_id);
        $this->assertSame($this->shopBoss->id, $task->handled_by_user_id);
        // 12:00 on the shop's clock is 09:00 UTC.
        $this->assertSame('2026-12-20 09:00:00', DB::table('it_tasks')->where('id', $task->id)->value('created_at'));
        $this->assertSame('2026-12-20 09:30:00', DB::table('it_tasks')->where('id', $task->id)->value('started_at'));

        $messages = $task->messages;
        $this->assertSame(['status', 'reply'], $messages->pluck('kind')->all());
        $this->assertSame([$this->shopBoss->id, 0], $messages->pluck('user_id')->all(), 'somebody with no sign-in on Main is nobody known');
        $this->assertSame('Tried that already.', $messages[1]->body);
        $this->assertSame('2026-12-20 09:45:00', DB::table('it_task_messages')->where('id', $messages[1]->id)->value('created_at'));

        // The pictures: the same files, each still on its task or its reply.
        $taskPicture = $task->files->sole();
        $this->assertSame(ItDesk::FOLDER . '/old-till.png', $taskPicture->path);
        $this->assertSame($this->shopDesk->id, $taskPicture->user_id);
        $this->assertSame([ItDesk::FOLDER . '/old-reply.png'], $messages[1]->files->pluck('path')->all());
        $this->actingAs($this->it)->get(route('it_tasks.picture', ['file' => $taskPicture->id]))->assertOk();

        // "Seen" is kept for the people Main knows.
        $this->assertSame([$this->shopBoss->id], DB::table('it_task_reads')->where('it_task_id', $task->id)->pluck('user_id')->map(static fn (mixed $id): int => (int) $id)->all());

        // IT reads both in the one list; the sender nobody knows any more is said so.
        Livewire::actingAs($this->it)->test(ItTaskList::class)
            ->assertSee('The shop till printer is jammed.')
            ->assertSee('Shop Desk')
            ->call('show', 'done')
            ->assertSee('An old request.')
            ->assertSee('Removed account');
    }

    public function test_the_tasks_already_on_main_are_named_and_moved_to_utc_once(): void
    {
        Setting::set('company.timezone', 'Asia/Bahrain');
        CompanyTimezone::apply();

        // As the first version of the page left it: no company, times on Main's own clock.
        $id = (int) DB::table('it_tasks')->insertGetId([
            'user_id' => $this->desk->id, 'description' => 'Main office wifi is slow.', 'status' => 'new',
            'last_activity_at' => '2026-12-20 12:10:00', 'created_at' => '2026-12-20 12:00:00', 'updated_at' => '2026-12-20 12:10:00',
        ]);
        DB::table('it_task_messages')->insert([
            'it_task_id' => $id, 'user_id' => $this->desk->id, 'kind' => 'reply', 'body' => 'It is the whole floor.',
            'created_at' => '2026-12-20 12:10:00', 'updated_at' => '2026-12-20 12:10:00',
        ]);

        $migration = require database_path(self::MIGRATION);
        $migration->up();
        $migration->up(); // a second run must not move a time twice

        $row = DB::table('it_tasks')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame(app(WorkspaceManager::class)->ensureMain()->id, (int) $row->workspace_id);
        $this->assertSame('Main', $row->workspace_name);
        $this->assertSame('2026-12-20 09:00:00', $row->created_at);
        $this->assertSame('2026-12-20 09:10:00', $row->last_activity_at);
        $this->assertSame('2026-12-20 09:10:00', DB::table('it_task_messages')->where('it_task_id', $id)->value('created_at'));

        // And it still reads 12:00 on Main's clock.
        $this->assertSame('12:00', ItTask::query()->findOrFail($id)->created_at?->format('H:i'));
    }

    // ---- nobody known ------------------------------------------------------------------------

    public function test_somebody_with_no_sign_in_on_main_sees_and_sends_nothing(): void
    {
        app(ItDesk::class)->create($this->desk, 'Main office wifi is slow.');

        $this->inShop(function (): void {
            $nobody = User::factory()->create(['email' => 'nobody@shop.test']);
            $desk = app(ItDesk::class);

            $this->assertSame(0, $desk->idOf($nobody));
            $this->assertSame(0, $desk->visibleTo($nobody)->count());
            $this->assertSame(0, $desk->newsFor($nobody)->count());
            $this->assertSame(['waiting' => 0, 'news' => 0, 'answered' => 0], $desk->countsFor($nobody));

            try {
                $desk->create($nobody, 'Let me in.');
                $this->fail('A task was sent by somebody Main does not know.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        });

        $this->assertSame(1, ItTask::query()->count());
    }
}

final class ItTasksFakePushSender implements PushSender
{
    /** @var list<array{subscription: PushSubscription, payload: array<string, mixed>}> */
    public array $sent = [];

    public function send(array $messages): array
    {
        $this->sent = array_merge($this->sent, $messages);

        return [];
    }
}
