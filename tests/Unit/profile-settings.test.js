import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
const source = readFileSync(new URL('../../public/js/profile-settings.js', import.meta.url), 'utf8');
const element = () => ({ listeners: {}, dataset: {}, addEventListener(name, callback) { this.listeners[name] = callback; }, setAttribute(name, value) { this[name] = value; } });
function fixture() {
    const input = element(), preview = element(), toggle = element(), password = { type: 'password', labels: [{ textContent: 'New Password' }] };
    const form = element(), submit = { disabled: false }; form.querySelector = () => submit;
    toggle.dataset.passwordToggle = 'password';
    const root = { querySelector: s => s === '[data-photo-input]' ? input : preview,
        querySelectorAll: s => s === '[data-password-toggle]' ? [toggle] : [form] };
    const handlers = {}, revoked = [];
    vm.runInNewContext(source, { document: { querySelector: () => root, getElementById: () => password },
        window: { addEventListener: (name, callback) => handlers[name] = callback },
        URL: { createObjectURL: () => 'blob:synthetic', revokeObjectURL: url => revoked.push(url) } });
    return { input, preview, toggle, password, form, submit, handlers, revoked };
}
test('photo preview is local, rejects unsupported types and releases object URLs', () => {
    const f = fixture();
    f.input.listeners.change({ target: { files: [{ type: 'image/png', size: 100 }] } });
    assert.equal(f.preview.hidden, false); assert.equal(f.preview.src, 'blob:synthetic');
    f.input.listeners.change({ target: { files: [{ type: 'image/svg+xml', size: 100 }] } });
    assert.equal(f.preview.hidden, true); assert.deepEqual(f.revoked, ['blob:synthetic']);
    f.input.listeners.change({ target: { files: [{ type: 'image/png', size: 3000000 }] } });
    assert.equal(f.preview.hidden, true);
});
test('password toggles expose accessible state and duplicate submissions are blocked', () => {
    const f = fixture(); f.toggle.listeners.click();
    assert.equal(f.password.type, 'text'); assert.equal(f.toggle['aria-pressed'], 'true');
    f.toggle.listeners.click(); assert.equal(f.password.type, 'password');
    f.form.listeners.submit({ preventDefault() { throw Error('First submit must pass'); } });
    assert.equal(f.submit.disabled, true);
    let blocked = false; f.form.listeners.submit({ preventDefault() { blocked = true; } }); assert.equal(blocked, true);
    f.handlers.pageshow(); assert.equal(f.submit.disabled, false); assert.equal(f.form.dataset.submitting, undefined);
});
