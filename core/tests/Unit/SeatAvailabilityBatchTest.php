<?php

namespace Tests\Unit;

use App\Constants\Status;
use App\Models\Trip;
use App\Models\VehicleRoute;
use App\Services\SeatConflictService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SeatAvailabilityBatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 16)->setTime(10, 0));
        config(['booking.kiosk_pending_payment_expiry_minutes' => 15]);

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
            $table->dateTime('expiry_limit')->nullable();
            $table->dateTime('processing_lease_expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('admin_seat_locks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->date('date_of_journey');
            $table->string('seat_no');
            $table->boolean('is_active')->default(true);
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
    }

    public function test_batch_matches_live_checks_for_segments_dates_locks_and_payment_expiry(): void
    {
        $forward = $this->trip(1, 1, 4);
        $reverse = $this->trip(2, 4, 1);
        $this->booking(1, 1, 2, 'D1');
        $this->booking(1, 2, 4, 'D2');
        $this->booking(1, 2, 4, 'D3', Status::BOOKED_PENDING);
        $this->booking(1, 2, 4, 'D4', Status::BOOKED_PENDING, ['created_at' => now()->subHour()]);
        $this->booking(1, 2, 4, 'D5', Status::BOOKED_APPROVED, ['date_of_journey' => '2026-12-18']);
        $this->booking(1, 2, 4, 'D6', Status::BOOKED_EXPIRED);
        $leased = $this->booking(1, 2, 4, 'D7', Status::BOOKED_PENDING, ['created_at' => now()->subHour()]);
        DB::table('deposits')->insert([
            'booked_ticket_id' => $leased,
            'status' => Status::PAYMENT_PENDING,
            'expiry_limit' => now()->subMinutes(5),
            'processing_lease_expires_at' => now()->addMinutes(2),
            'created_at' => now()->subHour(),
        ]);
        $this->booking(2, 4, 3, 'U1');
        $this->booking(2, 3, 1, 'U2');
        DB::table('admin_seat_locks')->insert([
            ['trip_id' => 1, 'date_of_journey' => '2026-12-17', 'seat_no' => ' d8 ', 'is_active' => 1],
            ['trip_id' => 1, 'date_of_journey' => '2026-12-17', 'seat_no' => 'D9', 'is_active' => 0],
        ]);
        foreach ([
            ['seat_no' => 'D10'],
            ['seat_no' => 'D11', 'expires_at' => now()->subMinute()],
            ['seat_no' => 'D12', 'released_at' => now()],
            ['seat_no' => 'D13', 'consumed_at' => now()],
            ['seat_no' => 'D14', 'pickup_point_id' => 1, 'dropping_point_id' => 2],
            ['seat_no' => 'D15', 'date_of_journey' => '2026-12-18'],
        ] as $overrides) {
            DB::table('transfer_seat_holds')->insert(array_replace([
                'trip_id' => 1, 'date_of_journey' => '2026-12-17',
                'pickup_point_id' => 2, 'dropping_point_id' => 4,
                'expires_at' => now()->addMinutes(5), 'released_at' => null, 'consumed_at' => null,
            ], $overrides));
        }
        $service = app(SeatConflictService::class);
        $trips = collect([$forward, $reverse]);

        foreach ([[2, 3], [3, 2], [null, null], [99, 3]] as [$pickup, $drop]) {
            $batch = $service->unavailableSeatsForTrips($trips, '2026-12-17', $pickup, $drop);
            foreach ($trips as $trip) {
                $this->assertEqualsCanonicalizing(
                    $service->unavailableSeats($trip, '2026-12-17', $pickup ?: $trip->start_from, $drop ?: $trip->end_to),
                    $batch[$trip->id]
                );
            }
        }
        $batch = $service->unavailableSeatsForTrips($trips, '2026-12-17', 2, 3);
        $this->assertEqualsCanonicalizing(['D2', 'D3', 'D7', 'D8', 'D10'], $batch[1]);
        $this->assertSame(['U2'], $batch[2]);

        $this->booking(1, 2, 4, 'D16');
        $this->assertNotContains('D16', $batch[1]);
        $this->assertContains('D16', $service->unavailableSeats($forward, '2026-12-17', 2, 3));
    }

    public function test_availability_query_count_is_constant_as_the_trip_page_grows(): void
    {
        $service = app(SeatConflictService::class);
        foreach ([1, 40] as $count) {
            $trips = collect(range(1, $count))->map(fn ($id) => $this->trip($id, 1, 4));
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $result = $service->unavailableSeatsForTrips($trips, '2026-12-17');
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }
            $this->assertCount($count, $result);
            $this->assertCount(3, $queries);
            $this->assertStringNotContainsString('date(', implode(' ', array_column($queries, 'query')));
        }
    }

    public function test_empty_pages_do_not_query_availability_tables(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->assertSame([], app(SeatConflictService::class)->unavailableSeatsForTrips(collect(), '2026-12-17'));
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_day_ranges_also_match_timestamp_backed_dates_without_including_the_next_day(): void
    {
        $trip = $this->trip(1, 1, 4);
        $this->booking(1, 1, 4, 'D1', Status::BOOKED_APPROVED, ['date_of_journey' => '2026-12-17 23:59:59']);
        $this->booking(1, 1, 4, 'D2', Status::BOOKED_APPROVED, ['date_of_journey' => '2026-12-18 00:00:00']);
        DB::table('admin_seat_locks')->insert([
            'trip_id' => 1, 'date_of_journey' => '2026-12-17 00:00:00', 'seat_no' => 'D3',
        ]);
        DB::table('transfer_seat_holds')->insert([
            'trip_id' => 1, 'date_of_journey' => '2026-12-17 12:00:00', 'seat_no' => 'D4',
            'pickup_point_id' => 1, 'dropping_point_id' => 4, 'expires_at' => now()->addMinutes(5),
        ]);
        $service = app(SeatConflictService::class);

        $this->assertSame(['D1', 'D3', 'D4'], $service->unavailableSeatsForTrips(collect([$trip]), '2026-12-17')[1]);
        $this->assertSame(['D1', 'D3', 'D4'], $service->unavailableSeats($trip, '2026-12-17', 1, 4));
    }

    private function trip(int $id, int $start, int $end): Trip
    {
        return (new Trip)->forceFill(['id' => $id, 'start_from' => $start, 'end_to' => $end])
            ->setRelation('route', (new VehicleRoute)->forceFill(['stoppages' => ['1', '2', '3', '4']]));
    }

    private function booking(int $tripId, int $pickup, int $drop, string $seat, int $status = Status::BOOKED_APPROVED, array $overrides = []): int
    {
        return DB::table('booked_tickets')->insertGetId(array_replace([
            'trip_id' => $tripId, 'pickup_point' => $pickup, 'dropping_point' => $drop,
            'date_of_journey' => '2026-12-17', 'seats' => json_encode([$seat]),
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ], $overrides));
    }
}
