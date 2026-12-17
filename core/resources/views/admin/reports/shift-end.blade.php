@extends('admin.layouts.app')

@section('panel')
    <div class="shift-report-card">
        @include('admin.partials.report-document-header', [
            'reportTitle' => 'Shift End Report',
            'reportDate' => $date,
            'reportDateFrom' => $dateFrom,
            'reportDateTo' => $dateTo,
            'reportDateLabel' => 'Report period',
            'reportSubject' => 'Cashier: ' . $admin->name,
        ])

        <section class="shift-report-section">
            <h3>Summary</h3>
            <div class="table-responsive">
                <table class="shift-summary-table">
                    <thead>
                        <tr>
                            <th>Cashier</th>
                            <th class="text-end">Tickets</th>
                            <th class="text-end">Gross Sales</th>
                            <th class="text-end">Discounts</th>
                            <th class="text-end">Surcharges</th>
                            <th class="text-end">Refunds</th>
                            <th class="text-end">Voids</th>
                            <th class="text-end">Net Collection</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>{{ $admin->name }}</td>
                            <td class="text-end">{{ $summary['tickets'] }}</td>
                            <td class="text-end">{{ showAmount($summary['gross_sales']) }}</td>
                            <td class="text-end">{{ showAmount($summary['discounts']) }}</td>
                            <td class="text-end">{{ showAmount($summary['surcharges']) }}</td>
                            <td class="text-end {{ $summary['refunds'] > 0 ? 'shift-negative' : '' }}">
                                {{ $summary['refunds'] > 0 ? '-' : '' }}{{ showAmount($summary['refunds']) }}
                            </td>
                            <td class="text-end {{ $summary['voids'] > 0 ? 'shift-negative' : '' }}">
                                {{ $summary['voids'] > 0 ? '-' : '' }}{{ showAmount($summary['voids']) }}
                            </td>
                            <td class="text-end"><strong>{{ $summary['net_collection'] < 0 ? '-' : '' }}{{ showAmount(abs($summary['net_collection'])) }}</strong></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="shift-report-section">
            <h3>Detail &middot; Transactions</h3>
            <div class="table-responsive shift-detail-scroll">
                <table class="shift-detail-table">
                    <colgroup>
                        <col width="10%" style="width: 10%">
                        <col width="4%" style="width: 4%">
                        <col width="7%" style="width: 7%">
                        <col width="8%" style="width: 8%">
                        <col width="10%" style="width: 10%">
                        <col width="10%" style="width: 10%">
                        <col width="4%" style="width: 4%">
                        <col width="7%" style="width: 7%">
                        <col width="8.5%" style="width: 8.5%">
                        <col width="7.5%" style="width: 7.5%">
                        <col width="8%" style="width: 8%">
                        <col width="16%" style="width: 16%">
                    </colgroup>
                    <thead>
                        <tr>
                            <th><span class="shift-column-label">Transaction<br>Date &amp; Time</span></th>
                            <th><span class="shift-column-label">Source</span></th>
                            <th><span class="shift-column-label">Reference<br>No.</span></th>
                            <th><span class="shift-column-label">Passenger</span></th>
                            <th><span class="shift-column-label">Departure</span></th>
                            <th><span class="shift-column-label">Trip</span></th>
                            <th><span class="shift-column-label">Seat<br>No.</span></th>
                            <th><span class="shift-column-label">Drop-Off</span></th>
                            <th class="text-end"><span class="shift-column-label">Payment<br>Details</span></th>
                            <th class="text-end"><span class="shift-column-label">Discount /<br>Refund</span></th>
                            <th><span class="shift-column-label">Status</span></th>
                            <th><span class="shift-column-label">Reason</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($transactions as $transaction)
                            @php
                                $statusClass = match ($transaction->status) {
                                    'Sold' => 'sold',
                                    'Rebooked', 'Seat Changed' => 'rebooked',
                                    'Upgraded', 'Downgraded', 'Transferred', 'Management Transferred' => 'transferred',
                                    'Cancelled' => 'cancelled',
                                    'Voided' => 'voided',
                                    'Refunded' => 'refunded',
                                    'Discount Override' => 'discount-override',
                                    'Validated' => 'validated',
                                    default => 'neutral',
                                };
                                $amount = (float) $transaction->amount;
                                $adjustmentAmount = in_array($transaction->status, ['Discount Override', 'Refunded'], true)
                                    || ($transaction->status === 'Management Transferred' && $amount < 0)
                                    ? abs($amount)
                                    : 0;
                            @endphp
                            <tr>
                                <td class="transaction-datetime">
                                    <strong>{{ $transaction->processed_at->format('M j, Y h:i A') }}</strong>
                                </td>
                                <td>{{ $transaction->source ?: '-' }}</td>
                                <td><strong class="shift-reference">{{ $transaction->reference_no ?: '-' }}</strong></td>
                                <td>
                                    <strong>{{ $transaction->passenger_name ?: 'Guest' }}</strong>
                                    <small>
                                        {{ $transaction->passenger_type ?: 'Regular' }}
                                        @if ($transaction->passenger_id)
                                            &middot; ID {{ $transaction->passenger_id }}
                                        @endif
                                    </small>
                                </td>
                                <td class="transaction-datetime">
                                    <strong>{{ $transaction->journey_date?->format('M j, Y') ?: '-' }} {{ $transaction->departure_time ? date('h:i A', strtotime($transaction->departure_time)) : '-' }}</strong>
                                </td>
                                <td>
                                    <strong>{{ $transaction->trip_class ?: '-' }}</strong>
                                    <small>{{ $transaction->trip_route ?: '-' }}</small>
                                </td>
                                <td><strong>{{ formatSeatLabel($transaction->seat_no) ?: '-' }}</strong></td>
                                <td>
                                    <strong>{{ $transaction->km_post_label ?: ($transaction->drop_off ?: '-') }}</strong>
                                    @if ($transaction->km_post_label && $transaction->drop_off)
                                        <small>{{ $transaction->drop_off }}</small>
                                    @endif
                                </td>
                                <td class="text-end payment-details-cell">
                                    @if ($transaction->hasReportPaymentMovement())
                                        <strong class="amount-cell {{ $amount < 0 ? 'shift-negative' : '' }}">
                                            {{ $amount < 0 ? '-' : '' }}{{ showAmount(abs($amount)) }}
                                        </strong>
                                        <small>{{ $transaction->payment_method ?: '-' }}</small>
                                    @endif
                                </td>
                                <td class="text-end {{ $adjustmentAmount > 0 ? 'shift-negative' : '' }}">
                                    {{ $adjustmentAmount > 0 ? '-' . showAmount($adjustmentAmount) : '-' }}
                                </td>
                                <td><span class="shift-status shift-status--{{ $statusClass }}">{{ $transaction->status_label }}</span></td>
                                <td>@include('admin.partials.transaction-reason', ['transaction' => $transaction])</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="12" class="shift-empty">No cashier transactions were recorded for this period.</td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="8"><strong>Period Total &middot; {{ $summary['transaction_count'] }} transactions</strong></td>
                            <td class="text-end"><strong>{{ $summary['net_collection'] < 0 ? '-' : '' }}{{ showAmount(abs($summary['net_collection'])) }}</strong></td>
                            <td colspan="3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <div class="shift-report-pagination">
                <span>{{ $transactions->firstItem() ?? 0 }}-{{ $transactions->lastItem() ?? 0 }} of {{ $transactions->total() }} transactions</span>
                {{ paginateLinks($transactions) }}
            </div>
        </section>

        <footer class="shift-report-footer">
            Gross Sales includes ticket collections, surcharges, and transfer upgrade add-fares. Net Collection deducts refunds, management transfer credits, and voids.
        </footer>
    </div>
