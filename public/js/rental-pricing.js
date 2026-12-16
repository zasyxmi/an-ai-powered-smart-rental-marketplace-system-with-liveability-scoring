export function initializeRentalPricing(root) {
    const type = root.querySelector('[name="pricing_type"]');
    const base = root.querySelector('[name="monthly_rent"]');
    const occupants = root.querySelector('[name="requested_slots"]') || root.querySelector('[data-example-occupants]');
    const duration = root.querySelector('[name="duration_months"]');
    const output = root.querySelector('[data-pricing-preview]');
    const label = root.querySelector('label[for="monthly_rent"]');
    const money = cents => `${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`;
    const update = () => {
        const pricing = type?.value || root.dataset.pricingType || 'fixed';
        if (label) label.textContent = pricing === 'per_pax' ? 'Monthly Rental per Pax (RM)' : 'Fixed Monthly Rental (RM)';
        const amount = String(base?.value || root.dataset.baseAmount || '');
        const count = occupants?.value || '1', months = duration?.value || '1';
        if (!/^\d{1,8}(?:\.\d{1,2})?$/.test(amount) || !/^[1-9]\d{0,3}$/.test(count) || !/^[1-9]\d{0,2}$/.test(months) || Number(count) > 1000 || Number(months) > 120) { if (output) output.textContent = 'Enter valid rent, occupants and duration for a preview.'; return; }
        const [whole, fraction = ''] = amount.split('.');
        const cents = BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'));
        const monthly = cents * (pricing === 'per_pax' ? BigInt(count) : 1n);
        if (cents < 1n || monthly > 9999999999n) { if (output) output.textContent = 'Enter a positive rental amount within the supported monthly limit.'; return; }
        if (output) output.textContent = `Pricing preview: MYR ${money(monthly)} / month for ${count} occupant(s). Contractual total: MYR ${money(monthly * BigInt(months))} over ${months} month(s), not payable upfront. Final amounts are validated by the server.`;
    };
    [type, base, occupants, duration].forEach(input => input?.addEventListener('input', update));
    update();
}
if (typeof document !== 'undefined') document.querySelectorAll('[data-rental-pricing]').forEach(initializeRentalPricing);
