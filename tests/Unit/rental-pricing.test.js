import { test } from 'node:test';
import assert from 'node:assert/strict';
import { initializeRentalPricing } from '../../public/js/rental-pricing.js';
function setup(pricing = 'per_pax', base = '230.00') {
    const make = value => ({ value, addEventListener(name, handler) { this[name] = handler; } });
    const type = make(pricing), amount = make(base), occupants = make('2'), duration = make('4');
    const output = { textContent: '' }, label = { textContent: '' };
    const fields = { '[name="pricing_type"]': type, '[name="monthly_rent"]': amount, '[name="requested_slots"]': occupants, '[name="duration_months"]': duration, '[data-pricing-preview]': output, 'label[for="monthly_rent"]': label };
    initializeRentalPricing({ dataset: {}, querySelector: key => fields[key] });
    return { type, amount, occupants, duration, output, label };
}
test('per-pax preview multiplies once and updates occupants and duration', () => {
    const ui = setup(); assert.match(ui.output.textContent, /460.00 \/ month/); assert.match(ui.output.textContent, /1840.00/);
    ui.occupants.value = '3'; ui.occupants.input(); assert.match(ui.output.textContent, /690.00/); assert.match(ui.label.textContent, /per Pax/);
});
test('fixed preview does not multiply by occupants and labels the amount clearly', () => {
    const ui = setup('fixed'); assert.match(ui.output.textContent, /230.00 \/ month/); assert.match(ui.output.textContent, /920.00/);
    ui.type.value = 'per_pax'; ui.type.input(); assert.match(ui.output.textContent, /460.00/);
});
test('decimal cents remain exact and invalid inputs do not produce misleading totals', () => {
    const ui = setup('per_pax', '0.10'); ui.duration.value = '3'; ui.duration.input(); assert.match(ui.output.textContent, /0.60/);
    ui.occupants.value = '0'; ui.occupants.input(); assert.match(ui.output.textContent, /Enter valid/);
});
