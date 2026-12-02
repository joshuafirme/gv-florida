<?php

namespace Tests\Unit;

use App\Constants\Status;
use App\Http\Controllers\Admin\OnlineTicketValidationController;
use App\Services\CashierTransactionRecorder;
use App\Support\BusinessTime;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class OnlineTicketValidationQueryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-14 06:00:00', BusinessTime::TIMEZONE));

        Schema::create('booked_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('kiosk_id')->nullable();
            $table->unsignedTinyInteger('status');
            $table->unsignedBigInteger('payment_source_deposit_id')->nullable();
            $table->unsignedBigInteger('trip_id')->nullable();
            $table->date('date_of_journey')->nullable();
            $table->string('pnr_number')->nullable();
            $table->text('passenger_manifest')->nullable();
        });
        Schema::create('schedules', function (Blueprint $table) {
            $table->id();
            $table->time('start_from');
        });
        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('schedule_id');
        });
        Schema::create('slip_series_numbers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booked_ticket_id');
            $table->string('seat');
        });
        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booked_ticket_id')->nullable();
            $table->unsignedTinyInteger('status');
            $table->string('trx')->nullable();
        });

        foreach (['ticket_refunds', 'ticket_cancellations', 'ticket_voids'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('slip_series_number_id')->unique();
            });
        }

        Schema::create('online_ticket_validations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('slip_series_number_id')->unique();
            $table->timestamp('validated_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_eligible_query_handles_both_payment_links_and_excludes_inactive_tickets(): void
    {
        $this->seedEligibilityRecords();

        $controller = $this->controller();
        $method = new ReflectionMethod($controller, 'eligibleTicketsQuery');
        $query = $method->invoke($controller);

        $this->assertSame([101, 102], $query->pluck('slip_series_numbers.id')->all());

        $counts = $method->invoke($controller)
            ->reorder()
            ->select([
                DB::raw('COUNT(*) AS total_count'),
                DB::raw('SUM(CASE WHEN validation_record.validated_at IS NULL THEN 1 ELSE 0 END) AS to_validate_count'),
                DB::raw('SUM(CASE WHEN validation_record.validated_at IS NOT NULL THEN 1 ELSE 0 END) AS validated_count'),
            ])
            ->first();

        $this->assertSame(2, (int) $counts->total_count);
        $this->assertSame(1, (int) $counts->to_validate_count);
        $this->assertSame(1, (int) $counts->validated_count);
    }

    public function test_exact_search_uses_pnr_reference_and_payment_identifiers(): void
    {
        $this->seedEligibilityRecords();

        $controller = $this->controller();
        $eligible = new ReflectionMethod($controller, 'eligibleTicketsQuery');
        $search = new ReflectionMethod($controller, 'applySearch');

        foreach ([
            'PNR-1' => [101],
            '102' => [102],
            'TRX-SOURCE' => [102],
        ] as $term => $expectedIds) {
            $query = $eligible->invoke($controller);
            $search->invoke($controller, $query, $term);

            $this->assertSame($expectedIds, $query->pluck('slip_series_numbers.id')->all());
        }
    }

    public function test_eligible_query_filters_by_travel_date_and_departure_time(): void
    {
        $this->seedEligibilityRecords();

        $controller = $this->controller();
        $method = new ReflectionMethod($controller, 'eligibleTicketsQuery');

        $this->assertSame(
            [101],
            $method->invoke($controller, '2026-10-14')->pluck('slip_series_numbers.id')->all()
        );
        $this->assertSame(
            [102],
            $method->invoke($controller, null, '09:00')->pluck('slip_series_numbers.id')->all()
        );
        $this->assertSame(
            [102],
            $method->invoke($controller, '2026-10-15', '09:00')->pluck('slip_series_numbers.id')->all()
        );
        $this->assertSame(
            [],
            $method->invoke($controller, '2026-10-14', '09:00')->pluck('slip_series_numbers.id')->all()
        );
        $this->assertSame(
            [],
            $method->invoke($controller, '2026-10-13')->pluck('slip_series_numbers.id')->all()
        );
    }

    public function test_date_time_sorting_orders_dates_then_departures_with_stable_seat_order(): void
    {
        $this->seedSortingRecords();
        $controller = $this->controller();
        $method = new ReflectionMethod($controller, 'eligibleTicketsQuery');

        $this->assertSame([102, 95, 101, 90], $method->invoke($controller, null, null, 'asc')->pluck('slip_series_numbers.id')->all());
        $this->assertSame([90, 101, 95, 102], $method->invoke($controller, null, null, 'desc')->pluck('slip_series_numbers.id')->all());
        $this->assertSame([102, 95, 101], $method->invoke($controller, '2026-10-14', null, 'asc')->pluck('slip_series_numbers.id')->all());
        $this->assertSame([90, 101, 95], $method->invoke($controller, null, '07:30', 'desc')->pluck('slip_series_numbers.id')->all());
    }

    public function test_date_time_sorting_and_filters_work_before_server_side_pagination(): void
    {
        $this->seedSortingRecords();
        $controller = $this->controller();
        $method = new ReflectionMethod($controller, 'eligibleTicketsQuery');
        $firstPage = $method->invoke($controller, '2026-10-14', null, 'asc')->paginate(2, ['*'], 'page', 1);
        $secondPage = $method->invoke($controller, '2026-10-14', null, 'asc')->paginate(2, ['*'], 'page', 2);

        $this->assertSame(3, $firstPage->total());
        $this->assertSame(3, $secondPage->total());
        $this->assertSame([102, 95], $firstPage->getCollection()->pluck('id')->all());
        $this->assertSame([101], $secondPage->getCollection()->pluck('id')->all());
    }

    public function test_invalid_sort_direction_is_rejected(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->controller()->index(\Illuminate\Http\Request::create('/validation', 'GET', ['sort' => 'invalid']));
    }

    public function test_search_pagination_retains_the_sort_and_status_filters(): void
    {
        $this->seedSortingRecords();
        $this->app->instance('request', \Illuminate\Http\Request::create('/validation', 'GET', [
            'search' => 'PNR-1', 'sort' => 'desc', 'status' => 'to_validate', 'travel_date' => '2026-10-14',
        ]));
        $controller = $this->controller();
        $query = (new ReflectionMethod($controller, 'eligibleTicketsQuery'))->invoke($controller, '2026-10-14', null, 'desc');
        $query->whereNull('validation_record.validated_at');
        (new ReflectionMethod($controller, 'applySearch'))->invoke($controller, $query, 'PNR-1');
        $page = $query->paginate(1, ['*'], 'page', 1)->withQueryString();

        $this->assertSame(2, $page->total());
        $this->assertSame([101], $page->getCollection()->pluck('id')->all());
        parse_str(parse_url($page->nextPageUrl(), PHP_URL_QUERY), $parameters);
        $this->assertSame([
            'search' => 'PNR-1', 'sort' => 'desc', 'status' => 'to_validate', 'travel_date' => '2026-10-14', 'page' => '2',
        ], $parameters);
    }

    private function seedSortingRecords(): void
    {
        $this->seedEligibilityRecords();
        DB::table('schedules')->where('id', 2)->update(['start_from' => '06:30:00']);
        DB::table('booked_tickets')->where('id', 2)->update(['date_of_journey' => '2026-10-14']);
        DB::table('slip_series_numbers')->insert(['id' => 95, 'booked_ticket_id' => 1, 'seat' => 'D11']);
        DB::table('booked_tickets')->insert([
            'id' => 11, 'user_id' => 10, 'status' => Status::BOOKED_APPROVED,
            'trip_id' => 1, 'date_of_journey' => '2026-10-15', 'pnr_number' => 'PNR-11',
        ]);
        DB::table('slip_series_numbers')->insert(['id' => 90, 'booked_ticket_id' => 11, 'seat' => 'D12']);
        DB::table('deposits')->insert(['id' => 22, 'booked_ticket_id' => 11, 'status' => Status::PAYMENT_SUCCESS]);
    }

    private function controller(): OnlineTicketValidationController
    {
        return new OnlineTicketValidationController(
            $this->createMock(CashierTransactionRecorder::class)
        );
    }

    private function seedEligibilityRecords(): void
    {
        DB::table('schedules')->insert([
            ['id' => 1, 'start_from' => '07:30:00'],
            ['id' => 2, 'start_from' => '09:00:00'],
        ]);
        DB::table('trips')->insert([
            ['id' => 1, 'schedule_id' => 1],
            ['id' => 2, 'schedule_id' => 2],
        ]);

        foreach (range(1, 10) as $ticketId) {
            DB::table('booked_tickets')->insert([
                'id' => $ticketId,
                'user_id' => $ticketId === 8 ? null : 10,
                'kiosk_id' => $ticketId === 3 ? 1 : null,
                'status' => $ticketId === 9 ? Status::BOOKED_PENDING : Status::BOOKED_APPROVED,
                'payment_source_deposit_id' => $ticketId === 2 ? 20 : null,
                'trip_id' => $ticketId === 2 ? 2 : 1,
                'date_of_journey' => match ($ticketId) {
                    2 => '2026-10-15',
                    10 => '2026-10-13',
                    default => '2026-10-14',
                },
                'pnr_number' => 'PNR-' . $ticketId,
                'passenger_manifest' => null,
            ]);
            DB::table('slip_series_numbers')->insert([
                'id' => 100 + $ticketId,
                'booked_ticket_id' => $ticketId,
                'seat' => 'D' . $ticketId,
            ]);
        }

        foreach ([1, 3, 5, 6, 7, 8, 9, 10] as $ticketId) {
            DB::table('deposits')->insert([
                'id' => $ticketId,
                'booked_ticket_id' => $ticketId,
                'status' => Status::PAYMENT_SUCCESS,
                'trx' => 'TRX-' . $ticketId,
            ]);
        }

        DB::table('deposits')->insert([
            [
                'id' => 4,
                'booked_ticket_id' => 4,
                'status' => Status::PAYMENT_PENDING,
                'trx' => 'TRX-4',
            ],
            [
                'id' => 20,
                'booked_ticket_id' => null,
                'status' => Status::PAYMENT_SUCCESS,
                'trx' => 'TRX-SOURCE',
            ],
            [
                'id' => 21,
                'booked_ticket_id' => 1,
                'status' => Status::PAYMENT_SUCCESS,
                'trx' => 'TRX-1-RETRY',
            ],
        ]);

        DB::table('ticket_refunds')->insert(['slip_series_number_id' => 105]);
        DB::table('ticket_cancellations')->insert(['slip_series_number_id' => 106]);
        DB::table('ticket_voids')->insert(['slip_series_number_id' => 107]);
        DB::table('online_ticket_validations')->insert([
            'slip_series_number_id' => 102,
            'validated_at' => now(),
        ]);
    }
}
