import assert from 'node:assert/strict';
import { test } from 'node:test';
import { initPasswordRecovery } from '../../resources/js/password-recovery.js';

function fixture(expiresAt = Date.now() + 600000) {
    const scope = { active: null, submissions: [] };
    const eventTarget = (properties = {}) => {
        const listeners = {};
        return Object.assign({
            addEventListener(type, listener) { (listeners[type] ??= []).push(listener); },
            fire(type, properties = {}) {
                const event = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...properties };
                (listeners[type] ?? []).forEach(listener => listener(event));
                return event;
            },
        }, properties);
    };
    const digits = Array.from({ length: 6 }, () => eventTarget({
        value: '', readOnly: false,
        focus() { scope.active = this; this.fire('focus'); },
        select() {},
    }));
    const button = eventTarget({ disabled: false });
    const status = {};
    const countdown = {};
    const form = eventTarget({
        querySelectorAll: () => digits,
        querySelector: (selector) => selector === '[data-code-submit]' ? button : status,
        setAttribute() {},
        removeAttribute() {},
        requestSubmit() {
            if (!this.fire('submit').defaultPrevented) scope.submissions.push(digits.map(digit => digit.value).join(''));
        },
    });
    const section = {
        dataset: { expiresAt: new Date(expiresAt).toISOString() },
        querySelector: (selector) => selector === '[data-code-form]' ? form : countdown,
    };
    const browser = eventTarget({ setInterval: () => 1, clearInterval() {} });
    const previous = globalThis.window;
    globalThis.window = browser;
    try {
        initPasswordRecovery(section);
    } finally {
        globalThis.window = previous;
    }
    const type = (index, value) => {
        digits[index].focus();
        digits[index].value = value;
        digits[index].fire('input');
    };
    const paste = (index, value) => digits[index].fire('paste', { clipboardData: { getData: () => value } });
    return { scope, digits, button, status, type, paste, form, browser };
}

test('pasting a full code into any field submits exactly once', () => {
    const f = fixture();
    f.paste(3, ' k7m-4x9 ');
    assert.deepEqual(f.scope.submissions, ['K7M4X9']);
    assert.ok(f.digits.every(digit => digit.readOnly));
    assert.equal(f.button.disabled, true);
    f.paste(0, 'K7M4X9');
    f.form.requestSubmit();
    assert.equal(f.scope.submissions.length, 1);
});

test('typing advances the focus and submits when the sixth character is entered', () => {
    const f = fixture();
    [...'b6t9r3'].forEach((character, index) => {
        f.type(index, character);
        if (index < 5) {
            assert.equal(f.scope.active, f.digits[index + 1]);
            assert.equal(f.scope.submissions.length, 0);
        }
    });
    assert.deepEqual(f.scope.submissions, ['B6T9R3']);
});

test('backspace, partial paste and invalid characters do not submit prematurely', () => {
    const f = fixture();
    f.type(0, 'K');
    f.type(1, '7');
    f.digits[2].fire('keydown', { key: 'Backspace' });
    assert.equal(f.digits[1].value, '');
    assert.equal(f.scope.active, f.digits[1]);
    f.paste(1, 'M4');
    assert.equal(f.digits[1].value, 'M');
    assert.equal(f.digits[2].value, '4');
    f.paste(0, 'O1M4X9');
    f.paste(0, 'K7M4X9 extra');
    assert.equal(f.scope.submissions.length, 0);
});

test('a full code supplied in one input event also submits', () => {
    const f = fixture();
    f.type(0, 'K7M4X9');
    assert.deepEqual(f.scope.submissions, ['K7M4X9']);
});

test('expired codes cannot be submitted', () => {
    const f = fixture(Date.now() - 1000);
    f.paste(0, 'K7M4X9');
    f.form.requestSubmit();
    assert.equal(f.button.disabled, true);
    assert.equal(f.scope.submissions.length, 0);
});
