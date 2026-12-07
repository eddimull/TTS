import DownloadContractPopup from '@/Pages/Bookings/Components/DownloadContractPopup.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

const contacts = [
  { id: 1, name: 'John Doe', email: 'john@example.com' },
  { id: 2, name: 'Jane Roe', email: 'jane@example.com' },
];

const mountPopup = (props = {}) =>
  mount(DownloadContractPopup, {
    props: { show: true, contacts, ...props },
    global: {
      stubs: {
        Dialog: { template: '<div><slot /></div>' },
        Listbox: { template: '<div class="listbox"></div>', props: ['modelValue'] },
        Button: { template: '<button><slot /></button>' },
      },
    },
  });

describe('DownloadContractPopup', () => {
  it('defaults to the first contact as the signer', () => {
    const wrapper = mountPopup();
    expect(wrapper.vm.selectedSignerIds).toEqual([1]);
  });

  it('emits the chosen signers and closes on confirm', () => {
    const wrapper = mountPopup();
    wrapper.vm.selectedSignerIds = [2, 1];
    wrapper.vm.confirm();

    expect(wrapper.emitted('confirm')[0]).toEqual([[2, 1]]);
    expect(wrapper.emitted('update:show')[0]).toEqual([false]);
  });

  it('resets to the first contact each time it opens', async () => {
    const wrapper = mountPopup({ show: false });
    wrapper.vm.selectedSignerIds = [2];

    await wrapper.setProps({ show: true });

    expect(wrapper.vm.selectedSignerIds).toEqual([1]);
  });
});
