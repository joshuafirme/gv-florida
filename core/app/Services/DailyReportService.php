<?php

namespace App\Services;

use App\Models\CashierTransactionEvent;
use App\Support\BusinessTime;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

class DailyReportService
{
    public const PAGE_SIZE = 50;

    private const ACTIVITY_STATUSES = [
        'sold' => 'Sold',
        'rebooked' => 'Rebooked',
        'seat_changed' => 'Seat Changed',
        'upgraded' => 'Upgraded',
        'downgraded' => 'Downgraded',
        'transferred' => 'Transferred',
        'management_transferred' => 'Management Transferred',
        'cancelled' => 'Cancelled',
        'voided' => 'Voided',
        'refunded' => 'Refunded',
        'discount_override' => 'Discount Override',
        'validated' => 'Validated',
    ];

    public function __construct(
        private readonly CashierTransactionRecorder $transactionRecorder,
        private readonly CashierDashboardService $dashboardService
    ) {
    }

    public function forDate(CarbonInterface $date, array $filters = []): array
    {
        return $this->forPeriod($date, $date, $filters);
    }

    public function forPeriod(
        CarbonInterface $dateFrom,
        CarbonInterface $dateTo,
        array $filters = [],
        ?int $printBatch = null
    ): array {
        return $this->buildReport($dateFrom, $dateTo, $filters, printBatch: $printBatch);
    }

    public function paginatedForPeriod(
        CarbonInterface $dateFrom,
        CarbonInterface $dateTo,
        array $filters = [],
        int $perPage = self::PAGE_SIZE,
        int $page = 1
    ): array {
        return $this->buildReport($dateFrom, $dateTo, $filters, max(1, min($perPage, 100)), max($page, 1));
    }

    private function buildReport(
        CarbonInterface $dateFrom,
        CarbonInterface $dateTo,
        array $filters,
        ?int $perPage = null,
        int $page = 1,
        ?int $printBatch = null
    ): array {
        $periodStart = BusinessTime::parse($dateFrom)->startOfDay();
        $periodEnd = BusinessTime::parse($dateTo)->endOfDay();
        $this->transactionRecorder->backfillAllForPeriod($periodStart, $periodEnd);
        $filters = $this->normalizeFilters($filters);
        $query = CashierTransactionEvent::query()
            ->bookingTransactions()
            ->reportableForPeriod($periodStart, $periodEnd)
            ->leftJoin('admins as report_admins', 'report_admins.id', '=', 'cashier_transaction_events.admin_id');
        $processorLabel = $this->processorLabelSql($query);

        // Only distinct filter values and grouped totals are loaded for the full period.
        $optionRows = (clone $query)->select('cashier_transaction_events.admin_id')
            ->selectRaw("{$processorLabel} AS processed_by_label")
            ->selectRaw("TRIM(COALESCE(cashier_transaction_events.source, '')) AS source")
            ->selectRaw("TRIM(COALESCE(cashier_transaction_events.payment_method, '')) AS payment_method")
            ->distinct()->toBase()->get();
        $filterOptions = $this->filterOptions($optionRows);
        $this->applyFilters($query, $filters, $processorLabel);
        $aggregates = (clone $query)
            ->select('cashier_transaction_events.status', 'cashier_transaction_events.admin_id')
            ->selectRaw("{$processorLabel} AS processed_by_label")
            ->selectRaw("TRIM(COALESCE(cashier_transaction_events.source, '')) AS source")
            ->selectRaw('COUNT(*) AS event_count, SUM(amount) AS amount, SUM(discount_amount) AS discount_amount,
                SUM(surcharge_amount) AS surcharge_amount,
                SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS positive_amount,
                SUM(CASE WHEN amount < 0 THEN amount ELSE 0 END) AS negative_amount')
            ->groupBy('cashier_transaction_events.status', 'cashier_transaction_events.admin_id')
            ->groupByRaw($processorLabel)
            ->groupByRaw("TRIM(COALESCE(cashier_transaction_events.source, ''))")
            ->toBase()->get();
        $report = $this->compileAggregates($aggregates);
        $query->select('cashier_transaction_events.*')
            ->with([
                'admin:id,name,username',
                'bookedTicket.trip.route',
                'bookedTicket.drop',
            ])
            ->orderByRaw("CASE WHEN reference_no IS NULL OR reference_no = '' THEN 1 ELSE 0 END")
            ->orderBy('reference_no')
            ->orderBy('cashier_transaction_events.id');
        if ($perPage !== null) {
            $transactions = $query->paginate($perPage, ['cashier_transaction_events.*'], 'page', $page, $report['summary']['transaction_count']);
            $this->dashboardService->applyDynamicKmPosts($transactions->getCollection());
        } else {
            $transactions = LazyCollection::make(function () use ($query, $printBatch) {
                if ($printBatch !== null) {
                    yield from $this->dashboardService->applyDynamicKmPosts($query
                        ->offset((max(1, $printBatch) - 1) * CashierDashboardService::PRINT_BATCH_SIZE)
                        ->limit(CashierDashboardService::PRINT_BATCH_SIZE)->get());

                    return;
                }
                foreach ($query->lazy(200)->chunk(200) as $batch) {
                    foreach ($this->dashboardService->applyDynamicKmPosts(collect($batch->all())) as $transaction) {
                        yield $transaction;
                    }
                }
            });
        }

        return array_merge(
            [
                'transactions' => $transactions,
                'filters' => $filters,
                'filter_options' => $filterOptions,
                'active_filter_labels' => $this->activeFilterLabels($filters, $filterOptions),
            ],
            $report
        );
    }

    private function processorLabelSql(Builder $query): string
    {
        $snapshotLabel = $query->getQuery()->getGrammar()->wrap('cashier_transaction_events.snapshot->processed_by');

        return "COALESCE(NULLIF(TRIM(report_admins.name), ''), NULLIF(TRIM(report_admins.username), ''),
            NULLIF(TRIM({$snapshotLabel}), ''), CASE cashier_transaction_events.source
            WHEN 'Online' THEN 'Online' WHEN 'Kiosk' THEN 'Kiosk' ELSE 'Counter' END)";
    }

