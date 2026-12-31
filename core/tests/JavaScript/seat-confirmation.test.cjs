const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const template = fs.readFileSync(path.join(__dirname, '../../resources/views/templates/basic/book_ticket.blade.php'), 'utf8');
const start = template.indexOf('function deckLabel(seat)');
const end = template.indexOf('// Handle Seat Clicks', start);
assert.ok(start >= 0 && end > start, 'The actual confirmation helpers must be present.');
const helpers = template.slice(start, end).replace(/\{\{\s*gs\('cur_sym'\)\s*\}\}/g, 'PHP ');

function confirm(seats, confirmationDeckNames, price = 1750) {
    const result = { tags: [], text: {} };
    const selected = { length: seats.length, each(callback) { seats.forEach(seat => callback.call(seat)); } };
    function $(selector) {
        if (typeof selector === 'object') {
            return {
                data: key => selector[key],
                closest: () => ({ data: () => selector.deck })
            };
        }
        if (selector === '.seat.selected') return selected;
        if (selector === 'input[name=price]') return { val: () => price };
        if (selector === '<span>') {
            const node = { textContent: '' };
            return { 0: node, text(value) { node.textContent = value; return this; } };
        }
        if (selector === '.js-confirm-tags') {
            return { empty() { result.tags = []; return this; }, append(tags) { result.tags = Array.from(tags); } };
        }
        return { text(value) { result.text[selector] = value; } };
    }
    vm.runInNewContext(helpers + '\nupdateConfirmModal();', { $, confirmationDeckNames });
    return result;
}

test('single-decker seat confirmation contains only the seat number, with no deck label or separator', () => {
    const result = confirm([{ seat: '1-14', deck: 1 }], []);
    assert.deepEqual(result.tags.map(tag => tag.textContent), ['14']);
    assert.equal(result.text['.js-confirm-count'], 1);
    assert.equal(result.text['.js-confirm-total'], 'PHP 1,750.00');
});

test('single-decker seat prefixes are preserved without being treated as deck indicators', () => {
    const result = confirm([{ seat: '1-D14', deck: 1 }, { seat: '1-U15', deck: 1 }], []);
    assert.deepEqual(result.tags.map(tag => tag.textContent), ['D14', 'U15']);
    assert.equal(result.text['.js-confirm-count'], 2);
    assert.equal(result.text['.js-confirm-total'], 'PHP 3,500.00');
});

test('double-decker confirmation retains the correct lower and upper deck labels', () => {
    const result = confirm([{ seat: '1-D4', deck: 1 }, { seat: '2-U9', deck: 2 }], { 1: 'Lower Deck', 2: 'Upper Deck' });
    assert.deepEqual(result.tags.map(tag => tag.textContent), ['D4 \u00b7 Lower Deck', 'U9 \u00b7 Upper Deck']);
    assert.equal(result.text['#btnBookConfirm'], 'Confirm seats');
});

test('a single selected seat on a double-decker still includes its deck', () => {
    for (const [deck, name] of [[1, 'Lower Deck'], [2, 'Upper Deck']]) {
        const result = confirm([{ seat: `${deck}-3`, deck }], { 1: 'Lower Deck', 2: 'Upper Deck' });
        assert.deepEqual(result.tags.map(tag => tag.textContent), [`3 \u00b7 ${name}`]);
    }
});

test('custom multi-deck names come from the configured layout rather than hard-coded defaults', () => {
    const result = confirm([{ seat: '2-B7', deck: 2 }], { 1: 'Main Level', 2: 'Gallery' });
    assert.deepEqual(result.tags.map(tag => tag.textContent), ['B7 \u00b7 Gallery']);
});

test('missing deck metadata does not produce Deck undefined or a dangling separator', () => {
    const result = confirm([{ seat: '1-14' }], { 1: 'Lower Deck', 2: 'Upper Deck' });
    assert.deepEqual(result.tags.map(tag => tag.textContent), ['14']);
});

test('seat and deck labels are inserted as text rather than interpolated HTML', () => {
    const result = confirm([{ seat: '1-<b>14</b>', deck: 1 }], { 1: '<b>Lower</b>', 2: 'Upper' });
    assert.deepEqual(result.tags.map(tag => tag.textContent), ['<b>14</b> \u00b7 <b>Lower</b>']);
});

test('empty selection clears confirmation tags and retains zero totals', () => {
    const result = confirm([], []);
    assert.deepEqual(result.tags, []);
    assert.equal(result.text['.js-confirm-total'], 'PHP 0.00');
});
