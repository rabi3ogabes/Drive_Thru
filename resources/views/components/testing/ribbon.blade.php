@props(['restaurant' => null])
{{-- Shown on the workspace and every operations screen while the restaurant is in test mode. --}}
@if ($restaurant?->test_mode_started_at !== null)
    <div role="status" {{ $attributes->merge(['class' => 'flex items-center justify-center gap-2 bg-status-progress px-4 py-1.5 text-center text-sm font-semibold text-ink-950']) }}>
        <svg class="size-4 shrink-0" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M7.5 2.5h5M8.5 2.5v5L4 15a1.6 1.6 0 0 0 1.4 2.5h9.2A1.6 1.6 0 0 0 16 15l-4.5-7.5v-5" stroke-linecap="round" stroke-linejoin="round"/></svg>
        <span>{{ __('testing.ribbon', ['minutes' => \App\Domain\Testing\TestMode::EVERY_MINUTES]) }}</span>
    </div>
@endif
