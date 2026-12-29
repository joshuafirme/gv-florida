const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const view = fs.readFileSync(path.join(__dirname, '../../resources/views/templates/basic/ticket.blade.php'), 'utf8');

function sourceBetween(start, end) {
    const first = view.indexOf(start);
    const last = view.indexOf(end, first + start.length);
    assert.ok(first >= 0 && last > first, `Missing script boundary: ${start}`);
    return view.slice(first, last).replace(/@lang\('([^']*)'\)/g, '$1');
}

const script = [
    sourceBetween('function dateGuideContextFor(', 'function initializeResultFilters('),
    sourceBetween('async function refreshTripList(', 'async function loadDroppingPoints('),
    sourceBetween('async function refreshForRouteChange(', 'const tripListRealtime ='),
].join('\n');
const url = destination => new URL(`https://booking.example.test/tickets?pickup=1&destination=${destination}`);
const statuses = state => ({ '2026-12-30': state });

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
    return { promise, resolve, reject };
}

function response(destination, state, html = `Trip ${destination}`) {
    return { ok: true, json: async () => ({
        html, journey_date: '2026-12-30', url: url(destination).href, date_statuses: statuses(state),
    }) };
}

function harness() {
    const requests = [];
    const errors = [];
    const region = { dataset: {} };
    const attributes = {};
    let redraws = 0;
    const context = vm.createContext({
        URL, AbortController,
        journeyDateStatuses: statuses('available'), dateGuideNeedsRefresh: false,
        dateGuideContext: '', tripRequestController: null,
        datePicker: { data: () => ({ updateCalendars() { redraws++; } }) },
        travelDateInput: { setAttribute(name, value) { attributes[name] = value; } },
        tripListRegion: { innerHTML: 'Original trips', setAttribute() {} },
        lastSuccessfulTripMarkup: 'Original trips', tripListRealtime: {},
        getResultsRegion: () => region,
        document: { querySelector: () => null },
        window: { history: { replaceState() {}, pushState() {} } },
        syncFilterContext() {}, syncTripStartOverNavigation() {}, syncMobileSearchClearance() {},
        showTripSkeleton() {}, reportTripListError: message => errors.push(message),
        buildTripListUrl: () => url(2), loadDroppingPoints: async () => {},
        fetch(requestUrl, options) {
            const result = deferred();
            requests.push({ url: new URL(requestUrl), options, ...result });
            return result.promise;
        },
    });
    vm.runInContext(script, context);
    context.dateGuideContext = context.dateGuideContextFor(url(1));
    return { context, requests, errors, region, attributes, redraws: () => redraws };
}

test('destination context ignores pagination and dates but includes route and channel filters', () => {
    const { context } = harness();
    const first = url(1);
    first.searchParams.set('fleetType[]', '2');
    const same = url(1);
    same.searchParams.set('fleetType[0]', '2');
    same.searchParams.set('page', '3');
    same.searchParams.set('date_of_journey', '12/30/2026');
    same.searchParams.set('include_date_guide', '1');
    assert.equal(context.dateGuideContextFor(first), context.dateGuideContextFor(same));
    for (const [key, value] of [['destination', '2'], ['pickup', '3'], ['kiosk_id', '7'], ['province', 'ISABELA'], ['routes[]', '5'], ['schedules[]', '9']]) {
        const changed = new URL(first);
        changed.searchParams.set(key, value);
        assert.notEqual(context.dateGuideContextFor(first), context.dateGuideContextFor(changed));
    }
});

test('destination changes clear the old guide and replace dates when the response arrives', async () => {
    const { context, requests, region, attributes, redraws } = harness();
    const pending = context.refreshTripList(url(2));
    assert.equal(requests[0].url.searchParams.get('include_date_guide'), '1');
    assert.equal(JSON.stringify(context.journeyDateStatuses), '{}');
    assert.equal(attributes['aria-busy'], 'true');
    requests[0].resolve(response(2, 'fully_booked'));
    await pending;
    assert.equal(context.journeyDateStatuses['2026-12-30'], 'fully_booked');
    assert.equal(region.dataset.availableDates, '[]');
    assert.equal(attributes['aria-busy'], 'false');
    assert.equal(context.dateGuideNeedsRefresh, false);
    assert.equal(redraws(), 2);
});

test('ordinary pagination retains the lightweight response without rebuilding the guide', async () => {
    const { context, requests, redraws } = harness();
    const page = url(1);
    page.searchParams.set('page', '2');
    const pending = context.refreshTripList(page);
    assert.equal(requests[0].url.searchParams.has('include_date_guide'), false);
    const lightweight = response(1, 'available');
    const payload = await lightweight.json();
    delete payload.date_statuses;
    requests[0].resolve({ ok: true, json: async () => payload });
    await pending;
    assert.equal(context.journeyDateStatuses['2026-12-30'], 'available');
    assert.equal(redraws(), 0);
});

test('an older response cannot overwrite the newly selected destination', async () => {
    const { context, requests, errors } = harness();
    const first = context.refreshTripList(url(2));
    const second = context.refreshTripList(url(3));
    assert.equal(requests[0].options.signal.aborted, true);
    requests[1].resolve(response(3, 'fully_booked'));
    await second;
    requests[0].resolve(response(2, 'available'));
    await first;
    assert.equal(context.dateGuideContext, context.dateGuideContextFor(url(3)));
    assert.equal(context.journeyDateStatuses['2026-12-30'], 'fully_booked');
    assert.equal(context.tripListRegion.innerHTML, 'Trip 3');
    assert.equal(errors.length, 0);
});

test('a newer lightweight refresh does not drop a pending destination guide request', async () => {
    const { context, requests } = harness();
    const first = context.refreshTripList(url(2));
    const second = context.refreshTripList(url(2), { skeleton: false });
    assert.equal(requests[1].url.searchParams.get('include_date_guide'), '1');
    requests[1].resolve(response(2, 'fully_booked'));
    await second;
    requests[0].resolve(response(2, 'available'));
    await first;
    assert.equal(context.journeyDateStatuses['2026-12-30'], 'fully_booked');
});

test('failed destination refreshes do not restore unrelated availability and can be retried', async () => {
    const { context, requests, errors } = harness();
    const first = context.refreshTripList(url(2));
    requests[0].reject(new Error('Connection interrupted'));
    await first;
    assert.equal(JSON.stringify(context.journeyDateStatuses), '{}');
    assert.equal(context.dateGuideNeedsRefresh, true);
    assert.deepEqual(errors, ['Connection interrupted']);
    const retry = context.refreshTripList(url(2));
    assert.equal(requests[1].url.searchParams.get('include_date_guide'), '1');
    requests[1].resolve(response(2, 'available'));
    await retry;
    assert.equal(context.journeyDateStatuses['2026-12-30'], 'available');
});

test('origin changes invalidate the guide before waiting for dropping points', async () => {
    const { context, requests, attributes } = harness();
    const destinations = deferred();
    context.loadDroppingPoints = () => destinations.promise;
    const pending = context.refreshForRouteChange('2');
    assert.equal(JSON.stringify(context.journeyDateStatuses), '{}');
    assert.equal(attributes['aria-busy'], 'true');
    assert.equal(requests.length, 0);
    destinations.resolve();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(requests.length, 1);
    assert.equal(requests[0].url.searchParams.get('include_date_guide'), '1');
    requests[0].resolve(response(2, 'available'));
    await pending;
});
