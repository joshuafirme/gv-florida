<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\CashierTransactionEvent;
use App\Support\BusinessTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

class CashierDashboardService
{
    public const PAGE_SIZE = 50;
    public const PRINT_BATCH_SIZE = 100;

    private const STATUS_LABELS = [
        'sold' => 'Sold',
        'rebooked' => 'Rebooked',
        'refunded' => 'Refunded',
        'voided' => 'Voided',
        'cancelled' => 'Cancelled',
    ];

    public function __construct(
        private readonly CashierTransactionRecorder $transactionRecorder,
        private readonly ?RouteStopService $routeStopService = null
    ) {
    }

    public function forDate(Admin $admin, CarbonInterface $date): array
    {
        return $this->forPeriod($admin, $date, $date);
    }

    public function forPeriod(
        Admin $admin,
        CarbonInterface $dateFrom,
        CarbonInterface $dateTo
    ): array {
        $periodStart = BusinessTime::parse($dateFrom)->startOfDay();
        $periodEnd = BusinessTime::parse($dateTo)->endOfDay();
        $this->transactionRecorder->backfillForPeriod($admin, $periodStart, $periodEnd);

        $transactions = CashierTransactionEvent::query()
            ->bookingTransactions()
            ->with(['bookedTicket.trip.route', 'bookedTicket.drop'])
            ->where('admin_id', $admin->id)
            ->reportableForPeriod($periodStart, $periodEnd)
            ->orderBy('processed_at')
            ->orderBy('id')
            ->get();
        $this->applyDynamicKmPosts($transactions);

        $newerStatusPriority = $this->statusPrioritySql('newer_events');
        $currentStatusPriority = $this->statusPrioritySql('cashier_transaction_events');

        $latestTransactions = CashierTransactionEvent::query()
            ->bookingTransactions()
            ->with(['bookedTicket.trip.route', 'bookedTicket.drop'])
            ->where('cashier_transaction_events.admin_id', $admin->id)
            ->reportableForPeriod($periodStart, $periodEnd)
            ->whereNotExists(function ($newerEvent) use ($newerStatusPriority, $currentStatusPriority) {
                $newerEvent
                    ->selectRaw('1')
                    ->from('cashier_transaction_events as newer_events')
                    ->whereColumn(
                        'newer_events.slip_series_number_id',
                        'cashier_transaction_events.slip_series_number_id'
                    )
                    ->where(function ($newer) use ($newerStatusPriority, $currentStatusPriority) {
                        $newer
                            ->whereColumn(
                                'newer_events.processed_at',
                                '>',
                                'cashier_transaction_events.processed_at'
                            )
                            ->orWhere(function ($sameTime) use ($newerStatusPriority, $currentStatusPriority) {
                                $sameTime
                                    ->whereColumn(
                                        'newer_events.processed_at',
                                        'cashier_transaction_events.processed_at'
                                    )
                                    ->where(function ($sameTimeOrder) use (
                                        $newerStatusPriority,
                                        $currentStatusPriority
                                    ) {
                                        $sameTimeOrder
                                            ->whereRaw("{$newerStatusPriority} > {$currentStatusPriority}")
                                            ->orWhere(function ($samePriority) use (
                                                $newerStatusPriority,
                                                $currentStatusPriority
                                            ) {
                                                $samePriority
                                                    ->whereRaw("{$newerStatusPriority} = {$currentStatusPriority}")
                                                    ->whereColumn(
                                                        'newer_events.id',
                                                        '>',
                                                        'cashier_transaction_events.id'
                                                    );
                                            });
                                    });
                            });
                    });
            })
            ->orderByDesc('processed_at')
            ->orderByDesc('id')
            ->get();
        $this->applyDynamicKmPosts($latestTransactions);

        return [
            'transactions' => $transactions,
            'summary' => $this->summarize($transactions),
            'status_metrics' => $this->statusMetrics($transactions, $latestTransactions),
            'latest_transactions' => $latestTransactions->take(5),
        ];
    }

    public function paginatedForPeriod(
        Admin $admin,
        CarbonInterface $dateFrom,
        CarbonInterface $dateTo,
        int $perPage = self::PAGE_SIZE,
        int $page = 1
    ): array {
        return $this->reportForPeriod($admin, $dateFrom, $dateTo, max(1, min($perPage, 100)), max(1, $page));
    }

    public function forPrintPeriod(Admin $admin, CarbonInterface $dateFrom, CarbonInterface $dateTo, int $batch = 1): array
    {
        return $this->reportForPeriod($admin, $dateFrom, $dateTo, printBatch: max(1, $batch));
    }

