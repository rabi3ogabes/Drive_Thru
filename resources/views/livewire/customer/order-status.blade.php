@php
    use App\Domain\Ordering\Enums\OrderStatus as Status;
    use App\Support\Money;
    $status = $order->status;
    $step = $status->step();
    $reached = $order->history->mapWithKeys(fn ($h) => [$h->to->value => $h->created_at->setTimezone($tz)]);
    $currency = $order->currency;
    $ready = $order->ready_estimate_at?->setTimezone($tz);
    $card = 'rounded-[calc(1.75rem*var(--radius-scale))] bg-white p-1.5 shadow-[var(--shadow-hairline)] ring-1 ring-ink-950/5';
    $core = 'rounded-[max(0px,calc(1.75rem*var(--radius-scale)-0.375rem))] p-4';
@endphp
<div @if ($live && ! $status->isFinal()) data-live-channel="order.{{ $order->short_code }}" data-live-auth="{{ route('realtime.auth') }}" x-on:live-update.debounce.100ms="$wire.$refresh()" wire:poll.30s.visible @elseif (! $status->isFinal()) wire:poll.5s.visible @endif
     x-data="{
        readyOpen: false,
        notify: 'Notification' in window && Notification.permission === 'granted',
        key: 'dtp.ready.{{ $order->id }}',
        init() {
            let seen = false;
            try { seen = localStorage.getItem(this.key) === '1' } catch (e) {}
            if (@js($owner && $status === Status::Ready) && ! seen) this.readyOpen = true;
        },
        changed(detail) {
            this.chime();
            navigator.vibrate?.(detail.status === 'ready' ? [200, 100, 200, 100, 300] : [120]);
            if (detail.status !== 'ready' || ! @js($owner)) return;
            this.readyOpen = true;
            if (document.hidden && this.notify) {
                try { new Notification(@js(__('guest.order.ready_title')), { body: @js(__('guest.order.ready_body', ['number' => $order->displayNumber()])), tag: this.key }) } catch (e) {}
            }
        },
        dismiss() { this.readyOpen = false; try { localStorage.setItem(this.key, '1') } catch (e) {} },
        async askNotify() {
            if (! ('Notification' in window)) return;
            // Web push reaches the guest even with this page closed; plain notifications are the fallback.
            try {
                if (window.dtpPush && (await window.dtpPush.enable({ restaurant: @js($restaurant->slug) })) === 'on') {
                    this.notify = true;
                    return;
                }
            } catch (e) {}
            this.notify = (await Notification.requestPermission()) === 'granted';
        },
        chime() {
            try {
                const audio = this.audio ??= new (window.AudioContext || window.webkitAudioContext)();
                audio.resume?.();
                [659.25, 830.61, 987.77, 1318.51].forEach((frequency, i) => {
                    const at = audio.currentTime + i * 0.13, osc = audio.createOscillator(), gain = audio.createGain();
                    osc.type = 'sine'; osc.frequency.value = frequency;
                    gain.gain.setValueAtTime(0.0001, at);
                    gain.gain.exponentialRampToValueAtTime(0.25, at + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.0001, at + 1);
                    osc.connect(gain).connect(audio.destination);
                    osc.start(at); osc.stop(at + 1.1);
                });
            } catch (e) {}
        },
     }"
     x-on:order-status.window="changed($event.detail)">
    @if ($live && ! $status->isFinal())
        @vite('resources/js/live.js')
    @endif
    <x-customer.shell :restaurant="$restaurant" :customer="$customer" active="orders" :menu-url="route('public.branch', [$restaurant, $order->branch->code])">
        {{-- Just placed: a short, calm celebration --}}
        @if ($celebrate)
            <div x-data="{ show: true }" x-init="setTimeout(() => show = false, 2200)" x-show="show" x-transition:leave="transition duration-500" x-transition:leave-end="opacity-0"
                 class="fixed inset-0 z-50 grid place-items-center bg-ivory-50/95 backdrop-blur" aria-hidden="true">
                <div class="text-center">
                    <svg class="mx-auto size-24" viewBox="0 0 96 96" fill="none">
                        <circle cx="48" cy="48" r="44" stroke="var(--brand)" stroke-width="4" stroke-linecap="round" pathLength="1" stroke-dasharray="1" stroke-dashoffset="1" style="animation: dt-draw .7s cubic-bezier(.32,.72,0,1) forwards"/>
                        <path d="m30 49 12 12 24-26" stroke="var(--brand)" stroke-width="5" stroke-linecap="round" stroke-linejoin="round" pathLength="1" stroke-dasharray="1" stroke-dashoffset="1" style="animation: dt-draw .45s .55s cubic-bezier(.32,.72,0,1) forwards"/>
                    </svg>
                    <p class="display mt-5 text-2xl text-ink-950">{{ __('guest.order.placed') }}</p>
                </div>
                <style>@keyframes dt-draw { to { stroke-dashoffset: 0 } } @media (prefers-reduced-motion: reduce) { [style*=dt-draw] { animation: none !important; stroke-dashoffset: 0 !important } }</style>
            </div>
        @endif

        {{-- Ready: full-screen, hard to miss, easy to dismiss --}}
        @if ($owner && $status === Status::Ready)
            <div x-show="readyOpen" x-cloak x-transition.opacity class="fixed inset-0 z-50 grid place-items-center bg-[var(--brand)] px-6 text-center text-on-brand" role="alertdialog" aria-modal="true" aria-labelledby="ready-title">
                <div class="max-w-sm">
                    <div class="mx-auto grid size-28 place-items-center rounded-full bg-white/15 ring-8 ring-white/10 motion-safe:animate-pulse">
                        <svg class="size-14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </div>
                    <h2 id="ready-title" class="display mt-8 text-4xl">{{ __('guest.order.ready_title') }}</h2>
                    <p class="mt-3 text-lg text-on-brand/85">{{ __('guest.order.ready_body', ['number' => $order->displayNumber()]) }}</p>
                    <p class="mt-6 text-sm uppercase tracking-[0.16em] text-on-brand/70 rtl:tracking-normal">{{ __('guest.order.pickup_code') }}</p>
                    <p class="mt-1 font-mono text-5xl font-semibold tracking-[0.2em]" dir="ltr">{{ $order->pickup_code }}</p>
                    <div class="mt-10 grid gap-3">
                        <button type="button" x-on:click="dismiss()" class="min-h-14 rounded-full bg-white text-lg font-semibold text-ink-950">{{ __('guest.order.ready_ok') }}</button>
                        <button type="button" x-on:click="chime(); navigator.vibrate?.([200, 100, 200])" class="min-h-12 rounded-full text-base font-medium text-on-brand/85">{{ __('guest.order.replay') }}</button>
                    </div>
                </div>
            </div>
        @endif

        {{-- Status hero --}}
        <section class="pt-4">
            <p class="text-sm font-medium text-ink-500">{{ __('guest.order.number', ['number' => $order->displayNumber()]) }} · {{ $order->branch->name }}</p>
            <h1 class="display mt-1 text-[2rem] leading-tight text-ink-950" aria-live="polite">
                @if ($waiting)
                    {{ __('guest.order.waiting_for_you') }}
                @else
                    {{ $status->getLabel() }}
                @endif
            </h1>
            @if ($status->isActive() && ! $waiting && $ready)
                <p class="mt-1 text-ink-600">
                    @if ($status === Status::Ready)
                        {{ __('guest.order.ready_now') }}
                    @else
                        {{ __('guest.order.ready_around', ['time' => $ready->format('H:i')]) }}
                    @endif
                </p>
            @elseif ($order->scheduled_for && ! $status->isFinal())
                <p class="mt-1 text-ink-600">{{ __('guest.order.scheduled_for', ['time' => $order->scheduled_for->setTimezone($tz)->translatedFormat('D j M, H:i')]) }}</p>
            @elseif ($status === Status::Scheduled && $order->prepare_at)
                <p class="mt-1 text-ink-600">{{ __('guest.order.starts_at', ['time' => $order->prepare_at->setTimezone($tz)->format('H:i'), 'ready' => $ready?->format('H:i')]) }}</p>
            @endif
        </section>

        {{-- Payment needed --}}
        @if ($owner && $status === Status::PendingPayment)
            <section class="mt-5 {{ $card }}">
                <div class="{{ $core }} bg-gradient-to-br from-brass-50 to-white">
                    <p class="font-semibold text-ink-950">{{ $paymentFailed ? __('guest.order.payment_failed') : __('guest.order.payment_pending') }}</p>
                    <p class="mt-0.5 text-sm text-ink-600">{{ __('guest.order.payment_hint') }}</p>
                    <div class="mt-3 grid gap-2">
                        @foreach ($onlineMethods as $method)
                            <button type="button" wire:click="pay('{{ $method->value }}')" wire:loading.attr="disabled"
                                    @class(['flex items-center justify-between rounded-full px-5 py-3 font-semibold transition active:scale-[0.98] disabled:opacity-60',
                                            'bg-[var(--brand)] text-on-brand' => $method === $order->payment_method,
                                            'bg-white text-ink-900 ring-1 ring-ink-950/10' => $method !== $order->payment_method])>
                                <span class="flex items-center gap-2"><x-filament::icon :icon="$method->getIcon()" class="size-5" /> {{ __('guest.order.pay_with', ['method' => $method->getLabel()]) }}</span>
                                <span class="tabular-nums" dir="ltr">{{ Money::format($order->total_minor, $currency) }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        {{-- I'm on the way --}}
        @if ($owner && $waiting && $status !== Status::PendingPayment)
            <section class="mt-5">
                <button type="button" wire:click="onTheWay" wire:loading.attr="disabled"
                        class="flex w-full items-center justify-between gap-3 rounded-full bg-[var(--brand)] py-2 pe-2 ps-6 text-on-brand shadow-lg transition active:scale-[0.985]">
                    <span class="font-semibold">{{ __('guest.order.on_the_way') }}</span>
                    <span class="grid size-11 place-items-center rounded-full bg-white/15" aria-hidden="true">
                        <svg class="flip-rtl size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M3 13h2l2-5h10l2 5h2M5 13v4h2m10 0h2v-4M7 17a2 2 0 1 0 4 0 2 2 0 0 0-4 0Zm6 0a2 2 0 1 0 4 0" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </button>
                <p class="mt-2 text-center text-sm text-ink-500">{{ __('guest.order.on_the_way_hint', ['minutes' => $order->prep_minutes]) }}</p>
            </section>
        @endif

        {{-- At the branch / on the way: arrival, live location, ready notification --}}
        @if ($owner && $status->isOpen() && $status !== Status::PendingPayment)
            <section class="mt-5 {{ $card }}" aria-labelledby="arrive-title">
                <div class="{{ $core }} space-y-4">
                    @if ($order->arrived_at)
                        <p id="arrive-title" class="flex items-center gap-2 font-semibold text-ink-950">
                            <span class="grid size-8 place-items-center rounded-full bg-sage-100 text-teal-900"><svg class="size-4" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="m3.5 8.5 3 3 6-7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                            {{ $order->lane ? __('guest.order.here_at', ['lane' => $order->lane->name]) : __('guest.order.here') }}
                        </p>
                        @if ($lanes->count() > 1)
                            <div class="flex flex-wrap gap-2">
                                @foreach ($lanes as $lane)
                                    <button type="button" wire:click="imHere({{ $lane->id }})" @class(['min-h-11 rounded-full px-4 text-sm font-medium ring-1', 'bg-[var(--brand)] text-on-brand ring-[var(--brand)]' => $order->lane_id === $lane->id, 'bg-white text-ink-700 ring-ink-950/10' => $order->lane_id !== $lane->id])>{{ $lane->name }}</button>
                                @endforeach
                            </div>
                        @endif
                    @else
                        <div>
                            <h2 id="arrive-title" class="font-semibold text-ink-950">{{ __('guest.order.arrive_title') }}</h2>
                            <p class="mt-0.5 text-sm text-ink-500">{{ __('guest.order.arrive_hint') }}</p>
                        </div>
                        @if ($lanes->count() > 1)
                            <div class="flex flex-wrap gap-2">
                                @foreach ($lanes as $lane)
                                    <button type="button" wire:click="imHere({{ $lane->id }})" class="min-h-12 rounded-full bg-white px-4 text-sm font-semibold text-ink-800 ring-1 ring-ink-950/10 transition active:scale-95">{{ __('guest.order.here_in', ['lane' => $lane->name]) }}</button>
                                @endforeach
                            </div>
                        @endif
                        <button type="button" wire:click="imHere" wire:loading.attr="disabled" class="flex min-h-14 w-full items-center justify-center rounded-full bg-ink-950 font-semibold text-white transition active:scale-[0.98]">{{ __('guest.order.im_here') }}</button>
                    @endif

                    @if ($tracking)
                        <div class="rounded-2xl bg-ivory-50 p-3 ring-1 ring-ink-950/5"
                             x-data="{
                                on: false, distance: null, eta: null, watch: null, last: 0, latest: null, timer: null,
                                every: {{ max(5, $order->branch->location_ping_seconds) * 1000 }},
                                key: 'dtp.loc.{{ $order->id }}',
                                init() { try { if (sessionStorage.getItem(this.key) === 'on') this.start() } catch (e) {} },
                                start() {
                                    if (! navigator.geolocation) return;
                                    this.on = true;
                                    try { sessionStorage.setItem(this.key, 'on') } catch (e) {}
                                    this.watch = navigator.geolocation.watchPosition(
                                        (p) => this.send(p),
                                        (e) => { if (e.code === 1) { this.stop(); $wire.locationDenied() } },
                                        { enableHighAccuracy: true, maximumAge: 10000, timeout: 20000 },
                                    );
                                },
                                async send(p) {
                                    // Too soon: keep the newest position and send it when its turn comes,
                                    // so a car that stops between two pings is still seen arriving.
                                    this.latest = p;
                                    const wait = this.every - (Date.now() - this.last);
                                    if (wait > 0) {
                                        this.timer ??= setTimeout(() => { this.timer = null; if (this.on) this.send(this.latest) }, wait);
                                        return;
                                    }
                                    this.last = Date.now();
                                    const r = await $wire.ping(p.coords.latitude, p.coords.longitude);
                                    this.distance = r?.distance_m ?? null;
                                    this.eta = r?.eta_minutes ?? null;
                                    if (r?.arrived) this.stop();
                                },
                                stop() {
                                    if (this.watch !== null) navigator.geolocation.clearWatch(this.watch);
                                    clearTimeout(this.timer);
                                    this.watch = this.timer = null;
                                    this.on = false;
                                    try { sessionStorage.removeItem(this.key) } catch (e) {}
                                },
                                destroy() { clearTimeout(this.timer); if (this.watch !== null) navigator.geolocation.clearWatch(this.watch) },
                                get away() { return this.distance === null ? '' : (this.distance >= 1000 ? (this.distance / 1000).toFixed(1) + ' ' + @js(__('guest.home.km')) : this.distance + ' ' + @js(__('guest.order.metres'))) },
                             }">
                            <div x-show="! on" class="flex items-center gap-3">
                                <svg class="size-5 shrink-0 text-ink-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M12 21s-7-6.1-7-11.5A7 7 0 0 1 19 9.5C19 14.9 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                                <p class="flex-1 text-sm text-ink-600">{{ __('guest.order.share_hint') }}</p>
                                <button type="button" x-on:click="start()" class="min-h-11 shrink-0 rounded-full bg-white px-4 text-sm font-semibold text-ink-900 ring-1 ring-ink-950/10">{{ __('guest.order.share_location') }}</button>
                            </div>
                            <div x-show="on" x-cloak class="flex items-center gap-3">
                                <span class="relative flex size-3 shrink-0"><span class="absolute inline-flex size-full animate-ping rounded-full bg-status-ready opacity-50"></span><span class="relative inline-flex size-3 rounded-full bg-status-ready"></span></span>
                                <p class="flex-1 text-sm text-ink-700">
                                    <span x-show="distance === null">{{ __('guest.order.locating') }}</span>
                                    <span x-show="distance !== null" x-text="@js(__('guest.order.distance', ['away' => '__A__', 'minutes' => '__M__'])).replace('__A__', away).replace('__M__', eta ?? '—')"></span>
                                </p>
                                <button type="button" x-on:click="stop()" class="min-h-11 shrink-0 rounded-full px-3 text-sm font-medium text-ink-500">{{ __('guest.order.stop_sharing') }}</button>
                            </div>
                        </div>
                    @endif

                    @if ($status !== Status::Ready)
                        <button type="button" x-show="'Notification' in window && ! notify" x-cloak x-on:click="askNotify()" class="flex min-h-11 w-full items-center justify-center gap-2 rounded-full text-sm font-medium text-[var(--brand)]">
                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            {{ __('guest.order.notify_me') }}
                        </button>
                    @endif
                </div>
            </section>
        @endif

        {{-- Timeline --}}
        @if ($status === Status::Cancelled)
            <p class="mt-5 rounded-2xl bg-white px-4 py-3 text-ink-700 ring-1 ring-ink-950/5">{{ __('guest.order.cancelled_note') }}</p>
        @elseif ($step !== null)
            <ol class="mt-6 grid grid-cols-4 gap-1.5" aria-label="{{ __('guest.order.progress') }}">
                @foreach ($steps as $i => $s)
                    <li class="min-w-0">
                        <div class="h-1.5 overflow-hidden rounded-full bg-ink-950/8">
                            <div @class(['h-full rounded-full bg-[var(--brand)] transition-all duration-700',
                                         'w-full' => $i < $step || ($i === $step && $s === Status::PickedUp) || ($i === $step && $s === Status::Ready),
                                         'w-1/2 animate-pulse' => $i === $step && ! in_array($s, [Status::Ready, Status::PickedUp], true),
                                         'w-0' => $i > $step])></div>
                        </div>
                        <p @class(['mt-2 truncate text-xs font-medium', 'text-ink-950' => $i <= $step, 'text-ink-400' => $i > $step])>{{ $s->getLabel() }}</p>
                        <p class="text-[0.6875rem] tabular-nums text-ink-400">{{ isset($reached[$s->value]) ? $reached[$s->value]->format('H:i') : ' ' }}</p>
                    </li>
                @endforeach
            </ol>
        @endif

        {{-- After pickup: how was it? --}}
        @if ($rating)
            <section id="rate" class="mt-6 {{ $card }}" aria-labelledby="rated-title" wire:key="rated-{{ $rating->id }}">
                <div class="{{ $core }} flex items-start gap-3.5">
                    <span class="grid size-11 shrink-0 place-items-center rounded-full bg-[var(--brand)] text-on-brand" aria-hidden="true">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m5 12.5 4.5 4.5L19 7.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                    <div class="min-w-0">
                        <h2 id="rated-title" class="font-semibold text-ink-950">{{ __('feedback.thanks.title') }}</h2>
                        <p class="mt-0.5 flex items-center gap-0.5 text-brass-500" role="img" aria-label="{{ trans_choice('feedback.card.stars', $rating->stars, ['count' => $rating->stars]) }}">
                            @for ($i = 1; $i <= 5; $i++)
                                <svg @class(['size-4', 'text-ink-200' => $i > $rating->stars]) viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2.8l2.8 5.9 6.4.8-4.7 4.4 1.2 6.4L12 17.1l-5.7 3.2 1.2-6.4-4.7-4.4 6.4-.8L12 2.8Z"/></svg>
                            @endfor
                        </p>
                        <p class="mt-1 text-sm text-ink-500">{{ $rating->isLow() ? __('feedback.thanks.low') : __('feedback.thanks.body') }}</p>
                        @if ($canReport && $reportCategory)
                            <button type="button" x-on:click="$dispatch('open-report')"
                                    class="mt-3 inline-flex min-h-10 items-center gap-2 rounded-full bg-ink-950 px-4 text-sm font-semibold text-white transition active:scale-95">
                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path d="M12 8v5m0 3.5v.01M10.3 3.9 2.6 17.2A2 2 0 0 0 4.3 20h15.4a2 2 0 0 0 1.7-2.8L13.7 3.9a2 2 0 0 0-3.4 0Z" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                {{ __('support.guest.report_after_rating') }}
                            </button>
                        @endif
                    </div>
                </div>
            </section>
        @elseif ($canRate)
            <section id="rate" class="mt-6 rounded-[calc(1.75rem*var(--radius-scale))] bg-[color-mix(in_oklab,var(--brand)_8%,white)] p-1.5 ring-1 ring-[var(--brand)]/15" aria-labelledby="rate-title"
                     x-data="{
                        stars: 0,
                        hover: 0,
                        tags: [],
                        comment: '',
                        positive: @js(\App\Domain\Feedback\RatingTags::POSITIVE),
                        negative: @js(\App\Domain\Feedback\RatingTags::NEGATIVE),
                        labels: @js(collect(\App\Domain\Feedback\RatingTags::all())->mapWithKeys(fn ($t) => [$t => __('feedback.tags.'.$t)])),
                        scale: @js(__('feedback.card.scale')),
                        get options() { return this.stars >= 4 ? this.positive : this.negative },
                        pick(n) { if ((this.stars >= 4) !== (n >= 4)) this.tags = []; this.stars = n },
                        toggle(tag) { this.tags = this.tags.includes(tag) ? this.tags.filter(t => t !== tag) : [...this.tags, tag] },
                     }">
                <div class="{{ $core }} bg-white">
                    <h2 id="rate-title" class="font-semibold text-ink-950">{{ __('feedback.card.title') }}</h2>
                    <p class="mt-0.5 text-sm text-ink-500">{{ __('feedback.card.subtitle', ['branch' => $order->branch->name]) }}</p>

                    <div class="mt-4 flex items-center justify-between gap-2" role="radiogroup" aria-labelledby="rate-title" x-on:mouseleave="hover = 0">
                        @for ($i = 1; $i <= 5; $i++)
                            <button type="button" role="radio" x-bind:aria-checked="stars === {{ $i }}"
                                    aria-label="{{ trans_choice('feedback.card.stars', $i, ['count' => $i]) }} · {{ __('feedback.card.scale')[$i] }}"
                                    x-on:click="pick({{ $i }})" x-on:mouseenter="hover = {{ $i }}"
                                    class="grid size-12 place-items-center rounded-2xl transition duration-200 ease-[cubic-bezier(0.32,0.72,0,1)] active:scale-90"
                                    x-bind:class="(hover || stars) >= {{ $i }} ? 'text-brass-500 scale-105' : 'text-ink-200'">
                                <svg class="size-8 drop-shadow-sm" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2.8l2.8 5.9 6.4.8-4.7 4.4 1.2 6.4L12 17.1l-5.7 3.2 1.2-6.4-4.7-4.4 6.4-.8L12 2.8Z"/></svg>
                            </button>
                        @endfor
                    </div>
                    <p class="mt-1 h-5 text-center text-sm font-medium text-ink-700" aria-live="polite" x-text="scale[hover || stars] ?? ''"></p>

                    <div x-show="stars > 0" x-cloak x-transition:enter="transition duration-300 ease-[cubic-bezier(0.32,0.72,0,1)]" x-transition:enter-start="opacity-0 -translate-y-1">
                        <p class="mt-3 text-sm font-medium text-ink-700" x-text="stars >= 4 ? @js(__('feedback.card.what_went_well')) : @js(__('feedback.card.what_went_wrong'))"></p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <template x-for="tag in options" :key="tag">
                                <button type="button" x-on:click="toggle(tag)" x-bind:aria-pressed="tags.includes(tag)"
                                        class="min-h-10 rounded-full px-3.5 text-sm font-medium ring-1 transition active:scale-95"
                                        x-bind:class="tags.includes(tag) ? 'bg-ink-950 text-white ring-ink-950' : 'bg-white text-ink-700 ring-ink-950/10'"
                                        x-text="labels[tag]"></button>
                            </template>
                        </div>

                        <label class="mt-4 block">
                            <span class="text-sm font-medium text-ink-700">{{ __('feedback.card.comment') }}</span>
                            <textarea x-model="comment" rows="2" maxlength="{{ \App\Domain\Feedback\Actions\RateOrder::COMMENT_LENGTH }}" placeholder="{{ __('feedback.card.comment_placeholder') }}"
                                      class="mt-1.5 w-full resize-none rounded-2xl border-0 bg-ivory-100 px-4 py-3 text-[1rem] text-ink-950 ring-1 ring-ink-950/5 placeholder:text-ink-400 focus:ring-2 focus:ring-[var(--brand)]"></textarea>
                        </label>

                        <button type="button" x-on:click="$wire.rate(stars, tags, comment)" wire:loading.attr="disabled" wire:target="rate"
                                class="mt-3 flex min-h-12 w-full items-center justify-center gap-2 rounded-full bg-[var(--brand)] px-6 font-semibold text-on-brand transition active:scale-[0.98] disabled:opacity-60">
                            <svg wire:loading wire:target="rate" class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".25" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                            {{ __('feedback.card.send') }}
                        </button>
                    </div>
                    @if ($order->picked_up_at)
                        <p class="mt-3 text-center text-xs text-ink-400">{{ __('feedback.card.closes', ['time' => $order->picked_up_at->addHours(\App\Domain\Feedback\Actions\RateOrder::WINDOW_HOURS)->setTimezone($tz)->format('d/m H:i')]) }}</p>
                    @endif
                </div>
            </section>
        @endif

        {{-- A reported problem: the conversation with the branch --}}
        @if ($ticket)
            <section id="support" class="mt-6 {{ $card }}" aria-labelledby="ticket-title" wire:key="ticket-{{ $ticket->id }}-{{ $ticket->messages->count() }}-{{ $ticket->status }}">
                <div class="{{ $core }}">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 id="ticket-title" class="font-semibold text-ink-950">{{ __('support.guest.title', ['number' => $ticket->displayNumber()]) }}</h2>
                            <p class="text-sm text-ink-500">{{ $ticket->category->getLabel() }}</p>
                        </div>
                        <span @class(['shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold ring-1',
                                      'bg-brass-50 text-brass-800 ring-brass-500/20' => $ticket->status === \App\Domain\Support\Models\SupportTicket::OPEN,
                                      'bg-[color-mix(in_oklab,var(--brand)_10%,white)] text-[var(--brand)] ring-[var(--brand)]/20' => $ticket->status === \App\Domain\Support\Models\SupportTicket::ANSWERED,
                                      'bg-ivory-100 text-ink-600 ring-ink-950/10' => $ticket->status === \App\Domain\Support\Models\SupportTicket::RESOLVED])>
                            {{ __('support.guest.status.'.$ticket->status) }}
                        </span>
                    </div>

                    <ol class="mt-4 space-y-3" aria-label="{{ __('support.guest.title', ['number' => $ticket->displayNumber()]) }}">
                        @foreach ($ticket->messages as $message)
                            <li @class(['flex', 'justify-end' => $message->fromGuest(), 'justify-start' => ! $message->fromGuest()])>
                                <div @class(['max-w-[85%] rounded-2xl px-3.5 py-2.5 text-[0.9375rem] leading-relaxed',
                                             'rounded-ee-md bg-ink-950 text-white' => $message->fromGuest(),
                                             'rounded-es-md bg-ivory-100 text-ink-900 ring-1 ring-ink-950/5' => ! $message->fromGuest()])>
                                    <p class="whitespace-pre-line break-words" dir="auto">{{ $message->body }}</p>
                                    <p @class(['mt-1 text-[0.6875rem]', 'text-white/60' => $message->fromGuest(), 'text-ink-400' => ! $message->fromGuest()])>
                                        {{ $message->fromGuest() ? __('support.guest.you') : __('support.guest.team', ['restaurant' => $restaurant->name]) }} · <span dir="ltr">{{ $message->created_at->setTimezone($tz)->format('d/m H:i') }}</span>
                                    </p>
                                </div>
                            </li>
                        @endforeach
                    </ol>

                    @if (! $ticket->isOpen())
                        <p class="mt-4 flex items-center gap-2 rounded-2xl bg-[color-mix(in_oklab,var(--brand)_8%,white)] px-3.5 py-3 text-sm font-medium text-ink-800">
                            <svg class="size-5 shrink-0 text-[var(--brand)]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            {{ match (true) {
                                $ticket->outcome === 'refund' && $ticket->refund => __('support.guest.outcome.refund', ['amount' => Money::format($ticket->refund->amount_minor, $currency)]),
                                $ticket->outcome === 'reward' && $ticket->walletReward => __('support.guest.outcome.reward', ['reward' => $ticket->walletReward->reward->name]),
                                default => __('support.guest.outcome.none'),
                            } }}
                        </p>
                    @else
                        <form class="mt-4 flex items-end gap-2" x-data="{ body: '' }" x-on:submit.prevent="if (body.trim()) { $wire.replyToTicket(body).then(() => body = '') }">
                            <label class="sr-only" for="ticket-reply">{{ __('support.guest.reply_placeholder') }}</label>
                            <textarea id="ticket-reply" x-model="body" rows="1" maxlength="{{ \App\Domain\Support\Models\TicketMessage::LENGTH }}" placeholder="{{ __('support.guest.reply_placeholder') }}"
                                      class="max-h-32 min-h-12 flex-1 resize-none rounded-2xl border-0 bg-ivory-100 px-4 py-3 text-[1rem] text-ink-950 ring-1 ring-ink-950/5 placeholder:text-ink-400 focus:ring-2 focus:ring-[var(--brand)]"
                                      x-on:input="$el.style.height = 'auto'; $el.style.height = $el.scrollHeight + 'px'"></textarea>
                            <button type="submit" x-bind:disabled="! body.trim()" wire:loading.attr="disabled" wire:target="replyToTicket"
                                    class="grid size-12 shrink-0 place-items-center rounded-full bg-[var(--brand)] text-on-brand transition active:scale-90 disabled:opacity-40" aria-label="{{ __('support.guest.reply') }}">
                                <svg class="flip-rtl size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </button>
                        </form>
                    @endif
                </div>
            </section>
        @endif

        {{-- Report a problem: a bottom sheet over the page (moved to <body>, above the tab bar) --}}
        @if ($canReport)
            @teleport('body')
            <div x-data="{
                    open: false,
                    category: @js($reportCategory),
                    items: [],
                    body: '',
                    withItems: @js(collect(\App\Domain\Support\Enums\TicketCategory::cases())->filter->asksForItems()->map->value->values()),
                    show() { this.open = true; this.$nextTick(() => this.$refs.panel?.focus()) },
                 }"
                 x-on:open-report.window="show()" x-on:ticket-opened.window="open = false; items = []; body = ''"
                 x-on:keydown.escape.window="open = false">
                <div x-show="open" x-cloak class="fixed inset-0 z-50 flex items-end justify-center" role="dialog" aria-modal="true" aria-labelledby="report-title">
                    <button type="button" class="absolute inset-0 bg-ink-950/40 backdrop-blur-[2px]" x-on:click="open = false" aria-label="{{ __('support.guest.cancel') }}"
                            x-show="open" x-transition.opacity.duration.300ms></button>
                    <div x-ref="panel" tabindex="-1" class="relative max-h-[92dvh] w-full max-w-2xl overflow-y-auto rounded-t-[calc(2rem*var(--radius-scale))] bg-white px-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] pt-3 shadow-2xl outline-none"
                         x-show="open" x-transition:enter="transition duration-[320ms] ease-[cubic-bezier(0.32,0.72,0,1)] motion-reduce:transition-none" x-transition:enter-start="translate-y-full" x-transition:leave="transition duration-200 ease-in" x-transition:leave-end="translate-y-full">
                        <div class="mx-auto mb-4 h-1.5 w-10 rounded-full bg-ink-200"></div>
                        <h2 id="report-title" class="display text-2xl text-ink-950">{{ __('support.guest.sheet_title') }}</h2>
                        <p class="mt-1 text-sm text-ink-500">{{ __('support.guest.report_hint') }}</p>

                        <div class="mt-4 flex flex-wrap gap-2" role="radiogroup" aria-labelledby="report-title">
                            @foreach (\App\Domain\Support\Enums\TicketCategory::cases() as $category)
                                <button type="button" role="radio" x-on:click="category = @js($category->value)" x-bind:aria-checked="category === @js($category->value)"
                                        class="min-h-11 rounded-full px-4 text-sm font-medium ring-1 transition active:scale-95"
                                        x-bind:class="category === @js($category->value) ? 'bg-ink-950 text-white ring-ink-950' : 'bg-white text-ink-700 ring-ink-950/10'">{{ $category->getLabel() }}</button>
                            @endforeach
                        </div>

                        <fieldset class="mt-5" x-show="withItems.includes(category)" x-cloak>
                            <legend class="text-sm font-medium text-ink-700">{{ __('support.guest.which_items') }}</legend>
                            <div class="mt-2 divide-y divide-ink-950/5 rounded-2xl bg-ivory-100/70 ring-1 ring-ink-950/5">
                                @foreach ($order->items as $item)
                                    <label class="flex min-h-12 cursor-pointer items-center gap-3 px-4 py-2.5">
                                        <input type="checkbox" value="{{ $item->id }}" x-model.number="items" class="size-5 rounded-md border-ink-300 text-[var(--brand)] focus:ring-[var(--brand)]">
                                        <span class="min-w-0 flex-1 text-[0.9375rem] text-ink-900"><span class="tabular-nums text-ink-500">{{ $item->quantity }}×</span> {{ $item->localName() }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>

                        <label class="mt-5 block">
                            <span class="text-sm font-medium text-ink-700">{{ __('support.guest.describe') }}</span>
                            <textarea x-model="body" rows="3" maxlength="{{ \App\Domain\Support\Models\TicketMessage::LENGTH }}" placeholder="{{ __('support.guest.describe_placeholder') }}"
                                      class="mt-1.5 w-full resize-none rounded-2xl border-0 bg-ivory-100 px-4 py-3 text-[1rem] text-ink-950 ring-1 ring-ink-950/5 placeholder:text-ink-400 focus:ring-2 focus:ring-[var(--brand)]"></textarea>
                        </label>

                        <div class="mt-5 flex gap-3">
                            <button type="button" x-on:click="open = false" class="flex-1 rounded-full bg-ivory-100 py-3.5 font-semibold text-ink-800 transition active:scale-[0.98]">{{ __('support.guest.cancel') }}</button>
                            <button type="button" x-on:click="$wire.reportProblem(category ?? '', items, body)" x-bind:disabled="! category || ! body.trim()"
                                    wire:loading.attr="disabled" wire:target="reportProblem"
                                    class="flex flex-[1.4] items-center justify-center gap-2 rounded-full bg-[var(--brand)] py-3.5 font-semibold text-on-brand transition active:scale-[0.98] disabled:opacity-40">
                                <svg wire:loading wire:target="reportProblem" class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".25" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                                {{ __('support.guest.send') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            @endteleport
        @endif

        {{-- Pickup pass --}}
        @if ($owner && $qr)
            <section class="mt-6 {{ $card }}" aria-labelledby="pass-title">
                <div class="{{ $core }} flex items-center gap-4">
                    <div class="size-28 shrink-0 rounded-2xl bg-white p-1.5 ring-1 ring-ink-950/8 [&>svg]:size-full" role="img" aria-label="{{ __('guest.order.qr') }}">{!! $qr !!}</div>
                    <div class="min-w-0">
                        <h2 id="pass-title" class="text-xs font-semibold uppercase tracking-[0.16em] text-ink-500 rtl:tracking-normal">{{ __('guest.order.pickup_code') }}</h2>
                        <p class="mt-1 font-mono text-3xl font-semibold tracking-[0.2em] text-ink-950" dir="ltr">{{ $order->pickup_code }}</p>
                        @if ($order->vehicle)
                            <p class="mt-1 truncate text-sm text-ink-500"><bdi>{{ $order->vehicle['label'] ?? $order->vehicle['plate'] ?? '' }}</bdi></p>
                        @endif
                        <p class="mt-1 text-xs text-ink-400">{{ __('guest.order.show_at_window') }}</p>
                    </div>
                </div>
            </section>
        @endif

        {{-- Polite install prompt: only after a real order, only when the browser offers it, never again once dismissed --}}
        @if ($owner)
            <div x-data="{
                    prompt: null,
                    show: false,
                    init() {
                        let seen = false;
                        try { seen = localStorage.getItem('dtp.install') === 'done' } catch (e) {}
                        if (seen || matchMedia('(display-mode: standalone)').matches) return;
                        window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); this.prompt = e; this.show = true });
                    },
                    done() { this.show = false; try { localStorage.setItem('dtp.install', 'done') } catch (e) {} },
                    async install() { if (! this.prompt) return; this.prompt.prompt(); await this.prompt.userChoice; this.done() },
                 }" x-show="show" x-cloak x-transition.opacity
                 class="mt-4 flex items-center gap-3 rounded-2xl bg-white px-4 py-3 ring-1 ring-ink-950/5">
                <x-public.restaurant-logo :restaurant="$restaurant" class="size-9 !ring-0" />
                <p class="min-w-0 flex-1 text-sm text-ink-700">{{ __('guest.install.body', ['restaurant' => $restaurant->name]) }}</p>
                <button type="button" x-on:click="done()" class="text-sm font-medium text-ink-400">{{ __('guest.install.later') }}</button>
                <button type="button" x-on:click="install()" class="rounded-full bg-ink-950 px-3.5 py-2 text-sm font-semibold text-white">{{ __('guest.install.add') }}</button>
            </div>
        @endif

        {{-- Share --}}
        @if (! $status->isFinal())
            <div class="mt-4 flex items-center justify-between gap-3 rounded-2xl bg-white/70 px-4 py-2.5 ring-1 ring-ink-950/5"
                 x-data="{ copied: false, async share() { const url = @js($shareUrl); if (navigator.share) { try { await navigator.share({ url }) } catch (e) {} return } await navigator.clipboard?.writeText(url); this.copied = true; setTimeout(() => this.copied = false, 1800) } }">
                <span class="text-sm text-ink-600">{{ __('guest.order.code') }} <span class="font-mono font-semibold tracking-wider text-ink-950" dir="ltr">{{ $order->short_code }}</span></span>
                <button type="button" x-on:click="share()" class="text-sm font-semibold text-[var(--brand)]">
                    <span x-show="! copied">{{ __('guest.order.share') }}</span>
                    <span x-show="copied" x-cloak>{{ __('guest.order.copied') }}</span>
                </button>
            </div>
        @endif

        {{-- What's in it --}}
        @if ($owner)
            <section class="mt-6 {{ $card }}" aria-labelledby="items-title">
                <div class="{{ $core }}">
                    <div class="flex items-baseline justify-between">
                        <h2 id="items-title" class="font-semibold text-ink-950">{{ __('guest.order.items') }}</h2>
                        <a href="{{ route('customer.receipt', [$restaurant, $order]) }}" target="_blank" class="text-sm font-medium text-[var(--brand)]">{{ __('guest.order.receipt') }}</a>
                    </div>
                    <ul class="mt-2 divide-y divide-ink-950/5">
                        @foreach ($order->items as $item)
                            <li class="flex justify-between gap-3 py-2.5">
                                <div class="min-w-0">
                                    <p class="font-medium text-ink-900"><span class="tabular-nums text-ink-500">{{ $item->quantity }}×</span> {{ $item->localName() }}</p>
                                    @if ($labels = $item->optionLabels())<p class="text-[0.8125rem] text-ink-500">{{ implode('، ', $labels) }}</p>@endif
                                </div>
                                <p class="shrink-0 text-sm tabular-nums text-ink-700" dir="ltr">{{ Money::format($item->line_total_minor, $currency) }}</p>
                            </li>
                        @endforeach
                    </ul>
                    @foreach ($order->adjustments as $adjustment)
                        @continue($adjustment->amount_minor === 0)
                        <div class="flex justify-between gap-3 py-1 text-sm text-teal-800"><span class="min-w-0 truncate">{{ $adjustment->localLabel() }}</span><span class="tabular-nums" dir="ltr">−{{ Money::format($adjustment->amount_minor, $currency) }}</span></div>
                    @endforeach
                    <div class="mt-2 flex justify-between border-t border-ink-950/8 pt-3 font-semibold text-ink-950">
                        <span>{{ __('guest.checkout.total') }}</span>
                        <span class="tabular-nums" dir="ltr">{{ Money::format($order->total_minor, $currency) }}</span>
                    </div>
                    <p class="mt-1 text-sm text-ink-500">{{ $order->payment_method->getLabel() }}@if ($order->payment_method->isOnline()) · {{ $order->payment_status->getLabel() }}@endif</p>
                    @if ($order->points_earned > 0)
                        <p class="mt-2 text-sm font-medium text-brass-800">{{ __('guest.order.points_earned', ['points' => number_format($order->points_earned)]) }}</p>
                    @endif
                </div>
            </section>

            <div class="mt-6 grid gap-2">
                @if ($status->isFinal())
                    <button type="button" wire:click="orderAgain" class="rounded-full bg-[var(--brand)] py-3.5 font-semibold text-on-brand transition active:scale-[0.98]">{{ __('guest.order.again') }}</button>
                @endif
                @if ($canReport)
                    <button type="button" x-on:click="$dispatch('open-report')"
                            class="flex items-center justify-center gap-2 rounded-full py-3 text-sm font-semibold text-ink-600 ring-1 ring-ink-950/10 transition hover:text-ink-900 active:scale-[0.98]">
                        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path d="M12 8v5m0 3.5v.01M10.3 3.9 2.6 17.2A2 2 0 0 0 4.3 20h15.4a2 2 0 0 0 1.7-2.8L13.7 3.9a2 2 0 0 0-3.4 0Z" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        {{ __('support.guest.report') }}
                    </button>
                @endif
                @if ($canCancel)
                    <button type="button" wire:click="cancel" wire:confirm="{{ __('guest.order.cancel_confirm') }}" class="rounded-full py-3 text-sm font-semibold text-ink-500 transition hover:text-ink-900">{{ __('guest.order.cancel') }}</button>
                @endif
                @if ($phone = collect($order->branch->phones ?? [])->first())
                    <a href="tel:{{ preg_replace('/[^\d+]/', '', $phone) }}" class="rounded-full py-3 text-center text-sm font-semibold text-ink-500">{{ __('guest.order.call_branch') }}</a>
                @endif
            </div>
        @endif
    </x-customer.shell>
</div>
