<?php

namespace Tests\Feature;

use App\Constants\Status;
use App\Http\Controllers\Gateway\PaymentController;
use App\Http\Middleware\BookingResponseHeaders;
use App\Http\Middleware\VerifyCsrfToken;
use App\Services\BookingSessionRecovery;
use App\Services\ScheduleBoardBroadcaster;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class KioskBookingNavigationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->mock(ScheduleBoardBroadcaster::class)->shouldReceive('passengerTransaction')->andReturnNull();
        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->unsignedBigInteger('start_from');
            $table->unsignedBigInteger('end_to');
        });
        Schema::create('booked_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('kiosk_id')->nullable();
            $table->unsignedBigInteger('payment_source_deposit_id')->nullable();
            $table->unsignedInteger('status');
            $table->string('pnr_number');
            $table->unsignedBigInteger('dropping_point');
            $table->date('date_of_journey');
            $table->timestamps();
        });
        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booked_ticket_id');
            $table->unsignedInteger('method_code')->default(0);
            $table->unsignedInteger('status')->default(Status::PAYMENT_INITIATE);
            $table->string('pchannel')->nullable();
            $table->timestamps();
        });
        Schema::create('slip_series_numbers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booked_ticket_id');
        });
        DB::table('trips')->insert(['id' => 1, 'title' => 'Test Trip', 'start_from' => 1, 'end_to' => 3]);
        DB::table('booked_tickets')->insert([
            'id' => 1, 'trip_id' => 1, 'kiosk_id' => 7, 'status' => Status::BOOKED_PENDING,
            'pnr_number' => 'NAVIGATION', 'dropping_point' => 3, 'date_of_journey' => '2027-01-02',
        ]);
    }

    public function test_repeated_back_requests_do_not_fail_after_the_first_release_clears_the_session(): void
    {
        session(['booked_ticket_id' => 1, 'kiosk_id' => 7]);
        $first = app(PaymentController::class)->releaseSeats($this->request());
        $second = app(PaymentController::class)->releaseSeats($this->request());

        $this->assertSame(303, $first->getStatusCode());
        $this->assertSame($first->getTargetUrl(), $second->getTargetUrl());
        $this->assertDatabaseCount('booked_tickets', 0);
        $this->assertNull(session('booked_ticket_id'));
    }

    public function test_missing_booking_session_restarts_without_releasing_a_ticket(): void
    {
        $response = app(PaymentController::class)->releaseSeats($this->request());

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame(route('ticket', ['kiosk_id' => 7]), $response->getTargetUrl());
        $this->assertDatabaseCount('booked_tickets', 1);
        $this->assertSame('error', session('notify')[0][0]);
    }

    public function test_ajax_back_replays_return_the_same_safe_destination(): void
    {
        session(['booked_ticket_id' => 1, 'kiosk_id' => 7]);
        foreach ([1, 2, 3] as $attempt) {
            $response = app(PaymentController::class)->releaseSeats($this->request([], true));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringContainsString('/ticket/1/test-trip?', $response->getData(true)['redirect_url']);
        }
        $this->assertDatabaseCount('booked_tickets', 0);
    }

    public function test_ajax_expired_session_has_a_recovery_code_and_does_not_query_or_mutate_tickets(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = app(PaymentController::class)->releaseSeats($this->request([], true));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(419, $response->getStatusCode());
        $this->assertSame('booking_session_expired', $response->getData(true)['code']);
        $this->assertSame(route('ticket', ['kiosk_id' => 7]), $response->getData(true)['redirect_url']);
        $this->assertEmpty($queries);
        $this->assertDatabaseCount('booked_tickets', 1);
    }

    public function test_ticket_kiosk_and_user_authorization_checks_remain_enforced(): void
    {
        foreach ([['booked_ticket_id' => 2, 'kiosk_id' => 7], ['booked_ticket_id' => 1, 'kiosk_id' => 8]] as $session) {
            session($session);
            try {
                app(PaymentController::class)->releaseSeats($this->request());
                $this->fail('A different ticket or kiosk must not be released.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        session(['booked_ticket_id' => 1, 'kiosk_id' => 7]);
        DB::table('booked_tickets')->where('id', 1)->update(['user_id' => 9]);
        try {
            app(PaymentController::class)->releaseSeats($this->request());
            $this->fail('A ticket belonging to another user must not be released.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('booked_tickets', 1);
    }

    public function test_a_release_receipt_cannot_clear_a_newer_booking_session(): void
    {
        session(['booked_ticket_id' => 1, 'kiosk_id' => 7]);
        app(PaymentController::class)->releaseSeats($this->request());
        session(['booked_ticket_id' => 2, 'pnr_number' => 'NEW-PASSENGER']);
        try {
            app(PaymentController::class)->releaseSeats($this->request());
            $this->fail('An old form must not modify a newer booking.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame(2, session('booked_ticket_id'));
        $this->assertSame('NEW-PASSENGER', session('pnr_number'));
    }

    public function test_initiated_pending_and_successful_payments_are_never_released(): void
    {
        session(['booked_ticket_id' => 1, 'kiosk_id' => 7]);
        DB::table('deposits')->insert(['id' => 1, 'booked_ticket_id' => 1, 'method_code' => 126, 'pchannel' => 'gcash']);
        foreach ([Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING, Status::PAYMENT_SUCCESS] as $status) {
            DB::table('deposits')->where('id', 1)->update(['status' => $status]);
            $response = app(PaymentController::class)->releaseSeats($this->request([], true));
            $this->assertSame(409, $response->getStatusCode());
            $this->assertSame('payment_already_started', $response->getData(true)['code']);
            $this->assertDatabaseHas('deposits', ['id' => 1, 'status' => $status]);
            $this->assertDatabaseCount('booked_tickets', 1);
            $this->assertSame(1, session('booked_ticket_id'));
        }
    }

    public function test_placeholder_releases_keep_the_audit_record_and_remain_repeatable(): void
    {
        session(['booked_ticket_id' => 1, 'kiosk_id' => 7]);
        DB::table('deposits')->insert(['id' => 1, 'booked_ticket_id' => 1]);
        foreach ([1, 2] as $attempt) {
            $this->assertSame(200, app(PaymentController::class)->releaseSeats($this->request([], true))->getStatusCode());
        }
        $this->assertDatabaseHas('booked_tickets', ['id' => 1, 'status' => Status::BOOKED_EXPIRED]);
        $this->assertDatabaseHas('deposits', ['id' => 1, 'status' => Status::PAYMENT_EXPIRED]);
    }

    public function test_expired_csrf_tokens_are_rejected_with_a_friendly_booking_recovery(): void
    {
        session(['_token' => 'fresh-token', 'booked_ticket_id' => 1, 'kiosk_id' => 7]);
        foreach (['user.deposit.release-seats', 'user.deposit.insert', 'user.deposit.manual.update'] as $routeName) {
            foreach ([false, true] as $json) {
                $request = $this->request(['_token' => 'expired-token'], $json);
                $route = (new \Illuminate\Routing\Route('POST', 'navigation', fn () => null))->name($routeName);
                $request->setRouteResolver(fn () => $route);
                $response = $this->csrfMiddleware()->handle($request, function () {
                    $this->fail('Expired tokens must never reach the booking controller.');
                });
                $this->assertSame($json ? 419 : 303, $response->getStatusCode());
                $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
                $this->assertSame('error', session('notify')[0][0]);
            }
        }
        $this->assertSame('fresh-token', session('_token'));
        $this->assertDatabaseCount('booked_tickets', 1);
    }

    public function test_valid_csrf_still_reaches_the_controller_and_other_routes_keep_standard_protection(): void
    {
        session(['_token' => 'fresh-token']);
        $request = $this->request(['_token' => 'fresh-token']);
        $response = $this->csrfMiddleware()->handle($request, fn () => response('accepted'));
        $this->assertSame('accepted', $response->getContent());

        $this->expectException(\Illuminate\Session\TokenMismatchException::class);
        $this->csrfMiddleware()->handle($this->request(['_token' => 'expired-token']), fn () => response('must not run'));
    }

    public function test_recovery_never_restores_a_ticket_from_a_query_parameter(): void
    {
        $request = $this->request(['booked_ticket_id' => 1]);
        $response = app(PaymentController::class)->deposit($request);
        $this->assertSame(303, $response->getStatusCode());
        $this->assertNull(session('booked_ticket_id'));
        $this->assertDatabaseCount('booked_tickets', 1);
    }

    public function test_payment_submission_with_a_missing_session_never_creates_or_retries_a_payment(): void
    {
        $response = app(PaymentController::class)->depositInsert($this->request([], true));
        $this->assertSame(419, $response->getStatusCode());
        $this->assertSame(BookingSessionRecovery::MESSAGE, $response->getData(true)['message']);
        $this->assertDatabaseCount('deposits', 0);
        Http::assertNothingSent();
    }

    public function test_booking_pages_are_not_cached_and_missing_payment_tracking_recovers(): void
    {
        $request = $this->request();
        $response = app(BookingResponseHeaders::class)->handle($request, fn () => response('Passenger details'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
        $this->app->instance('request', $request);
        foreach (['done', 'depositConfirm', 'manualDepositConfirm'] as $method) {
            $this->assertSame(303, app(PaymentController::class)->{$method}()->getStatusCode());
        }
        $this->assertSame(303, app(PaymentController::class)->manualDepositUpdate($request)->getStatusCode());
    }

    public function test_http_back_requests_pass_real_csrf_and_session_middleware_and_remain_idempotent(): void
    {
        $this->registerHttpRoute();
        $this->withSession(['_token' => 'valid-token', 'booked_ticket_id' => 1, 'kiosk_id' => 7]);
        foreach ([1, 2] as $attempt) {
            $this->postJson('/_navigation-test/release', [
                '_token' => 'valid-token', 'booked_ticket_id' => 1, 'kiosk_id' => 7,
            ])->assertOk()->assertJsonStructure(['redirect_url', 'message']);
        }
        $this->assertDatabaseCount('booked_tickets', 0);
    }

    public function test_http_expired_token_has_a_friendly_noncacheable_response_and_no_side_effects(): void
    {
        $this->registerHttpRoute();
        $this->withSession(['_token' => 'fresh-token', 'booked_ticket_id' => 1, 'kiosk_id' => 7]);
        $response = $this->postJson('/_navigation-test/release', [
            '_token' => 'old-token', 'booked_ticket_id' => 1, 'kiosk_id' => 7,
        ])->assertStatus(419)->assertJsonPath('code', 'booking_session_expired')
            ->assertJsonPath('redirect_url', route('ticket', ['kiosk_id' => 7]));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertDatabaseCount('booked_tickets', 1);
    }

    private function registerHttpRoute(): void
    {
        config(['session.driver' => 'array', 'app.url' => 'http://localhost']);
        app('url')->forceRootUrl('http://localhost');
        $this->app->bind(VerifyCsrfToken::class, fn () => $this->csrfMiddleware());
        Route::middleware([StartSession::class, VerifyCsrfToken::class, BookingResponseHeaders::class])
            ->post('/_navigation-test/release', [PaymentController::class, 'releaseSeats'])
            ->name('user.deposit.release-seats');
    }

    private function csrfMiddleware(): VerifyCsrfToken
    {
        return new class(app(), app(Encrypter::class)) extends VerifyCsrfToken {
            protected function runningUnitTests()
            {
                return false;
            }
        };
    }

    private function request(array $input = [], bool $json = false): Request
    {
        $request = Request::create('/user/payment/release-seats', 'POST', array_merge([
            'booked_ticket_id' => 1, 'kiosk_id' => 7,
        ], $input));
        $request->setLaravelSession(app('session.store'));
        if ($json) {
            $request->headers->set('Accept', 'application/json');
        }

        return $request;
    }
}
