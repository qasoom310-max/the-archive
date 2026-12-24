{{-- What is known about the emails sent to the customer for one record, as a
     small mark beside its reference on a list:

         Emailed 24 Dec        sent, nothing heard back yet
         Opened 24 Dec         the customer's mail program showed it
         Link pressed 24 Dec   the customer pressed the button in it

     <x-email-seen :mark="$emailMarks[$quote->id] ?? null" />

     The marks for a whole page come from one query:
     app(\App\Erp\Mail\EmailTracking::class)->marksFor($quotations).
     Nothing is drawn for a record that was never emailed. "Opened" is a hint,
     never proof, and no mark ever says "not opened": see EmailTracking. --}}
@props(['mark' => null])
@if (is_array($mark))
    @php
        $state = (string) $mark['state'];
        [$text, $tone, $when] = match ($state) {
            'pressed' => [__('Link pressed'), 'bg-emerald-100 text-emerald-700', $mark['pressed_at']],
            'opened' => [__('Opened'), 'bg-sky-100 text-sky-700', $mark['opened_at']],
            default => [__('Emailed'), 'bg-chrome-100 text-chrome-600', $mark['sent_at']],
        };
        $date = static fn (?\Illuminate\Support\Carbon $at): string => $at?->isoFormat('D MMM, HH:mm') ?? '';
        $title = match ($state) {
            'pressed' => __('Emailed to :to. The customer pressed the button in the email on :date.', ['to' => $mark['to'], 'date' => $date($mark['pressed_at'])]),
            'opened' => __('Emailed to :to. Opened :count times, last on :date. A hint, not proof: some mail programs open emails by themselves.', ['to' => $mark['to'], 'count' => $mark['opens'], 'date' => $date($mark['opened_at'])]),
            default => __('Emailed to :to on :date. Not seen yet. Some mail programs never tell us, so this does not mean it was ignored.', ['to' => $mark['to'], 'date' => $date($mark['sent_at'])]),
        };
    @endphp
    <span data-email-seen="{{ $state }}" title="{{ $title }}"
          {{ $attributes->class(['inline-flex items-center gap-1 whitespace-nowrap rounded px-1.5 py-0.5 align-middle text-[10px] font-semibold', $tone]) }}>
        <svg class="size-3 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            @if ($state === 'sent')
                <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25m19.5 0v.243a2.25 2.25 0 0 1-1.07 1.916l-7.5 4.615a2.25 2.25 0 0 1-2.36 0L3.32 8.91a2.25 2.25 0 0 1-1.07-1.916V6.75" />
            @else
                <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 9v.906a2.25 2.25 0 0 1-1.183 1.981l-6.478 3.488M2.25 9v.906a2.25 2.25 0 0 0 1.183 1.981l6.478 3.488m8.839 2.51-4.66-2.51m0 0-1.023-.55a2.25 2.25 0 0 0-2.134 0l-1.022.55m0 0-4.661 2.51m16.5 1.615a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V8.844a2.25 2.25 0 0 1 1.183-1.981l7.5-4.039a2.25 2.25 0 0 1 2.134 0l7.5 4.039a2.25 2.25 0 0 1 1.183 1.98V19.5Z" />
            @endif
        </svg>
        <span>{{ $text }}</span>
        <span class="font-normal opacity-80">{{ $when?->isoFormat('D MMM') }}</span>
    </span>
@endif
