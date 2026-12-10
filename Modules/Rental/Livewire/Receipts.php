<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Livewire\Concerns\PicksDocumentCurrency;
use App\Livewire\Concerns\SelectsListRows;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Services\RentalReceiptRows;

/**
 * Rental receipts list — "all receipts" + "find receipt" (search by reference
 * or customer name).
 */
#[Layout('components.layouts.app')]
#[Title('Receipts')]
final class Receipts extends Component
{
    use GuardsModelAccess;
    use PicksDocumentCurrency;
    use SelectsListRows;
    use WithPagination;

    #[Url]
    public string $search = '';

    /** cash · card · benefit · transfer, or empty for every method. */
    #[Url(except: '')]
    public string $method = '';

    /** The receipt's OWN date: when the money changed hands. */
    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    /** A name from {@see RentalReceiptRows::preparers()}, or empty for everyone. */
    #[Url(except: '')]
    public string $preparedBy = '';

    protected function accessModelKey(): string
    {
        return 'rental.receipt';
    }

    public function mount(): void
    {
        $this->guardAccess(Permission::Read);
    }

    /**
     * Any filter change: back to page 1, and a tick made against one filter
     * is not a tick against the next.
     */
    public function updated(string $name): void
    {
        if (in_array($name, ['search', 'method', 'from', 'to', 'preparedBy'], true)) {
            $this->resetPage();
            $this->clearSelection();
        }
    }

    /** @return \Illuminate\Database\Eloquent\Builder<RentalReceipt> */
    private function rowsQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return app(RentalReceiptRows::class)->query($this->search, $this->method, $this->from, $this->to, $this->preparedBy);
    }

    /**
     * The ids on the page being looked at, for the header checkbox. Same
     * query and order as the list, so "select all on this page" means what
     * the eye sees.
     *
     * @return list<int>
     */
    protected function currentPageIds(): array
    {
        return $this->rowsQuery()
            ->forPage($this->getPage(), 20)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function render(): View
    {
        // The same builder the export reads, so the screen and the download
        // can never disagree about which rows are in scope.
        $query = $this->rowsQuery();

        $total = (float) RentalReceipt::query()->sum(RentalReceipt::countedSql());
        $user = Auth::user();

        return view('rental::receipts', [
            'receipts' => $query->paginate(20),
            'collectedTotal' => $total,
            'canManage' => $user instanceof User && $user->canApproveMaintenance(),
            'preparedByOptions' => app(RentalReceiptRows::class)->preparers(),
        ]);
    }
}
