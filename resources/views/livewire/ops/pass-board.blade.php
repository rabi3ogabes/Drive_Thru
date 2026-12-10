@php
    $tz = $restaurant->timezone;
    $totals = $snapshot['totals'] ?? ['orders_today' => 0];
@endphp
<div wire:poll.10s>
    <x-ops.shell :restaurant="$restaurant" :title="__('ops.screens.overview')" :channel="'restaurant.'.$restaurant->id.'.dashboard'" screen="overview">
        <x-slot:tools>
            @if ($branches->count() > 1)
                <nav class="hidden items-center gap-1 rounded-full bg-white/6 p-1 ring-1 ring-white/10 lg:flex" aria-label="{{ __('ops.pass.branches') }}">
                    @foreach ($branches as $option)
                        <button type="button" wire:click="selectBranch({{ $option->id }})" wire:key="branch-{{ $option->id }}"
                                @class(['min-h-10 rounded-full px-4 text-sm font-semibold transition', 'bg-ivory-50 text-ink-950' => $option->id === $branch?->id, 'text-white/65 hover:text-white' => $option->id !== $branch?->id])
                                aria-pressed="{{ $option->id === $branch?->id ? 'true' : 'false' }}">{{ $option->name }}</button>
                    @endforeach
                </nav>
            @endif
            <div class="hidden text-end xl:block">
                <p class="text-xs text-white/45">{{ __('ops.pass.orders_today') }}</p>
                <p class="text-lg font-semibold tabular-nums" dir="ltr">{{ $totals['orders_today'] }}</p>
            </div>
        </x-slot:tools>

        <div class="pass" x-data="passBoard({{ now()->getTimestampMs() }})">
            @if ($branches->count() > 1)
                <nav class="flex gap-1 overflow-x-auto px-4 pt-4 lg:hidden" aria-label="{{ __('ops.pass.branches') }}">
                    @foreach ($branches as $option)
                        <button type="button" wire:click="selectBranch({{ $option->id }})" wire:key="branch-m-{{ $option->id }}"
                                @class(['min-h-11 shrink-0 rounded-full px-4 text-sm font-semibold ring-1 transition', 'bg-ivory-50 text-ink-950 ring-ivory-50' => $option->id === $branch?->id, 'text-white/70 ring-white/12' => $option->id !== $branch?->id])>{{ $option->name }}</button>
                    @endforeach
                </nav>
            @endif

            @include('livewire.ops.partials.pass-stage')
        </div>
    </x-ops.shell>
</div>
