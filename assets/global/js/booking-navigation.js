(function (root, factory) {
    'use strict';
    const api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.BookingNavigation = api;
})(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    function init(options) {
        const win = options.window || window;
        const doc = options.document || document;
        const releaseForm = options.releaseForm;
        const bookingForm = options.bookingForm;
        const controls = Array.from(doc.querySelectorAll('[data-booking-back], #confirmPayment, #backToDetails'));
        const historyKey = 'gvPaymentSeatRelease';
        const ticketId = String(options.ticketId);
        let releasePending = null;
        let paymentPending = false;
        let navigating = false;

        function lock(locked) {
            controls.forEach(function (control) {
                control.disabled = locked;
                control.setAttribute('aria-disabled', String(locked));
            });
            releaseForm.setAttribute('aria-busy', String(locked));
        }

        function navigate(url) {
            const target = new URL(url, win.location.href);
            if (target.origin !== win.location.origin) throw new Error('Invalid booking redirect.');
            navigating = true;
            win.location.replace(target.href);
        }

        async function performRelease() {
            try {
                const response = await win.fetch(releaseForm.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: new win.FormData(releaseForm),
                    redirect: 'error'
                });
                const payload = await response.json();
                if ((response.ok || (response.status === 419 && payload.code === 'booking_session_expired')) && payload.redirect_url) {
                    navigate(payload.redirect_url);
                    return;
                }
                options.notify(payload.message || options.errorMessage);
            } catch (error) {
                options.notify(options.errorMessage);
            } finally {
                if (!navigating) lock(false);
            }
        }

        function release() {
            if (paymentPending || navigating) return Promise.resolve();
            if (releasePending) return releasePending;
            lock(true);
            releasePending = performRelease().finally(function () { releasePending = null; });
            return releasePending;
        }

        releaseForm.addEventListener('submit', function (event) {
            event.preventDefault();
            release();
        });
        bookingForm.addEventListener('submit', function (event) {
            if (releasePending || navigating || paymentPending) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        }, true);

        const currentState = win.history.state || {};
        if (currentState[historyKey] !== ticketId) {
            win.history.replaceState({ ...currentState, [historyKey]: 'release-' + ticketId }, '', win.location.href);
            win.history.pushState({ ...currentState, [historyKey]: ticketId }, '', win.location.href);
        }
        win.addEventListener('popstate', function (event) {
            if (event.state?.[historyKey] !== 'release-' + ticketId) return;
            // Restore the guard before awaiting the POST so repeated Back taps cannot escape it.
            win.history.pushState({ ...(event.state || {}), [historyKey]: ticketId }, '', win.location.href);
            release();
        });
        win.addEventListener('pageshow', function (event) {
            if (event.persisted) navigate(options.refreshUrl);
        });

        return {
            release: release,
            paymentStarted: function () {
                paymentPending = true;
                lock(true);
            }
        };
    }

    return { init: init };
});
