<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[WebReinvent](https://webreinvent.com/)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Jump24](https://jump24.co.uk)**
- **[Redberry](https://redberry.international/laravel/)**
- **[Active Logic](https://activelogic.com)**
- **[byte5](https://byte5.de)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Online Payment Recovery Deployment

Back up the database and retain `storage/app/paynamics` merchant payloads and responses before deployment. Deploy the code and these migrations together during maintenance:

```sh
php artisan migrate --path=database/migrations/2026_12_01_000001_track_paynamics_payment_attempts.php --force
php artisan migrate --path=database/migrations/2026_12_01_000002_restore_missing_online_payment_records.php --force
php artisan config:clear
php artisan view:clear
```

The data migration restores missing online payment records without extending expired seat holds. It imports existing local Paynamics responses, but does not call Paynamics or assume cached successes are paid. Rolling it back deliberately retains real payment records. Keep HTTPS certificate verification enabled (`VERIFY_SSL=true`) in production.

Ensure Laravel's scheduler is running. The bounded `paynamics:reconcile --apply --limit=5` background job checks recent online payments every minute, independently of seat expiration. It queries existing Request IDs only; it never creates a charge. Payments remain subject to the original 30-minute deadline. A verified late success either confirms still-available seats or flags the paid booking for staff assistance without issuing conflicting tickets.

### Uncertain Payments

`GR052`, missing provider responses, timeouts after submission, and "no proc response" require reconciliation. Passenger **Pay Now** is hidden and server-side retries are blocked. These records appear in Initiated Payments (or retain their existing rejected/expired status). Authorized payment staff can use **Manual Reconciliation** from Payments lists or payment details. Each attempt retains its Request ID, response, and last checking administrator/time.

The button queries the selected existing Request ID with Paynamics. Only a verified, matching `GR001` confirms payment. Pending, ambiguous, unavailable, or unsuccessful query results do not prove that the acquiring bank did not collect money; uncertainty stays blocked. Staff must verify settlement with Paynamics/the acquiring bank before collecting another payment. There is no automatic "mark paid" or "retry charge" fallback.

### Historical PNR Recovery

Preview a specific PNR without provider calls or data changes:

```sh
php artisan paynamics:reconcile EXAMPLE-PNR
```

After reviewing the PNR, explicitly synchronize verified payments and recover older Request IDs from retained merchant payloads:

```sh
php artisan paynamics:reconcile EXAMPLE-PNR --recover-attempts --apply
```

The `--apply` operation can update payment/booking status and send confirmation notifications. It does not collect money. Older overwritten Request IDs can only be recovered automatically when the original merchant payload links them to that exact PNR. If those files are unavailable, obtain the merchant Request ID-to-PNR mapping from Paynamics for staff review; do not guess or ask the passenger to pay again. Test real callback delivery and merchant queries in the configured Paynamics environment before production rollout.

## Per-Ticket Payment Fees

Before using the per-ticket fixed fee calculation, apply the additive schema migration:

```sh
php artisan migrate --path=database/migrations/2026_12_06_000001_add_payment_fee_breakdown_to_deposits.php --force
```

New online and kiosk booking payments charge `(fixed fee x ticket count) + (discounted fare subtotal x percentage / 100)` for Cash and Paynamics. The existing conversion rate is applied to the resulting payable total. The saved `fee_breakdown` records the count, fixed fee, percentage, and subtotal used to calculate each new payment. Payment lists, details, cashier modals, booking confirmations, transaction details, and vouchers use this saved snapshot for the displayed computation, rather than the current gateway settings.

Unconfigured online recovery placeholders (`method_code = 0`) receive the per-ticket fee when a payment method is first selected. The existing payment record, transaction reference, and expiry deadline are retained, and payment attempts already submitted to Paynamics are resumed without recalculating their charge.

There is no data backfill or repricing of existing payments. Old records have a null snapshot and retain their stored charge without an inferred per-ticket breakdown. Existing legacy cashier discount calculations remain unchanged; new payments retain their captured per-ticket fee policy when a cashier adds or removes a discount. Generic API deposits without a booking/ticket association are not treated as multi-ticket bookings.

## Destination-Specific Date Guide

The Date Guide evaluates all trips that can serve the selected origin-to-destination segment, not just the current results page or trips with that endpoint. Routes running beyond the destination can qualify; trips ending before it cannot. Forward and reverse segments use the same validation as seat selection and booking. Fully Booked means every open matching trip has no bookable seats on that segment. Unrelated destinations cannot make the date available or unavailable.

Changing destination, origin, bus class, province, route, or schedule requests a fresh calendar. The open date picker redraws when it arrives. An old destination's map is cleared while the new one loads, and aborted/out-of-order responses cannot replace the latest map. Opening the calendar also refreshes availability; polling refreshes the guide only while the calendar is open. Ordinary pagination/list-only refreshes do not rebuild the entire advance-booking calendar.

The existing `GET /tickets` JSON response retains `html`, `summary_html`, `journey_date`, and `url`. Clients can opt into the additional `date_statuses` object with `include_date_guide=1` and an `Accept: application/json` header. Its `YYYY-MM-DD` keys map to `available`, `fully_booked`, `no_trip`, or `not_open` for the configured booking window. Supply the existing `pickup`/`counter_id`, `destination`/`selected_destination`, `kiosk_id`, `fleetType[]`, `province`, `routes[]`, and `schedules[]` filters as applicable. The returned canonical `url` omits the opt-in flag. Without the flag, the existing lightweight response and query behavior remain unchanged.

Calendar occupancy includes approved/unexpired seat-holding bookings, active administrator locks, and active unreleased/unconsumed transfer holds. Expired payments and released holds do not block seats. Priority-seat and dated channel restrictions still apply. Seat availability remains a display snapshot; server-side seat validation and transactional booking checks remain authoritative. No booking records, fares, or payment states are rewritten and no migration is required.

Regression checks use local SQLite fixtures and mocked browser fetches, not live bookings or payment providers:

```sh
php vendor/bin/phpunit tests/Unit/TripDateAvailabilityServiceTest.php tests/Feature/TripSearchPerformanceTest.php tests/Unit/TripListPartialRefreshTest.php
node --test tests/JavaScript/trip-date-guide.test.cjs
```

## Booking Query Performance

The trip list batches booked seats, administrator locks, and active transfer holds for the current page and selected travel date. Availability uses three queries regardless of the number of trip cards; route counters are loaded once per page. These are request-local display snapshots, not a cache used to approve bookings. Seat validation and payment processing still check live records and retain their locking safeguards.

Trip-list JSON refreshes do not rebuild the advance-booking calendar or reload unused filter lists. Initial full-page requests still populate the calendar. Route/province matching loads only trip identifiers and route segments; dropping-point discovery deduplicates equivalent trip routes. Seat selection no longer eager-loads a trip's historical bookings. Response fields, pagination totals, booking-channel restrictions, fares, and payment verification rules are unchanged.

Paynamics callbacks resolve legacy, active, and retry Request IDs using separate indexed lookups instead of an OR/EXISTS scan. All matching identifiers are checked for conflicting booking associations before resolution. Provider verification, amount/currency checks, reconciliation rules, and idempotency remain required.

Back up the database, confirm earlier payment-attempt migrations are installed, and apply the additive indexes during a low-traffic deployment:

```sh
php artisan migrate --path=database/migrations/2026_12_16_000001_optimize_booking_hot_path_indexes.php --force
php artisan view:clear
```

The migration adds lookup indexes for user booking history, trip origins, fare configurations, fare segments, frontend content, and legacy provider references. Existing covering indexes are retained without duplication. MySQL uses online DDL (`ALGORITHM=INPLACE, LOCK=NONE`) with a 15-second metadata lock wait; an unsupported online operation or lock timeout fails the migration rather than falling back to a blocking table rebuild. Resolve the contention and retry; index creation still consumes server I/O. No booking/payment data is rewritten. Rollback removes only this migration's named indexes.

Regression checks (SQLite fixtures and mocked provider responses; no live charges):

```sh
php vendor/bin/phpunit tests/Unit/SeatAvailabilityBatchTest.php tests/Unit/BookingHotPathIndexesTest.php tests/Feature/TripSearchPerformanceTest.php tests/Feature/PaynamicsPaymentRecoveryTest.php
```

Compare production query plans, request percentiles, memory, and PHP-FPM slow logs before and after rollout using the same search/date filters. Local query-count checks are not a production latency benchmark. Payment callbacks still contact Paynamics, voucher downloads render PDFs, and expiry cleanup processes due payments with transactional rechecks and notifications; database changes alone cannot eliminate upstream/network, rendering, or broadcasting delays. Do not benchmark production by submitting payments or replaying success callbacks.