@endsection

@push('breadcrumb-plugins')
    <div class="shift-report-controls">
        <form action="{{ route('admin.report.shift.end') }}" method="GET" id="shiftPeriodForm">
            <label class="shift-report-controls__field" for="shiftReportPeriod">
                <span>Period</span>
                <select id="shiftReportPeriod" name="period" data-today="{{ now()->format('Y-m-d') }}">
                    <option value="daily" @selected($period === 'daily')>Daily</option>
                    <option value="weekly" @selected($period === 'weekly')>Weekly</option>
                    <option value="monthly" @selected($period === 'monthly')>Monthly</option>
                    <option value="custom" @selected($period === 'custom')>Custom</option>
                </select>
            </label>
            <label class="shift-report-controls__field" for="shiftReportDateFrom">
                <span>Start Date</span>
                <input type="date" id="shiftReportDateFrom" name="date_from"
                    value="{{ $dateFrom->format('Y-m-d') }}" max="{{ now()->format('Y-m-d') }}" required>
            </label>
            <label class="shift-report-controls__field" for="shiftReportDateTo">
                <span>End Date</span>
                <input type="date" id="shiftReportDateTo" name="date_to"
                    value="{{ $dateTo->format('Y-m-d') }}" min="{{ $dateFrom->format('Y-m-d') }}"
                    max="{{ now()->format('Y-m-d') }}" required>
            </label>
            <label class="shift-report-controls__field" for="shiftReportPageSize">
                <span>Rows</span>
                <select id="shiftReportPageSize" name="per_page">
                    @foreach ([25, 50, 100] as $pageSize)
                        <option value="{{ $pageSize }}" @selected($transactions->perPage() === $pageSize)>{{ $pageSize }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="btn btn--primary">
                <i class="las la-filter"></i> Apply
            </button>
        </form>
        <a class="btn btn--primary" target="_blank"
            href="{{ route('admin.report.shift.end.pdf', [
                'period' => $period,
                'date_from' => $dateFrom->format('Y-m-d'),
                'date_to' => $dateTo->format('Y-m-d'),
            ]) }}">
            <i class="las la-print"></i> Print Shift Report
        </a>
    </div>
