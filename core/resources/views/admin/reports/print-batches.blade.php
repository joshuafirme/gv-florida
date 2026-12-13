@extends('admin.layouts.app')

@section('panel')
    <section class="report-print">
        @include('admin.partials.report-document-header', [
            'reportDate' => $date,
            'reportDateFrom' => $dateFrom,
            'reportDateTo' => $dateTo,
            'reportSubject' => isset($admin) ? 'Cashier: ' . $admin->name : null,
            'reportFilters' => $active_filter_labels,
        ])
        <dl class="report-print__totals">
            <div><dt>Transactions</dt><dd>{{ number_format($summary['transaction_count']) }}</dd></div>
            <div><dt>Print Batches</dt><dd>{{ number_format($batchCount) }}</dd></div>
            <div><dt>Transactions per Batch</dt><dd>{{ $batchSize }}</dd></div>
            <div><dt>Period Net Collection</dt><dd>{{ showAmount($summary['net_collection']) }}</dd></div>
        </dl>
        <form action="{{ route($pdfRoute) }}" method="GET" target="_blank" class="report-print__form">
            @foreach ($parameters as $name => $value)
                @if ($value !== null && $value !== '')
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endif
            @endforeach
            <label for="reportPrintBatch">Print Batch</label>
            <input type="number" id="reportPrintBatch" name="batch" value="1" min="1" max="{{ $batchCount }}" required>
            <span id="reportPrintRange" aria-live="polite">Transactions 1-{{ min($batchSize, $summary['transaction_count']) }} of {{ number_format($summary['transaction_count']) }}</span>
            <button class="btn btn--primary" type="submit"><i class="las la-print"></i> Print Batch</button>
        </form>
        <div class="report-print__actions">
            <a class="btn btn-light" href="{{ route($backRoute, $parameters) }}"><i class="las la-arrow-left"></i> Back to Report</a>
            @if ($csvRoute)
                <a class="btn btn-outline--primary" href="{{ route($csvRoute, $parameters) }}"><i class="las la-download"></i> Download CSV</a>
            @endif
        </div>
    </section>
@endsection

@push('style')
    <style>
        @include('admin.partials.report-document-header-styles')
        .report-print { padding: 20px; background: #fff; }
        .report-print__totals { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 20px; padding: 20px 0; margin: 0; border-bottom: 1px solid #dfe2e7; }
        .report-print__totals dt { color: #606975; font-size: 12px; }
        .report-print__totals dd { margin: 6px 0 0; color: #17202d; font-size: 18px; font-weight: 600; overflow-wrap: anywhere; }
        .report-print__form, .report-print__actions { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin-top: 20px; }
        .report-print__form label { margin: 0; }
        .report-print__form input { width: 100px; height: 40px; padding: 8px; border: 1px solid #cfd4dc; border-radius: 4px; }
        .report-print__form span { color: #606975; font-size: 13px; }
        @media (max-width: 767px) {
            .report-print { padding: 14px; }
            .report-print__totals { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .report-print__form span { flex-basis: 100%; }
        }
    </style>
@endpush

@push('script')
    <script>
        (() => {
            const input = document.getElementById('reportPrintBatch');
            const range = document.getElementById('reportPrintRange');
            const size = @json($batchSize);
            const total = @json($summary['transaction_count']);
            input.addEventListener('input', () => {
                if (input.validity.valid) {
                    const first = (Number(input.value) - 1) * size + 1;
                    const last = Math.min(Number(input.value) * size, total);
                    range.textContent = `Transactions ${first.toLocaleString()}-${last.toLocaleString()} of ${total.toLocaleString()}`;
                }
            });
        })();
    </script>
@endpush
