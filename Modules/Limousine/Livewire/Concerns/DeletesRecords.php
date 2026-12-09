<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Modules\Limousine\Services\RecordDeleter;

/**
 * "Delete" for the ticked rows of a Limousine list: the super admin's alone.
 *
 * The first press only shows what would go (the records, what goes with them,
 * warnings); the delete itself needs a reason and a second press. The host
 * says which kind it lists and which ids are ticked.
 */
trait DeletesRecords
{
    /** @var list<int> */
    #[Locked]
    public array $deleteIds = [];

    public bool $confirmingDelete = false;

    public string $deleteReason = '';

    public string $deleteNotice = '';

    /** invoice | receipt | quotation | booking */
    abstract protected function deleteKind(): string;

    /** @return list<int> */
    abstract protected function idsToDelete(): array;

    abstract public function clearSelection(): void;

    public function mayDeleteRecords(): bool
    {
        $user = Auth::user();

        return RecordDeleter::mayDelete($user instanceof User ? $user : null);
    }

    public function openDelete(): void
    {
        $this->guardDelete();
        $ids = $this->idsToDelete();
        if ($ids === []) {
            return;
        }
        $this->deleteIds = array_slice($ids, 0, RecordDeleter::MAX);
        $this->deleteReason = '';
        $this->deleteNotice = '';
        $this->resetErrorBag('deleteReason');
        $this->confirmingDelete = true;
    }

    public function closeDelete(): void
    {
        $this->confirmingDelete = false;
        $this->deleteIds = [];
        $this->deleteReason = '';
    }

    public function confirmDelete(): void
    {
        $this->guardDelete();
        $this->validate(['deleteReason' => 'required|string|min:3|max:300'], [], ['deleteReason' => __('Reason')]);

        $count = app(RecordDeleter::class)->delete($this->deleteKind(), $this->deleteIds, $this->deleteReason);

        $this->closeDelete();
        $this->clearSelection();
        $this->deleteNotice = (string) __(':count deleted. A backup was taken first (Activity log → Backups).', ['count' => $count]);
    }

    /** @return array{records: list<string>, also: list<string>, warnings: list<string>}|null */
    public function deletePreview(): ?array
    {
        if (! $this->confirmingDelete || $this->deleteIds === [] || ! $this->mayDeleteRecords()) {
            return null;
        }

        return app(RecordDeleter::class)->preview($this->deleteKind(), $this->deleteIds);
    }

    private function guardDelete(): void
    {
        abort_unless($this->mayDeleteRecords(), 403);
    }
}
