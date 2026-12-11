import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import ContractAmendmentsList from '../../Pages/Contact/Components/ContractAmendmentsList.vue';

const signed = {
  id: 1,
  title: 'Amendment No. 1',
  status: 'completed',
  is_signed: true,
  summary: [
    'Sat 6/12/2027 – Reception: end 11:00 PM → 11:30 PM',
    'Price: $5,000.00 → $5,500.00',
  ],
  note: 'Band plays an extra 30 minutes.',
  sent_at: 'Dec 8, 2026',
  signed_at: 'Dec 10, 2026',
  download_url: '/booking/7/contract/amendments/1',
};

const pending = {
  id: 2,
  title: 'Amendment No. 2',
  status: 'sent',
  is_signed: false,
  summary: [],
  note: null,
  sent_at: 'Dec 12, 2026',
  signed_at: null,
  download_url: null,
};

describe('ContractAmendmentsList', () => {
  it('renders nothing without amendments', () => {
    const wrapper = mount(ContractAmendmentsList, { props: { amendments: [] } });
    expect(wrapper.find('[data-testid="portal-amendments"]').exists()).toBe(false);
  });

  it('shows a signed amendment with its changes, note and download link', () => {
    const wrapper = mount(ContractAmendmentsList, { props: { amendments: [signed] } });
    const item = wrapper.find('[data-testid="portal-amendment"]');

    expect(item.text()).toContain('Amendment No. 1');
    expect(item.text()).toContain('Signed');
    expect(item.text()).toContain('end 11:00 PM → 11:30 PM');
    expect(item.text()).toContain('Price: $5,000.00 → $5,500.00');
    expect(item.text()).toContain('Band plays an extra 30 minutes.');
    expect(item.text()).toContain('Signed Dec 10, 2026');
    expect(item.find('a').attributes('href')).toBe('/booking/7/contract/amendments/1');
  });

  it('marks an unsigned amendment as awaiting signature', () => {
    const wrapper = mount(ContractAmendmentsList, { props: { amendments: [signed, pending] } });
    const items = wrapper.findAll('[data-testid="portal-amendment"]');

    expect(items).toHaveLength(2);
    expect(items[1].text()).toContain('Awaiting signature');
    expect(items[1].text()).toContain('Sent Dec 12, 2026');
    expect(items[1].find('a').exists()).toBe(false);
  });
});