    private function applyFilters(Builder $query, array $filters, string $processorLabel): void
    {
        foreach (['transaction_type' => 'status', 'source' => 'source', 'payment_method' => 'payment_method'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->whereRaw("LOWER(TRIM(cashier_transaction_events.{$column})) = LOWER(?)", [$filters[$filter]]);
            }
        }

        if (str_starts_with($filters['processed_by'], 'admin:') && ctype_digit(substr($filters['processed_by'], 6))) {
            $query->where('cashier_transaction_events.admin_id', (int) substr($filters['processed_by'], 6));
        } elseif (str_starts_with($filters['processed_by'], 'channel:')) {
            $query->whereNull('cashier_transaction_events.admin_id')
                ->whereRaw("{$processorLabel} = ?", [substr($filters['processed_by'], 8)]);
        } elseif ($filters['processed_by'] !== '') {
            $query->whereRaw('1 = 0');
        }
    }

    private function compileAggregates(Collection $aggregates): array
    {
        $cashiers = $aggregates->groupBy(fn ($row) => $this->processedByKey($row))
            ->map(fn (Collection $rows) => [
                'cashier' => $this->processedByLabel($rows->first()) ?: 'Unassigned',
                'summary' => $this->dashboardService->summarizeAggregates($rows),
            ])->sortBy(fn ($row) => strtolower($row['cashier']))->values();
        $channels = $aggregates->where('status', 'Sold')
            ->groupBy(fn ($row) => $row->source ?: 'Unspecified')
            ->map(fn (Collection $rows, string $channel) => [
                'channel' => $channel,
                'tickets' => (int) $rows->sum('event_count'),
                'amount' => (float) $rows->sum('amount'),
            ])->sortBy(fn ($row) => strtolower($row['channel']))->values();
        $activity = collect(self::ACTIVITY_STATUSES)->mapWithKeys(fn ($status, $key) => [
            $key => (int) $aggregates->where('status', $status)->sum('event_count'),
        ])->all();
        $activity['transfers'] = (int) $aggregates->whereIn('status', TicketTransferService::TRANSACTION_STATUSES)->sum('event_count');

        return [
            'summary' => $this->dashboardService->summarizeAggregates($aggregates),
            'cashier_collections' => $cashiers,
            'channel_collections' => $channels,
            'activity' => $activity,
        ];
    }

    public function filterTransactions(Collection $transactions, array $filters): Collection
    {
        $filters = $this->normalizeFilters($filters);

        return $transactions
            ->filter(function ($transaction) use ($filters) {
                if ($filters['transaction_type'] !== ''
                    && strcasecmp((string) $transaction->status, $filters['transaction_type']) !== 0) {
                    return false;
                }

                if ($filters['source'] !== ''
                    && strcasecmp(trim((string) $transaction->source), $filters['source']) !== 0) {
                    return false;
                }

                if ($filters['processed_by'] !== ''
                    && $this->processedByKey($transaction) !== $filters['processed_by']) {
                    return false;
                }

                return $filters['payment_method'] === ''
                    || strcasecmp(trim((string) $transaction->payment_method), $filters['payment_method']) === 0;
            })
            ->values();
    }

