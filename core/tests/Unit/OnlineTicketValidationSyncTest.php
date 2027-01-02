<?php

namespace Tests\Unit;

use App\Constants\Status;
use App\Http\Controllers\Admin\VehicleTicketController;
use App\Http\Controllers\Admin\OnlineTicketValidationController;
use App\Http\Controllers\User\UserController;
use App\Models\BookedTicket;
use App\Models\CashierTransactionEvent;
use App\Models\Counter;
use App\Models\Admin;
use App\Models\FleetType;
use App\Models\OnlineTicketValidation;
use App\Models\Schedule;
use App\Models\SlipSeriesNumber;
use App\Models\Trip;
use App\Services\OnlineTicketValidationSyncService;
use App\Services\BookingNotificationService;
use App\Services\CashierTransactionRecorder;
use App\Services\TicketPassengerResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class OnlineTicketValidationSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\App\Support\BusinessTime::parse('2026-12-01 10:00:00'));
        Schema::create('booked_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('kiosk_id')->nullable();
            $table->unsignedInteger('trip_id')->default(1);
            $table->unsignedInteger('ticket_count')->default(2);
            $table->unsignedInteger('status')->default(Status::BOOKED_APPROVED);
            $table->string('pnr_number')->default('SYNC-TEST');
            $table->date('date_of_journey')->default('2026-12-02');
            $table->decimal('unit_price', 14, 2);
            $table->decimal('sub_total', 14, 2);
            $table->json('seats');
            $table->json('passenger_manifest')->nullable();
            $table->timestamps();
        });
        Schema::create('slip_series_numbers', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('booked_ticket_id');
            $table->string('seat');
            $table->timestamps();
        });
        Schema::create('discounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('percentage', 8, 2);
        });
        Schema::create('online_ticket_validations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('booked_ticket_id');
            $table->unsignedInteger('slip_series_number_id');
            $table->unsignedInteger('deposit_id')->nullable();
            $table->unsignedInteger('discount_id')->nullable();
            $table->decimal('original_fare', 14, 2);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('discount_percentage', 8, 2)->default(0);
            $table->decimal('net_fare', 14, 2);
            $table->string('passenger_name')->nullable();
            $table->string('passenger_id')->nullable();
            $table->unsignedInteger('validated_by_admin_id')->nullable();
            $table->dateTime('validated_at')->nullable();
            $table->timestamps();
        });
        Schema::create('cashier_transaction_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('slip_series_number_id');
            $table->string('status');
            $table->dateTime('processed_at');
        });
        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('booked_ticket_id');
            $table->decimal('amount', 14, 2);
            $table->decimal('final_amount', 14, 2);
            $table->decimal('charge', 14, 2)->default(0);
            $table->decimal('rate', 10, 2)->default(1);
            $table->unsignedInteger('status')->default(Status::PAYMENT_SUCCESS);
        });
        foreach (['ticket_refunds', 'ticket_cancellations', 'ticket_voids'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('slip_series_number_id');
            });
        }
        DB::table('discounts')->insert(['id' => 1, 'name' => 'Senior Citizen', 'percentage' => 20]);
        DB::table('booked_tickets')->insert([
            'id' => 1, 'user_id' => 5, 'unit_price' => 755, 'sub_total' => 1510,
            'seats' => json_encode(['1-D1', '1-D2']),
            'passenger_manifest' => json_encode([
                ['seat' => '1-D1', 'name' => 'Original Name', 'passenger_type' => 'regular', 'base_fare' => 755,
                    'fare' => 755, 'contact_number' => '09171234567'],
                ['seat' => '1-D2', 'name' => 'Second Passenger', 'passenger_type' => 'regular', 'base_fare' => 755,
                    'fare' => 755, 'contact_number' => '09181234567'],
            ]),
        ]);
        DB::table('slip_series_numbers')->insert([
            ['id' => 101, 'booked_ticket_id' => 1, 'seat' => '1-D1'],
            ['id' => 102, 'booked_ticket_id' => 1, 'seat' => '1-D2'],
        ]);
        DB::table('deposits')->insert(['id' => 1, 'booked_ticket_id' => 1, 'amount' => 1510, 'final_amount' => 1510]);
        DB::table('online_ticket_validations')->insert([
            'id' => 10, 'booked_ticket_id' => 1, 'slip_series_number_id' => 101, 'discount_id' => 1,
            'original_fare' => 755, 'discount_amount' => 150, 'discount_percentage' => 20, 'net_fare' => 605,
            'passenger_name' => 'Verified Name', 'passenger_id' => 'SC-123', 'validated_by_admin_id' => 7,
            'validated_at' => '2026-12-01 10:00:00',
        ]);
    }

    public function test_validation_persists_the_discount_and_passenger_details_for_only_the_selected_seat(): void
    {
        $ticket = $this->synchronize();
        $passenger = (new TicketPassengerResolver())->forSeat($ticket, '1-D1');
        $this->assertSame('Verified Name', $passenger['name']);
        $this->assertSame('Senior Citizen', $passenger['type']);
        $this->assertSame('SC-123', $passenger['id_number']);
        $this->assertSame('0917 123 4567', $passenger['contact_number']);
        $this->assertEquals(755, $passenger['entry']['base_fare']);
        $this->assertEquals(150, $passenger['entry']['discount_amount']);
        $this->assertEquals(605, $passenger['entry']['fare']);
        $this->assertSame(10, $passenger['entry']['online_validation_id']);
        $this->assertSame('Second Passenger', $ticket->passenger_manifest[1]['name']);
        $this->assertEquals(755, $ticket->passenger_manifest[1]['fare']);
        $this->assertEquals(1360, $ticket->sub_total);
        $this->assertEquals(755, $ticket->unit_price);
        $this->assertSame(Status::BOOKED_APPROVED, (int) $ticket->status);
        $this->assertSame(1510.0, (float) DB::table('deposits')->value('final_amount'));
    }

    public function test_repeated_validation_is_idempotent_and_preserves_a_later_fare_change(): void
    {
        $ticket = $this->synchronize();
        $this->assertSame($ticket->passenger_manifest, $this->synchronize()->passenger_manifest);
        $manifest = $ticket->passenger_manifest;
        $manifest[0]['fare'] = 805;
        DB::table('booked_tickets')->where('id', 1)->update([
            'passenger_manifest' => json_encode($manifest), 'sub_total' => 1560,
        ]);
        $this->assertEquals(805, $this->synchronize()->passenger_manifest[0]['fare']);
        $this->assertEquals(1560, BookedTicket::findOrFail(1)->sub_total);
    }

    public function test_unvalidated_discount_does_not_change_the_main_booking(): void
    {
        $validation = OnlineTicketValidation::findOrFail(10);
        $validation->validated_at = null;
        $this->assertNull(app(OnlineTicketValidationSyncService::class)->synchronize($validation));
        $this->assertEquals(1510, BookedTicket::findOrFail(1)->sub_total);
    }

    public function test_validation_completion_automatically_synchronizes_the_booking(): void
    {
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('username');
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('trips', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('user_discounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('deposit_id');
        });
        OnlineTicketValidation::findOrFail(10)->forceFill(['validated_at' => null])->save();
        auth('admin')->setUser((new Admin())->forceFill(['id' => 7, 'name' => 'Validator']));
        $recorder = $this->mock(CashierTransactionRecorder::class);
        $recorder->shouldReceive('recordOnlineValidation')->once();
        $this->mock(BookingNotificationService::class)->shouldReceive('send')->once()->andReturnNull();

        $response = app(OnlineTicketValidationController::class)->validateTicket(SlipSeriesNumber::findOrFail(101));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertEquals(1360, BookedTicket::findOrFail(1)->sub_total);
        $this->assertSame('Verified Name', BookedTicket::findOrFail(1)->passenger_manifest[0]['name']);
    }

    public function test_legacy_booking_without_a_manifest_preserves_other_passengers_fares(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('firstname');
            $table->string('lastname');
            $table->string('mobile')->nullable();
            $table->string('dial_code')->nullable();
        });
        Schema::create('user_discounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('deposit_id');
        });
        DB::table('users')->insert(['id' => 5, 'firstname' => 'Account', 'lastname' => 'Passenger']);
        DB::table('booked_tickets')->where('id', 1)->update(['passenger_manifest' => null]);

        $ticket = $this->synchronize();

        $this->assertEquals(1360, $ticket->sub_total);
        $this->assertSame('Verified Name', $ticket->passenger_manifest[0]['name']);
        $this->assertSame('Account Passenger', $ticket->passenger_manifest[1]['name']);
        $this->assertEquals(755, $ticket->passenger_manifest[1]['fare']);
    }

    public function test_seat_synchronization_after_rebooking_keeps_the_validated_fare(): void
    {
        $ticket = $this->synchronize();
        BookedTicket::withoutEvents(fn () => (new ReflectionMethod(VehicleTicketController::class, 'syncTicketSeats'))
            ->invoke(app(VehicleTicketController::class), $ticket));

        $this->assertEquals(1360, BookedTicket::findOrFail(1)->sub_total);
    }

    public function test_multiple_validated_passengers_are_aggregated_without_changing_each_others_fares(): void
    {
        $this->synchronize();
        DB::table('online_ticket_validations')->insert([
            'id' => 11, 'booked_ticket_id' => 1, 'slip_series_number_id' => 102, 'discount_id' => 1,
            'original_fare' => 755, 'discount_amount' => 375, 'discount_percentage' => 50, 'net_fare' => 380,
            'passenger_name' => 'Second Verified Passenger', 'validated_at' => '2026-12-01 10:01:00',
        ]);
        app(OnlineTicketValidationSyncService::class)->synchronize(OnlineTicketValidation::findOrFail(11));
        $ticket = BookedTicket::findOrFail(1);
        $this->assertEquals(985, $ticket->sub_total);
        $this->assertEquals(605, $ticket->passenger_manifest[0]['fare']);
        $this->assertEquals(380, $ticket->passenger_manifest[1]['fare']);
        $this->assertSame(2, $ticket->fareSummary()['validated_count']);
    }

    public function test_a_zero_payable_fare_and_validation_without_a_discount_are_supported(): void
    {
        OnlineTicketValidation::findOrFail(10)->forceFill(['net_fare' => 0, 'discount_amount' => 755])->save();
        $this->assertEquals(755, $this->synchronize()->sub_total);
        DB::table('online_ticket_validations')->insert([
            'id' => 11, 'booked_ticket_id' => 1, 'slip_series_number_id' => 102,
            'original_fare' => 755, 'net_fare' => 755, 'validated_at' => '2026-12-01 10:01:00',
        ]);
        $ticket = app(OnlineTicketValidationSyncService::class)->synchronize(OnlineTicketValidation::findOrFail(11));
        $this->assertEquals(0, $ticket->passenger_manifest[0]['fare']);
        $this->assertSame('regular', $ticket->passenger_manifest[1]['passenger_type']);
        $this->assertSame(2, $ticket->fareSummary()['validated_count']);
    }

    public function test_repair_migration_updates_existing_validations_and_is_safe_to_rerun(): void
    {
        $migration = require database_path('migrations/2026_12_01_000001_sync_validated_online_ticket_details.php');
        $migration->up();
        $migration->up();
        $this->assertEquals(1360, BookedTicket::findOrFail(1)->sub_total);
        $this->assertSame('Verified Name', BookedTicket::findOrFail(1)->passenger_manifest[0]['name']);
    }

    public function test_repair_does_not_overwrite_a_later_transfer(): void
    {
        DB::table('cashier_transaction_events')->insert([
            'slip_series_number_id' => 101, 'status' => 'Upgraded', 'processed_at' => '2026-12-01 11:00:00',
        ]);
        $this->assertNull(app(OnlineTicketValidationSyncService::class)->synchronize(OnlineTicketValidation::findOrFail(10), true));
        $this->assertEquals(1510, BookedTicket::findOrFail(1)->sub_total);
    }

    public function test_all_tickets_and_passenger_history_read_the_same_validated_details(): void
    {
        $ticket = $this->displayTicket($this->synchronize());
        $slip = SlipSeriesNumber::findOrFail(101);
        $slip->setRelation('bookedTicket', $ticket);
        $slip->setRelation('onlineValidation', OnlineTicketValidation::findOrFail(10)->setRelation('validator', null));
        foreach (['refund', 'cancellation', 'voidRecord'] as $relation) {
            $slip->setRelation($relation, null);
        }
        $slip->setRelation('transactionEvents', collect());
        $allTicket = (new ReflectionMethod(VehicleTicketController::class, 'allTicketData'))
            ->invoke(app(VehicleTicketController::class), $slip);
        $history = (new ReflectionMethod(UserController::class, 'ticketDisplayData'))
            ->invoke(app(UserController::class), $ticket);

        $this->assertSame('Validated', $allTicket['status']);
        $this->assertSame('Verified Name', $allTicket['passenger_name']);
        $this->assertSame('Senior Citizen', $allTicket['passenger_type']);
        $this->assertSame(605.0, $allTicket['fare']);
        $this->assertSame(755.0, $allTicket['original_fare']);
        $this->assertSame(150.0, $allTicket['discount_amount']);
        $this->assertSame('Partially Validated', $history['ticket_status']);
        $this->assertSame(showAmount(1360), $history['fare_amount']);
        $this->assertSame(showAmount(1510), $history['original_fare']);
        $this->assertSame(showAmount(150), $history['discount_amount']);
        $this->assertStringContainsString('Verified Name', $history['passenger_names']);
    }

    public function test_validated_filter_matches_the_ticket_and_excludes_later_rebookings(): void
    {
        $query = (new ReflectionMethod(VehicleTicketController::class, 'allTicketRows'))
            ->invoke(app(VehicleTicketController::class), '', null, null, 'validated');
        $this->assertSame([101], (clone $query)->pluck('slip_series_numbers.id')->all());
        DB::table('cashier_transaction_events')->insert([
            'slip_series_number_id' => 101, 'status' => CashierTransactionEvent::STATUS_REBOOKED,
            'processed_at' => '2026-12-01 11:00:00',
        ]);
        $this->assertSame([], $query->pluck('slip_series_numbers.id')->all());
    }

    private function synchronize(): BookedTicket
    {
        return app(OnlineTicketValidationSyncService::class)->synchronize(OnlineTicketValidation::findOrFail(10));
    }

    private function displayTicket(BookedTicket $ticket): BookedTicket
    {
        $ticket->setRelation('trip', (new Trip())->setRelation('schedule', new Schedule(['start_from' => '17:00:00']))
            ->setRelation('fleetType', new FleetType(['name' => 'Test Bus'])));
        $ticket->setRelation('pickup', new Counter(['name' => 'Origin']));
        $ticket->setRelation('drop', new Counter(['name' => 'Destination']));
        foreach (['user', 'kiosk', 'approvedBy', 'paymentSourceDeposit'] as $relation) {
            $ticket->setRelation($relation, null);
        }
        $ticket->setRelation('deposit', null);

        return $ticket;
    }
}
