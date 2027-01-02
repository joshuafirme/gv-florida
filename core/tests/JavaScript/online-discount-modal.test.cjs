const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const os = require('node:os');
const { spawn } = require('node:child_process');
const { pathToFileURL } = require('node:url');

const root = path.resolve(__dirname, '../../..');
const chrome = process.env.CHROME_BIN || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const viewport = process.env.GV_DISCOUNT_VIEWPORT || '1280,900';

async function browserChecks() {
    const results = [];
    const check = (value, message) => { if (!value) throw new Error(message); };
    const visible = id => document.getElementById(id).classList.contains('show');
    const waitFor = async predicate => {
        for (let count = 0; count < 300; count++) {
            if (predicate()) return;
            await new Promise(resolve => setTimeout(resolve, 10));
        }
        throw new Error('Timed out waiting for the modal transition.');
    };
    const run = async (name, fn) => {
        try { await fn(); results.push({ name, passed: true }); }
        catch (error) { results.push({ name, passed: false, error: error.message }); throw error; }
    };
    const submit = () => $('#discountOverrideForm').trigger('submit');
    const requests = () => window.fixture.requests;
    const pending = () => window.fixture.pending.shift();
    const openDiscount = async () => {
        $('#openDiscountBtn').trigger('click');
        await waitFor(() => visible('discountOverrideModal') && !visible('onlineValidationModal') && document.activeElement.id === 'discountPassengerName');
        $('.discount-option').first().trigger('click');
        $('#discountPassengerName').val('Discounted Passenger');
        $('#discountPassengerId').val('SC-123');
        $('#discountReason').val('Senior citizen entitlement');
        $('#discountApprovalRemarks').val('ID checked');
    };

    try {
        $('.validation-details-btn').trigger('click');
        await waitFor(() => visible('onlineValidationModal') && !$('#openDiscountBtn').hasClass('d-none'));
        $('#openDiscountBtn').trigger('click');
        check(!visible('discountOverrideModal'), 'The discount dialog opened before the ticket dialog finished showing.');
        await new Promise(resolve => setTimeout(resolve, 400));
        await openDiscount();

        await run('incorrect authorization stays open, shows the reason, and preserves the selected discount and passenger details', async () => {
            $('#discountAuthorizationCode').val('wrong-code');
            submit();
            check(requests().length === 1, 'The discount request was not sent.');
            check(requests()[0].headers.Accept === 'application/json' && requests()[0].dataType === 'json', 'Discount requests must require JSON.');
            pending().reject({ status: 422, responseJSON: { errors: { authorization_code: ['Invalid Authorization Code'] } } });
            check(visible('discountOverrideModal') && !visible('onlineValidationModal'), 'An authorization failure closed the discount form.');
            check($('#discountError').text() === 'Invalid Authorization Code' && $('#discountError').is(':visible'), 'The authorization error is not visible.');
            check($('#discountPassengerName').val() === 'Discounted Passenger' && $('#discountPassengerId').val() === 'SC-123', 'Passenger fields were lost.');
            check($('#discountReason').val() === 'Senior citizen entitlement' && $('#discountApprovalRemarks').val() === 'ID checked', 'Discount notes were lost.');
            check($('.discount-option.is-active').length === 1, 'The selected discount was lost.');
            check($('#discountAuthorizationCode').val() === '' && document.activeElement.id === 'discountAuthorizationCode', 'The code field is not ready for retry.');
            check($('#validateTicketBtn').prop('disabled'), 'Validation was enabled after a failed discount.');
            const content = document.querySelector('#discountOverrideModal .modal-content').getBoundingClientRect();
            check(content.left >= 0 && content.right <= window.innerWidth, 'The discount form overflows the viewport.');
            for (const button of document.querySelectorAll('#discountOverrideModal .modal-footer button')) {
                check(button.scrollWidth <= button.clientWidth + 1, 'A discount action label overflows its button.');
            }
        });

        await run('dismissal and programmatic validation cannot bypass an unresolved discount attempt', async () => {
            bootstrap.Modal.getInstance(document.getElementById('discountOverrideModal')).hide();
            $('#validateTicketBtn').trigger('click');
            $('#discountCloseBtn').trigger('click');
            $('#discountBackBtn').trigger('click');
            check(visible('discountOverrideModal'), 'An unresolved discount was dismissed without consent.');
            check(requests().length === 1, 'Validation ran without resolving the discount attempt.');
        });

        await run('successful authorization can be retried, prevents duplicate submits, and waits for modal transitions', async () => {
            $('#discountAuthorizationCode').val('correct-code');
            submit(); submit();
            check(requests().length === 2, 'Duplicate discount requests were sent.');
            window.fixture.confirm = true;
            $('#discountCloseBtn').trigger('click');
            $('#discountBackBtn').trigger('click');
            check(visible('discountOverrideModal'), 'The form closed during authorization.');
            const updated = { ...window.fixture.ticket, discount_amount: 150, net_fare: 605, discount_name: 'Senior Citizen', discount_authorized_at: 'Jan 2, 2027 10:00 AM' };
            pending().resolve({ message: 'Discount applied.', ticket: updated });
            await waitFor(() => visible('onlineValidationModal') && !visible('discountOverrideModal') && !$('#validateTicketBtn').prop('disabled'));
            check($('#validationDetails').text().includes('605'), 'The discounted fare was not rendered.');
            check(requests().every(request => request.url === '/fixture/discount'), 'Applying a discount automatically validated the ticket.');
            check(document.querySelectorAll('.modal.show').length === 1, 'Modal transitions left overlapping dialogs.');
        });

        await run('validation is available only after success and still requires the cashier confirmation', async () => {
            window.fixture.confirm = false;
            $('#validateTicketBtn').trigger('click');
            check(requests().length === 2, 'Cancelling validation confirmation still sent a request.');
            window.fixture.confirm = true;
            $('#validateTicketBtn').trigger('click');
            check(requests().length === 3 && requests()[2].url === '/fixture/validate', 'Explicit validation was not sent.');
            pending().reject({ status: 422, responseJSON: { message: 'Test validation rejected.' } });
        });

        bootstrap.Modal.getInstance(document.getElementById('onlineValidationModal')).hide();
        await new Promise(resolve => setTimeout(resolve, 450));
        $('.validation-details-btn').trigger('click');
        await waitFor(() => visible('onlineValidationModal') && !$('#openDiscountBtn').hasClass('d-none'));
        await new Promise(resolve => setTimeout(resolve, 400));
        await openDiscount();

        await run('HTML redirects and malformed success payloads cannot close the form or enable validation', async () => {
            $('#discountAuthorizationCode').val('test-code'); submit();
            pending().resolve('<html>Redirected page</html>');
            check(visible('discountOverrideModal') && $('#discountError').is(':visible'), 'A malformed success closed the form.');
            check($('#validateTicketBtn').prop('disabled'), 'A malformed success unlocked validation.');
            submit();
            pending().reject({ status: 200, statusText: 'parsererror' });
            check(visible('discountOverrideModal') && $('#discountError').is(':visible'), 'An HTML parser error closed the form.');
        });

        await run('network failures and stale responses retain the discount decision guard', async () => {
            submit();
            pending().reject({ status: 0 });
            check(visible('discountOverrideModal') && !$('#applyDiscountBtn').prop('disabled'), 'A network failure prevented retry.');
            submit();
            pending().resolve({ message: 'Stale result', ticket: { ...window.fixture.ticket, slip_id: 999, discount_authorized_at: 'Jan 2, 2027' } });
            check(visible('discountOverrideModal') && $('#validateTicketBtn').prop('disabled'), 'A different ticket unlocked validation.');
        });

        await run('continuing without a discount requires explicit consent and never automatically validates', async () => {
            const count = requests().length;
            window.fixture.confirm = false;
            $('#discountBackBtn').trigger('click');
            check(visible('discountOverrideModal') && $('#validateTicketBtn').prop('disabled'), 'Cancelling the skip confirmation unlocked validation.');
            window.fixture.confirm = true;
            $('#discountBackBtn').trigger('click');
            await waitFor(() => visible('onlineValidationModal') && !visible('discountOverrideModal') && !$('#validateTicketBtn').prop('disabled'));
            check(requests().length === count, 'Skipping the discount automatically validated the ticket.');
            check($('#validationDetails').text().includes('755'), 'Skipping changed the original fare.');
        });
    } catch {}
    document.getElementById('qa-result').textContent = JSON.stringify(results);
}

