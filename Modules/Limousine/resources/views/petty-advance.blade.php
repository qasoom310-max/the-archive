<div class="mx-auto max-w-5xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Petty Cash')" :parent-url="url('/app/limousine/petty_cash')" :current="$advance->reference ?? __('Advance')" />

    <div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/[0.06]">
        <div class="flex flex-wrap items-center gap-3">
            <span class="text-sm font-semibold text-chrome-800">{{ $advance->reference }}</span>
            <span class="rounded border px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide {{ $advance->isCleared() ? 'border-emerald-400 text-emerald-600' : 'border-amber-400 text-amber-600' }}">{{ $advance->isCleared() ? __('Closed') : __('Open') }}</span>
            <span class="text-sm text-chrome-600">{{ $advance->driver?->name ?? '—' }}</span>
            <span class="text-sm text-chrome-400">{{ $advance->date?->isoFormat('DD-MMM-YYYY') }}</span>
            @if ($advance->issued_by)
                <span class="text-xs text-chrome-400">{{ __('Given by :name', ['name' => $advance->issued_by]) }}</span>
            @endif
        </div>
        <div class="flex items-center gap-2">
            @if ($advance->driver_id)
                <a href="{{ url('/app/limousine/petty_cash/driver/' . $advance->driver_id) }}" wire:navigate class="o-btn-primary text-sm" data-open-driver-page>{{ __('Open :driver’s page', ['driver' => $advance->driver?->name ?? '—']) }}</a>
            @endif
            @if ($canDelete)
                <x-dots-menu>
                    <button type="button" @click="open = false" wire:click="openDelete" class="flex w-full items-center gap-2 px-3 py-2 text-start text-xs font-medium text-red-600 hover:bg-chrome-50" data-delete-cash>{{ __('Delete this cash given') }}</button>
                </x-dots-menu>
            @endif
        </div>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06]">
                <h2 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Receipts from the driver') }}</h2>
                <p class="mb-4 text-xs text-chrome-500">{{ __('One line per paper receipt. Five slips that add up beat one figure nobody can check.') }}</p>

                @if ($advance->lines->isEmpty())
                    <p class="rounded-xl bg-chrome-50 px-3 py-4 text-sm text-chrome-500">{{ __('No receipts entered yet.') }}</p>
                @else
                    <table class="w-full text-sm">
                        <thead class="text-xs font-semibold uppercase tracking-wide text-chrome-500">
                            <tr>
                                <th class="py-1 text-start">{{ __('Date') }}</th>
                                <th class="py-1 text-start">{{ __('Category') }}</th>
                                <th class="py-1 text-start">{{ __('Description') }}</th>
                                <th class="py-1 text-end">{{ __('Amount') }}</th>
                                <th class="py-1"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-chrome-50">
                            @foreach ($advance->lines as $line)
                                <tr wire:key="pline-{{ $line->id }}">
                                    <td class="py-2 text-chrome-600">{{ $line->date?->isoFormat('DD-MMM') }}</td>
                                    <td class="py-2 text-chrome-700">{{ $line->category }}</td>
                                    <td class="py-2 text-chrome-700">
                                        {{ $line->description ?? '—' }}
                                        @if ($line->vehicle)
                                            <span class="ms-1 rounded bg-chrome-100 px-1.5 py-0.5 text-[11px] text-chrome-600">{{ $line->vehicle }}</span>
                                        @endif
                                        @if ($line->photo_path)
                                            <a href="{{ Storage::disk('public')->url($line->photo_path) }}" target="_blank" class="ms-1 text-xs text-primary-700 hover:underline">{{ __('Photo') }}</a>
                                        @endif
                                        @if ($line->expense_id)
                                            <a href="{{ url('/app/limousine/expense/' . $line->expense_id) }}" wire:navigate class="ms-1 rounded bg-emerald-50 px-1.5 py-0.5 text-[11px] font-medium text-emerald-700 hover:underline" data-line-expense>{{ __('Scanned in Expenses') }}</a>
                                        @endif
                                    </td>
                                    <td class="py-2 text-end font-medium text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($line->amount) }}</td>
                                    <td class="py-2 text-end">
                                        @if ($canRemove && ! $line->locked_at)
                                            <button type="button" wire:click="removeLine({{ $line->id }})" wire:confirm="{{ $line->expense_id ? __('Take this receipt off this petty cash? The expense itself stays in Expenses.') : __('Remove this bill? It was typed here and is not in Expenses, so it is removed for good.') }}" class="text-xs text-red-500 hover:underline" data-remove-line>{{ __('Remove') }}</button>
                                            @if ($line->expense_id && $canDeleteBill)
                                                <button type="button" wire:click="removeLine({{ $line->id }}, true)" wire:confirm="{{ __('Delete this bill? It comes off this petty cash AND is deleted from Expenses. This cannot be undone.') }}" class="ms-2 text-xs font-semibold text-red-600 hover:underline" data-delete-bill>{{ __('Delete bill') }}</button>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                @if ($canEdit)
                    <div class="mt-4 grid grid-cols-1 gap-3 rounded-xl bg-chrome-50 p-3 sm:grid-cols-3 lg:grid-cols-6"
                         x-data="{ uploading: false, uploadError: '' }">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Date') }}</label>
                            <x-date-field wire:model="lineDate" class="o-input w-full text-sm" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Category') }}</label>
                            <div class="flex items-center gap-1">
                                <select wire:model="lineCategory" class="o-input w-full text-sm">
                                    @foreach ($categories as $name)
                                        <option value="{{ $name }}">{{ $name }}</option>
                                    @endforeach
                                </select>
                                {{-- The list is the owner's: grow it from here
                                     rather than asking for a change. --}}
                                @if ($canAddCategory)
                                    <button type="button" wire:click="openCategory" title="{{ __('New category') }}" aria-label="{{ __('New category') }}"
                                            class="shrink-0 rounded-lg border border-chrome-200 px-2 py-1.5 text-sm text-chrome-600 hover:bg-chrome-50">＋</button>
                                @endif
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Car (optional)') }}</label>
                            <select wire:model="lineCarId" class="o-input w-full text-sm">
                                <option value="">—</option>
                                @foreach ($cars as $car)
                                    <option value="{{ $car->id }}">{{ $car->name }}{{ $car->plate_no ? ' · ' . $car->plate_no : '' }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Description') }}</label>
                            <input type="text" wire:model="lineDescription" class="o-input w-full text-sm" placeholder="{{ __('e.g. petrol, airport parking') }}">
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Amount') }}</label>
                            <input type="number" step="0.001" min="0" wire:model="lineAmount" class="o-input w-full text-sm">
                        </div>
                        <div class="flex items-end gap-2">
                            {{-- The paper itself, photographed — what settles an
                                 argument months later. --}}
                            <label class="o-btn-ghost cursor-pointer text-xs" :class="uploading && 'opacity-50'">
                                <span x-show="! uploading">{{ $linePhoto === '' ? __('Photo') : __('Photo ✓') }}</span>
                                <span x-show="uploading" x-cloak>…</span>
                                <input type="file" accept="image/*" class="hidden"
                                       x-on:change="
                                            const f = $event.target.files[0];
                                            if (!f) return;
                                            uploading = true; uploadError = '';
                                            const data = new FormData();
                                            data.append('file', f);
                                            data.append('bucket', 'limo_petty');
                                            fetch(@js(route('form.upload-image')), {
                                                method: 'POST',
                                                headers: {
                                                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                                                    'Accept': 'application/json',
                                                },
                                                body: data,
                                                credentials: 'same-origin',
                                            }).then(async (r) => {
                                                if (!r.ok) { uploadError = @js(__('Upload failed.')); return; }
                                                const j = await r.json();
                                                await $wire.set('linePhoto', j.path);
                                            }).finally(() => { uploading = false; $event.target.value = ''; });
                                       ">
                            </label>
                            <button type="button" wire:click="addLine" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Add') }}</button>
                        </div>
                        <p x-show="uploadError" x-cloak class="text-xs text-red-600 sm:col-span-3 lg:col-span-6" x-text="uploadError"></p>
                        @error('lineAmount') <p class="text-xs text-red-600 sm:col-span-3 lg:col-span-6">{{ $message }}</p> @enderror
                        @error('lineDate') <p class="text-xs text-red-600 sm:col-span-3 lg:col-span-6">{{ $message }}</p> @enderror
                    </div>

                    {{-- The same driver, day and amount is already there: nothing was
                         saved. The usual answer (same bill) is the main button. --}}
                    @if ($lookAlikes !== [])
                        <div class="mt-3 rounded-xl border-2 border-amber-400 bg-amber-50 p-3 text-amber-900" role="alert" data-line-look-alikes>
                            <p class="text-sm font-bold">{{ __('A bill with the same amount on the same day is already entered for :driver.', ['driver' => $advance->driver?->name ?? '—']) }}</p>
                            <ul class="mt-2 space-y-2">
                                @foreach ($lookAlikes as $bill)
                                    @include('limousine::partials.bill-look-alike', ['bill' => $bill])
                                @endforeach
                            </ul>
                            <div class="mt-3 flex flex-col gap-2 sm:flex-row">
                                <button type="button" wire:click="dropLine" wire:loading.attr="disabled" class="o-btn-primary w-full justify-center py-2.5 text-sm" data-line-same-bill>{{ __('Same bill: do not add it') }}</button>
                                <button type="button" wire:click="addLineAnyway" wire:loading.attr="disabled" class="o-btn-ghost w-full justify-center py-2.5 text-sm ring-1 ring-chrome-200" data-line-different-bill>{{ __('Different bill: add it anyway') }}</button>
                            </div>
                        </div>
                    @endif
                @endif

                {{-- Bills already scanned in Expenses for this driver and not on
                     any petty cash: one button adds them all, oldest first. --}}
                @if ($canEdit && $unlinked->isNotEmpty())
                    <div class="mt-5 rounded-xl border border-primary-600/30 bg-primary-400/10 p-4" data-unlinked-expenses>
                        <h3 class="text-sm font-semibold text-chrome-800">{{ __('His bills already in Expenses') }}</h3>
                        <p class="mb-3 text-xs text-chrome-600">{{ __('Scanned for this driver but not on any petty cash yet, oldest first. The button adds them all to this cash. They are not added to Expenses again. A wrong one can be removed after.') }}</p>
                        <ul class="divide-y divide-primary-600/10">
                            @foreach ($unlinked as $e)
                                <li wire:key="unl-{{ $e->id }}">
                                    <div class="flex items-center gap-3 py-2 text-sm">
                                        <span class="w-16 shrink-0 text-chrome-600">{{ $e->date?->isoFormat('DD-MMM') }}</span>
                                        <span class="min-w-0 flex-1 truncate text-chrome-800">{{ $e->payee ?? '—' }} <span class="text-xs text-chrome-500">· {{ $e->reference }}</span></span>
                                        <span class="font-medium text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($e->amount) }}</span>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                        <button type="button" wire:click="linkExpenses" wire:confirm="{{ __('Add all :count bills (:total) to this petty cash, oldest first?', ['count' => $unlinked->count(), 'total' => \App\Erp\Views\ValueFormat::money($unlinked->sum('amount'))]) }}" wire:loading.attr="disabled" class="o-btn-primary mt-3 text-sm" data-link-expenses>{{ __('Add all :count bills, oldest first (:total)', ['count' => $unlinked->count(), 'total' => \App\Erp\Views\ValueFormat::money($unlinked->sum('amount'))]) }}</button>
                    </div>
                @endif
            </div>
        </div>

        <div class="space-y-4">
            <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06]" data-advance-summary>
                <h2 class="mb-3 text-sm font-semibold text-chrome-800">{{ __('This cash') }}</h2>
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Given') }}</dt><dd class="font-semibold text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($advance->amount) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Bills filed here') }}</dt><dd class="font-medium text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($linesTotal) }}</dd></div>
                </dl>
                <p class="mt-4 text-xs text-chrome-500">{{ __('What he holds or is owed is one figure across all his cash. It is on his page, and that is where his petty cash is closed.') }}</p>

                @if ($advance->isCleared())
                    <div class="mt-3 rounded-xl border border-chrome-200 p-3 text-xs text-chrome-600">
                        {{ __('Closed by :name', ['name' => $advance->settled_by]) }} · {{ $advance->settled_at?->isoFormat('DD-MMM-YYYY') }}
                        @if ($advance->shortfall > 0)
                            <div class="mt-1">{{ __('Settled alone at the time: :amount was recorded as short. It is counted inside his one figure.', ['amount' => \App\Erp\Views\ValueFormat::money($advance->shortfall)]) }}</div>
                        @elseif ($advance->excess > 0)
                            <div class="mt-1">{{ __('Settled alone at the time: :amount was recorded as over. It is counted inside his one figure.', ['amount' => \App\Erp\Views\ValueFormat::money($advance->excess)]) }}</div>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- A new spending category, made where the need appears. --}}
    @if ($addingCategory)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeCategory()">
            <div class="w-full max-w-sm rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeCategory()">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('New category') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ __('In the expense reports it files under “Other”, keeping its own name on every line.') }}</p>
                <div class="mt-4">
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Name') }}</label>
                    <input type="text" wire:model="newCategory" wire:keydown.enter="saveCategory" class="o-input w-full" placeholder="{{ __('e.g. Car decoration') }}">
                    @error('newCategory') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeCategory" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveCategory" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Add') }}</button>
                </div>
            </div>
        </div>
    @endif
    {{-- Delete this cash given: the owner or the accountant, with a reason. --}}
    @if ($deleting)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeDelete()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeDelete()" data-delete-cash-dialog>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Delete this cash given') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">
                    {{ $advance->reference }} · {{ $advance->driver?->name ?? '—' }} · {{ $advance->date?->isoFormat('DD-MMM-YYYY') }} ·
                    <span class="font-semibold" dir="ltr">{{ \App\Erp\Views\ValueFormat::money((float) $advance->amount) }}</span>
                </p>
                <p class="mt-2 rounded-lg border border-red-300 px-3 py-2 text-xs text-red-600">{{ __('Only for cash entered by mistake. The office cash goes back up by this amount and the driver holds that much less. It cannot be brought back; what was deleted and why is kept in the activity log.') }}</p>

                {{-- Its bills: said before he presses. They move to his other
                     cash; only a driver's ONLY cash cannot go while it has bills. --}}
                @php $billCount = $advance->lines->count(); @endphp
                @if ($billCount > 0 && $billsHome)
                    <p class="mt-2 rounded-lg border border-amber-400 px-3 py-2 text-xs text-amber-600" data-delete-bills-move>{{ trans_choice('{1} This cash has :count bill (:total) filed under it. The bill is not deleted: it moves to :to, his other cash, and still counts on what he holds.|[2,*] This cash has :count bills (:total) filed under it. The bills are not deleted: they move to :to, his other cash, and still count on what he holds.', $billCount, ['count' => $billCount, 'total' => \App\Erp\Views\ValueFormat::money($linesTotal), 'to' => $billsHome->reference]) }}</p>
                @elseif ($billCount > 0)
                    <p class="mt-2 rounded-lg border border-red-300 px-3 py-2 text-xs font-semibold text-red-600" data-delete-bills-stay>{{ __('This is the only cash given to this driver, so its bills have no other cash to go to. It cannot be deleted while it has bills.') }}</p>
                @endif

                {{-- No reason is asked for a cash that cannot be deleted. --}}
                @php $deletable = $billCount === 0 || $billsHome; @endphp
                @if ($deletable)
                    <div class="mt-4">
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Reason') }} *</label>
                        <input type="text" wire:model="deleteReason" class="o-input w-full" maxlength="200" data-delete-reason>
                        @error('deleteReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                @endif

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeDelete" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    @if ($deletable)
                        <button type="button" wire:click="deleteCash" wire:loading.attr="disabled" class="rounded-lg border border-red-400 px-3 py-1.5 text-sm font-semibold text-red-600 hover:bg-chrome-50" data-delete-confirm>{{ __('Delete') }}</button>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
