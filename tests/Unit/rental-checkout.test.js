import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runInNewContext } from 'node:vm';
import { readFileSync } from 'node:fs';

test('checkout script never auto-submits and prevents duplicate form submissions until navigation', () => {
 const events = {}, windowEvents = {}, button = { disabled: false }, loading = { hidden: true };
 const form = { addEventListener: (name, callback) => events[name] = callback, querySelector: selector => selector.startsWith('button') ? button : loading };
 runInNewContext(readFileSync(new URL('../../public/js/rental-checkout.js', import.meta.url), 'utf8'), {
  document: { querySelectorAll: () => [form] }, window: { addEventListener: (name, callback) => windowEvents[name] = callback },
  fetch: () => { throw new Error('No automatic payment request is allowed'); }
 });
 assert.equal(button.disabled, false);
 let prevented = 0;
 const event = { preventDefault: () => prevented++ };
 events.submit(event); assert.equal(prevented, 0); assert.equal(button.disabled, true); assert.equal(loading.hidden, false);
 events.submit(event); assert.equal(prevented, 1);
 windowEvents.pageshow(); assert.equal(button.disabled, false); assert.equal(loading.hidden, true);
 events.submit(event); assert.equal(prevented, 1);
});
