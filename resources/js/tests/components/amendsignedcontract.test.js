import { describe, expect, it, beforeEach, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';

global.route = vi.fn((name, params) => `/${name}/${JSON.stringify(params)}`);

vi.mock('@inertiajs/vue3', () => ({
    router: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

vi.mock('@/composables/useBandRealtime', () => ({ useBandRealtime: vi.fn() }));

// VTU's `global.stubs` relies on a dev-only Vue hook that the production build
// used by `npm run test:pipeline` compiles out, so stub the dialog with vi.mock
// (as sendcontractpopup.test.js does). It renders the body and footer slots.
vi.mock('primevue/dialog', async () => {
    const { h } = await import('vue');
    return {
        default: {
            render() {
                return h('div', [this.$slots.default?.(), this.$slots.footer?.()]);
            },
        },
    };
});

import Contract from '@/Pages/Bookings/Contract.vue';
import AmendSignedContractDialog from '@/Pages/Bookings/Components/AmendSignedContractDialog.vue';
import { router } from '@inertiajs/vue3';

const signedBooking = {
    id: 5,
    band_id: 1,
    status: 'confirmed',
    price: '5000.00',
    contract_option: 'default',
    contract: { status: 'completed', asset_url: '/x.pdf' },
    contacts: [{ id: 9, name: 'Bride Person', email: 'bride@example.com' }],
};

const events = [{ id: 3, title: 'Reception', date: '2027-06-12', start_time: '19:00', end_time: '23:00' }];

const stubs = { ContractNone: true, ContractExternal: true, ContractEditor: true, ContractStatus: true, AmendSignedContractDialog: true };

const mountPage = (booking, amendments = []) =>
    mount(Contract, {
        props: { booking, band: { id: 1 }, amendments, amendmentEvents: events },
        global: { stubs, mocks: { route: global.route } },
    });

const mountDialog = () =>
    mount(AmendSignedContractDialog, {
        props: { show: true, booking: signedBooking, events, contacts: signedBooking.contacts },
    });

describe('Contract.vue amendments panel', () => {
    beforeEach(() => vi.mocked(router.post).mockClear());

    it('offers a new amendment on a signed contract', () => {
        const wrapper = mountPage(signedBooking);
        expect(wrapper.find('[data-testid="amendments-panel"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="new-amendment"]').attributes('disabled')).toBeUndefined();
    });

    it('is hidden until the contract is signed', () => {
        const wrapper = mountPage({ ...signedBooking, status: 'pending', contract: { status: 'sent' } });
        expect(wrapper.find('[data-testid="amendments-panel"]').exists()).toBe(false);
    });

    it('lists amendments and blocks a second one while one is out for signature', () => {
        const wrapper = mountPage(signedBooking, [
            { id: 1, title: 'Amendment No. 1', status: 'sent', summary: ['Price: $5,000.00 → $5,500.00'], note: null, has_pdf: true },
        ]);
        expect(wrapper.text()).toContain('Amendment No. 1');
        expect(wrapper.text()).toContain('Awaiting signature');
        expect(wrapper.find('[data-testid="new-amendment"]').attributes('disabled')).toBeDefined();
    });

    it('cancels an open amendment after confirming', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mountPage(signedBooking, [
            { id: 1, title: 'Amendment No. 1', status: 'sent', summary: [], note: null, has_pdf: true },
        ]);
        await wrapper.find('[data-testid="cancel-amendment-1"]').trigger('click');
        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post.mock.calls[0][0]).toContain('Cancel Contract Amendment');
    });
});

describe('AmendSignedContractDialog', () => {
    beforeEach(() => vi.mocked(router.post).mockClear());

    it('cannot send until something changes', () => {
        const wrapper = mountDialog();
        expect(wrapper.vm.canSend).toBe(false);
        expect(wrapper.text()).toContain('Nothing yet');
    });

    it('sends only the changed end time and new price for the preselected signer', async () => {
        const wrapper = mountDialog();
        await wrapper.find('[data-testid="amend-end-3"]').setValue('23:30');
        await wrapper.find('[data-testid="amend-price"]').setValue('5500');
        await nextTick();

        expect(wrapper.vm.summary).toEqual([
            'Sat, 6/12/2027 – Reception: end 11:00 PM → 11:30 PM',
            'Price: $5,000.00 → $5,500.00',
        ]);

        wrapper.vm.send();

        expect(router.post).toHaveBeenCalledTimes(1);
        const [url, payload] = router.post.mock.calls[0];
        expect(url).toContain('Store Contract Amendment');
        expect(payload).toEqual({
            price: 5500,
            events: [{ id: 3, start_time: null, end_time: '23:30' }],
            note: null,
            signer_ids: [9],
            cc_ids: [],
        });
    });
});
