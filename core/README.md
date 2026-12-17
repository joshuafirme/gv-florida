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

## Trip Booking Channel Priority

The Online Booking and Kiosk Booking switches in Add/Edit Trip are master controls. A disabled master channel cannot be reopened by a dated Available rule in Channel Access. For an enabled master channel, dated Blocked rules still close the channel for their selected dates; dated Available rules and dates without rules remain open, subject to normal trip, schedule, seat, and booking-window restrictions. The two channels operate independently.

Disabling or re-enabling a master switch does not delete or rewrite dated settings or their authorization history. Re-enabling the switch restores the saved dated rules. No migration or data backfill is required.

This policy applies to trip discovery, dropping points, calendar availability, seat selection, and server-side booking validation (including the locked booking recheck). A stale passenger page cannot bypass a channel disabled in Edit Trip. The Channel Access response keeps its existing shape: `trip.defaults` contains the master switches and `rules` contains the saved dated settings. The admin modal displays effective blocked states and disables its Available option when the corresponding master switch is off. Closed-channel seat validation continues to return HTTP 422 with `available: false` and the existing closed-channel message.

```sh
php vendor/bin/phpunit tests/Unit/TripBookingChannelTest.php tests/Unit/TripChannelAvailabilityTest.php tests/Unit/TripChannelAccessServiceTest.php tests/Unit/TripDateAvailabilityServiceTest.php
```
