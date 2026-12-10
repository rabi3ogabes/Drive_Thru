@props(['order' => null, 'customer' => null])
{{-- Marks a test-mode order or guest, wherever its number or name is shown. --}}
@if (($order?->is_test ?? false) || ($customer?->is_test ?? false))
    <span {{ $attributes->merge(['class' => 'inline-flex items-center rounded-full bg-status-progress px-2 py-0.5 align-middle text-[0.6875rem] font-bold uppercase leading-none tracking-wide text-ink-950 rtl:tracking-normal']) }}>{{ __('testing.tag') }}</span>
@endif