    public function compile(Collection $transactions): array
    {
        $cashierCollections = $transactions
            ->groupBy(fn ($transaction) => $this->processedByKey($transaction) ?: 'channel:Unassigned')
            ->map(function (Collection $cashierTransactions) {
                $first = $cashierTransactions->first();

                return [
                    'cashier' => $this->processedByLabel($first) ?: 'Unassigned',
                    'summary' => $this->dashboardService->summarize($cashierTransactions),
                ];
            })
            ->sortBy(fn (array $row) => strtolower($row['cashier']))
            ->values();

        $channelCollections = $transactions
            ->where('status', 'Sold')
            ->groupBy(fn ($transaction) => trim((string) ($transaction->source ?: 'Unspecified')))
            ->map(function (Collection $channelTransactions, string $channel) {
                return [
                    'channel' => $channel,
                    'tickets' => $channelTransactions->count(),
                    'amount' => (float) $channelTransactions->sum('amount'),
                ];
            })
            ->sortBy(fn (array $row) => strtolower($row['channel']))
            ->values();

        $activity = collect(self::ACTIVITY_STATUSES)
            ->mapWithKeys(fn (string $status, string $key) => [
                $key => $transactions->where('status', $status)->count(),
            ])
            ->all();
        $activity['transfers'] = collect(TicketTransferService::TRANSACTION_STATUSES)
            ->sum(fn (string $status) => $transactions->where('status', $status)->count());

        return [
            'summary' => $this->dashboardService->summarize($transactions),
            'cashier_collections' => $cashierCollections,
            'channel_collections' => $channelCollections,
            'activity' => $activity,
        ];
    }

    private function normalizeFilters(array $filters): array
    {
        return collect([
            'transaction_type' => '',
            'source' => '',
            'processed_by' => '',
            'payment_method' => '',
        ])->mapWithKeys(fn ($default, $key) => [
            $key => trim((string) ($filters[$key] ?? $default)),
        ])->all();
    }

    private function filterOptions(Collection $transactions): array
    {
        $processedBy = $transactions
            ->map(fn ($transaction) => [
                'value' => $this->processedByKey($transaction),
                'label' => $this->processedByLabel($transaction),
            ])
            ->filter(fn (array $option) => $option['value'] !== '' && $option['label'] !== '')
            ->unique('value')
            ->sortBy(fn (array $option) => strtolower($option['label']))
            ->values();

        return [
            'transaction_types' => collect(self::ACTIVITY_STATUSES)->values(),
            'sources' => $this->distinctValues($transactions, 'source'),
            'processed_by' => $processedBy,
            'payment_methods' => $this->distinctValues($transactions, 'payment_method'),
        ];
    }

    private function distinctValues(Collection $transactions, string $field): Collection
    {
        return $transactions
            ->pluck($field)
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique(fn (string $value) => strtolower($value))
            ->sortBy(fn (string $value) => strtolower($value))
            ->values();
    }

    private function processedByKey($transaction): string
    {
        if ($transaction->admin_id) {
            return 'admin:' . $transaction->admin_id;
        }

        $label = $this->processedByLabel($transaction);

        return $label === '' ? '' : 'channel:' . $label;
    }

    private function processedByLabel($transaction): string
    {
        if (isset($transaction->processed_by_label)) {
            return trim((string) $transaction->processed_by_label);
        }

        return trim((string) (
            $transaction->admin?->name
            ?: $transaction->admin?->username
            ?: data_get($transaction, 'snapshot.processed_by')
            ?: $transaction->source
            ?: 'Counter'
        ));
    }

    private function activeFilterLabels(array $filters, array $options): array
    {
        $processedBy = $options['processed_by']->firstWhere('value', $filters['processed_by']);

        return array_filter([
            'Transaction Type' => $filters['transaction_type'] === 'Discount Override'
                ? 'Discount Applied'
                : $filters['transaction_type'],
            'Source' => $filters['source'],
            'Processed By' => $processedBy['label'] ?? '',
            'Payment Method' => $filters['payment_method'],
        ], fn ($value) => $value !== '');
    }

}
