<?php

namespace Tests\Feature;

use App\Constants\Status;
use App\Http\Controllers\SiteController;
use App\Services\TripDateAvailabilityService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class TripSearchPerformanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Manila')->setDate(2026, 12, 16)->setTime(10, 0));
        Storage::fake('local');
        Cache::put('GeneralSetting', (object) [
            'active_template' => 'basic', 'paginate_number' => 2,
            'cur_sym' => 'PHP ', 'cur_text' => 'PHP', 'currency_format' => 1,
        ]);
        View::addNamespace('Template', resource_path('views/templates/basic'));

        Schema::create('schedules', function (Blueprint $table) {
            $table->id();
            $table->time('start_from');
            $table->boolean('status')->default(true);
        });
        Schema::create('counters', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('location');
            $table->boolean('status')->default(true);
        });
        Schema::create('vehicle_routes', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('stoppages');
            $table->boolean('status')->default(true);
        });
        Schema::create('fleet_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('seat_layout');
            $table->json('deck_seats');
            $table->boolean('status')->default(true);
        });
        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            foreach (['schedule_id', 'vehicle_route_id', 'fleet_type_id', 'start_from', 'end_to'] as $column) {
                $table->unsignedBigInteger($column);
            }
            $table->boolean('status')->default(true);
            $table->boolean('online_booking_enabled')->default(true);
            $table->boolean('kiosk_booking_enabled')->default(true);
            $table->json('day_off');
        });
        Schema::create('assigned_vehicles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->unsignedBigInteger('vehicle_id');
        });
        Schema::create('trip_channel_availabilities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->date('journey_date');
            $table->string('channel');
            $table->boolean('is_enabled');
        });
        Schema::create('trip_priority_seat_accesses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->date('journey_date');
            $table->boolean('online_enabled')->default(false);
            $table->boolean('walk_in_enabled')->default(true);
        });
        Schema::create('booked_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->unsignedBigInteger('kiosk_id')->nullable();
            $table->date('date_of_journey');
            $table->unsignedBigInteger('pickup_point');
            $table->unsignedBigInteger('dropping_point');
            $table->json('seats');
            $table->unsignedInteger('status');
            $table->timestamps();
        });
        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booked_ticket_id');
            $table->unsignedInteger('status');
            $table->timestamp('expiry_limit')->nullable();
            $table->timestamp('processing_lease_expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('admin_seat_locks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->date('date_of_journey');
            $table->string('seat_no');
            $table->boolean('is_active');
        });
        Schema::create('transfer_seat_holds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->date('date_of_journey');
            $table->unsignedBigInteger('pickup_point_id');
            $table->unsignedBigInteger('dropping_point_id');
            $table->string('seat_no');
            $table->timestamp('expires_at');
            $table->timestamp('released_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
        });
        Schema::create('ticket_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vehicle_route_id');
            $table->unsignedBigInteger('fleet_type_id');
        });
        Schema::create('ticket_price_by_stoppages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ticket_price_id');
            $table->json('source_destination');
            $table->decimal('price');
        });
        DB::table('schedules')->insert(['id' => 1, 'start_from' => '18:00:00']);
        DB::table('counters')->insert([
            ['id' => 1, 'name' => 'Origin', 'location' => 'METRO MANILA'],
            ['id' => 2, 'name' => 'Intermediate', 'location' => 'ISABELA'],
            ['id' => 3, 'name' => 'Endpoint', 'location' => 'CAGAYAN'],
        ]);
        DB::table('vehicle_routes')->insert(['id' => 1, 'name' => 'Test Route', 'stoppages' => '["1","2","3"]']);
        DB::table('fleet_types')->insert(['id' => 1, 'name' => 'Test Bus', 'seat_layout' => '1x1', 'deck_seats' => '[6]']);
        foreach (range(1, 30) as $id) {
            DB::table('trips')->insert([
                'id' => $id, 'title' => 'Trip '.$id, 'schedule_id' => 1,
                'vehicle_route_id' => 1, 'fleet_type_id' => 1,
                'start_from' => 1, 'end_to' => 3, 'day_off' => '[]',
            ]);
        }
        DB::table('ticket_prices')->insert(['id' => 1, 'vehicle_route_id' => 1, 'fleet_type_id' => 1]);
        DB::table('ticket_price_by_stoppages')->insert([
            'ticket_price_id' => 1, 'source_destination' => '["1","2"]', 'price' => 500,
        ]);
    }

    public function test_ajax_trip_refresh_is_paginated_and_skips_the_advance_booking_calendar(): void
    {
        $this->mock(TripDateAvailabilityService::class)->shouldNotReceive('statuses');
        foreach ([1, 2] as $page) {
            $request = $this->request('/tickets', [
                'pickup' => 1, 'destination' => 2, 'province' => 'ISABELA',
                'date_of_journey' => '12/17/2026', 'page' => $page,
            ]);
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $response = app(SiteController::class)->ticket($request);
                $queries = collect(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
            }
            $payload = $response->getData(true);
            $this->assertSame(['html', 'summary_html', 'journey_date', 'url'], array_keys($payload));
            $this->assertSame(2, substr_count($payload['html'], 'js-trip-card'));
            $this->assertStringContainsString('30 departures', $payload['summary_html']);
            $this->assertStringContainsString('PHP 500.00', $payload['html']);
            $this->assertStringContainsString('data-trip-id="'.($page * 2 - 1).'"', $payload['html']);
            $this->assertSame('2026-12-17', $payload['journey_date']);
            foreach (['booked_tickets', 'admin_seat_locks', 'transfer_seat_holds'] as $table) {
                $this->assertCount(1, $queries->filter(fn ($q) => str_contains($q['query'], 'from "'.$table.'"')));
            }
            $bookingQuery = $queries->first(fn ($q) => str_contains($q['query'], 'from "booked_tickets"'));
            $this->assertContains($page * 2 - 1, $bookingQuery['bindings']);
            $this->assertNotContains($page * 2 + 1, $bookingQuery['bindings']);
        }
    }

    public function test_dropping_points_are_distinct_and_include_intermediate_stops(): void
    {
        $request = $this->request('/trip/dropping-points/1', ['date_of_journey' => '12/17/2026']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $payload = app(SiteController::class)->getDroppingPoints($request, 1)->getData(true);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertSame([3, 2], array_column($payload, 'id'));
        $this->assertCount(3, $queries);
        $this->assertStringContainsString('select distinct', $queries[0]['query']);
    }

    public function test_opt_in_date_guide_refresh_uses_the_selected_destination_not_other_trips_or_the_current_page(): void
    {
        DB::table('counters')->insert(['id' => 4, 'name' => 'Other Destination', 'location' => 'OTHER']);
        DB::table('vehicle_routes')->insert(['id' => 2, 'name' => 'Other Route', 'stoppages' => '["1","4"]']);
        DB::table('trips')->where('id', 30)->update(['vehicle_route_id' => 2, 'end_to' => 4]);
        foreach (range(1, 29) as $tripId) {
            DB::table('booked_tickets')->insert([
                'trip_id' => $tripId, 'date_of_journey' => '2026-12-17', 'pickup_point' => 1, 'dropping_point' => 3,
                'seats' => '["1-1","1-2","1-3","1-4","1-5","1-6"]', 'status' => Status::BOOKED_APPROVED,
            ]);
        }
        foreach ([2 => 'fully_booked', 4 => 'available'] as $destination => $expected) {
            $request = $this->request('/tickets', [
                'pickup' => 1, 'destination' => $destination, 'date_of_journey' => '12/17/2026',
                'include_date_guide' => 1,
            ]);
            $payload = app(SiteController::class)->ticket($request)->getData(true);
            $this->assertSame($expected, $payload['date_statuses']['2026-12-17']);
            $this->assertStringNotContainsString('include_date_guide', $payload['url']);
            $this->assertStringContainsString('destination='.$destination, $payload['url']);
            $this->assertSame(31, count($payload['date_statuses']));
        }
        DB::table('booked_tickets')->where('trip_id', 29)->update(['status' => Status::BOOKED_EXPIRED]);
        $request = $this->request('/tickets', [
            'pickup' => 1, 'destination' => 2, 'date_of_journey' => '12/17/2026', 'page' => 1,
            'include_date_guide' => 1,
        ]);
        $payload = app(SiteController::class)->ticket($request)->getData(true);
        $this->assertSame('available', $payload['date_statuses']['2026-12-17']);
        $this->assertSame(2, substr_count($payload['html'], 'js-trip-card'));
        $this->assertStringNotContainsString('data-trip-id="29"', $payload['html']);
        $this->assertStringContainsString('29 departures', $payload['summary_html']);
    }

    public function test_destination_only_search_excludes_trips_ending_before_the_selected_stop(): void
    {
        DB::table('trips')->where('id', '<', 30)->update(['end_to' => 2]);
        $request = $this->request('/tickets', [
            'destination' => 3, 'date_of_journey' => '12/17/2026', 'include_date_guide' => 1,
        ]);
        $payload = app(SiteController::class)->ticket($request)->getData(true);

        $this->assertStringContainsString('1 departure', $payload['summary_html']);
        $this->assertSame(1, substr_count($payload['html'], 'js-trip-card'));
        $this->assertStringContainsString('data-trip-id="30"', $payload['html']);
        $this->assertSame('available', $payload['date_statuses']['2026-12-17']);
    }

    public function test_initial_page_still_receives_calendar_filters_and_batched_card_data(): void
    {
        $this->mock(TripDateAvailabilityService::class)->shouldReceive('statuses')->once()->andReturn([
            '2026-12-16' => TripDateAvailabilityService::FULLY_BOOKED,
            '2026-12-17' => TripDateAvailabilityService::AVAILABLE,
        ]);
        $request = $this->request('/tickets', ['pickup' => 1, 'destination' => 2, 'date_of_journey' => '12/17/2026']);
        $request->headers->set('Accept', 'text/html');
        $data = app(SiteController::class)->ticket($request)->getData();

        $this->assertSame(['2026-12-17'], $data['availableJourneyDates']);
        $this->assertCount(2, $data['tripSeatAvailability']);
        $this->assertCount(2, $data['tripRouteSequences']);
        $this->assertSame([1, 2, 3], $data['tripRouteSequences'][1]->pluck('id')->all());
        $this->assertCount(1, $data['fleetType']);
        $this->assertCount(1, $data['routes']);
        $this->assertCount(3, $data['provinces']);
    }

    public function test_departure_cutoff_remains_correct_at_midnight_and_on_future_dates(): void
    {
        foreach ([['10:00:00', '12/16/2026', 30], ['23:45:00', '12/16/2026', 0], ['23:45:00', '12/17/2026', 30]] as [$time, $date, $count]) {
            $this->travelTo(\Carbon\Carbon::parse('2026-12-16 '.$time, 'Asia/Manila'));
            $this->request('/tickets', ['date_of_journey' => $date]);
            $query = app(SiteController::class)->getTripQuery();
            $this->assertSame($count, $query->count());
            $this->assertStringNotContainsString('STR_TO_DATE', $query->toSql());
        }
    }

    public function test_seat_selection_never_loads_historical_bookings(): void
    {
        DB::table('booked_tickets')->insert([
            'trip_id' => 1, 'date_of_journey' => '2025-01-01', 'pickup_point' => 1, 'dropping_point' => 3,
            'seats' => '["1-1"]', 'status' => Status::BOOKED_APPROVED,
        ]);
        $request = $this->request('/ticket/1/test', ['date_of_journey' => '12/17/2026']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $view = app(SiteController::class)->showSeat($request, 1);
            $queries = collect(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
        $this->assertFalse($view->getData()['trip']->relationLoaded('bookedTickets'));
        $bookingQueries = $queries->filter(fn ($query) => str_contains($query['query'], 'from "booked_tickets"'));
        $this->assertNotEmpty($bookingQueries);
        foreach ($bookingQueries as $query) {
            $this->assertContains('2026-12-17', $query['bindings']);
            $this->assertContains('2026-12-18', $query['bindings']);
        }
        $this->assertSame($view->getData()['stoppages'], $view->getData()['routeSequence']);
    }

    private function request(string $url, array $parameters): Request
    {
        $request = Request::create($url, 'GET', $parameters, [], [], ['HTTP_ACCEPT' => 'application/json']);
        $request->setLaravelSession(app('session')->driver());
        $this->app->instance('request', $request);

        return $request;
    }
}
