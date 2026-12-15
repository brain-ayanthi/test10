@php
    // `$public` — rendered by the no-login /r/{token} viewer. Masks the
    // customer's contact details and drops the admin "Back" tool. Defaults
    // false so the admin receipt + thermal print callers are unaffected.
    $public = $public ?? false;
    // `$receiptUrl` — the sale's no-login public-receipt URL, encoded into
    // the QR when `receipt_show_qr` is on. Null when the caller didn't mint
    // a link (e.g. QR toggle off), so the QR block simply doesn't render.
    $receiptUrl = $receiptUrl ?? null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('sales.receipt.title', ['number' => $sale->number]) }}</title>
    {{-- Inline the receipt stylesheet rather than going through Vite —
         this is a print-only page rendered occasionally; a 4KB inline
         <style> beats a separate request + manifest dependency. --}}
    <style>{!! file_get_contents(resource_path('css/receipt.css')) !!}</style>
    <style>
        /* Keep the existing receipt typography; align the four item values. */
        .rcpt-item-columns {
            display: grid;
            column-gap: 3px;
            font-size: 10.5px;
            font-variant-numeric: tabular-nums;
        }
        .rcpt-item-columns > span {
            min-width: 0;
            text-align: right;
            overflow-wrap: anywhere;
        }
        .rcpt-item-columns-head { font-weight: 400; }
        .rcpt-item-values { grid-column: 1 / -1; }
        .rcpt-item-stacked { font-size: 10.5px; }
        .rcpt-item-stacked > div { display: flex; justify-content: space-between; gap: 8px; }
        .rcpt-item-stacked > div > span:last-child { min-width: 0; text-align: right; overflow-wrap: anywhere; }
        .receipt-paper-a4 .rcpt-item-columns, .receipt-paper-a4 .rcpt-item-stacked { font-size: 12px; }
        /* Match the native thermal receipt's monospaced text and meta order. */
        .receipt, .receipt-paper-a4 .receipt { font-family: ui-monospace, "SF Mono", Menlo, Consolas, monospace; }
        .rcpt-meta { display: flex; flex-direction: column; opacity: 1; }
        .rcpt-meta strong { font-size: 11px; font-weight: 700; }
        .rcpt-item-name { font-weight: 400; }

        /* Every summary row uses the sale-number font size and bold weight. */
        .rcpt-totals.rcpt-summary { font-size: 11px; font-weight: 700; gap: 3px; }
        .rcpt-summary > div { flex-wrap: wrap; column-gap: 8px; row-gap: 2px; }
        .rcpt-summary > div > span:first-child { min-width: 0; max-width: 100%; overflow-wrap: anywhere; }
        .rcpt-summary > div > span:last-child { flex: 0 0 auto; max-width: 100%; margin-left: auto; text-align: right; overflow-wrap: anywhere; }
        .rcpt-summary .rcpt-summary-strong, .rcpt-summary .rcpt-summary-emphasis { font-size: inherit; font-weight: inherit; }
        .rcpt-summary .rcpt-tax-incl { font-size: inherit; opacity: 1; }
        .rcpt-summary .rcpt-total { border-top: 0; margin-top: 0; padding-top: 0; }
        .rcpt-summary .rcpt-summary-divider { border-top: 1px dashed #888; padding-top: 5px; margin-top: 4px; }
        .receipt-paper-a4 .rcpt-meta strong, .receipt-paper-a4 .rcpt-totals.rcpt-summary { font-size: 12.5px; }
    </style>
</head>
<body class="receipt-body receipt-paper-{{ $paper }}">

    {{-- Toolbar — visible on screen, hidden when printing. The Print
         button works on every browser; downloads as PDF if the user picks
         "Save as PDF" in their print dialog. --}}
    <div class="receipt-toolbar" role="toolbar">
        @unless ($public)
            <a href="{{ url()->previous() }}" class="receipt-tool-btn">← {{ __('sales.receipt.back') }}</a>
        @endunless
        <span class="receipt-tool-spacer"></span>
        <button type="button" class="receipt-tool-btn" onclick="window.print()">🖨 {{ __('sales.receipt.print') }}</button>
    </div>

    <div class="receipt {{ $paper === 'a4' ? 'receipt-a4' : 'receipt-thermal' }}">
        @if ($company->receipt_show_logo && $company->logo_url)
            <div class="rcpt-logo-img"><img src="{{ $company->logo_url }}" alt=""></div>
        @elseif ($company->receipt_show_logo)
            <div class="rcpt-logo">{{ $company->display_app_name }}</div>
        @endif

        {{-- Store identity --}}
        <div class="rcpt-store">
            <div class="rcpt-store-name">{{ $sale->store->name }}</div>
            @php
                $addrLines = array_filter([
                    trim((string) ($sale->store->address_line1 ?? '')),
                    trim((string) ($sale->store->address_line2 ?? '')),
                    trim(implode(', ', array_filter([
                        $sale->store->city ?? null,
                        $sale->store->state ?? null,
                        $sale->store->postal_code ?? null,
                    ]))),
                ]);
            @endphp
            @foreach ($addrLines as $line)
                <div class="rcpt-store-addr">{{ $line }}</div>
            @endforeach
            @if ($sale->store->phone)
                <div class="rcpt-store-addr">{{ $sale->store->phone }}</div>
            @endif
            {{-- Tax registration lives on `company`, not `stores`
                 (single tax-ID per business, not per location). --}}
            @if ($company->tax_registration_number)
                <div class="rcpt-store-tax">{{ __('sales.receipt.gstin') }}: {{ $company->tax_registration_number }}</div>
            @endif
        </div>

        @if (trim((string) $company->receipt_header) !== '')
            <div class="rcpt-header">{{ $company->receipt_header }}</div>
        @endif

        <div class="rcpt-rule"></div>
        <div class="rcpt-meta">
            <div><strong>{{ $sale->number }}</strong></div>
            <div>{{ format_datetime($sale->sale_datetime ?? $sale->created_at) }}</div>
        </div>

        @if ($company->receipt_show_customer && $sale->customer)
            <div class="rcpt-line">
                {{ __('sales.receipt.customer') }}: {{ $sale->customer->name }}
                {{-- On the public /r/{token} page the phone is masked to
                     the last 4 digits so a shared link never leaks a full
                     contact number (docs/features/whatsapp-receipts.md §11.2). --}}
                @if ($sale->customer->phone)
                    @php $ph = (string) $sale->customer->phone; @endphp
                    · {{ $public && mb_strlen($ph) > 4 ? '••••'.mb_substr($ph, -4) : $ph }}
                @endif
            </div>
        @endif
        @if ($company->receipt_show_cashier && $sale->cashier)
            <div class="rcpt-line">{{ __('sales.receipt.cashier') }}: {{ $sale->cashier->name }}</div>
        @endif

        <div class="rcpt-rule"></div>

        {{-- Items list --}}
        @php
            // Size the four columns from saved values. On narrow paper, use
            // individually labelled values if they cannot fit without wrapping.
            $receiptQuantity = static function ($value) {
                $quantity = (string) ($value ?? '0');
                if (str_contains($quantity, '.')) {
                    $quantity = rtrim(rtrim($quantity, '0'), '.');
                }
                return $quantity !== '' && $quantity !== '-' ? $quantity : '0';
            };
            $receiptDisplayWidth = static function ($value) {
                $value = (string) $value;
                return function_exists('mb_strwidth') ? mb_strwidth($value) : strlen($value);
            };
            $receiptColumnWidths = [5, 3, 5, 6]; // Price, Qty, Disc., Amount
            foreach ($sale->items as $widthItem) {
                $widthValues = [
                    format_money($widthItem->unit_price),
                    $receiptQuantity($widthItem->quantity),
                    format_money($widthItem->discount_amount ?? 0),
                    format_money($widthItem->line_total),
                ];
                foreach ($widthValues as $i => $value) {
                    $receiptColumnWidths[$i] = max($receiptColumnWidths[$i], $receiptDisplayWidth($value));
                }
            }
            $receiptColumnBudget = match ($paper) {
                '58mm' => 30,
                'a4' => 80,
                default => 40,
            };
            $receiptColumnsFit = array_sum($receiptColumnWidths) + 3 <= $receiptColumnBudget;
            $receiptColumnStyle = 'grid-template-columns: '.implode(' ', array_map(
                static fn ($width) => 'minmax(0, '.$width.'fr)', $receiptColumnWidths
            )).';';
        @endphp
        <div class="rcpt-items">
            @if (count($sale->items) > 0 && $receiptColumnsFit)
                <div class="rcpt-item-columns rcpt-item-columns-head" style="{{ $receiptColumnStyle }}">
                    <span>Price</span><span>Qty</span><span>Disc.</span><span>Amount</span>
                </div>
            @endif
            @foreach ($sale->items as $item)
                <div class="rcpt-item">
                    <span class="rcpt-item-name">
                        {{ $item->product_name_snapshot ?: $item->product?->name }}
                        @if ($item->variant?->label)
                            <span class="rcpt-item-variant">· {{ $item->variant->label }}</span>
                        @endif
                    </span>
                    @php
                        // The receipt shows stored values; it does not reprice the sale.
                        $receiptLine = [
                            format_money($item->unit_price),
                            $receiptQuantity($item->quantity),
                            format_money($item->discount_amount ?? 0),
                            format_money($item->line_total),
                        ];
                    @endphp
                    @if ($receiptColumnsFit)
                        <div class="rcpt-item-columns rcpt-item-values" style="{{ $receiptColumnStyle }}">
                            @foreach ($receiptLine as $cell)
                                <span>{{ $cell }}</span>
                            @endforeach
                        </div>
                    @else
                        <div class="rcpt-item-values rcpt-item-stacked">
                            <div><span>Price</span><span>{{ $receiptLine[0] }}</span></div>
                            <div><span>Qty</span><span>{{ $receiptLine[1] }}</span></div>
                            <div><span>Disc.</span><span>{{ $receiptLine[2] }}</span></div>
                            <div><span>Amount</span><span>{{ $receiptLine[3] }}</span></div>
                        </div>
                    @endif
                    @if ($company->receipt_show_sku && ($sku = $item->sku_snapshot ?: $item->product?->sku))
                        <span class="rcpt-item-code">{{ __('sales.receipt.sku') }}: {{ $sku }}</span>
                    @endif
                    @if ($company->receipt_show_hsn && ($hsn = $item->hsn_snapshot ?: $item->product?->hsn_code))
                        <span class="rcpt-item-code">{{ __('sales.receipt.hsn') }}: {{ $hsn }}</span>
                    @endif
                    {{-- Per-line tax. "(incl.)" suffix when the tax was
                         extracted from the unit price rather than added
                         on top — read from the line's TaxBreakdown
                         snapshot so the suffix stays correct even if the
                         tax group flips inclusive later. --}}
                    @if ((float) $item->tax_amount > 0)
                        <span class="rcpt-item-tax">
                            {{ __('sales.receipt.tax') }} {{ format_money($item->tax_amount) }}
                            @if (! empty($item->tax_breakdown['is_inclusive']))
                                <span class="rcpt-item-tax-incl">{{ __('sales.totals.tax_incl_suffix') }}</span>
                            @endif
                        </span>
                    @endif
                    @if ($item->notes)
                        <span class="rcpt-item-note">{{ $item->notes }}</span>
                    @endif
                    {{-- Kit components — printed inline so the customer's
                         receipt enumerates what's inside the bundle. --}}
                    @if ($item->product && $item->product->type === 'kit' && $item->product->kitItems->isNotEmpty())
                        @foreach ($item->product->kitItems as $k)
                            <span class="rcpt-item-note rcpt-item-kit">
                                + {{ rtrim(rtrim((string) $k->quantity, '0'), '.') }}× {{ $k->component?->name ?: '—' }}@if ($k->variant?->label) · {{ $k->variant->label }}@endif
                            </span>
                        @endforeach
                    @endif
                </div>
            @endforeach
        </div>

        <div class="rcpt-rule"></div>

        @php
            // Pre-discount gross subtotal = sum of (qty × unit_price)
            // across every line. Sale row stores POST-discount net + tax,
            // so we add the discount back to recover the figure the
            // cashier saw. Math then reads:
            //   Subtotal − Discount = Total
            $grossSubtotal = bcadd(
                bcadd((string) $sale->subtotal, (string) $sale->tax_total, 4),
                (string) $sale->discount_total,
                4
            );

            // Loyalty redemption travels INSIDE discount_total (§9.3), but
            // the shopper should see what their points did, not a single
            // lumped "Discount". Split it back out for display.
            $loyaltyValue  = (string) ($sale->loyalty_value_redeemed ?? '0');
            $loyaltyPoints = (int) ($sale->loyalty_points_redeemed ?? 0);
            $cashierDiscount = bcsub((string) $sale->discount_total, $loyaltyValue, 4);
            if (bccomp($cashierDiscount, '0', 4) < 0) {
                $cashierDiscount = '0';
            }

            // Read each stored payment separately. Do not infer cash received
            // from paid_total: it excludes change. Null tender remains unknown.
            $receiptPayments = [];
            $receiptTenders = [];
            $receiptPaymentTypes = [];
            $receiptMultiplePayments = count($sale->payments) > 1;
            foreach ($sale->payments as $payment) {
                $methodName = trim((string) ($payment->paymentMethod?->name ?? $payment->method_code ?? ''));
                $methodName = $methodName !== '' ? $methodName : 'Other';
                if (! in_array($methodName, $receiptPaymentTypes, true)) {
                    $receiptPaymentTypes[] = $methodName;
                }
                $tender = $payment->tendered_amount ?? null;
                // Retain the paid-by-method detail for split payments or
                // when no tendered amount was recorded.
                if ($receiptMultiplePayments || $tender === null) {
                    $receiptPayments[] = [$methodName, format_money($payment->amount)];
                }
                $tenderLabel = $receiptMultiplePayments ? 'Tendered ('.$methodName.')' : 'Tendered';
                $receiptTenders[] = [$tenderLabel, $tender === null ? 'N/A' : format_money($tender)];
            }
            if ($receiptTenders === []) {
                $paidTotal = $sale->paid_total ?? null;
                $receiptTenders[] = ['Tendered', $paidTotal !== null && (float) $paidTotal === 0.0 ? format_money(0) : 'N/A'];
            }
            $receiptDue = $sale->balance_due ?? null;
            $receiptHasDue = $receiptDue !== null && (float) $receiptDue > 0;
            if ($receiptHasDue && ! in_array('Credit', $receiptPaymentTypes, true)) {
                $receiptPaymentTypes[] = 'Credit';
            }
            $receiptSaleType = $receiptPaymentTypes !== [] ? implode(' / ', $receiptPaymentTypes) : 'N/A';
            $receiptChange = $sale->change_returned ?? null;
            $receiptBalance = $receiptChange === null ? 'N/A' : format_money($receiptChange);
        @endphp
        <div class="rcpt-totals rcpt-summary">
            <div class="rcpt-summary-strong"><span>{{ __('sales.receipt.subtotal') }}</span><span>{{ format_money($grossSubtotal) }}</span></div>
            <div class="rcpt-summary-strong"><span>{{ __('sales.receipt.discount') }}</span><span>@if (bccomp($cashierDiscount, '0', 4) > 0)−@endif{{ format_money($cashierDiscount) }}</span></div>

            @if ($loyaltyPoints > 0)
                <div>
                    <span>{{ __('sales.receipt.points_redeemed', ['points' => number_format($loyaltyPoints)]) }}</span>
                    <span>−{{ format_money($loyaltyValue) }}</span>
                </div>
            @endif

            @if ((float) $sale->tax_total > 0)
                <div class="rcpt-tax-incl"><span>{{ __('sales.receipt.tax_already_included') }}</span><span>{{ format_money($sale->tax_total) }}</span></div>
            @endif

            @if ((float) ($sale->additional_charges_total ?? 0) > 0)
                <div><span>{{ __('sales.receipt.charges') }}</span><span>{{ format_money($sale->additional_charges_total) }}</span></div>
            @endif

            @if ((float) ($sale->rounding_adjustment ?? 0) !== 0.0)
                <div><span>{{ __('sales.receipt.rounding') }}</span><span>{{ format_money($sale->rounding_adjustment) }}</span></div>
            @endif

            <div class="rcpt-total rcpt-summary-emphasis"><span>Grand Total</span><span>{{ format_money($sale->grand_total) }}</span></div>

            @foreach ($receiptPayments as [$label, $value])
                <div><span>{{ $label }}</span><span>{{ $value }}</span></div>
            @endforeach
            @foreach ($receiptTenders as [$label, $value])
                <div class="rcpt-summary-strong"><span>{{ $label }}</span><span>{{ $value }}</span></div>
            @endforeach
            <div class="rcpt-summary-emphasis"><span>Balance</span><span>{{ $receiptBalance }}</span></div>
            @if ($receiptHasDue)
                <div class="rcpt-summary-strong"><span>Balance Due</span><span>{{ format_money($receiptDue) }}</span></div>
            @endif
            <div class="rcpt-summary-divider"><span>Sale Type</span><span>{{ $receiptSaleType }}</span></div>
            <div><span>Total Items</span><span>{{ count($sale->items) }}</span></div>
        </div>

        {{-- Loyalty stamp — what this sale did to the shopper's points.
             The whole reason a customer joins the programme, so it gets its
             own block rather than a totals line. Reads the ledger rows the
             sale wrote: the last one carries the resulting balance. --}}
        @php
            $loyaltyRows  = $sale->customer_id ? $sale->loyaltyLedger : collect();
            $earnedRow    = $loyaltyRows->firstWhere('type', \App\Models\CustomerCreditTransaction::TYPE_POINTS_EARN);
            $pointsEarned = (int) ($earnedRow->points ?? 0);
            $pointsAfter  = $loyaltyRows->last()?->balance_after_points;
        @endphp
        @if ($pointsEarned > 0 || $loyaltyPoints > 0)
            <div class="rcpt-rule"></div>
            <div class="rcpt-loyalty">
                @if ($pointsEarned > 0)
                    <div><span>{{ __('sales.receipt.points_earned') }}</span><span>{{ number_format($pointsEarned) }}</span></div>
                @endif
                @if ($pointsAfter !== null)
                    <div><span>{{ __('sales.receipt.points_balance') }}</span><span>{{ number_format((int) $pointsAfter) }}</span></div>
                @endif
            </div>
        @endif

        {{-- HSN-wise tax summary — the block a GST tax invoice needs below
             the totals. One row per HSN code with its taxable value and
             tax; the per-component amounts (CGST / SGST / …) print beneath.
             Aggregation lives in the shared ReceiptHsnSummary helper so the
             thermal receipt prints the identical figures. --}}
        @if ($company->receipt_show_hsn_summary)
            @php $hsnSummary = \App\Support\ReceiptHsnSummary::build($sale); @endphp
            @if (count($hsnSummary))
                <div class="rcpt-rule"></div>
                <div class="rcpt-hsn">
                    <div class="rcpt-hsn-title">{{ __('sales.receipt.hsn_summary') }}</div>
                    <div class="rcpt-hsn-head">
                        <span>{{ __('sales.receipt.hsn_col_code') }}</span>
                        <span>{{ __('sales.receipt.hsn_col_taxable') }}</span>
                        <span>{{ __('sales.receipt.hsn_col_tax') }}</span>
                    </div>
                    @foreach ($hsnSummary as $row)
                        <div class="rcpt-hsn-row">
                            <span>{{ $row['hsn'] }}</span>
                            <span>{{ format_money($row['taxable']) }}</span>
                            <span>{{ format_money($row['tax']) }}</span>
                        </div>
                        @foreach ($row['components'] as $c)
                            <div class="rcpt-hsn-comp">
                                <span>{{ $c['name'] }}</span>
                                <span>{{ format_money($c['amount']) }}</span>
                            </div>
                        @endforeach
                    @endforeach
                </div>
            @endif
        @endif

        <div class="rcpt-rule"></div>

        @if (trim((string) $company->receipt_footer) !== '')
            <div class="rcpt-footer">{{ $company->receipt_footer }}</div>
        @endif

        {{-- Real Code 128 barcode of the sale number (picqer SVG). The QR
             remains a stub pending a QR generator. --}}
        @if ($company->receipt_show_barcode)
            <x-receipt-barcode :value="$sale->number" />
            <div class="rcpt-barcode-number mono">{{ $sale->number }}</div>
        @endif

        @if ($company->receipt_show_qr && $receiptUrl)
            <div class="rcpt-qr">
                <x-receipt-qr :url="$receiptUrl" />
                <div class="rcpt-qr-caption">{{ __('sales.receipt.qr_caption') }}</div>
            </div>
        @endif

        @if (trim((string) $company->receipt_return_policy) !== '')
            <div class="rcpt-return">{{ $company->receipt_return_policy }}</div>
        @endif
    </div>

    @if ($auto)
        {{-- `data-auto-print` is what the receipt test asserts on — the
             Print button's own `onclick` also contains `window.print()`,
             so we need a marker that's unique to the autoprint path. --}}
        <script data-auto-print>
            // Auto-print on load — the success overlay's "Print receipt"
            // link sends `?print=1`. Run after one tick so the browser
            // has rendered the page before pulling up its print dialog.
            window.addEventListener('load', () => setTimeout(() => window.print(), 250));
        </script>
    @endif
</body>
</html>
