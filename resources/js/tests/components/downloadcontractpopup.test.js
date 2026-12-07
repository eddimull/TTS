import DownloadContractPopup from '@/Pages/Bookings/Components/DownloadContractPopup.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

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
    // Listener props, not wrapper.emitted(): VTU's emit tracking uses a
    // dev-only Vue hook that the pipeline's production build strips out.
    const onConfirm = vi.fn();
    const onUpdateShow = vi.fn();
    const wrapper = mountPopup({ onConfirm, 'onUpdate:show': onUpdateShow });
    wrapper.vm.selectedSignerIds = [2, 1];
    wrapper.vm.confirm();

    expect(onConfirm).toHaveBeenCalledExactlyOnceWith([2, 1]);
    expect(onUpdateShow).toHaveBeenCalledExactlyOnceWith(false);
  });

  it('resets to the first contact each time it opens', async () => {
    const wrapper = mountPopup({ show: false });
    wrapper.vm.selectedSignerIds = [2];

    await wrapper.setProps({ show: true });

    expect(wrapper.vm.selectedSignerIds).toEqual([1]);
  });
});
