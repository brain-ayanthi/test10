<x-cashier-layout :title="__('cashier.title')">
    {{-- Optional, read-only cart overview. Styles are local to the cashier view;
         no database, JavaScript bundle or print-server changes are needed. --}}
    <style>
        .bp-cart-count { display: flex; align-items: center; flex-wrap: wrap; gap: 4px; min-width: 0; }
        .bp-line-discount-hint { display: inline-flex; align-items: center; flex: 0 0 auto;
            padding: 1px 4px; font-size: 10px; line-height: 1.3; white-space: nowrap; }
        .bp-cart-view-toggle {
            display: inline-flex; align-items: center; justify-content: center;
            margin-inline-start: 3px; padding: 3px 7px; border: 0; border-radius: 5px;
            background: var(--accent-soft, #fff0e6); color: var(--accent, #ed6b19);
            font: inherit; font-size: 11px; font-weight: 600; line-height: 1.3; cursor: pointer;
        }
        .bp-cart-view-toggle:hover { filter: brightness(0.94); }
        .bp-cart-view-toggle:focus-visible { outline: 2px solid var(--accent, #ed6b19); outline-offset: 2px; }
        .bp-cart-preview-card { max-width: 560px; max-height: min(84vh, 720px); }
        .bp-cart-preview-list {
            flex: 1 1 auto; min-height: 0; max-height: min(58vh, 480px);
            padding: 0; overflow-y: auto; overflow-x: hidden; overscroll-behavior: contain;
        }
        .bp-cart-preview-table { width: 100%; table-layout: fixed; border-collapse: collapse; font-size: 13px; }
        .bp-cart-preview-table th, .bp-cart-preview-table td {
            padding: 10px 12px; border-bottom: 1px solid var(--border-subtle, #e5e7eb);
            text-align: start; vertical-align: top; overflow-wrap: anywhere;
        }
        .bp-cart-preview-table th {
            position: sticky; top: 0; z-index: 1; background: var(--bg-surface, #fff);
            color: var(--text-tertiary, #6b7280); font-size: 11px; font-weight: 600;
        }
        .bp-cart-preview-table .bp-cart-qty { text-align: end; }
        .bp-cart-preview-name { display: block; font-weight: 600; }
        .bp-cart-preview-variant { display: block; margin-top: 3px; color: var(--text-tertiary, #6b7280); font-size: 11px; }
        .bp-cart-preview-unit { color: var(--text-tertiary, #6b7280); }
        .bp-cart-preview-empty { padding: 24px 18px; color: var(--text-tertiary, #6b7280); text-align: center; }
    </style>
    <script>
/* BrainPos: open the most recently added cart line's existing discount dialog.
 * Observation only: the POS retains all cart, pricing and permission logic. */
(function () {
    'use strict';
    if (window.BrainPosLineDiscountV1) return;
    const roots = new WeakMap();
    const raw = (value) => (window.Alpine && typeof window.Alpine.raw === 'function')
        ? window.Alpine.raw(value) : value;

    function warn(message) {
        try {
            const toasts = window.Alpine && window.Alpine.store && window.Alpine.store('toasts');
            if (toasts && typeof toasts.push === 'function') {
                toasts.push({ type: 'warning', message: message });
                return;
            }
        } catch (_) {}
        let box = document.getElementById('bp-line-discount-notice');
        if (!box) {
            box = document.createElement('div');
            box.id = 'bp-line-discount-notice';
            box.setAttribute('role', 'status');
            box.setAttribute('aria-live', 'polite');
            Object.assign(box.style, {
                position: 'fixed', top: '16px', right: '16px', zIndex: '2147483646',
                maxWidth: 'min(440px, calc(100vw - 32px))', padding: '12px 16px',
                borderRadius: '8px', background: '#854d0e', color: '#fff',
                boxShadow: '0 4px 16px rgba(0,0,0,.25)', font: '600 14px/1.4 system-ui, sans-serif',
            });
            document.body.appendChild(box);
        }
        box.textContent = message;
        box.style.display = 'block';
        clearTimeout(box._brainposTimer);
        box._brainposTimer = setTimeout(() => { box.style.display = 'none'; }, 5000);
    }

    function snapshot(data) {
        if (!Array.isArray(data.cart)) return null;
        const before = new Map();
        for (const line of data.cart) {
            if (line && typeof line === 'object') before.set(raw(line), line.quantity);
        }
        return before;
    }

    // Badge state is presentation-only. Never modify a cart line or discount,
    // and never let a failed badge update interrupt the existing POS action.
    function syncBadge(state, data) {
        try {
            let next = null;
            if (state.hooked && state.target && Array.isArray(data.cart)) {
                const target = data.cart.find((line) => line && raw(line) === state.target);
                const changed = target && (!state.lastKnown || data.cart.some((line) => {
                    if (!line || typeof line !== 'object') return true;
                    const obj = raw(line);
                    return obj !== state.target && (!state.lastKnown.has(obj) || state.lastKnown.get(obj) !== line.quantity);
                }));
                if (target && !changed) next = state.target;
            }
            if (state.badgeTarget !== next) {
                state.badgeTarget = next;
                data.__brainPosLineBadgeRevision = ++state.badgeVersion;
            }
        } catch (_) {
            state.badgeTarget = null;
            try { data.__brainPosLineBadgeRevision = ++state.badgeVersion; } catch (_) {}
        }
    }

    // One small x-effect watches cart identities/quantities once; each badge
    // then checks only its own line, avoiding an O(n²) scan of the cart.
    function observeCart(root) {
        try {
            const state = roots.get(root);
            const data = window.Alpine && window.Alpine.$data && window.Alpine.$data(root);
            if (state && data) syncBadge(state, data);
        } catch (_) {}
    }
    function isCurrent(root, line) {
        try {
            const state = roots.get(root);
            return !!(state && state.badgeTarget && raw(line) === state.badgeTarget);
        } catch (_) { return false; }
    }

    function remember(state, data, before, result, sequence) {
        if (sequence !== state.sequence || !before || !Array.isArray(data.cart)) return;
        const changed = data.cart.filter((line) => {
            if (!line || typeof line !== 'object') return false;
            const obj = raw(line);
            return !before.has(obj) || before.get(obj) !== line.quantity;
        });
        let chosen = null;
        if (changed.length === 1) {
            chosen = changed[0];
        } else if (changed.length > 1 && result && typeof result === 'object') {
            // Some POS versions may update multiple lines. Only accept a
            // returned line if its actual object is one of those changes.
            const matches = changed.filter((line) => raw(line) === raw(result));
            if (matches.length === 1) chosen = matches[0];
        }
        state.target = chosen ? raw(chosen) : null;
        state.lastKnown = chosen ? snapshot(data) : null;
        syncBadge(state, data);
    }

    function install(root) {
        if (!root || roots.has(root)) return;
        const data = window.Alpine && window.Alpine.$data && window.Alpine.$data(root);
        if (!data) return;
        const state = { target: null, lastKnown: null, sequence: 0, hooked: false, badgeTarget: null, badgeVersion: 0 };
        roots.set(root, state);
        try { data.__brainPosLineBadgeRevision = 0; } catch (_) {}
        const originalPush = data._pushLine;
        if (typeof originalPush !== 'function') return;
        try {
            data._pushLine = function (...args) {
                // Tracking failure must never prevent the actual POS action.
                const sequence = ++state.sequence;
                state.target = null;
                state.lastKnown = null;
                syncBadge(state, this);
                let before = null;
                try { before = snapshot(this); } catch (_) {}
                const result = originalPush.apply(this, args);
                if (args[1]) return result; // bulk/held-sale restore is not a new scan
                const finish = (value) => {
                    try { remember(state, this, before, value, sequence); } catch (_) { state.target = null; state.lastKnown = null; syncBadge(state, this); }
                };
                if (result && typeof result.then === 'function') {
                    result.then(finish, () => {});
                } else {
                    finish(result);
                }
                return result;
            };
            state.hooked = data._pushLine !== originalPush;
        } catch (_) { state.hooked = false; }
        if (!state.hooked) return;

        // A failed or cancelled attempt must not leave a previous product as
        // the implicit shortcut target. Existing method behavior is unchanged.
        for (const name of ['addToCart', 'onScanEnter', 'onSearchEnter', '_pushVariantLine']) {
            const original = data[name];
            if (typeof original !== 'function') continue;
            try {
                data[name] = function (...args) {
                    state.sequence++;
                    state.target = null;
                    state.lastKnown = null;
                    syncBadge(state, this);
                    return original.apply(this, args);
                };
            } catch (_) {}
        }
    }

    function anyVisibleOverlay() {
        // Includes Cashier dialogs, the teleported cart preview, and the
        // mandatory Shift/Terminal gate outside the cashier root.
        const overlays = document.querySelectorAll('.scrim.overlay-host, [role="dialog"][aria-modal="true"], [role="alertdialog"][aria-modal="true"]');
        return Array.from(overlays).some((element) => {
            if (!element.isConnected || element.hasAttribute('x-cloak')) return false;
            const style = window.getComputedStyle(element);
            return style.display !== 'none' && style.visibility !== 'hidden' && element.getClientRects().length > 0;
        });
    }

    function handle(event, root) {
        if (!event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || event.repeat || event.isComposing || event.defaultPrevented) return;
        if (event.code !== 'KeyL' && String(event.key || '').toLowerCase() !== 'l') return;
        if (!root || !root.isConnected || root.getClientRects().length === 0 || anyVisibleOverlay()) return;
        const data = window.Alpine && window.Alpine.$data && window.Alpine.$data(root);
        if (!data) return;
        event.preventDefault();
        const state = roots.get(root);
        if (!state || !state.hooked) {
            warn('Line discount shortcut is unavailable. Use the discount icon on the product line.');
            return;
        }
        if (!data.settings || !data.settings.can_discount) {
            warn('You do not have permission to apply discounts.');
            return;
        }
        const target = Array.isArray(data.cart) && state.target
            ? data.cart.find((line) => line && raw(line) === state.target) : null;
        // A different POS build could add/change lines without calling its
        // normal _pushLine hook. Never silently choose an older item in that
        // case: require another scan or the existing per-line button.
        const untrackedChange = target && (!state.lastKnown || data.cart.some((line) => {
            if (!line || typeof line !== 'object') return true;
            const obj = raw(line);
            return obj !== state.target && (!state.lastKnown.has(obj) || state.lastKnown.get(obj) !== line.quantity);
        }));
        if (!target || untrackedChange) {
            state.target = null;
            state.lastKnown = null;
            syncBadge(state, data);
            warn('No last-added product could be confirmed. Add a product if the cart is empty; otherwise use its discount icon.');
            return;
        }
        if (typeof data.openLineDiscount !== 'function') {
            warn('Line discount is unavailable. Use the discount icon on the product line.');
            return;
        }
        data.openLineDiscount(target); // existing permission, validation and approval flow
        // Alpine x-show may display the dialog on a later frame. Wait briefly
        // for the actual input to be visible, without reopening or applying it.
        let frames = 0;
        const focusWhenVisible = () => {
            if (!data.lineDiscOpen) return;
            const input = root.querySelector('[data-bp-line-discount-input]');
            if (input && !input.disabled && input.getClientRects().length > 0) {
                input.focus();
                try { input.select(); } catch (_) {}
                return;
            }
            if (++frames < 30) window.requestAnimationFrame(focusWhenVisible);
        };
        window.requestAnimationFrame(focusWhenVisible);
    }
    window.BrainPosLineDiscountV1 = { install, handle, observeCart, isCurrent };
})();
    </script>
    @php
        // Customer-Facing Display (CFD). The channel is scoped to the bound
        // terminal so two POS on one machine can't cross-talk. The launcher
        // button only shows when the terminal has the display switched on.
        $cfdChannel   = 'pos-cfd:'.(current_terminal_id() ?: 'default');
        $cfdEnabled   = current_terminal()?->cfdEnabled() ?? false;
        $cfdTransport = current_terminal()?->cfdTransport() ?? 'same_machine';
    @endphp
    {{-- Settings-driven layout / sizing. The tile-density class stays
         server-rendered (tile size is an admin-set default, not a live
         toggle); the cart-side class binds REACTIVELY to `currentLayout`
         so the toolbar's Lane / Beam segmented control flips it on the
         fly without a reload. --}}
    <div class="cashier-page cashier-tiles-{{ $cashierSettings['tile_size'] }}"
         :class="'cashier-layout-' + currentLayout"
         x-data="cashierPage({
             completeUrl:              '{{ route('cashier.complete') }}',
             customerSearchUrl:        '{{ route('cashier.customers.search') }}',
             customerStoreUrl:         '{{ route('cashier.customers.store') }}',
             batchesUrl:               '{{ route('cashier.batches') }}',
             holdUrl:                  '{{ route('cashier.hold') }}',
             holdsListUrl:             '{{ route('cashier.holds.list') }}',
             holdResumeUrlTemplate:    '{{ route('cashier.holds.resume', ['sale' => '__ID__']) }}',
             holdVoidUrlTemplate:      '{{ route('cashier.holds.void', ['sale' => '__ID__']) }}',
             storeId:                  {{ Js::from($store->id) }},
             storeName:                {{ Js::from($store->name) }},
             products:                 {{ Js::from($products) }},
             quickPickIds:             {{ Js::from($quickPickIds ?? []) }},
             categories:               {{ Js::from($categories->map(fn ($c) => ['id' => (string) $c->id, 'name' => $c->name, 'color' => $c->color])->values()) }},
             {{-- `$paymentMethods` arrives as a pre-shaped array
                  collection from SaleController::buildCashierPayload —
                  already filtered to the fields the JS needs (including
                  the UPI `vpa` + `payee_name` for the cashier QR), so
                  we emit it as-is. --}}
             paymentMethods:           {{ Js::from($paymentMethods->values()) }},
             successDetailUrlTemplate: '{{ route('admin.sales.show', ['sale' => '__ID__']) }}',
             receiptUrlTemplate:       '{{ route('admin.sales.receipt', ['sale' => '__ID__']) }}',
             whatsappUrlTemplate:      '{{ route('admin.sales.whatsapp', ['sale' => '__ID__']) }}',
             printPayloadUrlTemplate:  '{{ route('admin.sales.print-payload', ['sale' => '__ID__']) }}',
             printLogUrl:              '{{ route('admin.print-logs.store') }}',
             reprintLastUrl:           '{{ route('cashier.reprint-last') }}',
             recentsListUrl:           '{{ route('cashier.recents') }}',
             refundLookupUrl:          '{{ route('cashier.refund.lookup') }}',
             refundShowUrlTemplate:    '{{ route('cashier.refund.show',  ['sale' => '__ID__']) }}',
             refundStoreUrlTemplate:   '{{ route('cashier.refund.store', ['sale' => '__ID__']) }}',
             gatewayStartUrl:          '{{ route('cashier.gateways.start') }}',
             gatewayStatusUrl:         '{{ route('cashier.gateways.status') }}',
             posSessionCreateUrl:      '{{ route('cashier.pos-sessions.create') }}',
             upiIntentUrl:             '{{ route('cashier.pos-sessions.upi') }}',
             posSessionStatusUrlTemplate: '{{ route('cashier.pos-sessions.status', ['uuid' => '__UUID__']) }}',
             posSessionCancelUrlTemplate: '{{ route('cashier.pos-sessions.cancel', ['uuid' => '__UUID__']) }}',
             settings:                 {{ Js::from($cashierSettings) }},
             {{-- Company/store receipt settings + translated labels so an
                  OFFLINE sale can compose + print its receipt fully client-
                  side (offline-sync doc §13). Null on paging responses. --}}
             receipt:                  {{ Js::from($receiptConfig ?? null) }},
             {{-- Customer-Facing Display (CFD) — same-machine channel +
                  the second-screen URL. See docs/features/customer-display.md. --}}
             cfdChannel:               {{ Js::from($cfdChannel) }},
             displayUrl:               '{{ route('cashier.display') }}',
             cfdTransport:             {{ Js::from($cfdTransport) }},
             cfdPushUrl:               '{{ route('cashier.display.push') }}',
             storeCreditLabels:        {{ Js::from([
                 'enter_amount'   => __('cashier.store_credit.enter_amount'),
                 'online_required'=> __('cashier.store_credit.online_required'),
                 'retry_online'   => __('cashier.store_credit.retry_online'),
             ]) }},
             whatsappLabels:           {{ Js::from([
                 'queued' => __('whatsapp.flash.queued'),
                 'failed' => __('whatsapp.errors.provider_failed'),
             ]) }},
         })"
         x-init="window.BrainPosLineDiscountV1?.install($el)"
         @keydown.window="window.BrainPosLineDiscountV1?.handle($event, $el)"
         @keydown.alt.c.window.prevent="$dispatch('open-calculator')"
         @keydown.escape.window="overflowOpen = false; customerPickerOpen = false">

        {{-- Customer-Facing Display bridge. This hidden element re-runs
             publishCfd() reactively whenever the cart / totals / customer
             change (x-effect tracks whatever the snapshot reads), pushing a
             fresh frame to the second screen. No-op when no display window
             is open. See docs/features/customer-display.md. --}}
        <div x-effect="publishCfd()" hidden aria-hidden="true"></div>
        {{-- Keep the shortcut hint on the actual latest line only. --}}
        <div x-effect="window.BrainPosLineDiscountV1?.observeCart?.($root, cart.map((line) => [line.id, line.quantity]))" hidden aria-hidden="true"></div>

        {{-- Tool strip: search | scan | overflow. Sits ABOVE the
             two-column layout so it spans the full page width — same
             real-world POS pattern where the search bar covers the
             entire chrome. --}}
        <div class="cashier-toolbar">
            <div class="cashier-search">
                <span class="cashier-search-icon"><x-icon name="search" class="w-5 h-5" /></span>
                <input type="text"
                       data-cashier-search
                       class="cashier-search-input"
                       {{-- Debounced (code-review #26): every keystroke drove
                            the full filter cascade synchronously, stuttering
                            input on large catalogs. Enter syncs the live
                            value first so a scan/fast-type + Enter never
                            acts on a stale query mid-debounce. --}}
                       x-model.debounce.150ms="searchQuery"
                       @keydown.enter.prevent="searchQuery = $event.target.value; onSearchEnter()"
                       @keydown.escape="searchQuery = ''"
                       autocomplete="off"
                       spellcheck="false"
                       placeholder="{{ __('cashier.search.placeholder') }}">
                <button type="button"
                        class="cashier-search-clear"
                        x-show="searchQuery.length > 0" x-cloak
                        @click="searchQuery = ''; focusSearch()"
                        aria-label="{{ __('cashier.search.clear') }}">
                    <x-icon name="x" class="w-4 h-4" />
                </button>
                <span class="cashier-search-shortcut">/</span>
            </div>

            <div class="cashier-scan">
                <span class="cashier-search-icon"><x-icon name="barcode" class="w-5 h-5" /></span>
                <input type="text"
                       data-cashier-scan
                       class="cashier-search-input cashier-scan-input mono"
                       x-model="scanQuery"
                       @keydown.enter.prevent="onScanEnter()"
                       @keydown.escape="scanQuery = ''"
                       autocomplete="off"
                       spellcheck="false"
                       placeholder="{{ __('cashier.scan.placeholder') }}">
                <span class="cashier-search-shortcut">{{ __('cashier.scan.shortcut') }}</span>
            </div>

            {{-- Camera scanner — for tablets / devices without a USB
                 scanner. Hidden when the device has no camera. --}}
            <button type="button"
                    x-show="cameraSupported"
                    class="cashier-seg-btn cashier-camera-btn"
                    @click="openCamera()"
                    :title="@js(__('cashier.scan.camera'))"
                    aria-label="{{ __('cashier.scan.camera') }}">
                <x-icon name="camera" class="w-5 h-5" />
            </button>

            {{-- Live layout switcher — Beam / Lane / Counter. The
                 cashier picks the shape; choice is stored in localStorage
                 so the same terminal stays consistent for the same
                 cashier. Mirrors the segmented control in the
                 design-system/Checkout.html mockup. --}}
            <div class="cashier-seg" role="group" aria-label="{{ __('cashier.layout.aria') }}">
                <button type="button"
                        :class="{ 'is-active': currentLayout === 'beam' }"
                        @click="setLayout('beam')"
                        :aria-pressed="currentLayout === 'beam'"
                        :title="@js(__('cashier.layout.beam'))">
                    <x-icon name="panel-left-open" class="w-4 h-4" />
                    <span class="cashier-seg-label">{{ __('cashier.layout.beam_short') }}</span>
                </button>
                <button type="button"
                        :class="{ 'is-active': currentLayout === 'lane' }"
                        @click="setLayout('lane')"
                        :aria-pressed="currentLayout === 'lane'"
                        :title="@js(__('cashier.layout.lane'))">
                    <x-icon name="panel-left-close" class="w-4 h-4" />
                    <span class="cashier-seg-label">{{ __('cashier.layout.lane_short') }}</span>
                </button>
                <button type="button"
                        :class="{ 'is-active': currentLayout === 'counter' }"
                        @click="setLayout('counter')"
                        :aria-pressed="currentLayout === 'counter'"
                        :title="@js(__('cashier.layout.counter'))">
                    <x-icon name="list" class="w-4 h-4" />
                    <span class="cashier-seg-label">{{ __('cashier.layout.counter_short') }}</span>
                </button>
            </div>

            {{-- Fullscreen toggle — maximises the POS for a distraction-free
                 till. Reflects Esc/F11 exits via the Fullscreen API. --}}
            <button type="button"
                    class="cashier-camera-btn"
                    x-data="fullscreenToggle()"
                    @click="toggle()"
                    :title="isFull ? @js(__('cashier.fullscreen.exit')) : @js(__('cashier.fullscreen.enter'))"
                    :aria-label="isFull ? @js(__('cashier.fullscreen.exit')) : @js(__('cashier.fullscreen.enter'))">
                <template x-if="!isFull"><x-icon name="maximize" class="w-5 h-5" /></template>
                <template x-if="isFull"><x-icon name="minimize" class="w-5 h-5" /></template>
            </button>

            {{-- Bound-terminal chip (Slice B) — read-only indicator of
                 which till this device is on. Selection happens via the
                 shift gate or Admin → Terminals. --}}
            @if (!empty($shiftGate['currentTerminalName']))
            <div class="cashier-terminal-chip" title="{{ __('shifts.gate.terminal_label') }}">
                <x-icon name="pos" class="w-4 h-4" />
                <span>{{ $shiftGate['currentTerminalName'] }}</span>
            </div>
            @endif

            {{-- Connectivity indicator (Slice 1) — small dot + popover.
                 Green/yellow/red reflects the connectivity state machine;
                 the popover surfaces last_synced + a "refresh now" CTA. --}}
            <div class="cashier-conn" @click.outside="connOpen = false" x-data="{ connOpen: false }">
                <button type="button"
                        class="cashier-conn-btn"
                        :class="{
                            'is-online':   connectivity.status === 'online',
                            'is-degraded': connectivity.status === 'degraded',
                            'is-offline':  connectivity.status === 'offline',
                            'is-unknown':  connectivity.status === 'unknown',
                        }"
                        @click="connOpen = !connOpen"
                        :title="@js(__('cashier.conn.title')) + ': ' + connectivity.status">
                    <span class="cashier-conn-dot"
                          :class="{ 'is-spinning': refreshing }"></span>
                    <span class="cashier-conn-label" x-text="connectivity.status === 'unknown' ? '—' : connectivity.status"></span>
                    <span class="cashier-conn-queue-badge"
                          x-show="queueDepth > 0" x-cloak
                          x-text="queueDepth"></span>
                </button>
                <div class="cashier-conn-popover"
                     x-show="connOpen" x-cloak
                     x-transition.opacity.duration.120ms>
                    <div class="cashier-conn-row">
                        <span class="cashier-conn-row-label">{{ __('cashier.conn.status') }}</span>
                        <span class="cashier-conn-row-value" x-text="connectivity.status"></span>
                    </div>
                    <div class="cashier-conn-row">
                        <span class="cashier-conn-row-label">{{ __('cashier.conn.last_synced') }}</span>
                        <span class="cashier-conn-row-value" x-text="lastSyncedLabel"></span>
                    </div>
                    <div class="cashier-conn-row">
                        <span class="cashier-conn-row-label">{{ __('cashier.conn.queue') }}</span>
                        <span class="cashier-conn-row-value tnum"
                              :class="queueDepth > 0 ? 'cashier-conn-queue-pending' : ''"
                              x-text="queueDepth === 0 ? @js(__('cashier.conn.queue_empty')) : queueDepth + ' ' + @js(__('cashier.conn.queue_pending'))"></span>
                    </div>
                    <button type="button"
                            class="cashier-conn-refresh"
                            :disabled="refreshing"
                            @click="refreshNow(); connOpen = false">
                        <x-icon name="refresh" class="w-4 h-4" />
                        <span x-text="refreshing ? @js(__('cashier.conn.refreshing')) : @js(__('cashier.conn.refresh'))"></span>
                    </button>

                    {{-- Slice 3: Install prompt — only renders when the
                         browser has fired `beforeinstallprompt`. --}}
                    <button type="button"
                            class="cashier-conn-refresh cashier-conn-install"
                            x-show="pwa.installable" x-cloak
                            @click="installNow(); connOpen = false">
                        <x-icon name="download" class="w-4 h-4" />
                        <span>{{ __('cashier.conn.install') }}</span>
                    </button>

                    {{-- Slice 3: Update prompt — only renders when a new
                         service worker is waiting. --}}
                    <button type="button"
                            class="cashier-conn-refresh cashier-conn-update"
                            x-show="pwa.updateAvailable" x-cloak
                            @click="updateNow(); connOpen = false">
                        <x-icon name="refresh" class="w-4 h-4" />
                        <span>{{ __('cashier.conn.update') }}</span>
                    </button>

                    {{-- Per-entry queue list. The badge alone says "3 sales
                         owe the server" without saying WHICH, or why one
                         isn't moving — an entry the server keeps rejecting
                         used to retry silently forever. Each row carries its
                         own error + Retry / Discard. --}}
                    <div class="cashier-queue" x-show="queueItems.length > 0" x-cloak>
                        <div class="cashier-queue-head">
                            <span>{{ __('cashier.queue.title') }}</span>
                            <span class="cashier-queue-stuck" x-show="stuckQueueCount > 0" x-cloak
                                  x-text="stuckQueueCount + ' ' + {{ \Illuminate\Support\Js::from(__('cashier.queue.stuck_suffix')) }}"></span>
                        </div>

                        <template x-for="entry in queueItems" :key="entry.id">
                            <div class="cashier-queue-row" :class="'is-' + entry.status">
                                <div class="cashier-queue-main">
                                    <span class="cashier-queue-amount tnum"
                                          x-text="entry.total !== null ? $formatMoney(entry.total) : '—'"></span>
                                    <span class="cashier-queue-meta"
                                          x-text="(entry.items ?? 0) + ' ' + {{ \Illuminate\Support\Js::from(__('cashier.queue.items')) }}"></span>
                                    <span class="cashier-queue-status" x-text="entry.status"></span>
                                </div>
                                <div class="cashier-queue-error" x-show="entry.last_error" x-cloak
                                     x-text="entry.last_error"></div>
                                <div class="cashier-queue-actions" x-show="entry.status !== 'syncing'" x-cloak>
                                    <button type="button" class="cashier-queue-btn"
                                            @click="retryQueueItem(entry.id, {{ \Illuminate\Support\Js::from(__('cashier.queue.retrying')) }})">
                                        {{ __('cashier.queue.retry') }}
                                    </button>
                                    <button type="button" class="cashier-queue-btn is-danger"
                                            @click="$store.confirm.show({
                                                title: {{ \Illuminate\Support\Js::from(__('cashier.queue.confirm_discard.title')) }},
                                                message: {{ \Illuminate\Support\Js::from(__('cashier.queue.confirm_discard.message')) }},
                                                intent: 'danger',
                                                confirmLabel: {{ \Illuminate\Support\Js::from(__('cashier.queue.discard')) }},
                                                onConfirm: () => discardQueueItem(entry.id, {{ \Illuminate\Support\Js::from(__('cashier.queue.discarded')) }}),
                                            })">
                                        {{ __('cashier.queue.discard') }}
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </div>

<script>
(function () {
    'use strict';
    const API = 'http://127.0.0.1:18181';
    const LS_CODE = 'brainpos_pair_code';
    const LS_ON   = 'brainpos_enabled';
    const get = (k) => { try { return localStorage.getItem(k); } catch (_) { return null; } };
    const set = (k, v) => { try { localStorage.setItem(k, v); } catch (_) {} };

    // ── On-screen toast (failures must be visible, not silent) ──
    function toast(msg, ok) {
        let t = document.getElementById('brainpos-toast');
        if (!t) {
            t = document.createElement('div');
            t.id = 'brainpos-toast';
            Object.assign(t.style, {
                position: 'fixed', left: '50%', bottom: '26px', transform: 'translateX(-50%)',
                zIndex: 2147483647, maxWidth: '80vw', padding: '11px 18px', borderRadius: '10px',
                background: ok ? '#16a34a' : '#b91c1c', color: '#fff', fontSize: '13.5px',
                fontWeight: 600, boxShadow: '0 8px 24px rgba(0,0,0,.28)',
                opacity: '0', transition: 'opacity .2s', pointerEvents: 'none', textAlign: 'center',
            });
            document.body.appendChild(t);
        }
        t.textContent = msg;
        t.style.background = ok ? '#16a34a' : '#b91c1c';
        requestAnimationFrame(() => { t.style.opacity = '1'; });
        clearTimeout(t._h);
        t._h = setTimeout(() => { t.style.opacity = '0'; }, ok ? 2200 : 9000);
    }

    // ── Floating control button ───────────────────────────────
    const btn = document.createElement('button');
    btn.type = 'button';
    Object.assign(btn.style, {
        position: 'fixed', left: '14px', bottom: '14px', zIndex: 2147483647,
        padding: '8px 12px', borderRadius: '9px', border: '0',
        background: get(LS_ON) ? '#16a34a' : '#334155', color: '#fff',
        fontSize: '12.5px', fontWeight: '600', cursor: 'pointer',
        boxShadow: '0 4px 14px rgba(0,0,0,.25)',
    });
    const paint = () => {
        btn.textContent = get(LS_ON) ? '🧾 BrainPos ON' : '🧾 BrainPos: Pair';
        btn.style.background = get(LS_ON) ? '#16a34a' : '#334155';
    };
    paint();
    btn.addEventListener('click', async () => {
        if (get(LS_ON)) {
            if (confirm('BrainPos local printing අක්‍රිය කරන්නද?')) {
                localStorage.removeItem(LS_ON); localStorage.removeItem(LS_CODE); paint();
            }
            return;
        }
        const code = (prompt('BrainPos Print Server pairing code (control panel එකේ ඇති 6 illakkama):') || '').trim();
        if (!/^\d{6}$/.test(code)) { alert('වලංගු 6-digit code එකක් ඇතුළත් කරන්න.'); return; }
        try {
            const r = await fetch(API + '/api/health');
            if (!r.ok) throw new Error('health');
            set(LS_CODE, code); set(LS_ON, '1'); paint();
            alert('සාර්ථකයි! දැන් sale අවසන් වූ විගස මෙම PC එකේ printer එකට යවනවා.');
        } catch (_) {
            alert('BrainPos Print Server එක සොයාගත නොහැක (127.0.0.1:18181). එය run වේද?');
        }
    });
    function mountButton() { if (document.body && !btn.isConnected) document.body.appendChild(btn); }
    if (document.readyState === 'loading') {
        window.addEventListener('DOMContentLoaded', mountButton);
    } else { mountButton(); }

    // ── Locate the live Alpine cashier component + payload URL ─
    function findCashierRoot() {
        // Root element declares x-data="cashierPage({...})" (line ~17 of the blade).
        const direct = document.querySelector('[x-data^="cashierPage"]');
        if (direct) return direct;
        // Fallback: any Alpine component that owns a successSale state.
        const els = document.querySelectorAll('[x-data]');
        for (const el of els) {
            try {
                const d = (window.Alpine && window.Alpine.$data(el)) || (el._x_dataStack && el._x_dataStack[0]);
                if (d && 'successSale' in d) return el;
            } catch (_) {}
        }
        return null;
    }
    function alpineData(el) {
        if (!el) return null;
        try {
            if (window.Alpine && window.Alpine.$data) return window.Alpine.$data(el);
            return (el._x_dataStack && el._x_dataStack[0]) || null;
        } catch (_) { return null; }
    }
    // The blade renders printPayloadUrlTemplate INSIDE the x-data attribute,
    // e.g.  printPayloadUrlTemplate: 'https://host/admin/sales/__ID__/print-payload'
    function extractTemplate(root) {
        const raw = root && root.getAttribute ? root.getAttribute('x-data') || '' : '';
        const m = raw.match(/printPayloadUrlTemplate:\s*'([^']+)'/);
        return m ? m[1] : '';
    }

    // ── Send one completed sale to the local print server ─────
    let lastSentId = 0;
    let sending = false;
    async function sendSale(saleId) {
        if (sending) return;
        sending = true;
        btn.textContent = '🧾 Printing…';
        try {
            const root = findCashierRoot();
            const tpl = extractTemplate(root);
            if (!tpl) throw new Error('printPayloadUrlTemplate not found on page');

            const res = await fetch(tpl.replace('__ID__', encodeURIComponent(saleId)), {
                method: 'GET',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!res.ok) throw new Error('payload fetch failed (' + res.status + ')');
            const payload = await res.json();
            if (!payload.escpos_bytes) throw new Error('print-payload has no escpos_bytes');

            const pr = await fetch(API + '/print', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Pairing-Code': get(LS_CODE) || '' },
                body: JSON.stringify({ escpos_bytes: payload.escpos_bytes }),
            });
            if (!pr.ok) {
                // Surface the engine's real reason (printer not set, OpenPrinter
                // Win32 code, spooler error…) instead of a bare status number.
                let detail = '';
                try { const j = await pr.json(); if (j && j.error) detail = String(j.error); } catch (_) {}
                if (pr.status === 401) throw new Error('pairing code වෙනස් වී ඇත — නැවත Pair කරන්න. ' + detail);
                throw new Error(detail || ('local server error (' + pr.status + ')'));
            }
            console.info('[BrainPos] receipt sent to local printer, sale #' + saleId);
            toast('BrainPos: receipt එක printer වෙත යවන ලදී ✓', true);
        } catch (e) {
            console.warn('[BrainPos] local print failed — use the Print (P) button:', e);
            toast('BrainPos print failed: ' + (e.message || e) + ' — P ඔබා manual print කරන්න', false);
        } finally {
            sending = false;
            paint(); // restores "BrainPos ON / Pair" label and color
        }
    }

    // ── Watch Alpine state (300ms poll = sub-second reaction) ─
    function tick() {
        if (!get(LS_ON)) return;
        const root = findCashierRoot();
        const data = alpineData(root);
        if (!data) return;
        // successOpen is the ONLINE + offline sale success flag; refund uses
        // refundSuccessOpen and is therefore ignored automatically.
        if (data.successOpen === true && data.successSale && data.successSale.id) {
            const id = data.successSale.id;
            if (id !== lastSentId) {
                lastSentId = id; // mark first so a re-render can never duplicate
                if (data.successSale.offline) {
                    toast('Offline sale: server payload නැත — P ඔබා receipt එක මුද්‍රණය කරන්න', false);
                    return;
                }
                sendSale(id);
            }
        }
    }
    setInterval(tick, 300);
    window.addEventListener('load', () => setTimeout(tick, 500));
})();
</script>




            <div class="cashier-overflow" @click.outside="overflowOpen = false">
                <button type="button"
                        class="cashier-icon-btn me-2"
                        @click="$dispatch('open-calculator')"
                        aria-label="{{ __('Calculator') }}"
                        title="{{ __('Calculator') }} (Alt+C)">
                    <x-icon name="calculator" class="w-[18px] h-[18px]" />
                </button>

                <button type="button"
                        class="cashier-icon-btn"
                        :class="{ 'is-active': overflowOpen }"
                        @click="toggleOverflow()"
                        aria-label="{{ __('cashier.overflow.open') }}"
                        title="{{ __('cashier.overflow.open') }}">
                    <x-icon name="dots" class="w-[18px] h-[18px]" />
                </button>
                <div class="cashier-overflow-menu"
                     x-show="overflowOpen" x-cloak
                     x-transition.opacity.duration.120ms>
                    <button type="button"
                            class="cashier-overflow-item"
                            :disabled="cart.length === 0"
                            @click="clearCart(); closeOverflow();">
                        <x-icon name="trash" class="w-4 h-4" />
                        <span>{{ __('cashier.overflow.clear_cart') }}</span>
                    </button>
                    <div class="cashier-overflow-sep" role="separator"></div>
                    <a href="{{ route('cashier.reprint-last') }}"
                       target="_blank"
                       class="cashier-overflow-item"
                       @click="closeOverflow()">
                        <x-icon name="receipt" class="w-4 h-4" />
                        <span>{{ __('cashier.overflow.reprint_last') }}</span>
                    </a>
                    {{-- Open the Customer-Facing Display on the second
                         screen. Only shown when this terminal has the
                         display switched on. See customer-display.md. --}}
                    @if ($cfdEnabled)
                    <button type="button"
                            class="cashier-overflow-item"
                            @click="openCustomerDisplay(); closeOverflow();">
                        <x-icon name="pos" class="w-4 h-4" />
                        <span>{{ __('cashier.overflow.customer_display') }}</span>
                    </button>
                    @endif
                    {{-- Close shift (Slice B) — shortcut to the close form
                         when this cashier has an open shift. Cash count +
                         Z-report live on the admin close screen for now. --}}
                    @if (!empty($activeShiftId))
                    <a href="{{ route('admin.shifts.x-report', $activeShiftId) }}"
                       target="_blank"
                       class="cashier-overflow-item"
                       @click="closeOverflow()">
                        <x-icon name="receipt" class="w-4 h-4" />
                        <span>{{ __('shifts.actions.view_x_report') }}</span>
                    </a>
                    <a href="{{ route('admin.shifts.close.form', $activeShiftId) }}"
                       class="cashier-overflow-item"
                       @click="closeOverflow()">
                        <x-icon name="lock" class="w-4 h-4" />
                        <span>{{ __('shifts.actions.close_shift') }}</span>
                    </a>
                    @endif
                    {{-- Cash in / out without leaving the till. Needs an open
                         shift — a drawer movement has to belong to one. --}}
                    @if (!empty($cashDrawer['recordUrl']) && ($cashDrawer['canPayIn'] || $cashDrawer['canPayOut']))
                    <button type="button"
                            class="cashier-overflow-item"
                            @click="$dispatch('open-cash-drawer'); closeOverflow();">
                        <x-icon name="cash" class="w-4 h-4" />
                        <span>{{ __('cash_drawer.till.overflow_open') }}</span>
                    </button>
                    @endif
                    @if (auth()->user()?->hasPermission('sales.refund'))
                    <button type="button"
                            class="cashier-overflow-item"
                            @click="openRefundLookup(); closeOverflow();">
                        <x-icon name="back" class="w-4 h-4" />
                        <span>{{ __('cashier.overflow.refund') }}</span>
                    </button>
                    @endif
                    <button type="button"
                            class="cashier-overflow-item"
                            @click="openHeldDrawer(); closeOverflow();">
                        <x-icon name="archive" class="w-4 h-4" />
                        <span>{{ __('cashier.held.overflow_open') }}</span>
                    </button>
                    <button type="button" class="cashier-overflow-item"
                            @click="openRecentsDrawer(); closeOverflow();">
                        <x-icon name="clock" class="w-4 h-4" />
                        <span>{{ __('cashier.overflow.recents') }}</span>
                    </button>
                    <button type="button" class="cashier-overflow-item"
                            @click="openShortcutsHelp(); closeOverflow();">
                        <x-icon name="key" class="w-4 h-4" />
                        <span>{{ __('cashier.overflow.shortcut_help') }}</span>
                    </button>
                </div>
            </div>
        </div>

        {{-- Category chips — also full-width, ABOVE the split. The
             Counter layout uses a vertical sidebar inside the split
             instead; this row is hidden then via CSS on the page. --}}
        <div class="cashier-cats">
            <button type="button"
                    class="cashier-cat"
                    :class="{ 'is-active': selectedCategory === 'all' }"
                    @click="pickCategory('all')">
                {{ __('cashier.categories.all') }}
                <span class="cashier-cat-count" x-text="products.length"></span>
            </button>
            <template x-for="cat in categories" :key="cat.id">
                <button type="button"
                        class="cashier-cat"
                        :class="{ 'is-active': selectedCategory === cat.id }"
                        :style="cat.color ? `--cat-color: ${cat.color}` : ''"
                        @click="pickCategory(cat.id)">
                    <span class="cashier-cat-dot" x-show="cat.color"></span>
                    <span x-text="cat.name"></span>
                    <span class="cashier-cat-count" x-text="products.filter(p => String(p.category_id) === cat.id).length"></span>
                </button>
            </template>
        </div>

        {{-- Two/three-column split:
             - Beam:    [catalog]  [cart]
             - Lane:    [cart]     [catalog]   (reordered via CSS `order:`)
             - Counter: [sidebar]  [list]      [cart]    --}}
        <div class="cashier-layout">
            {{-- ── Counter sidebar (vertical category nav) ─────────
                 Hidden via CSS in Lane/Beam; visible only in Counter.
                 Mirrors the design-system mockup's Layout C left rail. --}}
            <aside class="cashier-side">
                <div class="cashier-side-head">{{ __('cashier.listrow.category_label') }}</div>
                <nav class="cashier-side-list">
                    <button type="button"
                            class="cashier-side-item"
                            :class="{ 'is-active': selectedCategory === 'all' }"
                            @click="pickCategory('all')">
                        <span x-text="@js(__('cashier.categories.all'))"></span>
                        <span class="cashier-side-count tnum" x-text="products.length"></span>
                    </button>
                    <template x-for="cat in categories" :key="cat.id">
                        <button type="button"
                                class="cashier-side-item"
                                :class="{ 'is-active': selectedCategory === cat.id }"
                                @click="pickCategory(cat.id)">
                            <span class="cashier-side-dot" x-show="cat.color" :style="cat.color ? `background:${cat.color}` : ''"></span>
                            <span class="cashier-side-name" x-text="cat.name"></span>
                            <span class="cashier-side-count tnum" x-text="products.filter(p => String(p.category_id) === cat.id).length"></span>
                        </button>
                    </template>
                </nav>
            </aside>

            {{-- ── Catalog: tile grid + dense list (mode-swapped) ─── --}}
            <section class="cashier-catalog" :class="{ 'mobile-tab-hidden': mobileTab !== 'catalog' }">
                {{-- Quick picks — most-sold products as tappable chips. Toggled
                     by Settings → Cashier "Show Quick picks row". Each chip
                     reuses the normal addToCart() path. --}}
                <div class="cashier-quickpicks" x-show="quickPicks.length" x-cloak>
                    <span class="cashier-quickpicks-label">{{ __('Quick picks') }}</span>
                    <div class="cashier-quickpicks-row">
                        <template x-for="p in quickPicks" :key="'qp-' + p.id">
                            <button type="button"
                                    class="cashier-quickpick"
                                    :class="{ 'is-out': p._out || p._unlisted }"
                                    :disabled="(p._out || p._unlisted) && !p._oversell"
                                    @click="addToCart(p)">
                                <span class="cashier-quickpick-name" x-text="p.name"></span>
                                <span class="cashier-quickpick-price tnum" x-text="money(p.selling_price)"></span>
                            </button>
                        </template>
                    </div>
                </div>

                {{-- Lane/Beam view: tile grid. Gated with x-if (code-review
                     #24): CSS alone hid the inactive layout but Alpine kept
                     BOTH subtrees built and reactive — double DOM and double
                     filteredProducts consumers on the hottest screen. --}}
                <template x-if="currentLayout !== 'counter'">
                <div class="cashier-grid">
                    <template x-for="p in visibleProducts" :key="p.id">
                        {{-- Tile click always adds to cart — even "out of
                             stock" tiles are clickable. The server-side
                             CompleteSale action enforces the negative-stock
                             policy and surfaces a clear toast if the sale
                             actually fails. The badge is informational. --}}
                        <button type="button"
                                class="cashier-tile"
                                :class="{ 'is-out': p._out, 'is-unavailable': p._unlisted }"
                                :disabled="(p._out || p._unlisted) && !p._oversell"
                                :title="p._unlisted ? @js(__('cashier.stock.not_listed'))
                                        : p._out ? @js(__('cashier.stock.not_available'))
                                        : ''"
                                @click="addToCart(p)">
                            <span class="cashier-tile-art">
                                <template x-if="p.image_url">
                                    <img :src="p.image_url" alt="" loading="lazy">
                                </template>
                                <template x-if="!p.image_url">
                                    <span class="cashier-tile-mark" x-text="(p.name || '?').slice(0,1).toUpperCase()"></span>
                                </template>
                                {{-- Variant count chip — mirrors mockup
                                     "opts" pattern at Checkout.html L384.
                                     More useful than a generic "Sizes"
                                     label because the cashier knows
                                     up-front how many to scan through. --}}
                                <template x-if="p.has_variants">
                                    <span class="cashier-tile-variants">
                                        <span x-text="p.variant_count"></span>
                                        <span>{{ __('cashier.tile.options_suffix') }}</span>
                                    </span>
                                </template>
                                {{-- KIT badge — shown in place of (or
                                     alongside) the variants chip for
                                     `type = 'kit'` products. The
                                     components are listed below the
                                     name so the cashier knows what's
                                     in the bundle at a glance. --}}
                                <template x-if="p.is_kit">
                                    <span class="cashier-tile-kit">{{ __('cashier.tile.kit') }}</span>
                                </template>
                                <template x-if="p._tone">
                                    <span class="cashier-tile-stock"
                                          :class="`is-${p._tone}`"
                                          x-text="p._tone === 'out' ? @js(__('cashier.stock.out')) : (@js(__('cashier.stock.low_label')) + ' ' + _fmtQty(p.on_hand))"></span>
                                </template>
                            </span>
                            <span class="cashier-tile-name" x-text="p.name"></span>
                            {{-- Stock detail line under the name — matches
                                 the reference's "X unit in stock" sub-line.
                                 Hidden when track_stock=false or when on_hand
                                 is null (no row yet). --}}
                            <template x-if="p._stockLabel">
                                <span class="cashier-tile-stockdetail" x-text="p._stockLabel"></span>
                            </template>
                            {{-- Shelf location. "Where is the ibuprofen?" is
                                 the question a pharmacy counter answers all
                                 day; the answer belongs on the tile, not in
                                 someone's memory. Absent on products with no
                                 location, and on terminals whose cached
                                 catalog predates this field. --}}
                            {{-- Tap-through, not just a label: a pharmacy SKU
                                 can be on the rack, in the fridge AND in the
                                 locked cabinet, and the tile only has room
                                 for the pick face. @click.stop so reading the
                                 location never rings the item up. --}}
                            <template x-if="p.location">
                                <span class="cashier-tile-location"
                                      role="button"
                                      tabindex="0"
                                      :title="@js(__('products.locations.details.open'))"
                                      @click.stop="openLocations(p)"
                                      @keydown.enter.stop.prevent="openLocations(p)">
                                    <x-icon name="box" class="w-3 h-3" />
                                    <span x-text="p.location"></span>
                                    <template x-if="(p.locations?.length ?? 0) > 1">
                                        <span class="cashier-tile-location-more"
                                              x-text="'+' + (p.locations.length - 1)"></span>
                                    </template>
                                </span>
                            </template>
                            {{-- Kit components — one-line summary
                                 ("Includes: 2× Cola, 1× Chips") with
                                 ellipsis. Full breakdown lives on the
                                 cart line once the kit is added. --}}
                            <template x-if="p.is_kit && p.kit_items?.length">
                                <span class="cashier-tile-kit-list"
                                      :title="p._kitSummary"
                                      x-text="p._kitSummary"></span>
                            </template>
                            <span class="cashier-tile-price-row">
                                {{-- "from" prefix only when the price is
                                     genuinely a range (variant min < max).
                                     Otherwise the helper returns a single
                                     number and we omit the prefix. --}}
                                <template x-if="settings.show_from_prefix && p.has_variants && p.price_min !== p.price_max">
                                    <span class="cashier-tile-from">{{ __('cashier.tile.from_prefix') }}</span>
                                </template>
                                <span class="cashier-tile-price num tnum" x-text="p._priceLabel"></span>
                                {{-- MRP strike-through — only shown when
                                     it's strictly higher than the price
                                     (or, for variants, the min price). --}}
                                <template x-if="p._mrpLabel">
                                    <span class="cashier-tile-mrp num tnum" x-text="p._mrpLabel"></span>
                                </template>
                            </span>
                        </button>
                    </template>

                    {{-- Empty state when filters return nothing. --}}
                    <div class="cashier-grid-empty" x-show="visibleProducts.length === 0" x-cloak>
                        <x-icon name="search" class="w-10 h-10 fg-tertiary" />
                        <div class="cashier-grid-empty-title">{{ __('cashier.grid.empty_title') }}</div>
                        <div class="cashier-grid-empty-sub">{{ __('cashier.grid.empty_sub') }}</div>
                    </div>

                    {{-- Load more — reveals the next chunk of filtered
                         products. Spans the full grid row so it sits at
                         the bottom of the grid as a wide CTA. --}}
                    <div class="cashier-grid-loadmore" x-show="hasMoreProducts" x-cloak>
                        {{-- Infinite-scroll sentinel: only has layout while
                             "hasMoreProducts" is true, so it intersects (and
                             auto-loads the next chunk) exactly when there's
                             more to show. --}}
                        <span class="js-grid-sentinel" aria-hidden="true"></span>
                        <button type="button"
                                class="pos-btn pos-btn-ghost"
                                @click="loadMoreProducts()">
                            <x-icon name="plus" class="w-4 h-4" />
                            {{ __('cashier.grid.load_more') }}
                            <span class="cashier-grid-loadmore-count" x-text="'(' + hiddenCount + ')'"></span>
                        </button>
                    </div>
                </div>
                </template>

                {{-- Counter view: dense list rows. Matches the
                     `design-system/Checkout.html` Layout C "list-row"
                     pattern — thumb | PLU/SKU | name+meta | price | add.
                     x-if'd like the grid above (code-review #24); the CSS
                     display rules remain as belt-and-braces. --}}
                <template x-if="currentLayout === 'counter'">
                <div class="cashier-listrows">
                    {{-- Sub-header — just the category breadcrumb +
                         count. The mockup also showed "Sort: Name /
                         Show: All" stubs, but they don't do anything
                         in our build yet, so we omit them rather than
                         confuse the cashier with non-functional UI. --}}
                    <div class="cashier-listrows-sub">
                        <div class="cashier-listrows-sub-left">
                            <span class="cashier-listrows-sub-cat"
                                  x-text="currentCategoryName ?? @js(__('cashier.categories.all'))"></span>
                            <span class="cashier-listrows-sub-sep">·</span>
                            <span class="tnum" x-text="filteredProducts.length"></span>
                            <span class="cashier-listrows-sub-meta">{{ __('cashier.listrow.items_suffix') }}</span>
                        </div>
                    </div>

                    <div class="cashier-listrows-head">
                        <span class="cashier-listrow-thumb"></span>
                        <span class="cashier-listrow-sku">{{ __('cashier.listrow.plu_header') }}</span>
                        <span class="cashier-listrow-name">{{ __('cashier.listrow.item_header') }}</span>
                        <span class="cashier-listrow-price">{{ __('cashier.listrow.price_header') }}</span>
                        <span class="cashier-listrow-add"></span>
                    </div>

                    <template x-for="p in visibleProducts" :key="'row-' + p.id">
                        <button type="button"
                                class="cashier-listrow"
                                :class="{ 'is-out': p._out, 'is-unavailable': p._unlisted }"
                                :disabled="(p._out || p._unlisted) && !p._oversell"
                                :title="p._unlisted ? @js(__('cashier.stock.not_listed'))
                                        : p._out ? @js(__('cashier.stock.not_available'))
                                        : ''"
                                @click="addToCart(p)">
                            <span class="cashier-listrow-thumb">
                                <template x-if="p.image_url">
                                    <img :src="p.image_url" alt="" loading="lazy">
                                </template>
                                <template x-if="!p.image_url">
                                    <span class="cashier-listrow-mark" x-text="(p.name || '?').slice(0,1).toUpperCase()"></span>
                                </template>
                            </span>
                            <span class="cashier-listrow-sku mono" x-text="p.sku || '—'"></span>
                            <span class="cashier-listrow-name">
                                <span class="cashier-listrow-title">
                                    <span x-text="p.name"></span>
                                    <template x-if="p.has_variants">
                                        <span class="cashier-listrow-tag">
                                            <span x-text="p.variant_count"></span>
                                            <span>{{ __('cashier.tile.options_suffix') }}</span>
                                        </span>
                                    </template>
                                    <template x-if="p.is_kit">
                                        <span class="cashier-listrow-tag cashier-listrow-tag-kit">{{ __('cashier.tile.kit') }}</span>
                                    </template>
                                    <template x-if="p._tone">
                                        <span class="cashier-listrow-stock"
                                              :class="`is-${p._tone}`"
                                              x-text="p._tone === 'out' ? @js(__('cashier.stock.out')) : (@js(__('cashier.stock.low_label')) + ' ' + _fmtQty(p.on_hand))"></span>
                                    </template>
                                </span>
                                <span class="cashier-listrow-meta"
                                      x-text="p.is_kit ? p._kitSummary : ((p.unit ? p.unit : 'each') + (p._stockLabel ? ' · ' + p._stockLabel : ''))"></span>
                                {{-- Shelf location, same as the grid tile. --}}
                                <template x-if="p.location">
                                    <span class="cashier-tile-location">
                                        <x-icon name="box" class="w-3 h-3" />
                                        <span x-text="p.location"></span>
                                    </span>
                                </template>
                            </span>
                            <span class="cashier-listrow-price">
                                <span class="cashier-listrow-price-v num tnum" x-text="p._priceLabel"></span>
                                <template x-if="p._mrpLabel">
                                    <span class="cashier-listrow-price-mrp num tnum" x-text="p._mrpLabel"></span>
                                </template>
                            </span>
                            <span class="cashier-listrow-add" :aria-label="@js(__('cashier.listrow.add_aria', ['name' => '__NAME__'])).replace('__NAME__', p.name)">
                                <x-icon name="plus" class="w-4 h-4" />
                            </span>
                        </button>
                    </template>

                    {{-- Same Load-more in list view. --}}
                    <div class="cashier-grid-loadmore" x-show="hasMoreProducts" x-cloak>
                        {{-- Infinite-scroll sentinel: only has layout while
                             "hasMoreProducts" is true, so it intersects (and
                             auto-loads the next chunk) exactly when there's
                             more to show. --}}
                        <span class="js-grid-sentinel" aria-hidden="true"></span>
                        <button type="button"
                                class="pos-btn pos-btn-ghost"
                                @click="loadMoreProducts()">
                            <x-icon name="plus" class="w-4 h-4" />
                            {{ __('cashier.grid.load_more') }}
                            <span class="cashier-grid-loadmore-count" x-text="'(' + hiddenCount + ')'"></span>
                        </button>
                    </div>
                </div>
                </template>
            </section>

            {{-- ── RIGHT: cart ───────────────────────────────────────── --}}
            <aside class="cashier-cart" :class="{ 'mobile-tab-hidden': mobileTab !== 'cart' }">
                {{-- Order header — mirrors the canonical mockup's cart top
                     row at design-system/Checkout.html L191–199. Eyebrow
                     above a draft order id; "New" clears the cart so the
                     cashier can start a fresh order without leaving the
                     screen. --}}
                {{-- Order header — eyebrow only, no cosmetic UUID
                     number. The real number (SALE-MAIN-202606-XXXX) is
                     assigned server-side at checkout / hold; showing a
                     made-up one here was confusing cashiers. The receipt
                     and success overlay show the real number once it's
                     issued. --}}
                <div class="cashier-cart-order">
                    <div class="cashier-cart-order-meta">
                        <span class="cashier-cart-order-eyebrow">{{ __('cashier.cart.order_eyebrow') }}</span>
                        <span class="cashier-cart-order-draft">{{ __('cashier.cart.draft') }}</span>
                    </div>
                    <button type="button"
                            class="pos-btn pos-btn-sm pos-btn-ghost cashier-cart-new"
                            :disabled="cart.length === 0 && !customer && !discount.type"
                            @click="onClearClick()">
                        <x-icon name="trash" class="w-3.5 h-3.5" />
                        {{ __('cashier.cart.clear') }}
                    </button>
                </div>

                {{-- Customer card — bigger 2-line pill matching the
                     mockup's "Add customer / Earn loyalty…" block at
                     Checkout.html L203-215. Whole card is a button;
                     the small ✕ on the right resets to walk-in once a
                     customer is assigned. --}}
                <div class="cashier-cart-customer">
                    <button type="button"
                            class="cashier-customer-card"
                            :class="{ 'is-assigned': customer }"
                            @click="openCustomerPicker()"
                            :aria-label="customer ? @js(__('cashier.customer.change')) : @js(__('cashier.customer.add'))">
                        <span class="cashier-customer-avatar">
                            <x-icon name="user" class="w-4 h-4" />
                        </span>
                        <span class="cashier-customer-text">
                            <span class="cashier-customer-name" x-text="customer ? customer.name : @js(__('cashier.customer.add'))"></span>
                            <span class="cashier-customer-sub" x-text="customer ? ($formatPhone(customer.phone) || @js(__('cashier.customer.attached'))) : @js(__('cashier.customer.sub_default'))"></span>
                        </span>
                        <span class="cashier-kbd cashier-customer-kbd">F2</span>
                    </button>
                    <button type="button"
                            class="cashier-customer-reset"
                            x-show="customer" x-cloak
                            @click.stop="clearCustomer()"
                            :aria-label="@js(__('cashier.customer.reset'))"
                            :title="@js(__('cashier.customer.reset'))">
                        <x-icon name="x" class="w-3.5 h-3.5" />
                    </button>
                </div>

                <div class="cashier-cart-lines">
                    <template x-for="line in cart" :key="line.id">
                        {{-- Cart line — mirrors mockup Checkout.html
                             L229-273. Thumb + name+sku on top, "$X each"
                             below; right column stacks line total, qty
                             stepper, and the note/trash row. --}}
                        {{-- `data-cart-line` is the hook `_scrollLineIntoView()`
                             uses to reveal a just-added line. --}}
                        <div class="cashier-line" :data-cart-line="line.id"
                             :class="{ 'is-over-stock': isLineOverStock(line) }">
                            <span class="cashier-line-thumb">
                                <template x-if="line.image_url">
                                    <img :src="line.image_url" alt="" loading="lazy">
                                </template>
                                <template x-if="!line.image_url">
                                    <span class="cashier-line-mark" x-text="(line.name || '?').slice(0,1).toUpperCase()"></span>
                                </template>
                            </span>
                            <div class="cashier-line-meta">
                                <div class="cashier-line-head">
                                    <span class="cashier-line-name" x-text="line.name"></span>
                                    <span class="cashier-line-sku mono" x-text="line.sku"></span>
                                </div>
                                <template x-if="line.variant_label">
                                    <div class="cashier-line-variant" x-text="line.variant_label"></div>
                                </template>
                                {{-- Active-store pick face, matching the product
                                     card. It remains clickable so products kept
                                     in several places open the existing full
                                     shelf-location panel without changing qty. --}}
                                <template x-if="line.location">
                                    <span class="cashier-tile-location cashier-line-location"
                                          role="button"
                                          tabindex="0"
                                          :title="@js(__('products.locations.details.open'))"
                                          @click.stop="openLocations(line)"
                                          @keydown.enter.stop.prevent="openLocations(line)">
                                        <x-icon name="box" class="w-3 h-3" />
                                        <span x-text="line.location"></span>
                                        <template x-if="(line.locations?.length ?? 0) > 1">
                                            <span class="cashier-tile-location-more"
                                                  x-text="'+' + (line.locations.length - 1)"></span>
                                        </template>
                                    </span>
                                </template>
                                {{-- Batch label — visible only on batch-tracked
                                     lines so the cashier (and the customer
                                     peeking at the screen) sees which batch
                                     is leaving stock. Expiry is shown when
                                     known so an expiring-soon batch is
                                     obviously the right one to push. --}}
                                <template x-if="line.batch_id">
                                    <div class="cashier-line-batch mono">
                                        <span x-text="@js(__('cashier.batch.batch_prefix')) + ' ' + line.batch_number"></span>
                                        <template x-if="line.batch_expiry">
                                            <span class="fg-tertiary">
                                                · {{ __('cashier.batch.exp_prefix') }}
                                                <span x-text="line.batch_expiry"></span>
                                            </span>
                                        </template>
                                        {{-- The override for auto-picking: the batch the till
                                             chose is never a dead end — one tap reopens the
                                             picker and swaps it on this line, keeping the qty. --}}
                                        <button type="button"
                                                class="cashier-line-batch-change"
                                                @click.stop="changeBatch(line)"
                                                :title="@js(__('cashier.batch.change_hint'))">
                                            {{ __('cashier.batch.change') }}
                                        </button>
                                    </div>
                                </template>
                                {{-- Kit components — listed on the line
                                     so the cashier (and the customer
                                     peeking over the counter) sees what
                                     the bundle contains without opening
                                     the receipt. --}}
                                <template x-if="line.kit_items?.length">
                                    <ul class="cashier-line-kit">
                                        <template x-for="(k, i) in line.kit_items" :key="i">
                                            <li class="cashier-line-kit-item">
                                                <span class="tnum" x-text="_fmtQty(k.quantity)"></span>
                                                <span class="fg-tertiary">×</span>
                                                <span x-text="k.name"></span>
                                                <template x-if="k.variant_label">
                                                    <span class="cashier-line-kit-variant" x-text="'(' + k.variant_label + ')'"></span>
                                                </template>
                                            </li>
                                        </template>
                                    </ul>
                                </template>
                                <template x-if="line.note">
                                    <div class="cashier-line-note">
                                        <x-icon name="note" class="w-3 h-3 fg-tertiary" />
                                        <span x-text="line.note"></span>
                                    </div>
                                </template>
                                <div class="cashier-line-each tnum"
                                     x-text="line.weighed
                                         ? money(line.unit_price) + ' / ' + (line.unit || '')
                                         : money(line.unit_price) + ' ' + @js(__('cashier.line.each'))"></div>
                                {{-- Per-line discount indicator (Slice 4). --}}
                                <div class="cashier-line-disc tnum" x-show="line.discount && line.discount.type" x-cloak>
                                    <x-icon name="tag" class="w-3 h-3" />
                                    <span x-text="'−' + money(lineOwnDiscount(line)) + (line.discount?.type === 'pct' ? ' (' + line.discount.value + '%)' : '')"></span>
                                </div>
                                {{-- Per-line tax — only when the line is
                                     taxable AND there's an actual rate. The
                                     "(incl.)" suffix flips on for inclusive
                                     lines so the cashier knows the tax is
                                     baked into the unit price rather than
                                     stacked on top of it. --}}
                                <div class="cashier-line-tax tnum"
                                     x-show="_lineTax(line) > 0" x-cloak>
                                    <span>{{ __('cashier.line.tax') }}</span>
                                    <span class="num" x-text="money(_lineTax(line))"></span>
                                    <span class="cashier-line-tax-incl"
                                          x-show="line.tax_inclusive" x-cloak>{{ __('cashier.totals.tax_incl') }}</span>
                                </div>
                                {{-- Over-stock warning — visible when qty
                                     exceeds the snapshot on_hand. Server
                                     would also reject, but surfacing it
                                     inline saves a round-trip and lets
                                     the cashier clamp before payment. --}}
                                <div class="cashier-line-error"
                                     x-show="isLineOverStock(line)" x-cloak
                                     x-text="@js(__('cashier.line.over_stock', ['available' => '__N__'])).replace('__N__', _fmtQty(line.on_hand ?? 0))"></div>
                            </div>
                            <div class="cashier-line-right">
                                <div class="cashier-line-total num tnum" x-text="money(lineTotalDisplay(line))"></div>
                                <div class="cashier-line-qty">
                                    <button type="button" class="cashier-step" @click="decrement(line)" aria-label="−">
                                        <x-icon name="minus" class="w-3 h-3" />
                                    </button>
                                    {{-- Editable qty — `x-model.number.lazy`
                                         only commits on blur/Enter so the
                                         cashier can type a multi-digit number
                                         without each keystroke recomputing
                                         totals. `setQty(line, value)` guards
                                         against 0/negative input. --}}
                                    <input type="number"
                                           class="cashier-qty-value cashier-qty-input num tnum"
                                           :value="line.quantity"
                                           @change="setQty(line, $event.target.value); $event.target.value = line.quantity;"
                                           @keydown.enter.prevent="$event.target.blur()"
                                           step="any"
                                           min="0"
                                           aria-label="Quantity">
                                    <button type="button" class="cashier-step" @click="increment(line)" aria-label="+">
                                        <x-icon name="plus" class="w-3 h-3" />
                                    </button>
                                    <span class="cashier-qty-unit fg-tertiary"
                                          x-show="line.weighed" x-cloak
                                          x-text="line.unit"></span>
                                </div>
                                <div class="cashier-line-icons">
                                    <button type="button"
                                            class="cashier-line-icon"
                                            x-show="settings.can_discount" x-cloak
                                            :class="{ 'is-set': line.discount && line.discount.type }"
                                            @click="openLineDiscount(line)"
                                            :title="@js(__('cashier.line.discount'))"
                                            :aria-label="@js(__('cashier.line.discount'))">
                                        <x-icon name="tag" class="w-3.5 h-3.5" />
                                    </button>
                                    <span class="cashier-kbd bp-line-discount-hint"
                                          x-show="settings.can_discount && window.BrainPosLineDiscountV1?.isCurrent?.($root, line, $data.__brainPosLineBadgeRevision)"
                                          x-cloak
                                          title="{{ __('Alt + L: line discount for the last added product') }}"
                                          aria-label="{{ __('Alt + L: line discount for the last added product') }}">Alt + L</span>
                                    <button type="button"
                                            class="cashier-line-icon"
                                            :class="{ 'is-set': line.note }"
                                            @click="openNote(line)"
                                            :title="line.note ? @js(__('cashier.line.edit_note')) : @js(__('cashier.line.add_note'))"
                                            :aria-label="line.note ? @js(__('cashier.line.edit_note')) : @js(__('cashier.line.add_note'))">
                                        <x-icon name="note" class="w-3.5 h-3.5" />
                                    </button>
                                    <button type="button"
                                            class="cashier-line-icon cashier-line-icon-danger"
                                            @click="removeLine(line)"
                                            :aria-label="@js(__('cashier.line.remove'))">
                                        <x-icon name="trash" class="w-3.5 h-3.5" />
                                    </button>
                                </div>
                            </div>
                        </div>
                    </template>

                    <div class="cashier-cart-empty" x-show="cart.length === 0" x-cloak>
                        <span class="cashier-cart-empty-icon">
                            <x-icon name="cart" class="w-5 h-5 fg-tertiary" />
                        </span>
                        <div class="cashier-cart-empty-title">{{ __('cashier.cart.empty_title') }}</div>
                        <div class="cashier-cart-empty-sub">{{ __('cashier.cart.empty') }}</div>
                    </div>
                </div>

                {{-- Totals — restructured to match mockup Checkout.html
                     L278–312. Items+units inline with subtotal; discount
                     is a clickable "+ Add discount" line that becomes
                     "Discount X%" once applied; Tax line under that;
                     a divider, then the big "TOTAL DUE" row. --}}
                <div class="cashier-totals">
                    <div class="cashier-totals-row" x-data="{ cartItemsOpen: false }">
                        <span class="cashier-totals-meta bp-cart-count">
                            <span x-text="lineCount"></span>
                            <span>{{ __('cashier.totals.items') }}</span>
                            <span class="fg-tertiary">·</span>
                            <span class="tnum" x-text="itemCount"></span>
                            <span>{{ __('cashier.totals.units') }}</span>
                            <button type="button" id="bp-cart-items-trigger" class="bp-cart-view-toggle"
                                    x-show="cart.length > 0" x-cloak
                                    @click="cartItemsOpen = true; $nextTick(() => document.getElementById('bp-cart-items-close')?.focus())"
                                    :aria-expanded="cartItemsOpen ? 'true' : 'false'"
                                    aria-haspopup="dialog" aria-controls="bp-cart-items-dialog"
                                    title="{{ __('View all cart items') }}">
                                {{ __('View items') }}
                            </button>
                        </span>
                        <span class="num tnum cashier-totals-amount" x-text="money(subtotal)"></span>

                        {{-- Teleport avoids clipping by the cart pane. The list reads
                             the existing reactive cart; it never changes sale data. --}}
                        <template x-teleport="body">
                            <div class="scrim overlay-host" x-show="cartItemsOpen" x-cloak
                                 @keydown.escape.window="if (cartItemsOpen) { cartItemsOpen = false; $nextTick(() => document.getElementById('bp-cart-items-trigger')?.focus()); }">
                                <div class="modal-card bp-cart-preview-card" id="bp-cart-items-dialog"
                                     role="dialog" aria-modal="true" aria-labelledby="bp-cart-items-title"
                                     @keydown.tab="if ($event.shiftKey && document.activeElement.id === 'bp-cart-items-close') { $event.preventDefault(); document.getElementById('bp-cart-items-footer-close')?.focus(); } else if (!$event.shiftKey && document.activeElement.id === 'bp-cart-items-footer-close') { $event.preventDefault(); document.getElementById('bp-cart-items-close')?.focus(); }">
                                    <div class="modal-head">
                                        <div>
                                            <h2 class="modal-title" id="bp-cart-items-title">{{ __('Cart items') }}</h2>
                                            <div class="modal-sub">
                                                <span x-text="lineCount"></span> {{ __('cashier.totals.items') }}
                                                <span aria-hidden="true"> · </span>
                                                <span class="tnum" x-text="itemCount"></span> {{ __('cashier.totals.units') }}
                                            </div>
                                        </div>
                                        <button type="button" class="modal-x" id="bp-cart-items-close"
                                                @click="cartItemsOpen = false; $nextTick(() => document.getElementById('bp-cart-items-trigger')?.focus())"
                                                aria-label="{{ __('Close') }}">&times;</button>
                                    </div>
                                    <div class="modal-body bp-cart-preview-list" tabindex="0" aria-label="{{ __('Cart items') }}">
                                        <table class="bp-cart-preview-table" x-show="cart.length > 0">
                                            <colgroup><col style="width: 48px"><col><col style="width: 110px"></colgroup>
                                            <thead><tr>
                                                <th scope="col">#</th>
                                                <th scope="col">{{ __('Product') }}</th>
                                                <th scope="col" class="bp-cart-qty">{{ __('Quantity') }}</th>
                                            </tr></thead>
                                            <tbody>
                                                <template x-for="(line, index) in cart" :key="line.id">
                                                    <tr>
                                                        <td class="tnum" x-text="index + 1"></td>
                                                        <td>
                                                            <span class="bp-cart-preview-name" x-text="line.name || '—'"></span>
                                                            <span class="bp-cart-preview-variant" x-show="line.variant_label" x-cloak
                                                                  x-text="line.variant_label"></span>
                                                        </td>
                                                        <td class="bp-cart-qty tnum">
                                                            <span x-text="_fmtQty(line.quantity)"></span>
                                                            <span class="bp-cart-preview-unit" x-show="line.unit" x-cloak x-text="line.unit"></span>
                                                        </td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                        <div class="bp-cart-preview-empty" x-show="cart.length === 0" x-cloak>
                                            {{ __('cashier.cart.empty') }}
                                        </div>
                                    </div>
                                    <div class="modal-foot">
                                        <button type="button" id="bp-cart-items-footer-close" class="pos-btn pos-btn-sm pos-btn-ghost"
                                                @click="cartItemsOpen = false; $nextTick(() => document.getElementById('bp-cart-items-trigger')?.focus())">
                                            {{ __('Close') }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>

                    {{-- "Add discount" line — switches to "Discount X%" /
                         amount when set. Click anywhere on the row to
                         open the discount modal. F3 hint shows when
                         no discount is set. --}}
                    <button type="button"
                            class="cashier-totals-row cashier-totals-disc"
                            :class="{ 'is-set': discount.type }"
                            :disabled="cart.length === 0 || !settings.can_discount"
                            @click="openDiscount()">
                        <span class="cashier-totals-meta">
                            <x-icon name="tag" class="w-3.5 h-3.5" />
                            <span x-show="!discount.type">{{ __('cashier.totals.add_discount') }}</span>
                            <span x-show="discount.type" x-cloak
                                  x-text="@js(__('cashier.totals.discount')) + ' ' + (discount.type === 'pct' ? (discount.value + '%') : money(discount.value))"></span>
                            <span class="cashier-kbd" x-show="!discount.type">F3</span>
                        </span>
                        <span class="num tnum cashier-totals-neg"
                              x-show="discount.type" x-cloak
                              x-text="'−' + money(discountAmt)"></span>
                    </button>

                    {{-- Loyalty redemption — its own row, not folded into
                         the discount line, so the customer can see exactly
                         what their points bought. Applied from the payment
                         modal; this row is read-only. --}}
                    <div class="cashier-totals-row cashier-totals-loyalty"
                         x-show="loyaltyApplied" x-cloak>
                        <span class="cashier-totals-meta">
                            <x-icon name="star" class="w-3.5 h-3.5" />
                            <span x-text="@js(__('cashier.loyalty.totals_row')).replace(':points', loyaltyRedeem.points.toLocaleString())"></span>
                        </span>
                        <span class="num tnum cashier-totals-neg"
                              x-text="'−' + money(loyaltyValue)"></span>
                    </div>

                    {{-- One inline tax row. After the line-total refactor
                         the subtotal already carries every line's tax
                         (inclusive via unit_price, exclusive via
                         `lineTotalDisplay`), so the whole figure is
                         informational — hence "Tax (already included)". --}}
                    <div class="cashier-totals-row cashier-totals-tax"
                         x-show="settings.show_tax_line && tax > 0" x-cloak>
                        <span class="cashier-totals-meta">{{ __('cashier.totals.tax_already_included') }}</span>
                        <span class="num tnum" x-text="money(tax)"></span>
                    </div>

                    <div class="cashier-totals-grand">
                        <span class="cashier-totals-grand-label">{{ __('cashier.totals.grand_due') }}</span>
                        <span class="cashier-totals-grand-amount num tnum" x-text="money(grandTotal)"></span>
                    </div>
                </div>

                {{-- Action row — three equal-width buttons in a single
                     row: Hold · Discount · Charge (primary). Mirrors
                     the canonical mockup's
                     `.mt-4 grid grid-cols-3 gap-2` block in
                     design-system/Checkout.html L314-327. --}}
                <div class="cashier-actions">
                    <button type="button"
                            class="cashier-act-btn"
                            :disabled="cart.length === 0"
                            @click="onHoldClick()">
                        <x-icon name="archive" class="w-4 h-4" />
                        <span>{{ __('cashier.hold.label') }}</span>
                        <span class="cashier-kbd">F4</span>
                    </button>
                    <button type="button"
                            class="cashier-act-btn"
                            :disabled="cart.length === 0 || !settings.can_discount"
                            @click="onDiscountClick()">
                        <x-icon name="tag" class="w-4 h-4" />
                        <span>{{ __('cashier.cart.discount') }}</span>
                        <span class="cashier-kbd">F3</span>
                    </button>
                    <button type="button"
                            class="cashier-act-btn cashier-act-btn-primary"
                            :disabled="cart.length === 0 || hasBlockingOverStock"
                            @click="openPay()">
                        <x-icon name="arrow-right" class="w-4 h-4" />
                        <span>{{ __('cashier.checkout.label') }}</span>
                        <span class="cashier-kbd cashier-kbd-on-accent">F9</span>
                    </button>
                </div>
            </aside>
        </div>

        {{-- Mobile Bottom Navigation --}}
        <nav class="cashier-mobile-nav">
            <button type="button" 
                    class="cashier-mobile-nav-btn" 
                    :class="{ 'is-active': mobileTab === 'catalog' }"
                    @click="mobileTab = 'catalog'">
                <x-icon name="grid" class="w-6 h-6" />
                <span>Products</span>
            </button>
            <button type="button" 
                    class="cashier-mobile-nav-btn" 
                    :class="{ 'is-active': mobileTab === 'cart' }"
                    @click="mobileTab = 'cart'">
                <x-icon name="cart" class="w-6 h-6" />
                <span>Cart</span>
                <span class="cashier-mobile-badge" x-show="lineCount > 0" x-text="lineCount" x-cloak></span>
            </button>
        </nav>

        {{-- ── Payment modal ──────────────────────────────────────── --}}
        <div class="scrim overlay-host"
             x-show="payOpen" x-cloak
             @click.self="closePay()"
             @keydown.escape.window="if (payOpen) closePay()">
            {{-- Payment modal — 2-column layout mirroring mockup
                 Checkout.html L1098-1295. Header on top; left rail of
                 method "rows" (icon + label + sub); right panel adapts
                 to the picked method: cash UI, manual-reference UI, or
                 a generic processing screen. --}}
            <div class="modal-card cashier-pay-modal" role="alertdialog" aria-modal="true">
                <div class="cashier-pay-header">
                    <div>
                        <div class="cashier-pay-header-title">{{ __('cashier.pay.title') }}</div>
                        <div class="cashier-pay-header-sub">
                            <span>{{ __('cashier.cart.draft') }}</span>
                            <span class="fg-tertiary">·</span>
                            <span class="tnum" x-text="itemCount"></span>
                            <span>{{ __('cashier.totals.items') }}</span>
                        </div>
                    </div>
                    <button type="button" class="cashier-icon-btn" @click="closePay()" aria-label="{{ __('cashier.pay.cancel') }}">
                        <x-icon name="x" class="w-5 h-5" />
                    </button>
                </div>

                <div class="cashier-pay-body">
                    {{-- Method list — DB-driven so it respects what the
                         operator has configured in Settings → Payment
                         methods. Each row matches mockup's L1122-1143
                         style: icon square + label + sub-label. --}}
                    <aside class="cashier-pay-methods-list">
                        {{-- Cash methods first (mirrors physical workflow:
                             most rings are cash; QR sits right after as
                             the alternative). --}}
                        <template x-for="m in paymentMethods.filter(x => x.type === 'cash')" :key="m.id">
                            <button type="button"
                                    class="cashier-pay-method-row"
                                    :class="{ 'is-active': payMethodId === m.id && !paySession }"
                                    @click="pickMethod(m)">
                                <span class="cashier-pay-method-icon">
                                    <x-icon name="cash" class="w-4 h-4" />
                                </span>
                                <span class="cashier-pay-method-text">
                                    <span class="cashier-pay-method-name" x-text="m.name"></span>
                                    <span class="cashier-pay-method-sub">{{ __('cashier.pay.method_sub.cash') }}</span>
                                </span>
                            </button>
                        </template>

                        {{-- QR-chooser tile — inline with other methods,
                             styled the same. The customer scans → picks any
                             configured gateway on /pay/pos/{uuid}. --}}
                        <button type="button"
                                class="cashier-pay-method-row"
                                :class="{
                                    'is-active': paySession || payStatus === 'starting' || payStatus === 'paid',
                                    'is-disabled': connectivity?.status === 'offline',
                                }"
                                :disabled="connectivity?.status === 'offline'"
                                @click="payMethodId = null; startPaymentSession()">
                            <span class="cashier-pay-method-icon">
                                <x-icon name="qr-code" class="w-4 h-4" />
                            </span>
                            <span class="cashier-pay-method-text">
                                <span class="cashier-pay-method-name">{{ __('cashier.pay.qr_tile_title') }}</span>
                                <span class="cashier-pay-method-sub"
                                      x-text="connectivity?.status === 'offline'
                                                ? @js(__('cashier.pay.qr_tile_offline'))
                                                : @js(__('cashier.pay.qr_tile_sub'))"></span>
                            </span>
                        </button>

                        {{-- Remaining (non-cash) methods. --}}
                        <template x-for="m in paymentMethods.filter(x => x.type !== 'cash')" :key="m.id">
                            <button type="button"
                                    class="cashier-pay-method-row"
                                    :class="{ 'is-active': payMethodId === m.id && !paySession }"
                                    @click="pickMethod(m)">
                                <span class="cashier-pay-method-icon">
                                    <x-icon name="card" class="w-4 h-4" />
                                </span>
                                <span class="cashier-pay-method-text">
                                    <span class="cashier-pay-method-name" x-text="m.name"></span>
                                    <span class="cashier-pay-method-sub"
                                          x-text="m.requires_reference ? @js(__('cashier.pay.method_sub.ref')) : @js(__('cashier.pay.method_sub.terminal'))"></span>
                                </span>
                            </button>
                        </template>
                    </aside>

                    <section class="cashier-pay-detail">
                        {{-- Total Due row — mockup L1148-1151. The amount
                             shows what's STILL owed (`payRemaining`) so
                             split tender feels right: pay $30, this row
                             updates to "$20.00 due"; pay the rest, "$0.00". --}}
                        <div class="cashier-pay-detail-due">
                            <span class="cashier-pay-detail-due-label">{{ __('cashier.totals.grand_due') }}</span>
                            <span class="cashier-pay-detail-due-amount num tnum"
                                  x-text="money(payRemaining)"></span>
                        </div>

                        {{-- Customer store credit is a balance-backed tender.
                             It needs a live server check, so it is unavailable
                             offline and never enters the offline sale queue. --}}
                        <div class="cashier-pay-loyalty"
                             x-show="customer && (storeCreditBalance > 0 || storeCreditApplied > 0)" x-cloak>
                            <div class="cashier-pay-loyalty-head">
                                <span class="cashier-pay-loyalty-title">
                                    <x-icon name="wallet" class="w-4 h-4" />
                                    {{ __('cashier.store_credit.title') }}
                                </span>
                                <span class="cashier-pay-loyalty-balance tnum"
                                      x-text="@js(__('cashier.store_credit.balance')).replace(':amount', money(storeCreditBalance))"></span>
                            </div>

                            <div class="cashier-pay-loyalty-form"
                                 x-show="!storeCreditApplied && canUseStoreCredit">
                                <input type="number"
                                       class="pos-input tnum"
                                       step="0.01" min="0"
                                       :max="storeCreditMax"
                                       x-model="storeCreditInput"
                                       @keydown.enter.prevent="applyStoreCredit()"
                                       placeholder="0.00"
                                       aria-label="{{ __('cashier.store_credit.amount_aria') }}">
                                <button type="button" class="cashier-pay-loyalty-btn"
                                        @click="applyMaxStoreCredit()">
                                    {{ __('cashier.store_credit.max') }}
                                </button>
                                <button type="button" class="cashier-pay-loyalty-btn is-primary"
                                        @click="applyStoreCredit()">
                                    {{ __('cashier.store_credit.apply') }}
                                </button>
                            </div>

                            <div class="cashier-pay-loyalty-applied" x-show="storeCreditApplied > 0" x-cloak>
                                <span class="cashier-pay-loyalty-applied-text"
                                      x-text="@js(__('cashier.store_credit.applied')).replace(':amount', money(storeCreditApplied))"></span>
                                <button type="button" class="cashier-pay-loyalty-btn"
                                        :disabled="!!paySession || payStatus === 'starting'"
                                        @click="clearStoreCredit()">
                                    {{ __('cashier.store_credit.remove') }}
                                </button>
                            </div>

                            <div class="cashier-pay-loyalty-hint"
                                 x-show="connectivity?.status === 'offline'" x-cloak>
                                {{ __('cashier.store_credit.online_required') }}
                            </div>
                        </div>

                        {{-- Redeem points (§9.3). Only shown when the program
                             is on, a customer is attached, they hold enough
                             points, and we're online — redemption needs a live
                             balance, so it's hidden rather than failed offline.
                             Applying reduces the total before tender. --}}
                        <div class="cashier-pay-loyalty" x-show="canRedeemLoyalty" x-cloak>
                            <div class="cashier-pay-loyalty-head">
                                <span class="cashier-pay-loyalty-title">
                                    <x-icon name="star" class="w-4 h-4" />
                                    {{ __('cashier.loyalty.title') }}
                                </span>
                                <span class="cashier-pay-loyalty-balance tnum"
                                      x-text="@js(__('cashier.loyalty.balance')).replace(':points', loyaltyBalance.toLocaleString())"></span>
                            </div>

                            {{-- Not yet applied: enter points, or spend the max. --}}
                            <div class="cashier-pay-loyalty-form" x-show="!loyaltyApplied">
                                <input type="text"
                                       class="pos-input tnum"
                                       inputmode="numeric"
                                       x-model="loyaltyInput"
                                       @keydown.enter.prevent="applyLoyalty()"
                                       :placeholder="@js(__('cashier.loyalty.placeholder')).replace(':max', loyaltyMaxPoints.toLocaleString())"
                                       aria-label="{{ __('cashier.loyalty.placeholder_aria') }}">
                                <button type="button" class="cashier-pay-loyalty-btn"
                                        @click="redeemMaxLoyalty()">
                                    {{ __('cashier.loyalty.max') }}
                                </button>
                                <button type="button" class="cashier-pay-loyalty-btn is-primary"
                                        @click="applyLoyalty()">
                                    {{ __('cashier.loyalty.apply') }}
                                </button>
                            </div>

                            {{-- Applied: what it's worth + a way back out. --}}
                            <div class="cashier-pay-loyalty-applied" x-show="loyaltyApplied" x-cloak>
                                <span class="cashier-pay-loyalty-applied-text"
                                      x-text="@js(__('cashier.loyalty.applied'))
                                                .replace(':points', loyaltyRedeem.points.toLocaleString())
                                                .replace(':value', money(loyaltyValue))"></span>
                                <button type="button" class="cashier-pay-loyalty-btn"
                                        @click="clearLoyalty()">
                                    {{ __('cashier.loyalty.remove') }}
                                </button>
                            </div>

                            <div class="cashier-pay-loyalty-hint"
                                 x-show="!loyaltyApplied && loyaltyMaxPoints < loyaltyBalance" x-cloak
                                 x-text="@js(__('cashier.loyalty.capped')).replace(':max', loyaltyMaxPoints.toLocaleString())"></div>
                        </div>

                        {{-- Split-tender tally: one row per committed
                             payment, with a ✕ to drop it. Hidden when
                             empty (the most-common single-tender flow). --}}
                        <div class="cashier-pay-tally"
                             x-show="payments.length > 0" x-cloak>
                            <div class="cashier-pay-tally-head">
                                <span>{{ __('cashier.pay.split_so_far') }}</span>
                                <span class="num tnum" x-text="money(paymentsTotal)"></span>
                            </div>
                            <template x-for="(p, idx) in payments" :key="idx">
                                <div class="cashier-pay-tally-row">
                                    <span class="cashier-pay-tally-icon">
                                        <x-icon name="cash" class="w-4 h-4" x-show="p.method_type === 'cash'" />
                                        <x-icon name="card" class="w-4 h-4" x-show="p.method_type !== 'cash'" />
                                    </span>
                                    <span class="cashier-pay-tally-name" x-text="p.method_name"></span>
                                    <span class="cashier-pay-tally-ref mono"
                                          x-show="p.reference" x-cloak
                                          x-text="p.reference"></span>
                                    <span class="cashier-pay-tally-amount num tnum"
                                          x-text="money(p.amount)"></span>
                                    <button type="button"
                                            class="cashier-pay-tally-remove"
                                            :disabled="submitting"
                                            @click="removeCommittedPayment(idx)"
                                            :aria-label="@js(__('cashier.pay.remove_payment_aria'))"
                                            :title="@js(__('cashier.pay.remove_payment_aria'))">
                                        <x-icon name="x" class="w-3.5 h-3.5" />
                                    </button>
                                </div>
                            </template>
                        </div>

                        {{-- Credit-mode banner — visible when customer
                             is attached AND tendered < grand. Tells
                             the cashier the unpaid portion will land
                             on the customer's outstanding balance. --}}
                        <div class="cashier-pay-credit-banner"
                             x-show="isCreditMode" x-cloak>
                            <x-icon name="cash" class="w-4 h-4" />
                            <span>{{ __('cashier.pay.credit_balance') }}</span>
                            <span class="num tnum font-semibold" x-text="money(balanceDue)"></span>
                        </div>

                        {{-- Cash UI — when picked method type is cash --}}
                        <template x-if="pickedMethod && pickedMethod.type === 'cash' && !paySession && payStatus !== 'starting'">
                            <div class="cashier-pay-pane">
                                <div class="cashier-pay-eyebrow">{{ __('cashier.pay.cash_given') }}</div>
                                <div class="cashier-pay-cash-wrap">
                                    <span class="cashier-pay-cash-prefix" x-text="@js(app_currency()['symbol'] ?? '$')"></span>
                                    <input type="number"
                                           data-cashier-tendered
                                           x-model="payTendered"
                                           class="cashier-pay-cash-input num tnum"
                                           step="0.01" min="0"
                                           @keydown.enter.prevent="canComplete && complete()">
                                </div>
                                <div class="cashier-pay-quick">
                                    <template x-for="amt in quickTenderAmounts" :key="amt">
                                        <button type="button" class="cashier-pay-quick-tile" @click="quickTender(amt)">
                                            <span class="num tnum" x-text="money(amt)"></span>
                                        </button>
                                    </template>
                                </div>
                                <div class="cashier-pay-change-card">
                                    <span class="cashier-pay-change-label">{{ __('cashier.pay.change_due') }}</span>
                                    <span class="cashier-pay-change-amount num tnum"
                                          :class="{ 'is-pos': changeDue > 0 }"
                                          x-text="money(changeDue)"></span>
                                </div>
                                {{-- Two side-by-side buttons in split-tender
                                     mode: "Add payment" appends to the tally,
                                     "Complete sale" submits. In single-tender
                                     mode (most sales) only the right button
                                     shows — keeping the one-click flow. --}}
                                <div class="cashier-pay-actions">
                                    <button type="button"
                                            class="cashier-pay-add"
                                            x-show="!willCompleteCurrent && canAddCurrent"
                                            x-cloak
                                            :disabled="submitting"
                                            @click="addCurrentPayment()">
                                        <x-icon name="plus" class="w-4 h-4" />
                                        <span>{{ __('cashier.pay.add_payment') }}</span>
                                    </button>
                                    <button type="button"
                                            class="cashier-pay-accept"
                                            :disabled="!canComplete || submitting"
                                            @click="complete()">
                                        <svg x-show="submitting" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                                        </svg>
                                        <span x-text="submitting
                                            ? @js(__('cashier.pay.completing'))
                                            : (payments.length > 0 || isCreditMode
                                                ? @js(__('cashier.pay.complete'))
                                                : @js(__('cashier.pay.accept_cash')))"></span>
                                    </button>
                                </div>
                            </div>
                        </template>

                        {{-- Manual-reference UI (card / UPI / cheque) — when
                             picked method requires a reference but isn't cash --}}
                        <template x-if="pickedMethod && pickedMethod.type !== 'cash' && pickedMethod.requires_reference && !paySession && payStatus !== 'starting'">
                            <div class="cashier-pay-pane">

                                {{-- UPI VPA: customer scans this QR and
                                     pays in their UPI app. We have no
                                     webhook for VPA payments, so the
                                     cashier still confirms manually via
                                     the reference (UTR) field below. --}}
                                <template x-if="pickedMethod && pickedMethod.code === 'upi' && pickedMethod.vpa">
                                    <div class="upi-qr-pane">
                                        <div class="upi-qr-head">
                                            {{ __('cashier.pay.upi_scan_title') }}
                                        </div>
                                        <div class="upi-qr-art">
                                            <template x-if="upiQrDataUrl">
                                                <img :src="upiQrDataUrl" alt="UPI QR" width="220" height="220">
                                            </template>
                                        </div>
                                        <div class="upi-qr-vpa mono" x-text="pickedMethod.vpa"></div>
                                        <div class="upi-qr-hint">{{ __('cashier.pay.upi_scan_hint') }}</div>
                                    </div>
                                </template>

                                <div class="cashier-pay-eyebrow">{{ __('cashier.pay.reference') }}</div>
                                <input type="text"
                                       x-model="payReference"
                                       class="pos-input mono cashier-pay-ref-input"
                                       maxlength="191"
                                       placeholder="{{ __('cashier.pay.reference_placeholder') }}">
                                {{-- Amount input — visible only when split
                                     tender is live (otherwise the full
                                     remaining is charged automatically). --}}
                                <label class="field cashier-pay-amount-field"
                                       x-show="payments.length > 0 || (parseFloat(payTendered) || 0) < payRemaining"
                                       x-cloak>
                                    <span class="field-label">{{ __('cashier.pay.amount_charged') }}</span>
                                    <div class="cashier-pay-cash-wrap">
                                        <span class="cashier-pay-cash-prefix" x-text="@js(app_currency()['symbol'] ?? '$')"></span>
                                        <input type="number"
                                               x-model="payTendered"
                                               class="cashier-pay-cash-input num tnum"
                                               step="0.01" min="0">
                                    </div>
                                </label>
                                <div class="cashier-pay-hint">{{ __('cashier.pay.ref_hint') }}</div>
                                <div class="cashier-pay-actions">
                                    <button type="button"
                                            class="cashier-pay-add"
                                            x-show="!willCompleteCurrent && canAddCurrent"
                                            x-cloak
                                            :disabled="submitting"
                                            @click="addCurrentPayment()">
                                        <x-icon name="plus" class="w-4 h-4" />
                                        <span>{{ __('cashier.pay.add_payment') }}</span>
                                    </button>
                                    <button type="button"
                                            class="cashier-pay-accept"
                                            :disabled="!canComplete || submitting"
                                            @click="complete()">
                                        <svg x-show="submitting" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                                        </svg>
                                        <span x-text="submitting
                                            ? @js(__('cashier.pay.completing'))
                                            : (payments.length > 0 || isCreditMode
                                                ? @js(__('cashier.pay.complete'))
                                                : @js(__('cashier.pay.take_payment')))"></span>
                                    </button>
                                </div>
                            </div>
                        </template>

                        {{-- QR-chooser pane (provider-agnostic).
                             Cashier hits "Charge via QR" → backend
                             creates a pos_payment_sessions row →
                             cashier shows QR pointing at our domain →
                             customer picks any wired gateway on the
                             /pay/pos/{uuid} page → pays → cashier sees
                             "paid" via polling → sale auto-completes. --}}
                        <template x-if="paySession || payStatus === 'starting'">
                            <div class="cashier-pay-pane pay-qr">
                                <div class="pay-qr-head">
                                    <span class="pay-qr-status-dot"
                                          :class="{
                                              'is-pending': payStatus === 'pending' || payStatus === 'starting' || payStatus === 'selected',
                                              'is-paid':    payStatus === 'paid',
                                              'is-failed':  payStatus === 'failed' || payStatus === 'expired' || payStatus === 'cancelled',
                                          }"></span>
                                    <span class="pay-qr-head-text" x-text="
                                        payStatus === 'starting' ? @js(__('cashier.pay.qr_starting')) :
                                        payStatus === 'pending'  ? @js(__('cashier.pay.qr_waiting'))  :
                                        payStatus === 'selected' ? @js(__('cashier.pay.qr_selected')) :
                                        payStatus === 'paid'     ? @js(__('cashier.pay.qr_paid'))     :
                                        payStatus === 'expired'  ? @js(__('cashier.pay.qr_expired'))  :
                                        payStatus === 'cancelled'? @js(__('cashier.pay.qr_cancelled')):
                                        payStatus === 'failed'   ? @js(__('cashier.pay.qr_failed'))   :
                                                                   @js(__('cashier.pay.qr_idle'))"></span>
                                </div>

                                <div class="pay-qr-body">
                                    <div class="pay-qr-art"
                                         :class="{ 'is-dead': ['expired','cancelled','failed'].includes(payStatus) }">
                                        <template x-if="payQrDataUrl">
                                            <img :src="payQrDataUrl" alt="Payment QR" width="240" height="240">
                                        </template>
                                        <template x-if="!payQrDataUrl">
                                            <div class="pay-qr-art-placeholder">
                                                <x-icon name="qr-code" class="w-10 h-10" />
                                            </div>
                                        </template>
                                        {{-- Dead-link overlay — covers the QR once the session
                                             is expired / cancelled / failed so the cashier can't
                                             keep waving an un-payable code at the customer. --}}
                                        <div class="pay-qr-dead-overlay"
                                             x-show="['expired','cancelled','failed'].includes(payStatus)"
                                             x-cloak>
                                            <x-icon name="alert" class="w-9 h-9" />
                                            <span x-text="
                                                payStatus === 'expired'  ? @js(__('cashier.pay.qr_expired'))  :
                                                payStatus === 'cancelled'? @js(__('cashier.pay.qr_cancelled')):
                                                                           @js(__('cashier.pay.qr_failed'))"></span>
                                        </div>
                                    </div>

                                    <div class="pay-qr-meta">
                                        <div class="pay-qr-instructions"
                                             x-text="['expired','cancelled','failed'].includes(payStatus)
                                                        ? @js(__('cashier.pay.qr_dead_hint'))
                                                        : @js(__('cashier.pay.qr_instructions'))"></div>

                                        <div class="pay-qr-share-wrap"
                                             x-show="!['expired','cancelled','failed'].includes(payStatus)">
                                            <div class="pay-qr-row-label">{{ __('cashier.pay.qr_share_link') }}</div>
                                            <div class="pay-qr-share">
                                                <input type="text"
                                                       readonly
                                                       class="pay-qr-share-input mono"
                                                       :value="paySession?.pay_url || ''"
                                                       @click="$event.target.select()">
                                                <a class="pay-qr-share-copy"
                                                   :href="paySession?.pay_url || '#'"
                                                   target="_blank"
                                                   rel="noopener"
                                                   :title="@js(__('cashier.pay.qr_open'))">
                                                    <x-icon name="external" class="w-4 h-4" />
                                                </a>
                                                <button type="button"
                                                        class="pay-qr-share-copy"
                                                        @click="copyPayUrl()"
                                                        :title="@js(__('cashier.pay.qr_copy'))">
                                                    <x-icon name="copy" class="w-4 h-4" />
                                                </button>
                                            </div>
                                        </div>

                                        <button type="button"
                                                class="pay-qr-cancel"
                                                x-show="payStatus === 'pending' || payStatus === 'selected' || payStatus === 'starting'"
                                                x-cloak
                                                @click="cancelPaymentSession()">
                                            {{ __('cashier.pay.qr_cancel') }}
                                        </button>

                                        {{-- When the link is dead, offer a one-tap regenerate
                                             (mints a fresh session) instead of leaving the
                                             cashier stuck on an un-payable QR. --}}
                                        <button type="button"
                                                class="pay-qr-regenerate"
                                                x-show="['expired','cancelled','failed'].includes(payStatus)"
                                                x-cloak
                                                @click="payMethodId = null; startPaymentSession()">
                                            {{ __('cashier.pay.qr_regenerate') }}
                                        </button>
                                    </div>
                                </div>

                                <div class="pay-qr-foot"
                                     x-show="payCountdown && (payStatus === 'pending' || payStatus === 'selected' || payStatus === 'starting')"
                                     x-cloak>
                                    {{ __('cashier.pay.qr_expires_in') }}
                                    <span class="tnum" x-text="payCountdown"></span>
                                </div>
                            </div>
                        </template>


                        {{-- Generic terminal/processing UI — when method is
                             not cash and doesn't require a reference AND isn't
                             a wired-gateway provider. --}}
                        <template x-if="pickedMethod && pickedMethod.type !== 'cash' && !pickedMethod.requires_reference && !paySession && payStatus !== 'starting'">
                            <div class="cashier-pay-pane cashier-pay-pane-centered">
                                <div class="cashier-pay-icon-circle">
                                    <x-icon name="card" class="w-8 h-8" />
                                </div>
                                <div class="cashier-pay-headline">{{ __('cashier.pay.terminal_title') }}</div>
                                <div class="cashier-pay-subhead">{{ __('cashier.pay.terminal_sub') }}</div>
                                {{-- Optional amount field for split tender
                                     on a no-reference card terminal. --}}
                                <label class="field cashier-pay-amount-field"
                                       x-show="payments.length > 0 || (parseFloat(payTendered) || 0) < payRemaining"
                                       x-cloak>
                                    <span class="field-label">{{ __('cashier.pay.amount_charged') }}</span>
                                    <div class="cashier-pay-cash-wrap">
                                        <span class="cashier-pay-cash-prefix" x-text="@js(app_currency()['symbol'] ?? '$')"></span>
                                        <input type="number"
                                               x-model="payTendered"
                                               class="cashier-pay-cash-input num tnum"
                                               step="0.01" min="0">
                                    </div>
                                </label>
                                <div class="cashier-pay-actions">
                                    <button type="button"
                                            class="cashier-pay-add"
                                            x-show="!willCompleteCurrent && canAddCurrent"
                                            x-cloak
                                            :disabled="submitting"
                                            @click="addCurrentPayment()">
                                        <x-icon name="plus" class="w-4 h-4" />
                                        <span>{{ __('cashier.pay.add_payment') }}</span>
                                    </button>
                                    <button type="button"
                                            class="cashier-pay-accept cashier-pay-accept-inline"
                                            :disabled="!canComplete || submitting"
                                            @click="complete()">
                                        <span x-text="submitting
                                            ? @js(__('cashier.pay.completing'))
                                            : (payments.length > 0 || isCreditMode
                                                ? @js(__('cashier.pay.complete'))
                                                : @js(__('cashier.pay.send_terminal')))"></span>
                                    </button>
                                </div>
                            </div>
                        </template>
                    </section>
                </div>
            </div>
        </div>

        {{-- ── Variant picker modal ──────────────────────────────── --}}
        <div class="scrim overlay-host"
             x-show="variantPickerOpen" x-cloak
             @click.self="closeVariantPicker()"
             @keydown.escape.window="if (variantPickerOpen) closeVariantPicker()">
            <div class="modal-card cashier-variant-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold" x-text="variantPickerProduct?.name"></div>
                            <div class="cashier-variant-sub">{{ __('cashier.variant.pick_sub') }}</div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeVariantPicker()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <div class="cashier-variant-grid">
                        <template x-for="v in (variantPickerProduct?.variants ?? [])" :key="v.id">
                            {{-- Stock state, three cases (only when the parent
                                 product tracks stock — services / kits with
                                 track_stock=false skip every guard below):
                                   • on_hand === null  → "not listed yet"
                                     (never received). Tile is disabled with a
                                     "Stock not listed yet" title + badge.
                                   • on_hand <= 0      → "out of stock". Same
                                     disable + a danger badge.
                                   • otherwise          → live qty badge. --}}
                            <button type="button"
                                    class="cashier-variant-tile"
                                    :class="{
                                        'is-out':         variantPickerProduct?.track_stock && v.on_hand !== null && parseFloat(v.on_hand) <= 0,
                                        'is-unavailable': variantPickerProduct?.track_stock && (v.on_hand === null || v.on_hand === undefined),
                                    }"
                                    :disabled="variantPickerProduct?.track_stock && (v.on_hand === null || v.on_hand === undefined || parseFloat(v.on_hand) <= 0)"
                                    :title="!variantPickerProduct?.track_stock ? ''
                                            : (v.on_hand === null || v.on_hand === undefined) ? @js(__('cashier.stock.not_listed'))
                                            : (parseFloat(v.on_hand) <= 0) ? @js(__('cashier.stock.out'))
                                            : ''"
                                    @click="pickVariant(v)">
                                <div class="cashier-variant-tile-label" x-text="v.label"></div>
                                <div class="cashier-variant-tile-sku mono" x-text="v.sku"></div>
                                <div class="cashier-variant-tile-price-row">
                                    <span class="cashier-variant-tile-price num tnum" x-text="money(v.selling_price)"></span>
                                    <template x-if="v.mrp && parseFloat(v.mrp) > parseFloat(v.selling_price)">
                                        <span class="cashier-tile-mrp num tnum" x-text="money(v.mrp)"></span>
                                    </template>
                                </div>
                                <div class="cashier-variant-tile-stock"
                                     x-show="variantPickerProduct?.track_stock" x-cloak
                                     :class="{
                                        'is-out':         v.on_hand !== null && v.on_hand !== undefined && parseFloat(v.on_hand) <= 0,
                                        'is-low':         v.on_hand !== null && parseFloat(v.on_hand) > 0 && parseFloat(v.on_hand) <= 5,
                                        'is-unavailable': v.on_hand === null || v.on_hand === undefined,
                                     }">
                                    <span x-text="(v.on_hand === null || v.on_hand === undefined) ? @js(__('cashier.stock.not_listed'))
                                                  : parseFloat(v.on_hand) <= 0 ? @js(__('cashier.stock.out'))
                                                  : (v.on_hand + ' ' + @js(__('cashier.variant.in_stock')))"></span>
                                </div>
                            </button>
                        </template>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Batch picker modal (pharmacy / FEFO) ──────────────
             Opens automatically when the cashier adds a batch-tracked
             product to the cart. Lists every live batch (qty > 0) for
             the current store, sorted FEFO. Each tile shows batch_number,
             expiry (with "X days left" colour-coded), on_hand qty, and
             the batch's selling price + MRP. --}}
        <div class="scrim overlay-host"
             x-show="batchPickerOpen" x-cloak
             @click.self="closeBatchPicker()"
             @keydown.escape.window="if (batchPickerOpen) closeBatchPicker()">
            <div class="modal-card cashier-variant-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold">
                                <span x-text="batchPickerProduct?.name ?? ''"></span>
                                <template x-if="batchPickerVariant?.label">
                                    <span class="fg-tertiary"> · <span x-text="batchPickerVariant.label"></span></span>
                                </template>
                            </div>
                            <div class="cashier-variant-sub">{{ __('cashier.batch.pick_sub') }}</div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeBatchPicker()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <div class="cashier-batch-grid">
                        <template x-for="b in batchPickerResults" :key="b.id">
                            <button type="button"
                                    class="cashier-batch-tile"
                                    :class="{
                                        'is-expired': batchDaysToExpiry(b) !== null && batchDaysToExpiry(b) < 0,
                                        'is-soon':    batchDaysToExpiry(b) !== null && batchDaysToExpiry(b) >= 0 && batchDaysToExpiry(b) <= 30,
                                        'is-blocked': isBatchBlocked(b),
                                    }"
                                    :disabled="isBatchBlocked(b)"
                                    :title="isBatchBlocked(b) ? @js(__('cashier.batch.blocked_tooltip')) : ''"
                                    @click="pickBatch(b)">
                                <div class="cashier-batch-tile-head">
                                    <span class="cashier-batch-tile-num mono" x-text="b.batch_number"></span>
                                    <span class="cashier-batch-tile-stock tnum"
                                          x-text="b.on_hand + ' ' + (batchPickerProduct?.unit ?? '')"></span>
                                </div>
                                <div class="cashier-batch-tile-expiry"
                                     x-show="b.expiry_date" x-cloak>
                                    <span x-text="b.expiry_date"></span>
                                    <span class="cashier-batch-tile-days"
                                          x-show="batchDaysToExpiry(b) !== null"
                                          x-cloak
                                          x-text="
                                              batchDaysToExpiry(b) < 0
                                                  ? @js(__('cashier.batch.expired'))
                                                  : (batchDaysToExpiry(b) === 0
                                                      ? @js(__('cashier.batch.expires_today'))
                                                      : (@js(__('cashier.batch.days_left')).replace(':n', batchDaysToExpiry(b))))"></span>
                                </div>
                                <div class="cashier-batch-tile-prices">
                                    <span class="cashier-batch-tile-price num tnum"
                                          x-text="money(settings.pricing_method === 'batch_wise' && b.selling_price ? b.selling_price : (batchPickerVariant?.selling_price ?? batchPickerProduct?.selling_price ?? 0))"></span>
                                    <template x-if="b.mrp && parseFloat(b.mrp) > 0">
                                        <span class="cashier-tile-mrp num tnum"
                                              x-text="@js(__('cashier.batch.mrp_prefix')) + ' ' + money(b.mrp)"></span>
                                    </template>
                                </div>
                            </button>
                        </template>

                        <div class="cashier-grid-empty"
                             x-show="!batchPickerLoading && batchPickerResults.length === 0"
                             x-cloak>
                            <x-icon name="search" class="w-10 h-10 fg-tertiary" />
                            <div class="cashier-grid-empty-title">{{ __('cashier.batch.empty_title') }}</div>
                            <div class="cashier-grid-empty-sub">{{ __('cashier.batch.empty_sub') }}</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Weight prompt modal (sold-by-weight items) ────────── --}}
        <div class="scrim overlay-host"
             x-show="weightPromptOpen" x-cloak
             @click.self="cancelWeightPrompt()"
             @keydown.escape.window="if (weightPromptOpen) cancelWeightPrompt()">
            <div class="modal-card cashier-weight-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold" x-text="weightPromptName"></div>
                            <div class="cashier-variant-sub">{{ __('cashier.weight.sub') }}</div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="cancelWeightPrompt()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <label class="field">
                        <span class="field-label">{{ __('cashier.weight.label') }}</span>
                        <div class="cashier-weight-input-wrap">
                            <input type="number"
                                   x-ref="weightField"
                                   class="pos-input cashier-weight-input"
                                   x-model="weightInput"
                                   @keydown.enter.prevent="confirmWeight()"
                                   min="0" step="any" inputmode="decimal"
                                   autocomplete="off" placeholder="0">
                            <span class="cashier-weight-unit" x-text="weightPromptUnit"></span>
                        </div>
                    </label>

                    <div class="cashier-weight-preview">
                        <span class="fg-tertiary">{{ __('cashier.weight.line_total') }}</span>
                        <span class="num tnum font-semibold" x-text="money(weightPromptTotal)"></span>
                    </div>
                </div>
                <div class="modal-foot">
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="cancelWeightPrompt()">
                        {{ __('cashier.pay.cancel') }}
                    </button>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-primary" @click="confirmWeight()">
                        <x-icon name="check" class="w-4 h-4" />
                        {{ __('cashier.weight.add') }}
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Camera scanner modal (ZXing) ─────────────────────── --}}
        <div class="scrim overlay-host"
             x-show="cameraOpen" x-cloak
             @click.self="closeCamera()"
             @keydown.escape.window="if (cameraOpen) closeCamera()">
            <div class="modal-card cashier-camera-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold">{{ __('cashier.scan.camera_title') }}</div>
                            <div class="cashier-variant-sub">{{ __('cashier.scan.camera_sub') }}</div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeCamera()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <div class="cashier-camera-stage">
                        {{-- ZXing draws the live feed here; muted+playsinline so
                             mobile browsers autoplay without going fullscreen. --}}
                        <video x-ref="cameraVideo" class="cashier-camera-video" muted autoplay playsinline></video>
                    </div>

                    <p class="cashier-camera-error" x-show="cameraError" x-cloak x-text="cameraError"></p>
                </div>
                <div class="modal-foot">
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="closeCamera()">
                        {{ __('cashier.pay.cancel') }}
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Customer picker modal ─────────────────────────────── --}}
        <div class="scrim overlay-host"
             x-show="customerPickerOpen" x-cloak
             @click.self="closeCustomerPicker()"
             @keydown.escape.window="if (customerPickerOpen) closeCustomerPicker()">
            <div class="modal-card cashier-cust-picker-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="text-base font-semibold">{{ __('cashier.customer.pick_title') }}</div>
                        <button type="button" class="cashier-icon-btn" @click="closeCustomerPicker()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>
                    <label class="field">
                        <input type="text"
                               data-customer-picker-input
                               class="pos-input"
                               x-model="customerPickerQuery"
                               @input="_searchCustomersDebounced()"
                               autocomplete="off"
                               spellcheck="false"
                               placeholder="{{ __('cashier.customer.pick_placeholder') }}">
                    </label>

                    <div class="cashier-customer-results">
                        <template x-for="c in customerPickerResults" :key="c.id">
                            <button type="button"
                                    class="cashier-customer-result"
                                    @click="selectCustomer(c)">
                                <div class="cashier-customer-result-meta">
                                    <div class="cashier-customer-result-name" x-text="c.name"></div>
                                    <div class="cashier-customer-result-sub mono">
                                        <span x-text="$formatPhone(c.phone) || c.code || '—'"></span>
                                    </div>
                                </div>
                                <div class="cashier-customer-result-balance num tnum"
                                     x-show="parseFloat(c.outstanding_balance) > 0" x-cloak>
                                    <span x-text="money(c.outstanding_balance)"></span>
                                    <span class="ms-1 fg-tertiary">{{ __('cashier.customer.outstanding_short') }}</span>
                                </div>
                                <div class="cashier-customer-result-balance num tnum fg-positive"
                                     x-show="(parseFloat(c.store_credit_balance) || 0) + Math.max(0, -(parseFloat(c.outstanding_balance) || 0)) > 0" x-cloak>
                                    <span x-text="money((parseFloat(c.store_credit_balance) || 0) + Math.max(0, -(parseFloat(c.outstanding_balance) || 0)))"></span>
                                    <span class="ms-1 fg-tertiary">{{ __('cashier.customer.credit_short') }}</span>
                                </div>
                            </button>
                        </template>

                        <div class="cashier-customer-empty"
                             x-show="!customerPickerLoading && customerPickerResults.length === 0" x-cloak>
                            {{ __('cashier.customer.pick_empty') }}
                        </div>
                    </div>
                </div>
                <div class="modal-foot">
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="closeCustomerPicker()">
                        {{ __('cashier.pay.cancel') }}
                    </button>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-primary" @click="openCustomerAdd()">
                        <x-icon name="plus" class="w-4 h-4" />
                        {{ __('cashier.customer.add_new') }}
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Quick-add customer modal ──────────────────────────── --}}
        <div class="scrim overlay-host"
             x-show="customerAddOpen" x-cloak
             @click.self="closeCustomerAdd()"
             @keydown.escape.window="if (customerAddOpen) closeCustomerAdd()">
            <div class="modal-card cashier-customer-add-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="text-base font-semibold">{{ __('cashier.customer.add_title') }}</div>
                        <button type="button" class="cashier-icon-btn" @click="closeCustomerAdd()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>
                    <div class="form-stack">
                        <label class="field">
                            <span class="field-label is-required">{{ __('cashier.customer.add_name') }}</span>
                            <input type="text"
                                   data-customer-add-name
                                   class="pos-input"
                                   x-model="customerAddForm.name"
                                   @keydown.enter.prevent="submitCustomerAdd()"
                                   maxlength="191"
                                   autocomplete="off">
                        </label>
                        <label class="field">
                            <span class="field-label">{{ __('cashier.customer.add_phone') }}</span>
                            {{-- `js-phone` is the detector class for
                                 lib/phone-input.js — it auto-upgrades to
                                 intl-tel-input (flag + dial-code dropdown
                                 + libphonenumber formatting). MutationObserver
                                 catches the input when the modal opens
                                 (it's hidden via x-show, not removed from
                                 the DOM, so a one-shot attach is enough). --}}
                            {{-- NOT x-modeled: intl-tel-input and x-model fight
                                 and the field renders as "[object Object]". The
                                 submit handler reads the canonical E.164 straight
                                 off the intl-tel-input instance instead. --}}
                            <input type="tel"
                                   class="pos-input mono js-phone"
                                   maxlength="32"
                                   autocomplete="off">
                        </label>
                        <label class="field">
                            <span class="field-label">{{ __('cashier.customer.add_email') }}</span>
                            <input type="email"
                                   class="pos-input"
                                   x-model="customerAddForm.email"
                                   maxlength="191"
                                   autocomplete="off">
                        </label>
                    </div>
                </div>
                <div class="modal-foot">
                    <button type="button"
                            class="pos-btn pos-btn-sm pos-btn-ghost"
                            :disabled="customerAddSubmitting"
                            @click="closeCustomerAdd()">
                        {{ __('cashier.customer.add_cancel') }}
                    </button>
                    <button type="button"
                            class="pos-btn pos-btn-sm pos-btn-primary"
                            :disabled="customerAddSubmitting || !customerAddForm.name?.trim()"
                            @click="submitCustomerAdd()">
                        <svg x-show="customerAddSubmitting" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                        </svg>
                        {{ __('cashier.customer.add_save') }}
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Cash in / out modal ───────────────────────────────
             Posts to the same endpoint as the admin shift panel, so
             drawer movements have one server-side authority. A pay-out
             categorised as an expense also books an expenses row, which
             is what keeps petty cash out of the "unexplained variance"
             bucket at close-out (cash-drawer-shifts.md §4.3). --}}
        @if (!empty($cashDrawer['recordUrl']) && ($cashDrawer['canPayIn'] || $cashDrawer['canPayOut']))
        <div x-data="cashDrawerModal({{ \Illuminate\Support\Js::from([
                 'recordUrl'    => $cashDrawer['recordUrl'],
                 'availableUrl' => $cashDrawer['availableUrl'],
                 'canPayIn'     => $cashDrawer['canPayIn'],
                 'canPayOut'    => $cashDrawer['canPayOut'],
                 'categories'   => $cashDrawer['categories'],
             ]) }})"
             data-msg-amount="{{ __('cash_drawer.errors.amount_must_be_positive') }}"
             data-msg-reason="{{ __('cash_drawer.till.reason_required') }}"
             data-msg-over="{{ __('cash_drawer.errors.over_drawer') }}"
             data-msg-done="{{ __('cash_drawer.flash.recorded') }}"
             @open-cash-drawer.window="show()">
            <div class="scrim overlay-host"
                 x-show="open" x-cloak
                 @click.self="close()"
                 @keydown.escape.window="if (open) close()">
                <div class="modal-card cashier-drawer-card" role="dialog" aria-modal="true">
                    <div class="modal-body">
                        <div class="cashier-disc-head">
                            <div class="text-base font-semibold">{{ __('cash_drawer.till.title') }}</div>
                            <button type="button" class="cashier-icon-btn" @click="close()" aria-label="{{ __('cashier.pay.cancel') }}">
                                <x-icon name="x" class="w-5 h-5" />
                            </button>
                        </div>

                        {{-- Direction toggle instead of a signed amount — the
                             system never asks anyone to type a minus sign. --}}
                        <div class="cashier-drawer-dirs">
                            <button type="button" class="cashier-drawer-dir"
                                    :class="direction === 'pay_out' ? 'is-active' : ''"
                                    x-show="canPayOut"
                                    @click="setDirection('pay_out')">
                                <x-icon name="minus" class="w-4 h-4" />
                                {{ __('cash_drawer.till.cash_out') }}
                            </button>
                            <button type="button" class="cashier-drawer-dir"
                                    :class="direction === 'pay_in' ? 'is-active' : ''"
                                    x-show="canPayIn"
                                    @click="setDirection('pay_in')">
                                <x-icon name="plus" class="w-4 h-4" />
                                {{ __('cash_drawer.till.cash_in') }}
                            </button>
                        </div>

                        <div class="form-stack mt-4">
                            <label class="field">
                                <span class="field-label is-required">{{ __('cash_drawer.fields.amount') }}</span>
                                <input type="number" class="pos-input" step="0.01" min="0"
                                       x-ref="amountInput" x-model="amount" :max="maxAmount"
                                       @keydown.enter.prevent="submit()">
                                {{-- Live drawer figure, fetched on open. Cash can't
                                     leave a till that doesn't hold it — the server
                                     enforces the same cap. --}}
                                <p class="field-help" x-show="isPayOut && availableFormatted" x-cloak>
                                    {{ __('cash_drawer.fields.available') }}:
                                    <span class="tnum" x-text="availableFormatted"></span>
                                </p>
                                <p class="field-help fg-warning" x-show="overDrawer" x-cloak>
                                    {{ __('cash_drawer.errors.over_drawer') }}
                                </p>
                            </label>

                            <label class="field" x-show="isPayOut" x-cloak>
                                <span class="field-label is-required">{{ __('cash_drawer.fields.category') }}</span>
                                {{-- x-effect: the modal resets its state on each
                                     open, so push the value back into TomSelect. --}}
                                <select class="pos-input"
                                        x-data="enhancedSelect()"
                                        x-effect="ts && ts.setValue(category ?? 'expense', true)"
                                        x-model="category">
                                    @foreach (\App\Models\CashDrawerEntry::payOutCategories() as $cat)
                                        <option value="{{ $cat }}">{{ __('cash_drawer.categories.'.$cat) }}</option>
                                    @endforeach
                                </select>
                                <p class="field-help" x-show="booksExpense" x-cloak>
                                    {{ __('cash_drawer.help.pay_out_category_expense') }}
                                </p>
                            </label>

                            <label class="field" x-show="booksExpense" x-cloak>
                                <span class="field-label">{{ __('cash_drawer.fields.expense_category') }}</span>
                                {{-- Options come from x-for, so re-sync TomSelect
                                     whenever the list (or the selection) changes. --}}
                                <select class="pos-input"
                                        x-data="enhancedSelect()"
                                        x-effect="categories.length, ts && ts.setValue(expenseCategoryId ?? '', true)"
                                        x-model="expenseCategoryId">
                                    <option value="">{{ __('cash_drawer.fields.expense_category_none') }}</option>
                                    <template x-for="c in categories" :key="c.id">
                                        <option :value="c.id" x-text="c.name"></option>
                                    </template>
                                </select>
                            </label>

                            <label class="field">
                                <span class="field-label is-required">{{ __('cash_drawer.fields.reason') }}</span>
                                <input type="text" class="pos-input" maxlength="255" x-model="reason"
                                       @keydown.enter.prevent="submit()">
                            </label>
                        </div>
                    </div>
                    <div class="modal-foot">
                        <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="close()">
                            {{ __('cashier.pay.cancel') }}
                        </button>
                        <button type="button" class="pos-btn pos-btn-sm pos-btn-primary"
                                :disabled="submitting || overDrawer" @click="submit()">
                            <x-icon name="check" class="w-4 h-4" />
                            <span x-text="isPayOut
                                ? {{ \Illuminate\Support\Js::from(__('cash_drawer.actions.record_pay_out')) }}
                                : {{ \Illuminate\Support\Js::from(__('cash_drawer.actions.record_pay_in')) }}"></span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        @endif

        {{-- ── Line note modal — mirrors mockup Checkout.html L950-975 ─── --}}
        <div class="scrim overlay-host"
             x-show="noteLineId !== null" x-cloak
             @click.self="closeNote()"
             @keydown.escape.window="if (noteLineId !== null) closeNote()">
            <div class="modal-card cashier-note-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold">{{ __('cashier.line.note_title') }}</div>
                            <div class="cashier-variant-sub" x-text="noteLine?.name ?? ''"></div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeNote()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>
                    <textarea data-cashier-note
                              class="pos-input cashier-note-textarea"
                              x-model="noteText"
                              maxlength="500"
                              placeholder="{{ __('cashier.line.note_placeholder') }}"></textarea>
                </div>
                <div class="modal-foot">
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="closeNote()">
                        {{ __('cashier.pay.cancel') }}
                    </button>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-primary" @click="saveNote()">
                        <x-icon name="check" class="w-4 h-4" />
                        {{ __('cashier.line.note_save') }}
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Discount modal ────────────────────────────────────
             Mirrors mockup Checkout.html L911-948. Two tabs (Percent
             vs Amount), preset chips, an input with a $/% prefix, a
             "New total" preview, and Remove + Apply buttons in the
             footer. State lives on the cashier-page Alpine factory
             via `_discountForm` so it survives modal open/close. --}}
        <div class="scrim overlay-host"
             x-show="showDiscount" x-cloak
             @click.self="closeDiscount()"
             @keydown.escape.window="if (showDiscount) closeDiscount()">
            <div class="modal-card cashier-disc-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-disc-head">
                        <div class="text-base font-semibold">{{ __('cashier.discount.title') }}</div>
                        <button type="button" class="cashier-icon-btn" @click="closeDiscount()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <div class="cashier-seg cashier-disc-seg" role="tablist">
                        <button type="button"
                                :class="{ 'is-active': _discountForm.kind === 'pct' }"
                                @click="_discountForm.kind = 'pct'">
                            {{ __('cashier.discount.percent') }}
                        </button>
                        <button type="button"
                                :class="{ 'is-active': _discountForm.kind === 'amt' }"
                                @click="_discountForm.kind = 'amt'">
                            {{ __('cashier.discount.amount') }}
                        </button>
                    </div>

                    <div class="cashier-disc-presets" x-show="_discountForm.kind === 'pct'" x-cloak>
                        <template x-for="p in [5, 10, 15, 20]" :key="p">
                            <button type="button"
                                    class="cashier-disc-preset tnum"
                                    :class="{ 'is-active': parseFloat(_discountForm.val) === p }"
                                    @click="_discountForm.val = p"
                                    x-text="p + '%'"></button>
                        </template>
                    </div>

                    <label class="field cashier-disc-field">
                        <span class="field-label"
                              x-text="_discountForm.kind === 'pct' ? @js(__('cashier.discount.percent_off')) : @js(__('cashier.discount.amount_off'))"></span>
                        <div class="cashier-disc-input-wrap">
                            <span class="cashier-disc-input-prefix"
                                  x-text="_discountForm.kind === 'pct' ? '%' : @js(app_currency()['symbol'] ?? '$')"></span>
                            <input type="number"
                                   class="pos-input cashier-disc-input tnum"
                                   step="0.01"
                                   min="0"
                                   :max="_discountForm.kind === 'pct' ? 100 : (subtotal || null)"
                                   x-model.number="_discountForm.val">
                        </div>
                    </label>

                    <div class="cashier-disc-preview">
                        <span class="cashier-disc-preview-label">{{ __('cashier.discount.new_total') }}</span>
                        <span class="cashier-disc-preview-amount num tnum"
                              x-text="money(Math.max(0, subtotal - (_discountForm.kind === 'pct'
                                  ? (subtotal * (parseFloat(_discountForm.val) || 0)) / 100
                                  : Math.min(parseFloat(_discountForm.val) || 0, subtotal))))"></span>
                    </div>

                    {{-- Reason + category (Slice 3) — optional, for the audit trail. --}}
                    <label class="field cashier-disc-field">
                        <span class="field-label">{{ __('cashier.discount.reason_category') }}</span>
                        {{-- x-effect: the modal resets _discountForm on each open, so push
                             the (cleared) value back into TomSelect's chip. --}}
                        <select class="pos-input"
                                x-data="enhancedSelect()"
                                x-effect="ts && ts.setValue(_discountForm.reason_category ?? '', true)"
                                x-model="_discountForm.reason_category">
                            <option value="">{{ __('cashier.discount.reason_none') }}</option>
                            @foreach (__('cashier.discount.reason_categories') as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="field cashier-disc-field">
                        <span class="field-label">{{ __('cashier.discount.reason') }}</span>
                        <input type="text" class="pos-input" x-model="_discountForm.reason" maxlength="255"
                               placeholder="{{ __('cashier.discount.reason_ph') }}">
                    </label>
                </div>
                <div class="modal-foot">
                    <button type="button"
                            class="pos-btn pos-btn-sm pos-btn-ghost"
                            x-show="discount.type"
                            @click="removeDiscount()">
                        {{ __('cashier.discount.remove') }}
                    </button>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="closeDiscount()">
                        {{ __('cashier.pay.cancel') }}
                    </button>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-primary" @click="applyDiscount()">
                        <x-icon name="check" class="w-4 h-4" />
                        {{ __('cashier.discount.apply') }}
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Per-line discount modal (Slice 4) ─────────────────── --}}
        <div class="scrim overlay-host"
             x-show="lineDiscOpen" x-cloak
             @click.self="closeLineDiscount()"
             @keydown.escape.window="if (lineDiscOpen) closeLineDiscount()">
            <div class="modal-card cashier-disc-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-disc-head">
                        <div class="text-base font-semibold">
                            {{ __('cashier.line_discount.title') }}
                            <span class="fg-tertiary" x-text="_lineDiscTarget?.name ? '· ' + _lineDiscTarget.name + (_lineDiscTarget.variant_label ? ' · ' + _lineDiscTarget.variant_label : '') + (_lineDiscTarget.batch_number ? ' · Batch ' + _lineDiscTarget.batch_number : '') : ''"></span>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeLineDiscount()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <div class="cashier-seg cashier-disc-seg" role="tablist">
                        <button type="button" :class="{ 'is-active': _lineDiscForm.kind === 'pct' }" @click="_lineDiscForm.kind = 'pct'">
                            {{ __('cashier.discount.percent') }}
                        </button>
                        <button type="button" :class="{ 'is-active': _lineDiscForm.kind === 'amt' }" @click="_lineDiscForm.kind = 'amt'">
                            {{ __('cashier.discount.amount') }}
                        </button>
                    </div>

                    <label class="field cashier-disc-field">
                        <span class="field-label"
                              x-text="_lineDiscForm.kind === 'pct' ? @js(__('cashier.discount.percent_off')) : @js(__('cashier.discount.amount_off'))"></span>
                        <div class="cashier-disc-input-wrap">
                            <span class="cashier-disc-input-prefix"
                                  x-text="_lineDiscForm.kind === 'pct' ? '%' : @js(app_currency()['symbol'] ?? '$')"></span>
                            <input type="number" class="pos-input cashier-disc-input tnum" step="0.01" min="0"
                                   data-bp-line-discount-input
                                   :max="_lineDiscForm.kind === 'pct' ? 100 : null"
                                   x-model.number="_lineDiscForm.val">
                        </div>
                    </label>
                </div>
                <div class="modal-foot">
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost"
                            x-show="_lineDiscTarget?.discount?.type" @click="removeLineDiscount()">
                        {{ __('cashier.discount.remove') }}
                    </button>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="closeLineDiscount()">
                        {{ __('cashier.pay.cancel') }}
                    </button>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-primary" @click="applyLineDiscount()">
                        <x-icon name="check" class="w-4 h-4" />
                        {{ __('cashier.discount.apply') }}
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Manager approval modal (over-threshold discount, Slice 2) ── --}}
        <div class="scrim overlay-host"
             x-show="approvalOpen" x-cloak
             @click.self="closeApproval()"
             @keydown.escape.window="if (approvalOpen) closeApproval()">
            <div class="modal-card cashier-customer-add-card" role="dialog" aria-modal="true">
                <form class="modal-body" @submit.prevent="submitApproval()">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold">{{ __('cashier.discount_approval.title') }}</div>
                            {{-- `_pendingApproval` is { revert, effectivePct } — see cashier-page.js. --}}
                            <div class="text-sm fg-tertiary" x-text="{{ Js::from(__('cashier.discount_approval.sub')) }}.replace('__PCT__', (Number(_pendingApproval?.effectivePct) || 0).toFixed(1))"></div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeApproval()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <div class="form-stack mt-3">
                        <label class="field">
                            <span class="field-label is-required">{{ __('cashier.discount_approval.manager') }}</span>
                            <input type="email" class="pos-input" x-model="approvalForm.manager" autocomplete="off" required placeholder="{{ __('cashier.discount_approval.manager_ph') }}">
                        </label>
                        <label class="field">
                            <span class="field-label is-required">{{ __('cashier.discount_approval.password') }}</span>
                            <input type="password" class="pos-input" x-model="approvalForm.password" autocomplete="off" required>
                        </label>
                    </div>

                    <div class="modal-foot mt-4">
                        <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="closeApproval()" :disabled="approvalSubmitting">
                            {{ __('cashier.pay.cancel') }}
                        </button>
                        <button type="submit" class="pos-btn pos-btn-sm pos-btn-primary" :disabled="approvalSubmitting">
                            <svg x-show="approvalSubmitting" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                            </svg>
                            <span x-text="approvalSubmitting ? @js(__('cashier.discount_approval.approving')) : @js(__('cashier.discount_approval.approve'))"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- ── Hold prompt modal (name the hold) ─────────────────── --}}
        <div class="scrim overlay-host"
             x-show="holdNamePromptOpen" x-cloak
             @click.self="closeHoldPrompt()"
             @keydown.escape.window="if (holdNamePromptOpen) closeHoldPrompt()">
            <div class="modal-card cashier-customer-add-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold">{{ __('cashier.hold.prompt_title') }}</div>
                            <div class="cashier-variant-sub">{{ __('cashier.hold.prompt_sub') }}</div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeHoldPrompt()" aria-label="{{ __('cashier.hold.prompt_cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>
                    <label class="field">
                        <input type="text"
                               data-hold-label
                               class="pos-input"
                               x-model="holdLabel"
                               maxlength="64"
                               @keydown.enter.prevent="submitHold()"
                               placeholder="{{ __('cashier.hold.prompt_placeholder') }}">
                    </label>
                </div>
                <div class="modal-foot">
                    <button type="button"
                            class="pos-btn pos-btn-sm pos-btn-ghost"
                            :disabled="holdSubmitting"
                            @click="closeHoldPrompt()">
                        {{ __('cashier.hold.prompt_cancel') }}
                    </button>
                    <button type="button"
                            class="pos-btn pos-btn-sm pos-btn-primary"
                            :disabled="holdSubmitting"
                            @click="submitHold()">
                        <svg x-show="holdSubmitting" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                        </svg>
                        <span x-text="holdSubmitting ? @js(__('cashier.hold.prompt_saving')) : @js(__('cashier.hold.prompt_save'))"></span>
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Held drawer ───────────────────────────────────────── --}}
        <div class="scrim overlay-host"
             x-show="heldDrawerOpen" x-cloak
             @click.self="closeHeldDrawer()"
             @keydown.escape.window="if (heldDrawerOpen) closeHeldDrawer()">
            <div class="modal-card cashier-held-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold">{{ __('cashier.held.drawer_title') }}</div>
                            <div class="cashier-variant-sub">{{ __('cashier.held.drawer_sub') }}</div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeHeldDrawer()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <div class="cashier-held-list">
                        <template x-for="held in heldList" :key="held.id">
                            <div class="cashier-held-row">
                                <div class="cashier-held-row-meta">
                                    <div class="cashier-held-row-label" x-text="held.label || @js(__('cashier.held.no_label'))"></div>
                                    <div class="cashier-held-row-sub mono" x-text="held.number"></div>
                                    <div class="cashier-held-row-stat">
                                        <span x-text="held.item_count"></span>
                                        <span class="ms-1 fg-tertiary">{{ __('cashier.held.items') }}</span>
                                        <span class="mx-2 fg-tertiary">·</span>
                                        <span class="num tnum" x-text="money(held.grand_total)"></span>
                                        <template x-if="held.customer">
                                            <span class="ms-2 fg-tertiary">· <span x-text="held.customer"></span></span>
                                        </template>
                                    </div>
                                </div>
                                <div class="cashier-held-row-actions">
                                    <button type="button"
                                            class="pos-btn pos-btn-sm pos-btn-ghost"
                                            :disabled="heldVoidingId === held.id"
                                            @click="voidHeld(held)">
                                        <x-icon name="trash" class="w-4 h-4" />
                                        {{ __('cashier.held.delete') }}
                                    </button>
                                    <button type="button"
                                            class="pos-btn pos-btn-sm pos-btn-primary"
                                            @click="resumeHeld(held)">
                                        <x-icon name="back" class="w-4 h-4" />
                                        {{ __('cashier.held.resume') }}
                                    </button>
                                </div>
                            </div>
                        </template>
                        <div class="cashier-customer-empty" x-show="!heldLoading && heldList.length === 0" x-cloak>
                            {{ __('cashier.held.empty') }}
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Recent sales drawer ─────────────────────────────── --}}
        <div class="scrim overlay-host"
             x-show="recentsDrawerOpen" x-cloak
             @click.self="closeRecentsDrawer()"
             @keydown.escape.window="if (recentsDrawerOpen) closeRecentsDrawer()">
            <div class="modal-card cashier-held-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold">{{ __('cashier.recents.drawer_title') }}</div>
                            <div class="cashier-variant-sub">{{ __('cashier.recents.drawer_sub') }}</div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeRecentsDrawer()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <div class="cashier-held-list">
                        <template x-for="sale in recentsList" :key="sale.id">
                            <div class="cashier-held-row">
                                <div class="cashier-held-row-meta">
                                    <div class="cashier-held-row-label mono" x-text="sale.number"></div>
                                    <div class="cashier-held-row-sub" x-text="_fmtRecentDate(sale.sale_datetime)"></div>
                                    <div class="cashier-held-row-stat">
                                        <span class="num tnum" x-text="money(sale.grand_total)"></span>
                                        <template x-if="sale.customer">
                                            <span class="ms-2 fg-tertiary">· <span x-text="sale.customer"></span></span>
                                        </template>
                                    </div>
                                </div>
                                <div class="cashier-held-row-actions">
                                    <button type="button"
                                            class="pos-btn pos-btn-sm pos-btn-primary"
                                            @click="viewRecentReceipt(sale)">
                                        <x-icon name="receipt" class="w-4 h-4" />
                                        {{ __('cashier.recents.view_receipt') }}
                                    </button>
                                </div>
                            </div>
                        </template>
                        <div class="cashier-customer-empty" x-show="recentsLoading" x-cloak>
                            {{ __('cashier.recents.loading') }}
                        </div>
                        <div class="cashier-customer-empty" x-show="!recentsLoading && recentsList.length === 0" x-cloak>
                            {{ __('cashier.recents.empty') }}
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Keyboard shortcuts help ─────────────────────────── --}}
        <div class="scrim overlay-host"
             x-show="shortcutsHelpOpen" x-cloak
             @click.self="closeShortcutsHelp()"
             @keydown.escape.window="if (shortcutsHelpOpen) closeShortcutsHelp()">
            <div class="modal-card cashier-variant-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="text-base font-semibold">{{ __('cashier.shortcuts.title') }}</div>
                        <button type="button" class="cashier-icon-btn" @click="closeShortcutsHelp()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>
                    <ul class="cashier-shortcut-list">
                        <li><span>{{ __('cashier.shortcuts.search') }}</span><span class="cashier-kbd">/</span></li>
                        <li><span>{{ __('Calculator') }}</span><span class="cashier-kbd">Alt+C</span></li>
                        <li><span>{{ __('cashier.shortcuts.customer') }}</span><span class="cashier-kbd">F2</span></li>
                        <li><span>{{ __('cashier.shortcuts.discount') }}</span><span class="cashier-kbd">F3</span></li>
                        <li><span>{{ __('Line discount (last added item)') }}</span><span class="cashier-kbd">Alt+L</span></li>
                        <li><span>{{ __('cashier.shortcuts.hold') }}</span><span class="cashier-kbd">F4</span></li>
                        <li><span>{{ __('cashier.shortcuts.scan') }}</span><span class="cashier-kbd">F8</span></li>
                        <li><span>{{ __('cashier.shortcuts.checkout') }}</span><span class="cashier-kbd">F9</span></li>
                        <li><span>{{ __('cashier.shortcuts.print_receipt') }}</span><span class="cashier-kbd">P</span></li>
                        <li><span>{{ __('cashier.shortcuts.new_sale') }}</span><span class="cashier-kbd">N</span></li>
                    </ul>
                </div>
            </div>
        </div>

        {{-- ── Refund lookup modal ────────────────────────────────
             Operator opens this from the overflow menu, types a sale
             number (or scans the receipt's barcode into the search
             box), picks the matching sale, lands in the refund modal.
             When empty, shows the 20 most recent completed sales in
             the current store so a refund-at-the-counter is two taps. --}}
        <div class="scrim overlay-host"
             x-show="refundLookupOpen" x-cloak
             @click.self="closeRefundLookup()"
             @keydown.escape.window="if (refundLookupOpen) closeRefundLookup()">
            <div class="modal-card cashier-cust-picker-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold">{{ __('cashier.refund.lookup_title') }}</div>
                            <div class="cashier-variant-sub">{{ __('cashier.refund.lookup_sub') }}</div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeRefundLookup()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>
                    <label class="field">
                        <input type="text"
                               data-refund-lookup-input
                               class="pos-input"
                               x-model="refundLookupQuery"
                               @input="_refundLookupDebounced()"
                               autocomplete="off"
                               spellcheck="false"
                               placeholder="{{ __('cashier.refund.lookup_placeholder') }}">
                    </label>

                    <div class="cashier-refund-results">
                        <template x-for="s in refundLookupResults" :key="s.id">
                            <button type="button"
                                    class="cashier-refund-result"
                                    @click="pickRefundSale(s)">
                                <div class="cashier-refund-result-meta">
                                    <div class="cashier-refund-result-num mono" x-text="s.number"></div>
                                    <div class="cashier-refund-result-sub">
                                        <span x-text="s.customer || @js(__('cashier.customer.walk_in'))"></span>
                                        <template x-if="s.sale_datetime">
                                            <span class="ms-2 fg-tertiary" x-text="_formatDate(s.sale_datetime)"></span>
                                        </template>
                                        <template x-if="s.status === 'partially_refunded'">
                                            <span class="ms-2 cashier-refund-partial-tag">{{ __('cashier.refund.partial_tag') }}</span>
                                        </template>
                                    </div>
                                </div>
                                <div class="cashier-refund-result-total num tnum" x-text="money(s.grand_total)"></div>
                            </button>
                        </template>

                        <div class="cashier-customer-empty"
                             x-show="!refundLookupLoading && refundLookupResults.length === 0" x-cloak>
                            {{ __('cashier.refund.lookup_empty') }}
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- ── Refund modal ──────────────────────────────────────
             Two-pane: left = sale lines with per-line qty + restock,
             right = reason / refund-to / notes + totals. Defaults to
             a one-click full refund (all remaining qty, restock=on,
             original-method as refund-to). The cashier clamps qty per
             line if they're only refunding part. --}}
        <div class="scrim overlay-host"
             x-show="refundOpen" x-cloak
             @click.self="closeRefund()"
             @keydown.escape.window="if (refundOpen) closeRefund()">
            <div class="modal-card cashier-refund-card" role="dialog" aria-modal="true">
                <div class="modal-body">
                    <div class="cashier-customer-head">
                        <div class="cashier-variant-title">
                            <div class="text-base font-semibold"
                                 x-text="@js(__('cashier.refund.title')) + (refundSale ? ' — ' + refundSale.number : '')"></div>
                            <div class="cashier-variant-sub">{{ __('cashier.refund.sub') }}</div>
                        </div>
                        <button type="button" class="cashier-icon-btn" @click="closeRefund()" aria-label="{{ __('cashier.pay.cancel') }}">
                            <x-icon name="x" class="w-5 h-5" />
                        </button>
                    </div>

                    <div class="cashier-refund-grid">
                        {{-- LEFT: line picker --}}
                        <div class="cashier-refund-lines">
                            <div class="cashier-refund-lines-head">
                                <span class="cashier-refund-col-name">{{ __('cashier.refund.col_item') }}</span>
                                <span class="cashier-refund-col-qty num">{{ __('cashier.refund.col_qty') }}</span>
                                <span class="cashier-refund-col-price num">{{ __('cashier.refund.col_unit_price') }}</span>
                                <span class="cashier-refund-col-total num">{{ __('cashier.refund.col_line_total') }}</span>
                            </div>
                            <template x-for="(r, idx) in refundRows" :key="r.id">
                                <div class="cashier-refund-line">
                                    <div class="cashier-refund-line-meta">
                                        <div class="cashier-refund-line-name" x-text="r.name"></div>
                                        <div class="cashier-refund-line-sub mono">
                                            <span x-text="r.sku"></span>
                                            <template x-if="r.variant">
                                                <span> · <span x-text="r.variant"></span></span>
                                            </template>
                                            <span class="fg-tertiary ms-2"
                                                  x-text="@js(__('cashier.refund.remaining_n', ['n' => '__N__'])).replace('__N__', _fmtQty(r.remaining))"></span>
                                        </div>
                                    </div>
                                    <div class="cashier-refund-line-qty">
                                        <div class="cashier-line-qty">
                                            <button type="button" class="cashier-step" @click="refundDecrement(r)" aria-label="−">
                                                <x-icon name="minus" class="w-3 h-3" />
                                            </button>
                                            <input type="number"
                                                   class="cashier-qty-value cashier-qty-input num tnum"
                                                   :value="r.refundQty"
                                                   @change="setRefundQty(r, $event.target.value); $event.target.value = r.refundQty"
                                                   step="any"
                                                   min="0"
                                                   :max="r.remaining"
                                                   aria-label="Refund quantity">
                                            <button type="button" class="cashier-step" @click="refundIncrement(r)" aria-label="+">
                                                <x-icon name="plus" class="w-3 h-3" />
                                            </button>
                                        </div>
                                    </div>
                                    <div class="cashier-refund-line-price num tnum" x-text="money(r.unit_price)"></div>
                                    <div class="cashier-refund-line-total num tnum"
                                         x-text="money(refundLineTotal(r))"></div>
                                </div>
                            </template>
                        </div>

                        {{-- RIGHT: reason + method + notes + totals --}}
                        <div class="cashier-refund-side">
                            <label class="field">
                                <span class="field-label is-required">{{ __('cashier.refund.reason') }}</span>
                                {{-- Options come from x-for, so re-sync TomSelect whenever the
                                     list (or the selected id) changes. --}}
                                <select class="pos-input"
                                        x-data="enhancedSelect()"
                                        x-effect="refundReasons.length, syncOptions(refundReasonId)"
                                        x-model.number="refundReasonId">
                                    <option value="">{{ __('cashier.refund.reason_placeholder') }}</option>
                                    <template x-for="r in refundReasons" :key="r.id">
                                        <option :value="r.id" x-text="r.name"></option>
                                    </template>
                                </select>
                            </label>

                            <label class="field">
                                <span class="field-label">{{ __('cashier.refund.method') }}</span>
                                <select class="pos-input"
                                        x-data="enhancedSelect()"
                                        x-effect="refundMethods.length, syncOptions(refundMethodId)"
                                        x-model.number="refundMethodId">
                                    <option value="">{{ __('cashier.refund.method_placeholder') }}</option>
                                    <template x-for="m in refundMethods" :key="m.id">
                                        <option :value="m.id" x-text="m.name"></option>
                                    </template>
                                </select>
                            </label>

                            <label class="field-toggle">
                                <input type="checkbox" x-model="refundRestock">
                                <span>{{ __('cashier.refund.restock') }}</span>
                            </label>

                            <label class="field">
                                <span class="field-label">{{ __('cashier.refund.notes') }}</span>
                                <textarea class="pos-input" rows="2" maxlength="2000"
                                          x-model="refundNotes"
                                          placeholder="{{ __('cashier.refund.notes_placeholder') }}"></textarea>
                            </label>

                            <div class="cashier-refund-totals">
                                <div class="cashier-refund-totals-row">
                                    <span class="fg-tertiary">{{ __('cashier.refund.totals_subtotal') }}</span>
                                    <span class="num tnum" x-text="money(refundTotals.subtotal)"></span>
                                </div>
                                <div class="cashier-refund-totals-row">
                                    <span class="fg-tertiary">{{ __('cashier.refund.totals_tax') }}</span>
                                    <span class="num tnum" x-text="money(refundTotals.tax)"></span>
                                </div>
                                <div class="cashier-refund-totals-row cashier-refund-totals-grand">
                                    <span class="font-semibold">{{ __('cashier.refund.totals_grand') }}</span>
                                    <span class="num tnum font-semibold" x-text="money(refundTotals.grand)"></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-foot">
                    <button type="button"
                            class="pos-btn pos-btn-sm pos-btn-ghost"
                            :disabled="refundSubmitting"
                            @click="closeRefund()">
                        {{ __('cashier.pay.cancel') }}
                    </button>
                    <button type="button"
                            class="pos-btn pos-btn-sm pos-btn-primary"
                            :disabled="!canSubmitRefund || refundSubmitting"
                            @click="submitRefund()">
                        <svg x-show="refundSubmitting" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                        </svg>
                        <x-icon name="check" class="w-4 h-4" x-show="!refundSubmitting" x-cloak />
                        <span x-text="refundSubmitting ? @js(__('cashier.refund.submitting')) : @js(__('cashier.refund.submit'))"></span>
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Refund success overlay ────────────────────────────── --}}
        <div class="scrim overlay-host cashier-success-scrim"
             x-show="refundSuccessOpen" x-cloak
             @click.self="refundSuccessOpen = false"
             @keydown.escape.window="if (refundSuccessOpen) refundSuccessOpen = false">
            <div class="modal-card cashier-success-card" role="alertdialog" aria-modal="true">
                <div class="cashier-success-icon">
                    <x-icon name="check" class="w-10 h-10" />
                </div>
                <div class="cashier-success-title">{{ __('cashier.refund.success_title') }}</div>
                <div class="cashier-success-number mono" x-text="refundSuccess?.number ?? ''"></div>
                <div class="cashier-success-amount num tnum" x-text="money(refundSuccess?.grand_total ?? 0)"></div>
                <div class="cashier-success-change">
                    {{ __('cashier.refund.success_sale_prefix') }}
                    <span class="mono" x-text="refundSuccess?.sale_number ?? ''"></span>
                </div>
                <div class="cashier-success-actions">
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-primary"
                            @click="refundSuccessOpen = false">
                        {{ __('cashier.refund.success_done') }}
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Success overlay ─────────────────────────────────────
             `@click.self` so a click on the inner card (or its buttons)
             doesn't bubble up and dismiss the overlay before the cashier
             can decide whether to view/print the receipt. Escape still
             closes; the "New sale" button explicitly closes too. --}}
        <div class="scrim overlay-host cashier-success-scrim"
             x-show="successOpen" x-cloak
             @click.self="successOpen = false"
             @keydown.escape.window="if (successOpen) successOpen = false"
             {{-- Rebuild-free keyboard shortcuts: Alpine .window listeners
                  work even while focus sits in the background search/scan
                  input (payment completion auto-refocuses it). Gated on
                  successOpen and preventDefault is INSIDE the guard, so
                  normal typing of p/n elsewhere is never blocked. No Vite
                  build needed — this ships with the Blade view itself. --}}
             @keydown.p.window="if (successOpen) { $event.preventDefault(); (successSale?.offline && successSale?.receipt) ? printOfflineReceipt() : printSaleReceipt(); }"
             @keydown.n.window="if (successOpen) { $event.preventDefault(); successOpen = false; }">
            <div class="modal-card cashier-success-card" role="alertdialog" aria-modal="true">
                <div class="cashier-success-icon">
                    <x-icon name="check" class="w-10 h-10" />
                </div>
                <div class="cashier-success-title">{{ __('cashier.success.title') }}</div>
                <div class="cashier-success-number mono" x-text="successSale?.number ?? ''"></div>
                <div class="cashier-success-amount num tnum" x-text="money(successSale?.grand_total ?? 0)"></div>
                <div class="cashier-success-change" x-show="(parseFloat(successSale?.change_returned) || 0) > 0" x-cloak>
                    {{ __('cashier.success.change') }}
                    <span class="num tnum" x-text="money(successSale?.change_returned ?? 0)"></span>
                </div>
                <div class="cashier-success-actions cashier-success-actions--sale">
                    {{-- "Print receipt" drives the hardware print bridge
                         (WebUSB thermal → browser-print fallback), parking
                         a failed print in the queue. "View receipt" opens
                         the receipt page without auto-printing so the
                         cashier can show it on screen. Both need a synced
                         sale id, so they're shown only for an ONLINE sale. --}}
                    <a :href="receiptUrl()" target="_blank" class="pos-btn pos-btn-sm pos-btn-ghost"
                       x-show="successSale?.id" x-cloak>
                        <x-icon name="receipt" class="w-4 h-4" />
                        {{ __('cashier.success.view') }}
                    </a>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost"
                            x-show="successSale?.id" x-cloak
                            :disabled="printingReceipt"
                            @click="printSaleReceipt()">
                        <svg x-show="printingReceipt" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                        </svg>
                        <template x-if="!printingReceipt"><x-icon name="printer" class="w-4 h-4" /></template>
                        {{ __('cashier.success.print') }}
                        <span class="cashier-kbd">P</span>
                    </button>
                    @can('whatsapp.send_receipt')
                        <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost"
                                x-show="successSale?.id" x-cloak :disabled="sendingWhatsApp"
                                @click="sendSaleWhatsApp()">
                            <x-icon name="external" class="w-4 h-4" />
                            <span x-text="sendingWhatsApp ? @js(__('whatsapp.actions.sending')) : @js(__('whatsapp.actions.send'))"></span>
                        </button>
                    @endcan

                    {{-- OFFLINE counterparts. The receipt is composed
                         client-side from the cart snapshot (offline-sync
                         doc §13) — no server id needed — so the cashier can
                         still hand the customer a paper receipt at the
                         counter. Shown only when there's a snapshot to
                         render. --}}
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost"
                            x-show="successSale?.offline && successSale?.receipt" x-cloak
                            @click="viewOfflineReceipt()">
                        <x-icon name="receipt" class="w-4 h-4" />
                        {{ __('cashier.success.view') }}
                    </button>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost"
                            x-show="successSale?.offline && successSale?.receipt" x-cloak
                            :disabled="printingReceipt"
                            @click="printOfflineReceipt()">
                        <svg x-show="printingReceipt" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/>
                        </svg>
                        <template x-if="!printingReceipt"><x-icon name="printer" class="w-4 h-4" /></template>
                        {{ __('cashier.success.print') }}
                        <span class="cashier-kbd">P</span>
                    </button>
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-primary"
                            x-ref="successNewSaleBtn"
                            @click="successOpen = false">
                        {{ __('cashier.success.new') }}
                        <span class="cashier-kbd cashier-kbd-on-accent">N</span>
                    </button>
                </div>
            </div>
        </div>
        {{-- ── Shelf location details ──────────────────────────────────────
             "Where is the ibuprofen?" mid-sale. The tile shows the pick face;
             this shows every place the SKU is kept at this store — rack,
             godown, fridge, locked cabinet — without leaving the cart. --}}
        <div class="scrim overlay-host"
             x-show="locationsPanel" x-cloak
             @click.self="locationsPanel = false"
             @keydown.escape.window="if (locationsPanel) locationsPanel = false">
            <div class="modal-card prod-loc-modal" role="dialog" aria-modal="true">
                <div class="modal-head">
                    <div>
                        <div class="modal-title">{{ __('products.locations.details.title') }}</div>
                        <div class="modal-sub" x-text="locationsProduct"></div>
                    </div>
                    <button type="button" class="modal-x" @click="locationsPanel = false"
                            aria-label="{{ __('products.locations.details.close') }}">
                        <x-icon name="x" class="w-4 h-4" />
                    </button>
                </div>

                <div class="modal-body">
                    <ul class="prod-loc-list">
                        <template x-for="(loc, i) in locationsRows" :key="i">
                            <li class="prod-loc-list-item" :class="{ 'is-primary': loc.is_primary }">
                                <div class="prod-loc-list-head">
                                    <span class="prod-loc-chip" x-text="loc.label || '—'"></span>
                                    <span class="prod-loc-list-kind" x-text="loc.kind"></span>
                                    <template x-if="loc.is_primary">
                                        <span class="prod-badge prod-badge-positive">{{ __('products.locations.primary') }}</span>
                                    </template>
                                </div>
                                <template x-if="loc.note">
                                    <p class="prod-loc-list-note" x-text="loc.note"></p>
                                </template>
                            </li>
                        </template>
                    </ul>
                </div>

                <div class="modal-foot">
                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="locationsPanel = false">
                        {{ __('products.locations.details.close') }}
                    </button>
                </div>
            </div>
        </div>

        {{-- ── Calculator modal ────────────────────────────────────────── --}}
        <div class="scrim overlay-host"
             x-data="calculator()"
             @open-calculator.window="open = true"
             x-show="open" x-cloak
             @click.self="open = false"
             @keydown.window="handleKey($event)"
             @keydown.escape.window="if (open) open = false">

            <div class="modal-card calc-card" role="dialog" aria-modal="true">
                <div class="calc-head">
                    <h3 class="calc-title">{{ __('Calculator') }}</h3>
                    <button type="button" class="cashier-icon-btn calc-close" @click="open = false" aria-label="{{ __('Close') }}">
                        <x-icon name="x" class="w-4 h-4"/>
                    </button>
                </div>

                <div class="calc-screen">
                    <div class="calc-expr" x-text="liveExpr" x-show="liveExpr" x-cloak></div>
                    <div class="calc-display" x-text="display"></div>
                </div>

                <div class="calc-grid">
                    <button type="button" class="calc-key calc-key-op" @click="press('C')">C</button>
                    <button type="button" class="calc-key calc-key-op" @click="press('CE')">CE</button>
                    <button type="button" class="calc-key calc-key-op" @click="press('/')">&divide;</button>
                    <button type="button" class="calc-key calc-key-op" @click="press('*')">&times;</button>

                    <button type="button" class="calc-key" @click="press(7)">7</button>
                    <button type="button" class="calc-key" @click="press(8)">8</button>
                    <button type="button" class="calc-key" @click="press(9)">9</button>
                    <button type="button" class="calc-key calc-key-op" @click="press('-')">&minus;</button>

                    <button type="button" class="calc-key" @click="press(4)">4</button>
                    <button type="button" class="calc-key" @click="press(5)">5</button>
                    <button type="button" class="calc-key" @click="press(6)">6</button>
                    <button type="button" class="calc-key calc-key-op" @click="press('+')">+</button>

                    <button type="button" class="calc-key" @click="press(1)">1</button>
                    <button type="button" class="calc-key" @click="press(2)">2</button>
                    <button type="button" class="calc-key" @click="press(3)">3</button>
                    <button type="button" class="calc-key calc-key-eq" @click="press('=')">=</button>

                    <button type="button" class="calc-key calc-key-zero" @click="press(0)">0</button>
                    <button type="button" class="calc-key" @click="press('.')">.</button>
                </div>

                {{-- History — most recent first; tap a row to reuse its result. --}}
                <div class="calc-history">
                    <div class="calc-history-head">
                        <span class="calc-history-title">{{ __('History') }}</span>
                        <button type="button" class="calc-history-clear" @click="clearHistory()" x-show="history.length" x-cloak>
                            {{ __('Clear') }}
                        </button>
                    </div>
                    <div class="calc-history-list">
                        <template x-for="(h, i) in history" :key="i">
                            <button type="button" class="calc-history-item" @click="useHistory(h)" :title="@js(__('Use this result'))">
                                <span class="calc-history-expr" x-text="h.expr"></span>
                            </button>
                        </template>
                        <div class="calc-history-empty" x-show="!history.length" x-cloak>{{ __('No calculations yet') }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ── Shift gate (Slices A + B) ─────────────────────────────────
         Blocking overlay over the cashier. Step 1 (Slice B): pick the
         terminal this device runs, when the store has terminals and
         none is bound. Step 2 (Slice A): open a shift when the store
         enforces shifts. Bypass-permission holders can skip the shift.
         The denomination helper + "use yesterday's close" land in Slice C. --}}
    @if (($shiftGate['needsTerminal'] ?? false) || (($shiftGate['enforce'] ?? false) && ! ($shiftGate['hasOpen'] ?? false)))
    <div class="scrim overlay-host cashier-shift-gate"
         x-data="shiftGate({
            openUrl:       @js($shiftGate['openUrl']),
            canBypass:     @js($shiftGate['canBypass']),
            reloadUrl:     @js(route('cashier.index')),
            needsTerminal: @js($shiftGate['needsTerminal'] ?? false),
            terminalUrl:   @js($shiftGate['terminalUrl'] ?? null),
            terminals:     @js($shiftGate['terminals'] ?? []),
            currentTerminalId: @js($shiftGate['currentTerminalId'] ?? null),
            denominations: @js($shiftGate['denominations'] ?? []),
         })"
         x-show="visible" x-cloak>
        <div class="modal-card cashier-shift-gate-card" role="alertdialog" aria-modal="true">

            {{-- Step 1 — terminal selection (Slice B) --}}
            <template x-if="mode === 'terminal'">
                <div>
                    <div class="cashier-shift-gate-head">
                        <span class="cashier-shift-gate-icon"><x-icon name="pos" class="w-6 h-6" /></span>
                        <div>
                            <div class="cashier-shift-gate-title">{{ __('shifts.gate.terminal_title') }}</div>
                            <div class="cashier-shift-gate-sub">{{ __('shifts.gate.terminal_sub') }}</div>
                        </div>
                    </div>

                    <form class="form-stack" @submit.prevent="selectTerminal()">
                        <p class="field-help" x-show="!terminals.length">{{ __('terminals.select.none_available') }}</p>
                        <div class="field">
                            <label class="field-label" for="gate-terminal">{{ __('shifts.gate.terminal_label') }}</label>
                            {{-- `terminals` is server-rendered and never changes, so this
                                 effect fires exactly once — during the select's own directive
                                 pass, BEFORE Alpine renders the x-for beneath it. Without the
                                 $nextTick, syncOptions() reads an empty option list and the
                                 dropdown opens blank. --}}
                            <select id="gate-terminal" class="pos-input"
                                    x-data="enhancedSelect()"
                                    x-effect="terminals.length, $nextTick(() => syncOptions(terminalId))"
                                    x-model.number="terminalId" x-ref="terminalSelect">
                                <template x-for="t in terminals" :key="t.id">
                                    <option :value="t.id" x-text="t.code ? (t.name + ' (' + t.code + ')') : t.name"></option>
                                </template>
                            </select>
                        </div>

                        <div class="cashier-shift-gate-actions">
                            <button type="submit" class="pos-btn pos-btn-primary" :disabled="submitting || !terminalId">
                                <span x-show="!submitting">{{ __('shifts.gate.terminal_continue') }}</span>
                                <span x-show="submitting" x-cloak>{{ __('shifts.gate.starting') }}</span>
                            </button>
                        </div>

                        {{-- The gate covers the whole cashier screen and has no dismiss.
                             Someone who opened /cashier by mistake, or who isn't ready to
                             bind this device to a till, needs a way back out. --}}
                        <a href="{{ route('admin.dashboard') }}" class="cashier-shift-gate-back">
                            <x-icon name="back" class="w-4 h-4" />
                            {{ __('shifts.gate.leave') }}
                        </a>
                    </form>
                </div>
            </template>

            {{-- Step 2 — open shift (Slice A) --}}
            <template x-if="mode === 'shift'">
                <div>
                    <div class="cashier-shift-gate-head">
                        <span class="cashier-shift-gate-icon"><x-icon name="lock" class="w-6 h-6" /></span>
                        <div>
                            <div class="cashier-shift-gate-title">{{ __('shifts.gate.title') }}</div>
                            <div class="cashier-shift-gate-sub">{{ __('shifts.gate.sub') }}</div>
                        </div>
                    </div>

                    <form class="form-stack" @submit.prevent="submit()" novalidate>
                        <template x-if="terminals.length">
                            <div class="field">
                                <label class="field-label" for="shift-terminal">{{ __('shifts.gate.terminal_label') }}</label>
                                <select id="shift-terminal" class="pos-input"
                                        x-data="enhancedSelect()"
                                        x-effect="terminals.length, $nextTick(() => syncOptions(terminalId))"
                                        x-model.number="terminalId" x-ref="terminalSelect">
                                    <template x-for="t in terminals" :key="t.id">
                                        <option :value="t.id" x-text="t.code ? (t.name + ' (' + t.code + ')') : t.name"></option>
                                    </template>
                                </select>
                            </div>
                        </template>
                        <div class="field">
                            <label class="field-label" for="gate-opening-cash">{{ __('shifts.fields.opening_cash') }}</label>
                            <input id="gate-opening-cash"
                                   type="number" step="0.01" min="0" inputmode="decimal"
                                   class="pos-input num tnum"
                                   x-model="openingCash"
                                   x-ref="openingCash"
                                   placeholder="0.00">
                        </div>

                        {{-- Denomination helper (Slice C) — count the drawer
                             and push the total into the field above. --}}
                        <div class="denom-helper" x-show="denoms.length" x-cloak>
                            <button type="button" class="denom-toggle" @click="denomOpen = !denomOpen" :aria-expanded="denomOpen">
                                <x-icon name="chevron" class="w-4 h-4 denom-chevron" />
                                <span>{{ __('shifts.denom.toggle') }}</span>
                            </button>
                            <div class="denom-body" x-show="denomOpen" x-cloak>
                                <div class="denom-grid">
                                    <template x-for="d in denoms" :key="d">
                                        <div class="denom-row">
                                            <span class="denom-face tnum" x-text="$formatMoney(d)"></span>
                                            <span class="denom-x">×</span>
                                            <input type="number" min="0" step="1" inputmode="numeric"
                                                   class="pos-input denom-count num tnum"
                                                   x-model.number="denomCounts[d]"
                                                   placeholder="0">
                                            <span class="denom-sub tnum" x-text="$formatMoney(denomSubtotal(d))"></span>
                                        </div>
                                    </template>
                                </div>
                                <div class="denom-total">
                                    <span class="denom-total-label">{{ __('shifts.denom.total') }}</span>
                                    <span class="denom-total-value tnum" x-text="$formatMoney(denomTotal)"></span>
                                    <button type="button" class="pos-btn pos-btn-sm pos-btn-ghost" @click="applyDenomTotal()">
                                        {{ __('shifts.denom.use_total') }}
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="field">
                            <label class="field-label" for="gate-notes">{{ __('shifts.fields.notes') }}</label>
                            <input id="gate-notes" type="text" maxlength="1000" class="pos-input" x-model="notes">
                        </div>

                        <div class="cashier-shift-gate-actions">
                            <button type="submit" class="pos-btn pos-btn-primary" :disabled="submitting">
                                <span x-show="!submitting">{{ __('shifts.actions.start_shift') }}</span>
                                <span x-show="submitting" x-cloak>{{ __('shifts.gate.starting') }}</span>
                            </button>
                            <template x-if="canBypass">
                                <button type="button" class="pos-btn pos-btn-ghost" :disabled="submitting" @click="bypass()">
                                    {{ __('shifts.gate.sell_without') }}
                                </button>
                            </template>
                        </div>

                        <a href="{{ route('admin.dashboard') }}" class="cashier-shift-gate-back">
                            <x-icon name="back" class="w-4 h-4" />
                            {{ __('shifts.gate.leave') }}
                        </a>
                    </form>
                </div>
            </template>
        </div>
    </div>
   
    
    @endif
</x-cashier-layout>
