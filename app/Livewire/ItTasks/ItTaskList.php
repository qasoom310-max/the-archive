<?php

declare(strict_types=1);

namespace App\Livewire\ItTasks;

use App\Erp\ItTasks\ItDesk;
use App\Livewire\Concerns\ScrollsToFirstError;
use App\Models\ItTasks\ItTask;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * "IT Department tasks" (owner, 2026-12-20): everybody sends IT what they need
 * here, with pictures, instead of a private message; the tasks are the rows IT
 * works through. A person sees only the tasks they sent; the people picked as
 * IT and the owner see them all, with one next-step button per row (Start,
 * then Done) and the rest under the three dots.
 *
 * It is ONE list for every company database: the same rows whichever database
 * the reader is in, each labelled with the company it came from.
 */
#[Layout('components.layouts.app')]
#[Title('IT Department tasks')]
final class ItTaskList extends Component
{
    use ActsOnItTasks;
    use ScrollsToFirstError;
    use WithPagination;

    public const TABS = ['open', 'done', 'rejected'];

    public const PER_PAGE = 20;

    #[Url(except: 'open')]
    public string $tab = 'open';

    /** The "New task" form is showing. */
    public bool $composing = false;

    public string $description = '';

    /** The owner's "Who handles IT tasks?" box. */
    public bool $choosingHandlers = false;

    public string $newHandler = '';

    public function mount(): void
    {
        abort_unless(ItDesk::ready(), 404);
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'open';
        }
        // The dashboard's "New task" button lands here with the form open.
        $this->composing = request()->boolean('new');
    }

    public function show(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : 'open';
        $this->notice = '';
        $this->resetPage();
    }

    public function compose(): void
    {
        $this->composing = true;
        $this->notice = '';
    }

    public function cancelCompose(): void
    {
        $this->composing = false;
        $this->description = '';
        $this->resetErrorBag('description');
    }

    /** @param  array<mixed>  $pictureIds  numbers of the pictures the form uploaded */
    public function send(array $pictureIds = []): void
    {
        $me = $this->me();
        $this->description = trim($this->description);

        $what = (string) __('Write what you need from IT.');
        $this->validateFocusing(
            ['description' => ['required', 'string', 'min:3', 'max:' . ItDesk::MAX_TEXT]],
            [
                'description.required' => $what,
                'description.min' => $what,
                'description.max' => (string) __('That is too long. Keep the main point here and add the rest as a reply.'),
            ],
        );

        $task = app(ItDesk::class)->create($me, $this->description, ItDesk::pictureIds($pictureIds));

        $this->description = '';
        $this->composing = false;
        $this->tab = 'open';
        $this->resetPage();
        $this->notice = (string) __('Sent to IT as task :number. The bell tells you when IT answers.', ['number' => '#' . $task->id]);
    }

    public function addHandler(): void
    {
        // Whoever is picked sees the tasks of EVERY company, so only the owner
        // of everything picks: never the top manager of one company.
        abort_unless(app(ItDesk::class)->isOwner($this->me()), 403);

        // People are picked by their account on Main, where every sign-in lives.
        $user = ctype_digit($this->newHandler) ? User::on(ItDesk::connection())->find((int) $this->newHandler) : null;
        if (! $user instanceof User || $user->isPaused()) {
            $this->addError('newHandler', (string) __('Choose a person from the list.'));

            return;
        }

        app(ItDesk::class)->addHandler($user);
        $this->newHandler = '';
        $this->resetErrorBag('newHandler');
        $this->notice = (string) __(':name now handles IT tasks: sees every task and gets the alerts.', ['name' => $user->name]);
    }

    public function removeHandler(int $userId): void
    {
        abort_unless(app(ItDesk::class)->isOwner($this->me()), 403);

        app(ItDesk::class)->removeHandler($userId);
        $this->notice = (string) __('Taken off the people who handle IT tasks.');
    }

    public function render(ItDesk $desk): View
    {
        $me = $this->me();
        $seesAll = $desk->seesAll($me);
        $isOwner = $desk->isOwner($me);

        // Worked out once, then copied for each count and for the page of rows.
        $visible = $desk->visibleTo($me);
        $base = static fn (): Builder => clone $visible;

        // Tasks with something this person has not opened yet. They stay in the
        // first tab whatever their status, so a reply on a finished task, or a
        // task IT just finished, is never missed.
        $news = array_map('intval', $desk->newsFor($me)->pluck('id')->all());

        $open = static fn (): Builder => $base()->where(static function (Builder $query) use ($news): void {
            $query->whereIn('status', ItTask::OPEN);
            if ($news !== []) {
                $query->orWhereIn('id', $news);
            }
        });

        $counts = [
            'open' => $open()->count(),
            'done' => $base()->where('status', ItTask::DONE)->count(),
            'rejected' => $base()->where('status', ItTask::REJECTED)->count(),
        ];

        $query = match ($this->tab) {
            'done' => $base()->where('status', ItTask::DONE)->orderByDesc('done_at')->orderByDesc('id'),
            'rejected' => $base()->where('status', ItTask::REJECTED)->orderByDesc('rejected_at')->orderByDesc('id'),
            // Not started first, then in progress, then the finished ones that have news.
            default => $open()
                ->orderByRaw("CASE status WHEN 'new' THEN 0 WHEN 'active' THEN 1 ELSE 2 END")
                ->orderByDesc('id'),
        };

        $handlers = $isOwner ? $desk->handlers() : new Collection();
        $showHandlerBox = $isOwner && ($handlers->isEmpty() || $this->choosingHandlers);

        return view('livewire.it-tasks.list', [
            'myId' => $desk->idOf($me),
            // Who gets the buttons: IT and the owner on every row, a company's
            // top manager on that company's rows.
            'actsEverywhere' => $seesAll,
            'actsInCompany' => $seesAll ? null : $desk->companyManagedBy($me),
            'showCompany' => $seesAll && $desk->severalCompanies(),
            'isOwner' => $isOwner,
            'tasks' => $query->with('requester')->withCount('files')->paginate(self::PER_PAGE),
            'counts' => $counts,
            'news' => $news,
            'handlers' => $handlers,
            'showHandlerBox' => $showHandlerBox,
            'people' => $showHandlerBox
                ? $desk->people()->reject(static fn (User $user): bool => $handlers->contains('id', $user->id))->values()
                : new Collection(),
            'uploader' => ItTaskPage::uploaderConfig(),
        ]);
    }
}
