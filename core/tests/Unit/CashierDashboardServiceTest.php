<?php

namespace Tests\Unit;

use App\Models\BookedTicket;
use App\Models\CashierTransactionEvent;
use App\Models\Counter;
use App\Models\Trip;
use App\Models\VehicleRoute;
use App\Services\CashierDashboardService;
use App\Services\CashierTransactionRecorder;
use App\Services\RouteStopService;
use Tests\TestCase;

class CashierDashboardServiceTest extends TestCase
{
    public function test_summary_uses_signed_transaction_amounts_and_separates_adjustments(): void
    {
        $service = new CashierDashboardService(
            $this->createMock(CashierTransactionRecorder::class)
        );

        $transactions = collect([
            $this->transaction('Sold', 900, 100, 50),
            $this->transaction('Sold', 500),
            $this->transaction('Refunded', -300),
            $this->transaction('Voided', -200),
            $this->transaction('Rebooked', 0),
            $this->transaction('Cancelled', 0),
            $this->transaction('Discount Override', -100, 100),
            $this->transaction('Validated', 0),
        ]);

        $this->assertSame([
            'tickets' => 2,
            'gross_sales' => 1400.0,
            'discounts' => 200.0,
            'surcharges' => 50.0,
            'refunds' => 400.0,
            'voids' => 200.0,
            'rebooked' => 1,
            'cancelled' => 1,
            'net_collection' => 800.0,
            'transaction_count' => 8,
        ], $service->summarize($transactions));
    }

    public function test_rebooking_does_not_remove_the_original_sale_from_status_metrics(): void
    {
        $service = new CashierDashboardService(
            $this->createMock(CashierTransactionRecorder::class)
        );

        $transactions = collect([
            $this->transaction('Sold', 900, slipId: 1),
            $this->transaction('Rebooked', 0, slipId: 1),
            $this->transaction('Sold', 500, slipId: 2),
            $this->transaction('Refunded', -500, slipId: 2),
        ]);
        $latestTransactions = collect([
            $transactions[1],
            $transactions[3],
        ]);

        $metrics = $service->statusMetrics($transactions, $latestTransactions);

        $this->assertSame(1, $metrics['sold']['count']);
        $this->assertSame(900.0, $metrics['sold']['amount']);
        $this->assertSame(1, $metrics['rebooked']['count']);
        $this->assertSame(0.0, $metrics['rebooked']['amount']);
        $this->assertSame(1, $metrics['refunded']['count']);
        $this->assertSame(500.0, $metrics['refunded']['amount']);
    }

    public function test_transfer_upgrade_and_management_refund_affect_collection_totals(): void
    {
        $service = new CashierDashboardService(
            $this->createMock(CashierTransactionRecorder::class)
        );
        $transactions = collect([
            $this->transaction('Sold', 1680),
            $this->transaction('Upgraded', 420),
            $this->transaction('Management Transferred', -300),
        ]);

        $summary = $service->summarize($transactions);

        $this->assertSame(2100.0, $summary['gross_sales']);
        $this->assertSame(420.0, $summary['surcharges']);
        $this->assertSame(300.0, $summary['refunds']);
        $this->assertSame(1800.0, $summary['net_collection']);
    }

    public function test_upgrade_fare_is_included_in_gross_sales(): void
    {
        $service = new CashierDashboardService(
            $this->createMock(CashierTransactionRecorder::class)
        );
        $transactions = collect([
            $this->transaction('Sold', 129080),
            $this->transaction('Upgraded', 800),
            $this->transaction('Refunded', -540),
        ]);

        $summary = $service->summarize($transactions);

        $this->assertSame(129880.0, $summary['gross_sales']);
        $this->assertSame(800.0, $summary['surcharges']);
        $this->assertSame(540.0, $summary['refunds']);
        $this->assertSame(129340.0, $summary['net_collection']);
    }

    public function test_report_transactions_use_the_route_specific_km_post(): void
    {
        $route = new VehicleRoute([
            'route_stops' => [
                ['counter_id' => '1', 'km_post' => 0, 'sequence' => 1],
                ['counter_id' => '2', 'km_post' => 595, 'sequence' => 2],
            ],
        ]);
        $trip = new Trip();
        $trip->setRelation('route', $route);
        $drop = (new Counter())->forceFill(['id' => 2, 'name' => 'Laoag', 'km_post' => 488]);
        $ticket = (new BookedTicket())->forceFill(['dropping_point' => 2]);
        $ticket->setRelation('trip', $trip);
        $ticket->setRelation('drop', $drop);
        $transaction = (new CashierTransactionEvent())->forceFill([
            'drop_off' => 'Laoag',
            'km_post' => 488,
            'snapshot' => ['dropping_point' => 2],
        ]);
        $transaction->setRelation('bookedTicket', $ticket);
        $service = new CashierDashboardService(
            $this->createMock(CashierTransactionRecorder::class),
            new RouteStopService()
        );

        $service->applyDynamicKmPosts(collect([$transaction]));

        $this->assertSame(595, $transaction->km_post);
        $this->assertSame('KM 595', $transaction->km_post_label);
    }

    public function test_repeated_route_and_drop_off_lookups_are_resolved_once_per_batch(): void
    {
        $route = (new VehicleRoute())->forceFill(['id' => 10]);
        $trip = (new Trip())->setRelation('route', $route);
        $ticket = (new BookedTicket())->forceFill(['dropping_point' => 2]);
        $ticket->setRelation('trip', $trip);
        $ticket->setRelation('drop', new Counter(['name' => 'Destination']));
        $transaction = (new CashierTransactionEvent())->forceFill([
            'drop_off' => 'Destination', 'km_post' => 488, 'snapshot' => ['dropping_point' => 2],
        ]);
        $transaction->setRelation('bookedTicket', $ticket);
        $routeStops = $this->createMock(RouteStopService::class);
        $routeStops->expects($this->once())->method('kmPostForRoute')->with($route, 2, 488)->willReturn(595);
        $service = new CashierDashboardService($this->createMock(CashierTransactionRecorder::class), $routeStops);
        $transactions = collect(range(1, 50))->map(fn () => clone $transaction);

        $service->applyDynamicKmPosts($transactions);

        $this->assertSame([595], $transactions->pluck('km_post')->unique()->values()->all());
    }

    private function transaction(
        string $status,
        float $amount,
        float $discount = 0,
        float $surcharge = 0,
        ?int $slipId = null
    ): object {
        return (object) [
            'status' => $status,
            'amount' => $amount,
            'discount_amount' => $discount,
            'surcharge_amount' => $surcharge,
            'slip_series_number_id' => $slipId,
        ];
    }
}
