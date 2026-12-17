<?php

namespace Tests\Unit;

use App\Models\Trip;
use App\Models\TripChannelAvailability;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TripChannelAvailabilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('trips', function (Blueprint $table) {
            $table->id();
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
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('performed_by_admin_id')->nullable();
            $table->unsignedBigInteger('authorized_by_admin_id')->nullable();
            $table->timestamps();
        });
    }

    public function test_dated_channel_settings_apply_only_when_the_master_channel_is_enabled(): void
    {
        $trip = Trip::query()->create([
            'online_booking_enabled' => true,
            'kiosk_booking_enabled' => false,
        ]);
        $trip->channelAvailabilities()->createMany([
            [
                'journey_date' => '2026-08-25',
                'channel' => TripChannelAvailability::ONLINE,
                'is_enabled' => false,
            ],
            [
                'journey_date' => '2026-08-25',
                'channel' => TripChannelAvailability::KIOSK,
                'is_enabled' => true,
            ],
        ]);

        $this->assertFalse($trip->bookingEnabledFor(null, '2026-08-25'));
        $this->assertFalse($trip->bookingEnabledFor(1, '2026-08-25'));
        $this->assertTrue($trip->bookingEnabledFor(null, '2026-08-26'));
        $this->assertFalse($trip->bookingEnabledFor(1, '2026-08-26'));
    }

    public function test_channel_scope_uses_dated_override_then_falls_back_to_trip_default(): void
    {
        $trip = Trip::query()->create([
            'online_booking_enabled' => true,
            'kiosk_booking_enabled' => false,
        ]);
        $trip->channelAvailabilities()->create([
            'journey_date' => '2026-08-25',
            'channel' => TripChannelAvailability::ONLINE,
            'is_enabled' => false,
        ]);

        $this->assertFalse(Trip::query()->forBookingChannel(null, '2026-08-25')->whereKey($trip->id)->exists());
        $this->assertTrue(Trip::query()->forBookingChannel(null, '2026-08-26')->whereKey($trip->id)->exists());
    }

    public function test_channel_scope_uses_today_when_the_trip_list_has_no_date_filter(): void
    {
        Carbon::setTestNow('2026-08-22 10:00:00');

        try {
            $trip = Trip::query()->create([
                'online_booking_enabled' => true,
                'kiosk_booking_enabled' => true,
            ]);
            $trip->channelAvailabilities()->create([
                'journey_date' => '2026-08-22',
                'channel' => TripChannelAvailability::KIOSK,
                'is_enabled' => false,
            ]);

            $this->assertFalse(
                Trip::query()->forBookingChannel(1)->whereKey($trip->id)->exists(),
                'A kiosk block for today must apply when the ticket filters are cleared.'
            );
            $this->assertTrue(
                Trip::query()->forBookingChannel(null)->whereKey($trip->id)->exists(),
                'The kiosk-only override must not block the online channel.'
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_master_switches_override_dated_access_in_queries_and_loaded_or_unloaded_models(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));

        foreach ([[null, 'online', 'online_booking_enabled', 1], [1, 'kiosk', 'kiosk_booking_enabled', null]] as [$kioskId, $channel, $column, $otherKioskId]) {
            foreach ([true, false] as $masterEnabled) {
                foreach ([null, true, false] as $datedEnabled) {
                    $id = DB::table('trips')->insertGetId(array_replace([
                        'online_booking_enabled' => true, 'kiosk_booking_enabled' => true,
                    ], [$column => $masterEnabled]));
                    if ($datedEnabled !== null) {
                        DB::table('trip_channel_availabilities')->insert([
                            'trip_id' => $id, 'journey_date' => '2026-12-16',
                            'channel' => $channel, 'is_enabled' => $datedEnabled,
                        ]);
                    }
                    $expected = $masterEnabled && $datedEnabled !== false;
                    $trip = Trip::findOrFail($id);

                    $this->assertSame($expected, $trip->bookingEnabledFor($kioskId, '2026-12-16'));
                    $this->assertSame($expected, Trip::forBookingChannel($kioskId, '2026-12-16')->whereKey($id)->exists());
                    $this->assertSame($expected, Trip::forBookingChannel($kioskId)->whereKey($id)->exists());
                    $trip->load('channelAvailabilities');
                    $this->assertSame($expected, $trip->bookingEnabledFor($kioskId, '2026-12-16'));
                    $this->assertSame($masterEnabled, $trip->bookingEnabledFor($kioskId, '2026-12-17'));
                    $this->assertTrue($trip->bookingEnabledFor($otherKioskId, '2026-12-16'));
                }
            }
        }
    }

    public function test_reenabling_a_master_channel_restores_saved_dated_rules_without_changing_them(): void
    {
        foreach ([[null, 'online', 'online_booking_enabled'], [1, 'kiosk', 'kiosk_booking_enabled']] as [$kioskId, $channel, $column]) {
            $id = DB::table('trips')->insertGetId(['online_booking_enabled' => true, 'kiosk_booking_enabled' => true]);
            DB::table('trip_channel_availabilities')->insert([
                ['trip_id' => $id, 'journey_date' => '2026-12-17', 'channel' => $channel, 'is_enabled' => true],
                ['trip_id' => $id, 'journey_date' => '2026-12-18', 'channel' => $channel, 'is_enabled' => false],
            ]);
            $rules = DB::table('trip_channel_availabilities')->where('trip_id', $id)->get()->toJson();
            foreach ([false, true, false] as $enabled) {
                DB::table('trips')->where('id', $id)->update([$column => $enabled]);
                $trip = Trip::findOrFail($id);
                $this->assertSame($enabled, $trip->bookingEnabledFor($kioskId, '2026-12-17'));
                $this->assertSame($enabled, Trip::forBookingChannel($kioskId, '2026-12-17')->whereKey($id)->exists());
                $this->assertFalse($trip->bookingEnabledFor($kioskId, '2026-12-18'));
                $this->assertFalse(Trip::forBookingChannel($kioskId, '2026-12-18')->whereKey($id)->exists());
                $this->assertSame($rules, DB::table('trip_channel_availabilities')->where('trip_id', $id)->get()->toJson());
            }
        }
    }

    public function test_preloaded_rules_are_used_without_extra_queries(): void
    {
        $id = DB::table('trips')->insertGetId(['online_booking_enabled' => true, 'kiosk_booking_enabled' => true]);
        DB::table('trip_channel_availabilities')->insert([
            'trip_id' => $id, 'journey_date' => '2026-12-17', 'channel' => 'online', 'is_enabled' => false,
        ]);
        $trip = Trip::with('channelAvailabilities')->findOrFail($id);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->assertFalse($trip->bookingEnabledFor(null, '2026-12-17'));
            $this->assertTrue($trip->bookingEnabledFor(1, '2026-12-17'));
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }
}
