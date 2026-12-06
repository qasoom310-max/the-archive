<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Rental\Models\FareCar;

/**
 * Rent Car Fares: every car the website sells, with its picture, from-price and
 * an Active switch. The website shows only active cards (a later step).
 */
#[Layout('components.layouts.app')]
#[Title('Rent Car Fares')]
final class FareCars extends Component
{
    use GuardsModelAccess;

    #[Url(except: '')]
    public string $search = '';

    /** '' (all) or one of FareCar::CATEGORIES */
    #[Url(except: '')]
    public string $category = '';

    /** '' | active | inactive */
    #[Url(except: '')]
    public string $status = '';

    public string $flash = '';

    protected function accessModelKey(): string
    {
        return 'rental.fare_car';
    }

    public function mount(): void
    {
        $this->guardAccess(Permission::Read);
    }

    /** Switch a card on or off the website. */
    public function toggleActive(int $id): void
    {
        $this->guardAccess(Permission::Write);

        $car = FareCar::query()->findOrFail($id);
        $car->active = ! $car->active;
        $car->save();

        $this->flash = $car->active
            ? __(':name is now active on the website.', ['name' => $car->name_en])
            : __(':name is no longer shown on the website.', ['name' => $car->name_en]);
    }

    public function render(): View
    {
        $this->guardAccess(Permission::Read);

        $cars = FareCar::query()
            ->with('images')
            ->withCount('vehicles')
            ->when(trim($this->search) !== '', function (Builder $q): void {
                $term = '%' . trim($this->search) . '%';
                $q->where(fn (Builder $w) => $w->where('name_en', 'like', $term)->orWhere('name_ar', 'like', $term)->orWhere('slug', 'like', $term));
            })
            ->when(in_array($this->category, FareCar::CATEGORIES, true), fn (Builder $q) => $q->where('category', $this->category))
            ->when($this->status === 'active', fn (Builder $q) => $q->where('active', true))
            ->when($this->status === 'inactive', fn (Builder $q) => $q->where('active', false))
            ->orderBy('sort')
            ->orderBy('name_en')
            ->get();

        return view('rental::fare-cars', [
            'cars' => $cars,
            'categories' => FareCar::categoryOptions(),
            'mayEdit' => $this->mayAccess(Permission::Write),
            'mayCreate' => $this->mayAccess(Permission::Create),
        ]);
    }
}