    private function reportForPeriod(
        Admin $admin,
        CarbonInterface $dateFrom,
        CarbonInterface $dateTo,
        ?int $perPage = null,
        int $page = 1,
        ?int $printBatch = null
    ): array {
        $start = BusinessTime::parse($dateFrom)->startOfDay();
        $end = BusinessTime::parse($dateTo)->endOfDay();
        $this->transactionRecorder->backfillForPeriod($admin, $start, $end);
        $query = CashierTransactionEvent::query()->bookingTransactions()
            ->where('admin_id', $admin->id)->reportableForPeriod($start, $end);
        $aggregates = (clone $query)->select('status')
            ->selectRaw('COUNT(*) AS event_count, SUM(amount) AS amount, SUM(discount_amount) AS discount_amount,
                SUM(surcharge_amount) AS surcharge_amount,
                SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS positive_amount,
                SUM(CASE WHEN amount < 0 THEN amount ELSE 0 END) AS negative_amount')
            ->groupBy('status')->toBase()->get();
        $summary = $this->summarizeAggregates($aggregates);
        $query->with(['bookedTicket.trip.route', 'bookedTicket.drop'])->orderBy('processed_at')->orderBy('id');
        if ($perPage !== null) {
            $transactions = $query->paginate($perPage, ['*'], 'page', $page, $summary['transaction_count']);
            $this->applyDynamicKmPosts($transactions->getCollection());
        } else {
            $transactions = LazyCollection::make(function () use ($query, $printBatch) {
                yield from $this->applyDynamicKmPosts($query
                    ->offset(($printBatch - 1) * self::PRINT_BATCH_SIZE)
                    ->limit(self::PRINT_BATCH_SIZE)->get());
            });
        }

        return compact('transactions', 'summary');
    }

    public function summarize(Collection $transactions): array
    {
        return $this->summarizeAggregates($transactions->groupBy('status')->map(
            fn (Collection $events, string $status) => (object) [
                'status' => $status,
                'event_count' => $events->count(),
                'amount' => $events->sum('amount'),
                'positive_amount' => $events->filter(fn ($event) => (float) $event->amount > 0)->sum('amount'),
                'negative_amount' => $events->filter(fn ($event) => (float) $event->amount < 0)->sum('amount'),
                'discount_amount' => $events->sum('discount_amount'),
                'surcharge_amount' => $events->sum('surcharge_amount'),
            ]
        ));
    }

    public function summarizeAggregates(Collection $aggregates): array
    {
        $sold = $aggregates->where('status', 'Sold');
        $upgradeFares = (float) $aggregates->where('status', TicketTransferService::STATUS_UPGRADED)->sum('positive_amount');
        $managementRefunds = (float) $aggregates->where('status', TicketTransferService::STATUS_MANAGEMENT_TRANSFERRED)->sum('negative_amount');
        $overrides = (float) $aggregates->where('status', 'Discount Override')->sum('amount');

        return [
            'tickets' => (int) $sold->sum('event_count'),
            // Sold amounts already include sale-time surcharges. Upgrade fares
            // are separate positive collections and also form part of gross sales.
            'gross_sales' => (float) $sold->sum('amount') + $upgradeFares,
            'discounts' => (float) $sold->sum('discount_amount') + abs($overrides),
            'surcharges' => (float) $sold->sum('surcharge_amount') + $upgradeFares,
            // A discount override on an already-paid online ticket is money
            // returned by the cashier, so it is a refund outflow for collection
            // reconciliation even though it remains classified as a discount.
            'refunds' => abs((float) $aggregates->where('status', 'Refunded')->sum('amount') + $overrides + $managementRefunds),
            'voids' => abs((float) $aggregates->where('status', 'Voided')->sum('amount')),
            'rebooked' => (int) $aggregates->where('status', 'Rebooked')->sum('event_count'),
            'cancelled' => (int) $aggregates->where('status', 'Cancelled')->sum('event_count'),
            'net_collection' => (float) $aggregates->sum('amount'),
            'transaction_count' => (int) $aggregates->sum('event_count'),
        ];
    }

    public function applyDynamicKmPosts(Collection $transactions): Collection
    {
        $routeStops = $this->routeStopService ?? app(RouteStopService::class);
        $kmPosts = [];

        return $transactions->each(function ($transaction) use ($routeStops, &$kmPosts) {
            if (!$transaction instanceof CashierTransactionEvent || !$transaction->bookedTicket) {
                return;
            }

            $ticket = $transaction->bookedTicket;
            $snapshotDropId = data_get($transaction->snapshot, 'dropping_point');
            $dropId = $snapshotDropId ?: $ticket->dropping_point;
            $sameCurrentDrop = !$transaction->drop_off
                || !$ticket->drop?->name
                || strcasecmp((string) $transaction->drop_off, (string) $ticket->drop->name) === 0;

            if (!$snapshotDropId && !$sameCurrentDrop) {
                return;
            }

            $route = $ticket->trip?->route;
            $routeKey = $route ? ($route->getKey() ?? spl_object_id($route)) : null;
            $key = json_encode([$routeKey, $dropId, $transaction->km_post]);
            if (!array_key_exists($key, $kmPosts)) {
                $kmPosts[$key] = $routeStops->kmPostForRoute($route, $dropId, $transaction->km_post);
            }
            $kmPost = $kmPosts[$key];

            if ($kmPost !== null) {
                $transaction->setAttribute('km_post', $kmPost);
            }
        });
    }

    public function statusMetrics(Collection $transactions, Collection $latestTransactions): array
    {
        $terminalStatuses = ['Refunded', 'Voided', 'Cancelled'];
        $terminalSlipIds = $latestTransactions
            ->whereIn('status', $terminalStatuses)
            ->pluck('slip_series_number_id')
            ->filter()
            ->unique();
        $activeSold = $transactions
            ->where('status', 'Sold')
            ->reject(fn ($transaction) => $terminalSlipIds->contains($transaction->slip_series_number_id));

        return collect(self::STATUS_LABELS)
            ->mapWithKeys(function (string $status, string $key) use ($activeSold, $latestTransactions) {
                $metricTransactions = $status === 'Sold'
                    ? $activeSold
                    : $latestTransactions->where('status', $status);

                return [
                    $key => [
                        'status' => $status,
                        'count' => $metricTransactions->count(),
                        'amount' => abs((float) $metricTransactions->sum('amount')),
                    ],
                ];
            })
            ->all();
    }

    private function statusPrioritySql(string $table): string
    {
        return "CASE {$table}.status
            WHEN 'Refunded' THEN 6
            WHEN 'Voided' THEN 5
            WHEN 'Cancelled' THEN 4
            WHEN 'Rebooked' THEN 3
            WHEN 'Seat Changed' THEN 2
            WHEN 'Sold' THEN 1
            ELSE 0
        END";
    }
}