@endpush

@push('style')
    <style>
        .shift-report-pagination { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; margin-top: 14px; }
        .shift-report-pagination > span { color: #606975; font-size: 12px; }
        @media print { .shift-report-pagination { display: none; } }
        .shift-report-controls {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .shift-report-controls form {
            display: flex;
            align-items: flex-end;
            gap: 8px;
        }

        .shift-report-controls__field {
            margin: 0;
        }

        .shift-report-controls__field span {
            display: block;
            margin-bottom: 3px;
            color: #505766;
            font-size: 10px;
            font-weight: 600;
        }

        .shift-report-controls input,
        .shift-report-controls select {
            width: 145px;
            height: 38px;
            padding: 7px 10px;
            background: #fff;
            border: 1px solid #d9dce3;
            border-radius: 7px;
            color: #303642;
            font-size: 12px;
        }

        .shift-report-controls select {
            width: 105px;
        }

        .shift-report-controls .btn {
            align-items: center;
            display: inline-flex;
            gap: 5px;
            height: 38px;
            justify-content: center;
            white-space: nowrap;
        }

        @media (max-width: 1199px) {
            .shift-report-controls,
            .shift-report-controls form {
                flex-wrap: wrap;
                justify-content: flex-end;
            }

            .shift-report-controls {
                width: 100%;
            }
        }

        .shift-report-card {
            padding: 18px 20px;
            background: #fff;
            border: 1px solid #e1e3e8;
            border-radius: 8px;
            color: #222936;
        }

        @include('admin.partials.report-document-header-styles')

        .shift-report-section {
            margin-top: 14px;
        }

        .shift-report-section h3 {
            margin: 0 0 5px;
            color: #303642;
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .shift-summary-table,
        .shift-detail-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
        }

        .shift-summary-table th,
        .shift-detail-table th {
            padding: 4px 5px;
            color: #fff;
            background: #d92378;
            border: 1px solid #e26ba1;
            font-weight: 600;
            white-space: nowrap;
        }

        .shift-summary-table td,
        .shift-detail-table td {
            padding: 4px 5px;
            border: 1px solid #dfe2e7;
            line-height: 1.2;
            vertical-align: top;
        }

        .shift-detail-table {
            min-width: 1500px;
            table-layout: fixed;
        }

        .shift-detail-table th,
        .shift-detail-table td {
            overflow-wrap: anywhere;
        }

        .shift-detail-table th {
            overflow-wrap: normal;
            word-break: normal;
        }

        .shift-column-label {
            display: block;
            line-height: 1.15;
            white-space: normal;
            color: #fff;
        }

        .transaction-datetime {
            white-space: nowrap;
        }

        .shift-detail-table tbody tr:nth-child(even) {
            background: #f8f9fa;
        }

        .shift-detail-table td small {
            display: block;
            margin-top: 1px;
            color: #78808e;
            font-size: 9px;
            line-height: 1.15;
        }

        .transaction-reason span {
            display: block;
        }

        .transaction-reason span + span {
            margin-top: 2px;
        }

        .shift-detail-table tfoot td {
            background: #e7e9ed;
        }

        .shift-reference {
            color: #d92378;
            font-size: 12px;
            font-family: monospace;
        }

        .amount-cell {
            display: block;
            font-weight: 600;
            white-space: nowrap;
        }

        .shift-negative {
            color: #c62828;
        }

        .shift-status {
            display: inline-flex;
            align-items: center;
            padding: 3px 7px;
            border: 1px solid;
            border-radius: 4px;
            font-size: 9px;
            line-height: 1.15;
            max-width: 100%;
            white-space: nowrap;
        }

        .shift-status--sold { color: #087a4b; background: #e9f8f0; border-color: #bce5cf; }
        .shift-status--rebooked { color: #1264a3; background: #e8f4fd; border-color: #bfdef4; }
        .shift-status--transferred { color: #0f6f75; background: #e8f8f8; border-color: #b8dfe1; }
        .shift-status--cancelled { color: #a15c00; background: #fff4df; border-color: #f0d59d; }
        .shift-status--voided { color: #812bb4; background: #f4eafa; border-color: #ddc1ec; }
        .shift-status--refunded { color: #b42318; background: #fff0ef; border-color: #f4c7c3; }
        .shift-status--discount-override { color: #a15c00; background: #fff7df; border-color: #efd69b; }
        .shift-status--validated { color: #087a4b; background: #e9f8f0; border-color: #bce5cf; }

        .shift-empty {
            padding: 35px !important;
            color: #7a818e;
            text-align: center;
        }

        .shift-report-footer {
            margin-top: 12px;
            color: #8a919e;
            font-size: 9px;
        }

        @media (max-width: 767px) {
            .shift-report-controls {
                align-items: stretch;
                flex-direction: column;
                width: 100%;
            }

            .shift-report-controls form {
                align-items: stretch;
                flex-direction: column;
                justify-content: stretch;
            }

            .shift-report-controls input,
            .shift-report-controls select,
            .shift-report-controls .btn {
                width: 100%;
            }

            .shift-report-card {
                padding: 16px 14px;
            }
        }

        @media print {
            @page {
                size: Letter landscape;
                margin: 10mm 14mm 12mm 18mm;
            }

            body {
                background: #fff !important;
                box-sizing: border-box;
                padding: 0 !important;
            }

            .sidebar,
            .navbar-wrapper,
            .breadcrumb,
            .shift-report-controls {
                display: none !important;
            }

            .page-wrapper,
            .body-wrapper,
            .bodywrapper__inner,
            .container-fluid {
                width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
            }

            .shift-report-card {
                padding: 0;
                border: 0;
            }

            .shift-report-section {
                margin-top: 7px;
            }

            .shift-report-section h3 {
                margin-bottom: 3px;
                font-size: 8px;
            }

            .shift-detail-scroll {
                overflow: visible !important;
            }

            .shift-detail-table {
                min-width: 0;
                font-size: 6.5px;
            }

            .shift-summary-table {
                font-size: 7px;
            }

            .shift-summary-table th,
            .shift-summary-table td,
            .shift-detail-table th,
            .shift-detail-table td {
                padding: 2px 3px;
                line-height: 1.1;
            }

            .shift-detail-table th {
                white-space: normal;
            }

            .shift-detail-table td small,
            .shift-status {
                font-size: 5.5px;
            }

            .shift-status {
                padding: 1.5px 3px;
            }

            .shift-report-footer {
                margin-top: 6px;
                font-size: 6px;
            }
        }
    </style>
@endpush

@push('script')
    <script>
        (function() {
            'use strict';

            const period = document.getElementById('shiftReportPeriod');
            const dateFrom = document.getElementById('shiftReportDateFrom');
            const dateTo = document.getElementById('shiftReportDateTo');

            if (!period || !dateFrom || !dateTo) {
                return;
            }

            const toInputDate = (date) => {
                const year = date.getFullYear();
                const month = String(date.getMonth() + 1).padStart(2, '0');
                const day = String(date.getDate()).padStart(2, '0');

                return `${year}-${month}-${day}`;
            };
            const parseDate = (value) => new Date(`${value}T00:00:00`);
            const syncLimits = () => {
                dateTo.min = dateFrom.value;
                dateFrom.max = dateTo.value || period.dataset.today;
            };

            period.addEventListener('change', function() {
                if (this.value === 'custom') {
                    return;
                }

                const today = parseDate(this.dataset.today);
                const start = new Date(today);

                if (this.value === 'weekly') {
                    const daysSinceMonday = (start.getDay() + 6) % 7;
                    start.setDate(start.getDate() - daysSinceMonday);
                } else if (this.value === 'monthly') {
                    start.setDate(1);
                }

                dateFrom.value = toInputDate(start);
                dateTo.value = toInputDate(today);
                syncLimits();
            });

            dateFrom.addEventListener('change', function() {
                period.value = 'custom';
                if (dateTo.value && this.value > dateTo.value) {
                    dateTo.value = this.value;
                }
                syncLimits();
            });

            dateTo.addEventListener('change', function() {
                period.value = 'custom';
                if (dateFrom.value && this.value < dateFrom.value) {
                    dateFrom.value = this.value;
                }
                syncLimits();
            });

            syncLimits();
        })();
    </script>
@endpush
