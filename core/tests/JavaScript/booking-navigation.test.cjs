const test = require('node:test');
const assert = require('node:assert/strict');
const { init } = require('../../../assets/global/js/booking-navigation.js');

function harness() {
    const events = {};
    const requests = [];
    const redirects = [];
    const messages = [];
    const controls = Array.from({ length: 3 }, () => ({ disabled: false, setAttribute() {} }));
    function form() {
        return { events: {}, action: 'https://booking.test/user/payment/release-seats',
            setAttribute() {}, addEventListener(name, handler) { this.events[name] = handler; } };
    }
    const releaseForm = form();
    const bookingForm = form();
    const win = {
        location: { href: 'https://booking.test/user/payment/deposit?kiosk_id=7', origin: 'https://booking.test',
            replace(url) { redirects.push(url); } },
        history: { state: null, pushes: [],
            replaceState(state) { this.state = state; },
            pushState(state) { this.state = state; this.pushes.push(state); } },
        FormData: class { constructor(form) { this.form = form; } },
        fetch(url, options) {
            return new Promise((resolve, reject) => requests.push({ url, options, resolve, reject }));
        },
        addEventListener(name, handler) { events[name] = handler; }
    };
    const navigation = init({ window: win, document: { querySelectorAll() { return controls; } },
        releaseForm, bookingForm, ticketId: 1, refreshUrl: '/user/payment/deposit?kiosk_id=7',
        errorMessage: 'Unable to go back safely.', notify(message) { messages.push(message); } });
    const respond = (index, status, payload) => requests[index].resolve({
        ok: status >= 200 && status < 300, status, json: async () => payload
    });
    return { events, requests, redirects, messages, controls, releaseForm, bookingForm, win, navigation, respond };
}

test('rapid Back clicks send only one CSRF-protected POST and use replace navigation', async () => {
    const h = harness();
    const pending = h.navigation.release();
    for (let i = 0; i < 30; i++) {
        h.releaseForm.events.submit({ preventDefault() {} });
        assert.equal(h.navigation.release(), pending);
    }
    assert.equal(h.requests.length, 1);
    assert.ok(h.controls.every(control => control.disabled));
    assert.equal(h.requests[0].options.body.form, h.releaseForm);
    assert.equal(h.requests[0].options.credentials, 'same-origin');
    assert.equal(h.requests[0].options.redirect, 'error');
    h.respond(0, 200, { redirect_url: '/ticket/1/test-trip?kiosk_id=7' });
    await pending;
    assert.deepEqual(h.redirects, ['https://booking.test/ticket/1/test-trip?kiosk_id=7']);
    await h.navigation.release();
    assert.equal(h.requests.length, 1);
});

test('browser Back is rearmed immediately while the release is still loading', async () => {
    const h = harness();
    for (let i = 0; i < 20; i++) h.events.popstate({ state: { gvPaymentSeatRelease: 'release-1' } });
    assert.equal(h.requests.length, 1);
    assert.equal(h.win.history.pushes.length, 21);
    assert.equal(h.win.history.state.gvPaymentSeatRelease, '1');
    h.respond(0, 200, { redirect_url: '/tickets?kiosk_id=7' });
    await h.navigation.release();
});

test('expired sessions restart safely and never retry the POST', async () => {
    const h = harness();
    const pending = h.navigation.release();
    h.respond(0, 419, { code: 'booking_session_expired', redirect_url: '/tickets?kiosk_id=7' });
    await pending;
    assert.deepEqual(h.redirects, ['https://booking.test/tickets?kiosk_id=7']);
    assert.equal(h.requests.length, 1);
});

test('a started payment refuses release and displays its reason', async () => {
    const h = harness();
    const pending = h.navigation.release();
    h.respond(0, 409, { code: 'payment_already_started', message: 'Please check the existing payment.' });
    await pending;
    assert.deepEqual(h.messages, ['Please check the existing payment.']);
    assert.deepEqual(h.redirects, []);
    assert.ok(h.controls.every(control => !control.disabled));
});

test('a network error permits a deliberate retry but never retries automatically', async () => {
    const h = harness();
    const pending = h.navigation.release();
    h.requests[0].reject(new Error('offline'));
    await pending;
    assert.equal(h.requests.length, 1);
    assert.deepEqual(h.messages, ['Unable to go back safely.']);
    assert.ok(h.controls.every(control => !control.disabled));
    const retry = h.navigation.release();
    h.respond(1, 200, { redirect_url: '/tickets' });
    await retry;
    assert.equal(h.requests.length, 2);
});

test('Back and payment submission cannot race each other', async () => {
    const h = harness();
    const pending = h.navigation.release();
    let prevented = 0;
    h.bookingForm.events.submit({ preventDefault() { prevented++; }, stopImmediatePropagation() { prevented++; } });
    assert.equal(prevented, 2);
    h.respond(0, 409, { message: 'Already processing' });
    await pending;
    h.navigation.paymentStarted();
    await h.navigation.release();
    assert.equal(h.requests.length, 1);
    assert.ok(h.controls.every(control => control.disabled));
});

test('bfcache restoration performs a fresh GET rather than replaying a POST', () => {
    const h = harness();
    h.events.pageshow({ persisted: false });
    assert.deepEqual(h.redirects, []);
    h.events.pageshow({ persisted: true });
    assert.deepEqual(h.redirects, ['https://booking.test/user/payment/deposit?kiosk_id=7']);
    assert.equal(h.requests.length, 0);
});

test('raw error pages and off-site redirects never become navigation targets', async () => {
    for (const payload of [{ redirect_url: 'https://untrusted.test/' }, null]) {
        const h = harness();
        const pending = h.navigation.release();
        h.respond(0, 200, payload);
        await pending;
        assert.deepEqual(h.redirects, []);
        assert.deepEqual(h.messages, ['Unable to go back safely.']);
    }
});