test(`online discount authorization in real Chromium with the existing jQuery and Bootstrap (${viewport})`, { timeout: 60000 }, async t => {
    try { await fs.access(chrome); } catch { t.skip('Set CHROME_BIN to run the browser regression tests.'); return; }
    const temporary = await fs.mkdtemp(path.join(os.tmpdir(), 'gv-discount-modal-'));
    try {
        const source = await fs.readFile(path.join(root, 'core/resources/views/admin/ticket/online-validation.blade.php'), 'utf8');
        const modalStart = source.indexOf('<div class="modal fade" id="onlineValidationModal"');
        const modals = source.slice(modalStart, source.indexOf('@endsection', modalStart));
        const styles = Array.from(source.matchAll(/<style>([\s\S]*?)<\/style>/g), match => match[0]).join('\n');
        const scriptStart = source.indexOf('<script>', source.indexOf("@push('script')")) + '<script>'.length;
        const script = source.slice(scriptStart, source.indexOf('</script>', scriptStart))
            .replace(/\{\{\s*csrf_token\(\)\s*\}\}/g, 'test-csrf')
            .replace(/@json\(__\('([^']+)'\)\)/g, (_, text) => JSON.stringify(text));
        const asset = name => pathToFileURL(path.join(root, name)).href;
        const html = `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="${asset('assets/global/css/bootstrap.min.css')}">${styles}</head><body>
            <button class="validation-details-btn" data-url="/fixture/details">Validate</button>${modals}<pre id="qa-result"></pre>
            <script src="${asset('assets/global/js/jquery-3.7.1.min.js')}"></script><script src="${asset('assets/global/js/bootstrap.bundle.min.js')}"></script>
            <script>
                window.fixture={requests:[],pending:[],confirm:false,ticket:{slip_id:101,pnr:'TEST-PNR',reference_no:'101',passenger_name:'Passenger',booking_passenger_name:'Passenger',original_fare:755,net_fare:755,discount_amount:0,validated:false,discounts:[{id:1,name:'Senior Citizen',percentage:20}],discount_url:'/fixture/discount',validate_url:'/fixture/validate',print_url:'/fixture/print'}};
                window.notify=function(){};window.confirm=function(){return window.fixture.confirm;};window.open=function(){throw new Error('Printing must not happen during this test.');};
                $.getJSON=function(){const request=$.Deferred();setTimeout(()=>request.resolve({...window.fixture.ticket}),0);return request.promise();};
                $.ajax=function(options){const request=$.Deferred();window.fixture.requests.push(options);window.fixture.pending.push(request);return request.promise();};
            </script><script>${script}</script><script>(${browserChecks.toString()})();</script></body></html>`;
        const fixture = path.join(temporary, 'fixture.html');
        await fs.writeFile(fixture, html);
        const output = await new Promise((resolve, reject) => {
            const child = spawn(chrome, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--disable-background-networking',
                '--allow-file-access-from-files', `--window-size=${viewport}`, `--user-data-dir=${path.join(temporary, 'profile')}`, '--dump-dom', '--virtual-time-budget=15000', pathToFileURL(fixture).href],
            { windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'], timeout: 45000 });
            let stdout = ''; let stderr = '';
            child.stdout.on('data', data => { stdout += data; });
            child.stderr.on('data', data => { stderr += data; });
            child.on('error', reject);
            child.on('close', code => code === 0 ? resolve(stdout) : reject(new Error(`Chromium exited ${code}: ${stderr.slice(-1000)}`)));
        });
        const match = output.match(/<pre id="qa-result">([\s\S]*?)<\/pre>/);
        assert.ok(match && match[1], 'Browser checks did not complete.');
        const results = JSON.parse(match[1].replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&'));
        for (const result of results) await t.test(result.name, () => assert.ok(result.passed, result.error));
        assert.equal(results.length, 7, 'All browser scenarios must complete.');
    } finally {
        const absolute = path.resolve(temporary);
        if (!absolute.startsWith(path.resolve(os.tmpdir()) + path.sep)) throw new Error('Invalid temporary directory.');
        await fs.rm(absolute, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
    }
});
