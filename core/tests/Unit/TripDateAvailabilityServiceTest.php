<?php

namespace Tests\Unit;

use App\Constants\Status;
use App\Http\Controllers\Admin\ManageTripController;
use App\Http\Controllers\SiteController;
use App\Models\Trip;
use App\Services\ScheduleBoardBroadcaster;
use App\Services\TripDateAvailabilityService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TripDateAvailabilityServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('schedules', function (Blueprint $table) {
            $table->id();
            $table->time('start_from');
            $table->time('end_at')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('counters', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('location')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('vehicle_routes', function (Blueprint $table) {
            $table->id();
            $table->string('name')->default('Test Route');
            $table->unsignedBigInteger('start_from')->default(1);
            $table->unsignedBigInteger('end_to')->default(3);
            $table->json('stoppages');
            $table->timestamps();
        });
        Schema::create('fleet_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('seat_layout');
            $table->json('deck_seats');
            $table->json('last_row')->nullable();
            $table->json('prefixes')->nullable();
            $table->json('disabled_seats')->nullable();
            $table->string('cr_position')->nullable();
            $table->unsignedInteger('cr_row')->nullable();
            $table->unsignedInteger('cr_row_covered')->nullable();
            $table->unsignedInteger('cr_column_covered')->nullable();
            $table->boolean('cr_override_seat')->default(false);
            $table->timestamps();
        });
        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->unsignedBigInteger('schedule_id');
            $table->unsignedBigInteger('vehicle_route_id');
            $table->unsignedBigInteger('fleet_type_id');
            $table->unsignedBigInteger('start_from');
            $table->unsignedBigInteger('end_to');
            $table->boolean('status')->default(true);
            $table->string('trip_status')->nullable();
            $table->json('day_off')->nullable();
            $table->boolean('online_booking_enabled')->default(true);
            $table->boolean('kiosk_booking_enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('trip_channel_availabilities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->date('journey_date');
            $table->string('channel');
            $table->boolean('is_enabled');
            $table->timestamps();
        });
        Schema::create('trip_priority_seat_accesses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->date('journey_date');
            $table->boolean('online_enabled')->default(false);
            $table->boolean('walk_in_enabled')->default(true);
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->unsignedBigInteger('authorized_by_admin_id')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamps();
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
            $table->unsignedBigInteger('booked_ticket_id')->nullable();
            $table->unsignedInteger('status')->default(0);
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
            $table->timestamps();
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
        Schema::create('kiosks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('counter_id');
            $table->boolean('status')->default(true);
        });
    }

    public function test_it_distinguishes_available_full_closed_and_unscheduled_dates(): void
    {
        Carbon::setTestNow('2026-10-21 09:00:00');

        try {
            DB::table('schedules')->insert([
                'id' => 1,
                'start_from' => '23:00:00',
                'end_at' => '23:30:00',
                'status' => 1,
            ]);
            DB::table('vehicle_routes')->insert([
                'id' => 1,
                'stoppages' => json_encode(['1', '2', '3']),
            ]);
            DB::table('counters')->insert([
                ['id' => 1, 'name' => 'Origin', 'location' => 'METRO MANILA', 'status' => 1],
                ['id' => 2, 'name' => 'Intermediate Stop', 'location' => 'ISABELA', 'status' => 1],
                ['id' => 3, 'name' => 'Endpoint', 'location' => 'CAGAYAN', 'status' => 1],
            ]);
            DB::table('fleet_types')->insert([
                'id' => 1,
                'name' => 'Test Bus',
                'seat_layout' => '1x1',
                'deck_seats' => json_encode([3]),
                'last_row' => json_encode([0]),
                'prefixes' => json_encode(['']),
                'disabled_seats' => json_encode([]),
                'cr_override_seat' => 0,
            ]);
            DB::table('trips')->insert([
                'id' => 1,
                'schedule_id' => 1,
                'vehicle_route_id' => 1,
                'fleet_type_id' => 1,
                'start_from' => 1,
                'end_to' => 3,
                'status' => 1,
                'trip_status' => Status::TRIP_ON_TIME,
                'day_off' => json_encode(['6']),
                'online_booking_enabled' => 1,
                'kiosk_booking_enabled' => 1,
            ]);
            DB::table('booked_tickets')->insert([
                'trip_id' => 1,
                'date_of_journey' => '2026-10-22',
                'pickup_point' => 1,
                'dropping_point' => 3,
                'seats' => json_encode(['1-1', '1-2', '1-3']),
                'status' => Status::BOOKED_APPROVED,
            ]);
            DB::table('trip_channel_availabilities')->insert([
                'trip_id' => 1,
                'journey_date' => '2026-10-23',
                'channel' => 'online',
                'is_enabled' => 0,
            ]);

            $statuses = app(TripDateAvailabilityService::class)->statuses(
                null,
                [],
                1,
                3,
                3
            );

            $this->assertSame(TripDateAvailabilityService::AVAILABLE, $statuses['2026-10-21']);
            $this->assertSame(TripDateAvailabilityService::FULLY_BOOKED, $statuses['2026-10-22']);
            $this->assertSame(TripDateAvailabilityService::NOT_OPEN, $statuses['2026-10-23']);
            $this->assertSame(TripDateAvailabilityService::NO_TRIP, $statuses['2026-10-24']);

            $provinceStatuses = app(TripDateAvailabilityService::class)->statuses(
                null,
                [],
                1,
                null,
                3,
                [],
                'ISABELA'
            );

            $this->assertSame(TripDateAvailabilityService::AVAILABLE, $provinceStatuses['2026-10-21']);
            $this->assertSame(TripDateAvailabilityService::FULLY_BOOKED, $provinceStatuses['2026-10-22']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_edit_trip_master_switches_control_calendar_and_seat_availability(): void
    {
        $this->seedOpenTripWithAvailableRules();
        $service = app(TripDateAvailabilityService::class);

        foreach ([[null, 'online_booking_enabled', 1], [1, 'kiosk_booking_enabled', null]] as [$kioskId, $column, $otherKioskId]) {
            foreach ([false, true] as $enabled) {
                DB::table('trips')->where('id', 1)->update([$column => $enabled]);
                $statuses = $service->statuses($kioskId, $kioskId ? [1] : [], 1, 3, 1);
                $expected = $enabled ? TripDateAvailabilityService::AVAILABLE : TripDateAvailabilityService::NOT_OPEN;
                $this->assertSame($expected, $statuses['2026-12-17']);
                $this->assertSame($expected, $service->tripStatus(Trip::findOrFail(1), '2026-12-17', $kioskId, 1, 3));
                $this->assertSame(TripDateAvailabilityService::AVAILABLE,
                    $service->tripStatus(Trip::findOrFail(1), '2026-12-17', $otherKioskId, 1, 3));
            }
        }
        $this->assertDatabaseCount('trip_channel_availabilities', 2);
        $this->assertSame(2, DB::table('trip_channel_availabilities')->where('is_enabled', true)->count());
    }

    public function test_seat_validation_rejects_a_disabled_master_channel_despite_available_rules(): void
    {
        $this->seedOpenTripWithAvailableRules();
        DB::table('trips')->where('id', 1)->update(['online_booking_enabled' => false, 'kiosk_booking_enabled' => false]);

        foreach ([null, 1] as $kioskId) {
            $request = Request::create('/ticket/validate/1', 'POST', [
                'pickup_point' => 1, 'dropping_point' => 3, 'date_of_journey' => '2026-12-17',
                'seats' => '1-1', 'kiosk_id' => $kioskId,
            ]);
            $response = app(SiteController::class)->validateSeats($request, 1);
            $this->assertSame(422, $response->getStatusCode());
            $this->assertFalse($response->getData(true)['available']);
            $this->assertSame('This trip is closed or not open for booking through this channel.', $response->getData(true)['message']);
        }
        $this->assertDatabaseCount('booked_tickets', 0);
    }

    public function test_saving_edit_trip_overrides_available_rules_without_deleting_them(): void
    {
        $this->seedOpenTripWithAvailableRules();
        $this->mock(ScheduleBoardBroadcaster::class)->shouldReceive('scheduleDataUpdated')->andReturnNull();
        $originalRules = DB::table('trip_channel_availabilities')->get()->toJson();

        foreach ([[false, true], [true, false], [false, false], [true, true]] as [$online, $kiosk]) {
            $request = Request::create('/admin/manage/trip/1', 'POST', [
                'schedule_id' => 1, 'vehicle_route_id' => 1, 'fleet_type_id' => 1,
                'online_booking_enabled' => $online, 'kiosk_booking_enabled' => $kiosk,
            ]);
            $response = app(ManageTripController::class)->tripStore($request, 1);
            $this->assertSame(302, $response->getStatusCode());
            $trip = Trip::findOrFail(1);
            $this->assertSame($online, $trip->bookingEnabledFor(null, '2026-12-17'));
            $this->assertSame($kiosk, $trip->bookingEnabledFor(1, '2026-12-17'));
            $this->assertSame($online, Trip::forBookingChannel(null, '2026-12-17')->whereKey(1)->exists());
            $this->assertSame($kiosk, Trip::forBookingChannel(1, '2026-12-17')->whereKey(1)->exists());
            $this->assertSame($originalRules, DB::table('trip_channel_availabilities')->get()->toJson());
        }
    }

    private function seedOpenTripWithAvailableRules(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00', 'Asia/Manila'));
        Storage::fake('local');
        DB::table('schedules')->insert(['id' => 1, 'start_from' => '23:00:00']);
        DB::table('vehicle_routes')->insert(['id' => 1, 'stoppages' => '["1","2","3"]']);
        DB::table('fleet_types')->insert([
            'id' => 1, 'name' => 'Test Bus', 'seat_layout' => '1x1', 'deck_seats' => '[6]',
            'last_row' => '[0]', 'prefixes' => '[""]', 'disabled_seats' => '[]',
        ]);
        DB::table('trips')->insert([
            'id' => 1, 'title' => 'Test Route - Test Bus', 'schedule_id' => 1, 'vehicle_route_id' => 1,
            'fleet_type_id' => 1, 'start_from' => 1, 'end_to' => 3, 'day_off' => '[]',
            'trip_status' => Status::TRIP_ON_TIME,
        ]);
        DB::table('trip_channel_availabilities')->insert([
            ['trip_id' => 1, 'journey_date' => '2026-12-17', 'channel' => 'online', 'is_enabled' => true],
            ['trip_id' => 1, 'journey_date' => '2026-12-17', 'channel' => 'kiosk', 'is_enabled' => true],
        ]);
        DB::table('counters')->insert(['id' => 1, 'name' => 'Origin']);
        DB::table('kiosks')->insert(['id' => 1, 'counter_id' => 1]);
    }
}
