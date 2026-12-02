<?php

use Illuminate\Support\Facades\Route;


Route::
        namespace('Auth')->group(function () {
            Route::middleware('admin.guest')->group(function () {
                Route::controller('LoginController')->group(function () {
                    Route::get('/', 'showLoginForm')->name('login');
                    Route::post('/', 'login')->name('login');
                    Route::get('logout', 'logout')->middleware('admin')->withoutMiddleware('admin.guest')->name('logout');
                });

                // Admin Password Reset
                Route::controller('ForgotPasswordController')->prefix('password')->name('password.')->group(function () {
                    Route::get('reset', 'showLinkRequestForm')->name('reset');
                    Route::post('reset', 'sendResetCodeEmail');
                    Route::get('code-verify', 'codeVerify')->name('code.verify');
                    Route::post('verify-code', 'verifyCode')->name('verify.code');
                });

                Route::controller('ResetPasswordController')->group(function () {
                    Route::get('password/reset/{token}', 'showResetForm')->name('password.reset.form');
                    Route::post('password/reset/change', 'reset')->name('password.change');
                });
            });
        });

Route::middleware('admin')->group(function () {
    Route::controller('AdminController')->group(function () {
        Route::get('unauthorize', function () {
            $pageTitle = "Unauthorize";
            return view('admin.auth.unauthorize', compact('pageTitle'));
        })->name('unauthorize');

        Route::get('dashboard', 'dashboard')->name('dashboard')->middleware(['role:admin.dashboard']);
        Route::get('payment-chart', 'paymentReport')->name('payment.chart');
        Route::get('profile', 'profile')->name('profile');
        Route::post('profile', 'profileUpdate')->name('profile.update');
        Route::get('password', 'password')->name('password');
        Route::post('password', 'passwordUpdate')->name('password.update');
        //Notification
        Route::get('notifications', 'notifications')->name('notifications');
        Route::get('notification/read/{id}', 'notificationRead')->name('notification.read');
        Route::get('notifications/read-all', 'readAllNotification')->name('notifications.read.all');
        Route::post('notifications/delete-all', 'deleteAllNotification')->name('notifications.delete.all');
        Route::post('notifications/delete-single/{id}', 'deleteSingleNotification')->name('notifications.delete.single');

        //Report Bugs
        Route::get('request-report', 'requestReport')->name('request.report');
        Route::post('request-report', 'reportSubmit');

        Route::get('download-attachments/{file_hash}', 'downloadAttachment')->name('download.attachment');
    });

    Route::controller('AdminUserController')->prefix('admin')->group(function () {
        Route::post('users/bulk-status', 'bulkStatus')->name('users.bulk');
        Route::get('users', 'index')->name('users');
        Route::get('users/{id}/authorization-code', 'authorizationCode')->name('users.authorization.code');
        Route::post('users', 'store')->name('users.store');
        Route::post('users/{id}', 'update')->name('users.update');
        Route::post('users/remove/{id}', 'remove')->name('users.remove');
    });

    Route::controller('RoleController')->group(function () {
        Route::post('roles/bulk-status', 'bulkStatus')->name('roles.bulk');
        Route::get('roles', 'index')->name('roles');
        Route::post('roles', 'store')->name('roles.store');
        Route::post('roles/{id}', 'update')->name('roles.update');
        Route::post('roles/remove/{id}', 'remove')->name('roles.remove');
    });

    Route::controller('CounterController')->name('counter.')->prefix('counter')->group(function () {

        Route::get('reservation-slip', 'reservationSlip')->name('reservation-slip');
        Route::post('reservation-slip', 'updateReservationSlip')->name('reservation-slip.udpate');

        Route::delete('remove/{id}', 'remove')->name('remove');
        Route::post('bulk-status', 'bulkStatus')->name('bulk');
        Route::get('', 'counters')->name('index');
        Route::get('schedule-board/{id}', 'scheduleBoard')->name('scheduleBoard');
        Route::get('schedule-board/json/{id}', 'scheduleBoardJSON')->name('scheduleBoardJSON');
        Route::post('/{id?}', 'counterStore')->name('store');
        Route::post('status/{id}', 'status')->name('status');
    });

    Route::controller('ScheduleBoardController')
        ->name('counter.schedule-board.')
        ->prefix('counter/{counter}/schedule-board/manage')
        ->middleware('role:admin.counter.schedule-board.manage')
        ->group(function () {
            Route::get('/', 'index')->name('manage');
            Route::post('settings', 'updateSettings')->name('settings');
            Route::post('trips', 'updateTrips')->name('trips');
            Route::post('advertisements', 'storeAdvertisement')->name('advertisements.store');
            Route::post('advertisements/{advertisement}', 'updateAdvertisement')->name('advertisements.update');
            Route::post('advertisements/{advertisement}/delete', 'destroyAdvertisement')->name('advertisements.destroy');
            Route::post('notices', 'storeNotice')->name('notices.store');
            Route::post('notices/{notice}', 'updateNotice')->name('notices.update');
            Route::post('notices/{notice}/delete', 'destroyNotice')->name('notices.destroy');
        });

    Route::controller('KioskController')->name('kiosk.')->prefix('kiosk')->group(function () {
        Route::get('', 'kiosks')->name('index');
        Route::post('/{id?}', 'kioskStore')->name('store');
        Route::get('/open/{id}', 'openKiosk')->name('open');
        Route::post('status/{id}', 'status')->name('status');
    });

    Route::controller('DiscountController')->name('discount.')->prefix('discount')->group(function () {
        Route::get('', 'discounts')->name('index');
        Route::post('/{id?}', 'DiscountStore')->name('store');
        Route::get('/open/{id}', 'openDiscount')->name('open');
        Route::post('status/{id}', 'status')->name('status');
    });

    Route::controller('AdvanceBookingController')->name('advance.booking.')->prefix('advance-booking')->group(function () {
        Route::post('update-allowed-days', 'updateAllowedAdvanceBookingDays')->name('update-allowed-days');
        Route::get('settings', 'advanceBookingDaysSettings')->name('settings');
    });

    Route::controller('ManageFleetController')->name('fleet.')->prefix('fleet')->group(function () {

        Route::prefix('layouts')->name('layouts.')->group(function () {
            Route::get('', 'layout')->name('index');
            Route::post('store/{id?}', 'layoutStore')->name('store');
            Route::post('remove/{id}', 'removeLayout')->name('remove');
        });

        Route::prefix('type')->name('type.')->group(function () {
            Route::get('', 'type')->name('index');
            Route::get('details/{id}', 'seatLayoutDetails')->name('seatLayoutDetails');
            Route::post('preview', 'typePreview')->name('preview');
            Route::post('store/{id?}', 'typeStore')->name('store');
            Route::post('status/{id}', 'typeStatus')->name('status');
        });

        Route::prefix('vehicles')->name('vehicles.')->group(function () {
            Route::get('', 'vehicles')->name('index');
            Route::post('store/{id?}', 'vehiclesStore')->name('store');
            Route::post('status/{id}', 'vehicleStatus')->name('status');
            Route::post('delete/{id}', 'deleteVehicle')->name('delete');
        });
    });

    Route::controller('ManageTripController')->prefix('manage')->name('trip.')->group(function () {
        Route::prefix('trip')->group(function () {
            Route::get('/', 'trips')->name('list');
            Route::post('/store/{id?}', 'tripStore')->name('store');
            Route::post('status/{id}', 'tripStatus')->name('status');
            Route::post('/change-all-status', 'changeAllStatus')->name('changeAllStatus');
            Route::get('reservation-slip/{id}', 'reservationSlip')->name('reservationSlip');
            Route::get('manifest-seat-layout/{trip_id}', 'manifestSeatLayout')->name('manifestSeatLayout');
            Route::get('manifest-seat-layout/{trip_id}/pdf', 'manifestSeatLayoutPdf')->name('manifestSeatLayoutPdf');
            Route::post('bulk-status', 'bulkTripStatus')->name('bulk');

        });

        Route::prefix('route')->name('route.')->group(function () {
            Route::get('/', 'routeList')->name('index');
            Route::get('route-form/{id?}', 'routeForm')->name('form');
            Route::post('store', 'routeStore')->name('store');
            Route::get('edit/{id}', 'routeEdit')->name('edit');
            Route::post('update/{id}', 'routeUpdate')->name('update');
            Route::post('status/{id}', 'routeStatus')->name('status');
            Route::post('bulk-status', 'bulkStatus')->name('bulk');
        });

        Route::prefix('schedule')->name('schedule.')->group(function () {
            Route::get('/', 'schedules')->name('index');
            Route::post('store/{id?}', 'scheduleStore')->name('store');
            Route::post('status/{id}', 'scheduleStatus')->name('status');
            Route::post('bulk-status', 'bulkScheduleStatus')->name('bulk');
        });

        Route::prefix('assigned-vehicle')->name('vehicle.assign.')->group(function () {
            Route::get('/', 'assignedVehicleLists')->name('index');
            Route::post('store/{id?}', 'assignVehicle')->name('store');

        });
    });

    Route::controller('BookingReminderController')
        ->prefix('manage/booking-reminders')
        ->name('trip.booking-reminders.')
        ->middleware('role:admin.trip.booking-reminders.index')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::post('{reminder}', 'update')->name('update');
            Route::post('{reminder}/status', 'status')->name('status');
            Route::post('{reminder}/move', 'move')->name('move');
            Route::post('{reminder}/delete', 'destroy')->name('destroy');

            Route::post('trip-codes/store', 'storeTripCode')->name('trip-codes.store');
            Route::post('trip-codes/{tripCode}', 'updateTripCode')->name('trip-codes.update');
            Route::post('trip-codes/{tripCode}/status', 'statusTripCode')->name('trip-codes.status');
            Route::post('trip-codes/{tripCode}/move', 'moveTripCode')->name('trip-codes.move');
            Route::post('trip-codes/{tripCode}/delete', 'destroyTripCode')->name('trip-codes.destroy');
        });

    Route::controller('AdminSeatLockController')
        ->prefix('manage/trip/{trip}/seat-locks')
        ->name('trip.seat-locks.')
        ->middleware('role:admin.trip.seat-locks.index')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'change')->name('change');
            Route::post('/priority-access', 'priorityAccess')->name('priority-access');
        });

    Route::controller('TripChannelAccessController')
        ->prefix('manage/trip/{trip}/channel-access')
        ->name('trip.channel-access.')
        ->middleware('role:admin.trip.channel-access.index')
          ->group(function () {
              Route::get('/', 'index')->name('index');
              Route::post('/authorize', 'authorizeCode')->name('authorize');
              Route::delete('/rules/{availability}', 'destroy')->name('destroy');
              Route::post('/', 'store')->name('store');
          });



    Route::controller('VehicleTicketController')->prefix('manage')->name('trip.ticket.')->group(function () {

        Route::prefix('price')->name('price.')->group(function () {
            Route::get('/', 'ticketPriceList')->name('index');
            Route::get('form/{id?}', 'ticketPriceForm')->name('form');
            Route::post('store', 'ticketPriceStore')->name('store');
            Route::get('edit/{id}', 'ticketPriceEdit')->name('edit');
            Route::post('update/{id}', 'ticketPriceUpdate')->name('update');
            Route::post('delete/{id}', 'ticketPriceDelete')->name('delete');
        });

        Route::get('price/check_price', 'checkTicketPrice')->name('check_price');
        Route::get('route-data', 'getRouteData')->name('get_route_data');
        Route::post('cancel-booking/{id}', 'cancelBooking')->name('cancel.booking');
        Route::post('update-booking-date/{id}', 'updateBookingDate')->name('update.booking.date');
        Route::get('get-seat-layout', 'getSeatLayout')->name('get-seat-layout');
        Route::get('rebook/{id}/options', 'rebookingOptions')->name('rebook.options');
        Route::get('rebook/{id}/availability', 'rebookingAvailability')->name('rebook.availability');
        Route::post('rebook/{id}/confirm', 'confirmRebooking')->name('rebook.confirm');
        Route::get('transfer/{slip}/options', 'transferOptions')->name('transfer.options');
        Route::get('transfer/{slip}/availability', 'transferAvailability')->name('transfer.availability');
        Route::post('transfer/{slip}/hold', 'holdTransferSeat')->name('transfer.hold');
        Route::post('transfer/{slip}/release', 'releaseTransferSeat')->name('transfer.release');
        Route::post('transfer/{slip}/confirm', 'confirmTransfer')->name('transfer.confirm');
    });

    Route::controller('VehicleTicketController')->prefix('tickets')->name('vehicle.ticket.')->group(function () {
        Route::get('booked', 'booked')->name('booked');
        Route::get('rebooked', 'rebooked')->name('rebooked');
        Route::get('rebooked/{event}/details', 'rebookedDetails')->name('rebooked.details');
        Route::get('refunded', 'refunded')->name('refunded');
        Route::get('refund/{slip}/options', 'refundOptions')->name('refund.options');
        Route::post('refund/{slip}/confirm', 'confirmRefund')->name('refund.confirm');
        Route::get('cancelled', 'cancelled')->name('cancelled');
        Route::get('cancel/{slip}/options', 'cancelOptions')->name('cancel.options');
        Route::post('cancel/{slip}/authorize', 'authorizeCancellation')->name('cancel.authorize');
        Route::post('cancel/{slip}/confirm', 'confirmCancellation')->name('cancel.confirm');
        Route::get('cancel/{id}/acknowledgment', 'cancellationAcknowledgment')->name('cancel.acknowledgment');
        Route::get('voided', 'voided')->name('voided');
        Route::get('void/{slip}/options', 'voidOptions')->name('void.options');
        Route::post('void/{slip}/confirm', 'confirmVoid')->name('void.confirm');
        Route::get('void/{id}/details', 'voidDetails')->name('void.details');
        Route::get('pending', 'pending')->name('pending');
        Route::get('rejected', 'rejected')->name('rejected');
        Route::get('all', 'list')->name('list');
        Route::get('pending/details/{id}', 'pendingDetails')->name('pending.details');
        Route::get('{scope}/search', 'search')->name('search');
        Route::post('{ticket}/notify-passenger', 'notifyPassenger')->name('notify');
    });

    Route::controller('OnlineTicketValidationController')
        ->prefix('online-ticket-validation')
        ->name('online.ticket.validation.')
        ->middleware('role:admin.online.ticket.validation.index')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('{slip}/details', 'details')->name('details');
            Route::post('{slip}/discount', 'applyDiscount')->name('discount');
            Route::post('{slip}/validate', 'validateTicket')->name('validate');
        });





    // Users Manage user
    Route::controller('ManageUsersController')->name('users.')->prefix('users')->group(function () {
        Route::get('/', 'allUsers')->name('all');
        Route::get('active', 'activeUsers')->name('active');
        Route::get('banned', 'bannedUsers')->name('banned');
        Route::get('email-verified', 'emailVerifiedUsers')->name('email.verified');
        Route::get('email-unverified', 'emailUnverifiedUsers')->name('email.unverified');
        Route::get('mobile-unverified', 'mobileUnverifiedUsers')->name('mobile.unverified');
        Route::get('mobile-verified', 'mobileVerifiedUsers')->name('mobile.verified');

        Route::get('detail/{id}', 'detail')->name('detail');
        Route::post('update/{id}', 'update')->name('update');
        Route::post('add-sub-balance/{id}', 'addSubBalance')->name('add.sub.balance');
        Route::get('send-notification/{id}', 'showNotificationSingleForm')->name('notification.single');
        Route::post('send-notification/{id}', 'sendNotificationSingle')->name('notification.single');
        Route::get('login/{id}', 'login')->name('login');
        Route::post('status/{id}', 'status')->name('status');

        Route::get('send-notification', 'showNotificationAllForm')->name('notification.all');
        Route::post('send-notification', 'sendNotificationAll')->name('notification.all.send');
        Route::get('list', 'list')->name('list');
        Route::get('count-by-segment/{methodName}', 'countBySegment')->name('segment.count');
        Route::get('notification-log/{id}', 'notificationLog')->name('notification.log');
    });

    Route::controller('PaymentSettingController')
        ->prefix('payment-settings')
        ->name('payment.settings.')
        ->middleware('role:admin.setting.system')
        ->group(function () {
            Route::get('/', 'edit')->name('edit');
            Route::put('/', 'update')->name('update');
        });

    Route::controller('DeveloperController')->prefix('developer')->name('developer.')->group(function () {
        Route::middleware('role:admin.developer.payment.transactions')->group(function () {
            Route::get('payment-transactions', 'paymentTransactions')->name('payment.transactions');
            Route::get('payment-transactions/export', 'exportPaymentTransactions')->name('payment.transactions.export');
        });

        Route::get('webhook-logs', 'webhookLogs')
            ->middleware('role:admin.developer.webhook.logs')
            ->name('webhook.logs');
    });

    Route::get('gateway/automatic/{path?}', function () {
        return to_route('admin.payment.settings.edit');
    })->where('path', '.*')->name('gateway.automatic.index');

    Route::get('gateway/manual/{path?}', function () {
        return to_route('admin.payment.settings.edit');
    })->where('path', '.*')->name('gateway.manual.index');


    // DEPOSIT SYSTEM
    Route::controller('DepositController')->prefix('deposit')->name('deposit.')->group(function () {
        Route::get('all/{user_id?}', 'deposit')->name('list');
        Route::get('export', 'export');
        Route::get('pending/scan', 'scanPending')->name('pending.scan');
        Route::post('pending/{deposit}/discount', 'adjustPendingDiscount')
            ->middleware('role:admin.deposit.pending')
            ->name('pending.discount');
        Route::get('pending/status', 'pendingStatus')->name('pending.status');
        Route::post('pending/processing/heartbeat', 'renewProcessing')->name('pending.processing.heartbeat');
        Route::post('pending/processing/release', 'releaseProcessing')->name('pending.processing.release');
        Route::post('pending/confirm', 'confirmPendingPayment')
            ->middleware('role:admin.deposit.pending')
            ->name('pending.confirm');
        Route::get('pending/{user_id?}', 'pending')->name('pending');
        Route::get('rejected/{user_id?}', 'rejected')->name('rejected');
        Route::get('approved/{user_id?}', 'approved')->name('approved');
        Route::get('successful/{user_id?}', 'successful')->name('successful');
        Route::get('initiated/{user_id?}', 'initiated')->name('initiated');
        Route::get('expired/{user_id?}', 'expired')->name('expired');
        Route::get('details/{id}', 'details')->name('details');
        Route::post('status-override', 'overrideStatus')->name('status.override');
        Route::post('{deposit}/reconcile', 'reconcilePayment')->name('reconcile');
        Route::post('reject', 'reject')->name('reject');
        Route::post('approve/{id}', 'approve')->name('approve');
    });



    // Report
    Route::controller('ReportController')->prefix('report')->name('report.')->group(function () {
        Route::get('audit-trail', 'auditTrail')->name('audit.trail');
        Route::get('shift-end', 'shiftEnd')->name('shift.end');
        Route::get('shift-end/pdf', 'shiftEndPdf')->name('shift.end.pdf');
        Route::get('daily', 'daily')->name('daily');
        Route::get('daily/pdf', 'dailyPdf')->name('daily.pdf');
        Route::get('daily/csv', 'dailyCsv')->name('daily.csv')->middleware('role:admin.report.daily');
        Route::get('transaction/{user_id?}', 'transaction')->name('transaction');
        Route::get('login/history', 'loginHistory')->name('login.history');
        Route::get('travel-manifest', 'travelManifest')->name('travelManifest');
        Route::get('login/ipHistory/{ip}', 'loginIpHistory')->name('login.ipHistory');
        Route::get('notification/history', 'notificationHistory')->name('notification.history');
        Route::get('email/detail/{id}', 'emailDetails')->name('email.details');
    });


    // Admin Support
    Route::controller('SupportTicketController')->prefix('ticket')->name('ticket.')->group(function () {
        Route::get('/', 'tickets')->name('index');
        Route::get('pending', 'pendingTicket')->name('pending');
        Route::get('closed', 'closedTicket')->name('closed');
        Route::get('answered', 'answeredTicket')->name('answered');
        Route::get('view/{id}', 'ticketReply')->name('view');
        Route::post('reply/{id}', 'replyTicket')->name('reply');
        Route::post('close/{id}', 'closeTicket')->name('close');
        Route::get('download/{attachment_id}', 'ticketDownload')->name('download');
        Route::post('delete/{id}', 'ticketDelete')->name('delete');
    });


    // Language Manager
    Route::controller('LanguageController')->prefix('language')->name('language.')->group(function () {
        Route::get('/', 'langManage')->name('manage');
        Route::post('/', 'langStore')->name('manage.store');
        Route::post('delete/{id}', 'langDelete')->name('manage.delete');
        Route::post('update/{id}', 'langUpdate')->name('manage.update');
        Route::get('edit/{id}', 'langEdit')->name('key');
        Route::post('import', 'langImport')->name('import.lang');
        Route::post('store/key/{id}', 'storeLanguageJson')->name('store.key');
        Route::post('delete/key/{id}', 'deleteLanguageJson')->name('delete.key');
        Route::post('update/key/{id}', 'updateLanguageJson')->name('update.key');
        Route::get('get-keys', 'getKeys')->name('get.key');
    });

    Route::controller('GeneralSettingController')->group(function () {

        Route::get('system-setting', 'systemSetting')->name('setting.system');
        Route::get('system-setting/kiosk-settings', 'kioskSettings')->name('setting.kiosk');
        Route::post('system-setting/kiosk-settings', 'kioskSettingsUpdate')->name('setting.kiosk.update');

        // General Setting
        Route::get('general-setting', 'general')->name('setting.general');
        Route::post('general-setting', 'generalUpdate');

        Route::get('setting/social/credentials', 'socialiteCredentials')->name('setting.socialite.credentials');
        Route::post('setting/social/credentials/update/{key}', 'updateSocialiteCredential')->name('setting.socialite.credentials.update');
        Route::post('setting/social/credentials/status/{key}', 'updateSocialiteCredentialStatus')->name('setting.socialite.credentials.status.update');

        //configuration
        Route::get('setting/system-configuration', 'systemConfiguration')->name('setting.system.configuration');
        Route::post('setting/system-configuration', 'systemConfigurationSubmit');

        // Logo-Icon
        Route::get('setting/logo-icon', 'logoIcon')->name('setting.logo.icon');
        Route::post('setting/logo-icon', 'logoIconUpdate')->name('setting.logo.icon');

        //Custom CSS
        Route::get('custom-css', 'customCss')->name('setting.custom.css');
        Route::post('custom-css', 'customCssSubmit');

        Route::get('sitemap', 'sitemap')->name('setting.sitemap');
        Route::post('sitemap', 'sitemapSubmit');

        Route::get('robot', 'robot')->name('setting.robot');
        Route::post('robot', 'robotSubmit');

        //Cookie
        Route::get('cookie', 'cookie')->name('setting.cookie');
        Route::post('cookie', 'cookieSubmit');

        //maintenance_mode
        Route::get('maintenance-mode', 'maintenanceMode')->name('maintenance.mode');
        Route::post('maintenance-mode', 'maintenanceModeSubmit');

    });

    //Notification Setting
    Route::name('setting.notification.')->controller('NotificationController')->prefix('notification')->group(function () {
        //Template Setting
        Route::get('global/email', 'globalEmail')->name('global.email');
        Route::post('global/email/update', 'globalEmailUpdate')->name('global.email.update');

        Route::get('global/sms', 'globalSms')->name('global.sms');
        Route::post('global/sms/update', 'globalSmsUpdate')->name('global.sms.update');

        Route::get('global/push', 'globalPush')->name('global.push');
        Route::post('global/push/update', 'globalPushUpdate')->name('global.push.update');

        Route::get('templates', 'templates')->name('templates');
        Route::get('template/edit/{type}/{id}', 'templateEdit')->name('template.edit');
        Route::post('template/update/{type}/{id}', 'templateUpdate')->name('template.update');

        //Email Setting
        Route::get('email/setting', 'emailSetting')->name('email');
        Route::post('email/setting', 'emailSettingUpdate');
        Route::post('email/test', 'emailTest')->name('email.test');

        //SMS Setting
        Route::get('sms/setting', 'smsSetting')->name('sms');
        Route::post('sms/setting', 'smsSettingUpdate');
        Route::post('sms/test', 'smsTest')->name('sms.test');

        Route::get('notification/push/setting', 'pushSetting')->name('push');
        Route::post('notification/push/setting', 'pushSettingUpdate');
        Route::post('notification/push/setting/upload', 'pushSettingUpload')->name('push.upload');
        Route::get('notification/push/setting/download', 'pushSettingDownload')->name('push.download');
    });

    // Plugin
    Route::controller('ExtensionController')->prefix('extensions')->name('extensions.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('update/{id}', 'update')->name('update');
        Route::post('status/{id}', 'status')->name('status');
    });


    //System Information
    Route::controller('SystemController')->name('system.')->prefix('system')->group(function () {
        Route::get('info', 'systemInfo')->name('info');
        Route::get('server-info', 'systemServerInfo')->name('server.info');
        Route::get('optimize', 'optimize')->name('optimize');
        Route::get('optimize-clear', 'optimizeClear')->name('optimize.clear');
        Route::get('system-update', 'systemUpdate')->name('update');
        Route::post('system-update', 'systemUpdateProcess')->name('update.process');
        Route::get('system-update/log', 'systemUpdateLog')->name('update.log');
    });


    // SEO
    Route::get('seo', 'FrontendController@seoEdit')->name('seo');


    // Frontend
    Route::name('frontend.')->prefix('frontend')->group(function () {

        Route::controller('FrontendController')->group(function () {
            Route::get('index', 'index')->name('index');
            Route::get('templates', 'templates')->name('templates');
            Route::post('templates', 'templatesActive')->name('templates.active');
            Route::get('frontend-sections/{key?}', 'frontendSections')->name('sections');
            Route::post('frontend-content/{key}', 'frontendContent')->name('sections.content');
            Route::get('frontend-element/{key}/{id?}', 'frontendElement')->name('sections.element');
            Route::get('frontend-slug-check/{key}/{id?}', 'frontendElementSlugCheck')->name('sections.element.slug.check');
            Route::get('frontend-element-seo/{key}/{id}', 'frontendSeo')->name('sections.element.seo');
            Route::post('frontend-element-seo/{key}/{id}', 'frontendSeoUpdate');
            Route::post('remove/{id}', 'remove')->name('remove');
        });

        // Page Builder
        Route::controller('PageBuilderController')->group(function () {
            Route::get('manage-pages', 'managePages')->name('manage.pages');
            Route::get('manage-pages/check-slug/{id?}', 'checkSlug')->name('manage.pages.check.slug');
            Route::post('manage-pages', 'managePagesSave')->name('manage.pages.save');
            Route::post('manage-pages/update', 'managePagesUpdate')->name('manage.pages.update');
            Route::post('manage-pages/delete/{id}', 'managePagesDelete')->name('manage.pages.delete');
            Route::get('manage-section/{id}', 'manageSection')->name('manage.section');
            Route::post('manage-section/{id}', 'manageSectionUpdate')->name('manage.section.update');

            Route::get('manage-seo/{id}', 'manageSeo')->name('manage.pages.seo');
            Route::post('manage-seo/{id}', 'manageSeoStore');
        });
    });
});
