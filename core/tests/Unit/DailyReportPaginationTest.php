<?php

namespace Tests\Unit;

use App\Http\Controllers\Admin\ReportController;
use App\Models\CashierTransactionEvent;
use App\Services\CashierDashboardService;
use App\Services\CashierTransactionRecorder;
use App\Services\DailyReportService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use Tests\TestCase;

class DailyReportPaginationTest extends TestCase
{
    private DailyReportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('username')->nullable();
            $table->boolean('status')->default(true);
        });
        Schema::create('booked_tickets', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('cashier_transaction_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->unsignedBigInteger('booked_ticket_id')->nullable();
            $table->unsignedBigInteger('slip_series_number_id')->nullable();
            $table->string('status');
            $table->timestamp('processed_at')->index();
            $table->date('journey_date');
            $table->string('reference_no')->nullable();
            $table->string('source')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('passenger_name')->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('surcharge_amount', 14, 2)->default(0);
            $table->json('snapshot')->nullable();
        });
        DB::table('admins')->insert([
            ['id' => 1, 'name' => 'Alice', 'username' => 'alice'],
            ['id' => 2, 'name' => null, 'username' => 'ben'],
        ]);
        $recorder = $this->createMock(CashierTransactionRecorder::class);
        $this->service = new DailyReportService($recorder, new CashierDashboardService($recorder));
    }

    public function test_pages_are_bounded_and_period_totals_remain_the_same_on_every_page(): void
    {
        $this->seedSales(127);
        $first = $this->report(page: 1);
        $second = $this->report(page: 2);
        $last = $this->report(page: 3);

        $this->assertInstanceOf(LengthAwarePaginator::class, $first['transactions']);
        $this->assertCount(50, $first['transactions']);
        $this->assertCount(50, $second['transactions']);
        $this->assertCount(27, $last['transactions']);
        $this->assertSame(127, $first['transactions']->total());
        $this->assertSame(12700.0, $first['summary']['net_collection']);
        $this->assertSame($first['summary'], $last['summary']);
        $this->assertEquals($first['cashier_collections'], $second['cashier_collections']);
        $this->assertEquals($first['channel_collections'], $second['channel_collections']);
        $ids = collect([$first, $second, $last])->flatMap(fn ($report) => $report['transactions']->pluck('id'));
        $this->assertCount(127, $ids->unique());
        $this->assertSame(range(1, 127), $ids->sort()->values()->all());
    }

    public function test_sql_summaries_match_the_existing_accounting_rules_for_all_statuses(): void
    {
        foreach ([
            ['Sold', 900, 100, 50], ['Sold', 500, 0, 0], ['Upgraded', 800, 0, 0],
            ['Refunded', -300, 0, 0], ['Voided', -200, 0, 0], ['Discount Override', -100, 100, 0],
            ['Management Transferred', -150, 0, 0], ['Management Transferred', 0, 0, 0],
            ['Rebooked', 0, 0, 0], ['Seat Changed', 0, 0, 0], ['Cancelled', 0, 0, 0],
            ['Validated', 0, 0, 0], ['Downgraded', 0, 0, 0], ['Transferred', 0, 0, 0],
        ] as $index => [$status, $amount, $discount, $surcharge]) {
            $this->insert($index + 1, [
                'status' => $status, 'amount' => $amount, 'discount_amount' => $discount,
                'surcharge_amount' => $surcharge, 'admin_id' => $index % 2 ? 2 : null,
                'source' => $index % 2 ? 'Counter' : 'Online',
            ]);
        }

        $expected = $this->service->compile(CashierTransactionEvent::with('admin')->orderBy('reference_no')->get());
        $actual = $this->report();

        foreach (['summary', 'activity', 'cashier_collections', 'channel_collections'] as $field) {
            $this->assertEquals($expected[$field], $actual[$field], $field);
        }
        $this->assertSame(2200.0, $actual['summary']['gross_sales']);
        $this->assertSame(1450.0, $actual['summary']['net_collection']);
    }

    public function test_filters_apply_to_the_whole_period_and_options_do_not_shrink_to_the_current_page(): void
    {
        $this->seedSales(121);
        $this->insert(122, ['source' => 'Online', 'payment_method' => 'GCash', 'admin_id' => null]);
        $this->insert(123, ['status' => 'Refunded', 'amount' => -50]);
        $this->insert(124, ['processed_at' => '2026-10-31 23:59:59']);
        $this->insert(125, ['processed_at' => '2026-09-30 23:59:59']);
        $this->insert(126, ['processed_at' => '2026-11-01 00:00:00']);
        $this->insert(127, ['journey_date' => '2026-09-30']);
        $filters = ['transaction_type' => 'Sold', 'source' => 'counter', 'processed_by' => 'admin:1', 'payment_method' => 'cash'];
        $report = $this->report($filters, 2);

        $this->assertCount(50, $report['transactions']);
        $this->assertSame(122, $report['transactions']->total());
        $this->assertSame(12200.0, $report['summary']['gross_sales']);
        $this->assertContains('GCash', $report['filter_options']['payment_methods']);
        $this->assertContains('Online', $report['filter_options']['sources']);
        $this->assertSame($filters, $report['filters']);
    }

    public function test_channel_processor_filter_honors_the_historical_snapshot_label(): void
    {
        $this->insert(1, ['admin_id' => null, 'snapshot' => json_encode(['processed_by' => 'Legacy Cashier'])]);
        $this->insert(2, ['admin_id' => null, 'source' => 'Online']);
        $report = $this->report(['processed_by' => 'channel:Legacy Cashier']);

        $this->assertSame([1], $report['transactions']->pluck('id')->all());
        $this->assertSame('Legacy Cashier', $report['cashier_collections']->first()['cashier']);
        $this->assertSame(100.0, $report['summary']['net_collection']);
        $this->assertContains('channel:Online', $report['filter_options']['processed_by']->pluck('value'));
    }

    public function test_large_range_hydrates_only_one_page_of_transactions(): void
    {
        $this->seedSales(5000, str_repeat('x', 2048));
        $retrieved = 0;
        $eventName = 'eloquent.retrieved: ' . CashierTransactionEvent::class;
        Event::listen($eventName, function () use (&$retrieved) { $retrieved++; });
        DB::enableQueryLog();
        try {
            $report = $this->report(page: 40);
            $this->assertSame(50, $retrieved);
            $this->assertSame(5000, $report['transactions']->total());
            $this->assertSame(500000.0, $report['summary']['net_collection']);
            $detailQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], '"cashier_transaction_events".*'));
            $this->assertCount(1, $detailQueries);
            $this->assertStringContainsString('limit 50 offset 1950', $detailQueries->first()['query']);
            $this->assertLessThanOrEqual(6, count(DB::getQueryLog()));
        } finally {
            Event::forget($eventName);
            DB::disableQueryLog();
        }
    }

    public function test_controller_pagination_links_preserve_all_filters_and_dates(): void
    {
        $this->seedSales(51);
        $request = Request::create('/admin/report/daily', 'GET', [
            'date_from' => '2026-10-01', 'date_to' => '2026-10-31', 'period' => 'custom',
            'source' => 'Counter', 'processed_by' => 'admin:1', 'payment_method' => 'Cash',
            'transaction_type' => 'Sold', 'per_page' => 25,
        ]);
        $this->app->instance('request', $request);
        $data = app(ReportController::class)->daily($request, $this->service)->getData();
        parse_str(parse_url($data['transactions']->url(2), PHP_URL_QUERY), $parameters);

        $this->assertEquals($request->query() + ['page' => 2], $parameters);
        $this->assertCount(25, $data['transactions']);
        $this->assertSame(5100.0, $data['summary']['net_collection']);
    }

    public function test_export_rows_are_lazy_and_fetched_in_bounded_batches(): void
    {
        $this->seedSales(405);
        $report = $this->service->forPeriod(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));
        $this->assertInstanceOf(LazyCollection::class, $report['transactions']);
        DB::enableQueryLog();
        $this->assertCount(405, $report['transactions']);
        $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], '"cashier_transaction_events".*'));
        DB::disableQueryLog();

        $this->assertCount(3, $queries);
        foreach ($queries as $query) {
            $this->assertStringContainsString('limit 200', $query['query']);
        }
    }

    public function test_large_pdf_returns_a_clear_message_before_loading_detail_rows(): void
    {
        $this->seedSales(DailyReportService::PDF_TRANSACTION_LIMIT + 1);
        $request = Request::create('/admin/report/daily/pdf', 'GET', ['date_from' => '2026-10-01', 'date_to' => '2026-10-31']);
        $this->app->instance('request', $request);
        DB::enableQueryLog();
        $response = app(ReportController::class)->dailyPdf($request, $this->service);
        $detailQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], '"cashier_transaction_events".*'));
        DB::disableQueryLog();

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(0, $detailQueries);
        $this->assertStringContainsString('Download CSV', session('notify')[0][1]);
        $this->assertStringContainsString('date_from=2026-10-01', $response->getTargetUrl());
    }

    public function test_csv_stream_includes_all_filtered_rows_and_period_totals(): void
    {
        $this->seedSales(205);
        $this->insert(206, ['passenger_name' => '=UNTRUSTED()', 'payment_method' => 'Cash']);
        $this->insert(207, ['source' => 'Online', 'payment_method' => 'GCash']);
        $request = Request::create('/admin/report/daily/csv', 'GET', [
            'date_from' => '2026-10-01', 'date_to' => '2026-10-31', 'source' => 'Counter',
        ]);
        $this->app->instance('request', $request);
        $response = app(ReportController::class)->dailyCsv($request, $this->service);
        ob_start();
        $response->sendContent();
        $csv = ob_get_clean();

        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('"Gross Sales",20600', $csv);
        $this->assertStringContainsString('REF-000205', $csv);
        $this->assertStringContainsString("'=UNTRUSTED()", $csv);
        $this->assertStringNotContainsString('REF-000207', $csv);
    }

    private function report(array $filters = [], int $page = 1): array
    {
        return $this->service->paginatedForPeriod(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), $filters, 50, $page);
    }

    private function seedSales(int $count, string $payload = ''): void
    {
        foreach (array_chunk(range(1, $count), 200) as $ids) {
            DB::table('cashier_transaction_events')->insert(array_map(fn ($id) => [
                'id' => $id, 'admin_id' => 1, 'status' => 'Sold', 'processed_at' => '2026-10-15 08:00:00',
                'journey_date' => '2026-11-01', 'source' => 'Counter', 'payment_method' => 'Cash',
                'reference_no' => sprintf('REF-%06d', $id), 'amount' => 100, 'snapshot' => json_encode(['payload' => $payload]),
            ], $ids));
        }
    }

    private function insert(int $id, array $attributes = []): void
    {
        DB::table('cashier_transaction_events')->insert(array_merge([
            'id' => $id, 'admin_id' => 1, 'status' => 'Sold', 'processed_at' => '2026-10-15 08:00:00',
            'journey_date' => '2026-11-01', 'source' => 'Counter', 'payment_method' => 'Cash',
            'reference_no' => sprintf('REF-%06d', $id), 'amount' => 100,
        ], $attributes));
    }
}
