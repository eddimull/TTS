import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import EditableContractWYSIWYG from '../../Pages/Bookings/Components/EditableContractWYSIWYG.vue';
import { balanceDueClause, balanceDueDays, numberToWords } from '../../utils/balanceDue';

const band = { name: 'Test Band', address: '123 Main', city: 'NOLA', state: 'LA', zip: '70112' };
const booking = (overrides = {}) => ({
  price: '1000.00',
  deposit_type: 'percent',
  deposit_value: '50.00',
  expected_deposit_amount: '500.00',
  name: 'Test',
  contacts: [{ name: 'Devon Hyde', email: 'devon@example.com', pivot: { title: 'President/CEO' } }],
  contract: null,
  is_multi_event: false,
  events: [],
  ...overrides,
});

const global = {
  stubs: {
    Toolbar: { template: '<div><slot name="start" /><slot name="end" /></div>' },
    Button: { template: '<button><slot /></button>' },
    InputText: { template: '<input />' },
    Textarea: { template: '<textarea />' },
    draggable: { template: '<div><slot name="item" :element="{}" /></div>' },
  },
};

const text = (wrapper) => wrapper.text().replace(/\s+/g, ' ');

describe('balanceDue helpers', () => {
  it('spells numbers the way the PDF does', () => {
    expect([1, 10, 21, 105, 365].map(numberToWords)).toEqual([
      'one', 'ten', 'twenty-one', 'one hundred five', 'three hundred sixty-five',
    ]);
  });

  it('words the clause for the default, a custom number of days and the day of', () => {
    expect(balanceDueClause(null)).toBe('at least ten (10) days before the Performance');
    expect(balanceDueClause(1)).toBe('at least one (1) day before the Performance');
    expect(balanceDueClause(30)).toBe('at least thirty (30) days before the Performance');
    expect(balanceDueClause(0)).toBe('on the day of the Performance');
    expect(balanceDueDays('')).toBe(10);
    expect(balanceDueDays(-2)).toBe(10);
  });
});

describe('EditableContractWYSIWYG contract terms', () => {
  it('shows the signer title in the signature block', () => {
    const wrapper = mount(EditableContractWYSIWYG, {
      props: { booking: booking(), band, initialTerms: [], buyerNameOverride: 'Lake Charles Memorial Health System' },
      global,
    });

    expect(text(wrapper)).toContain('By: Devon Hyde, President/CEO, on behalf of Lake Charles Memorial Health System');
  });

  it('keeps the title out of the Buyer party name but signs with it', () => {
    const wrapper = mount(EditableContractWYSIWYG, { props: { booking: booking(), band, initialTerms: [] }, global });
    const t = text(wrapper);

    expect(t).toContain('with Devon Hyde (hereinafter referred to as "Buyer")');
    expect(t).toContain('Devon Hyde, President/CEO -');
  });

  it('uses the standard ten days by default', () => {
    const wrapper = mount(EditableContractWYSIWYG, { props: { booking: booking(), band, initialTerms: [] }, global });

    expect(text(wrapper)).toContain('remaining gross compensation of $500.00 at least ten (10) days before the Performance.');
  });

  it('shows day-of payment and drops the deposit paragraph when there is no deposit', () => {
    const wrapper = mount(EditableContractWYSIWYG, {
      props: {
        booking: booking({ deposit_type: 'amount', deposit_value: '0.00', expected_deposit_amount: '0.00' }),
        band,
        initialTerms: [],
        balanceDueDays: 0,
      },
      global,
    });
    const t = text(wrapper);

    expect(t).toContain('full gross compensation of $1000.00 on the day of the Performance.');
    expect(t).not.toContain('Buyer will pay a deposit');
    expect(t).not.toContain('days before the Performance');
  });
});
