import { describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';

const route = (name) => `/mock-route/${name}`;
global.route = route;

vi.mock('@inertiajs/vue3', () => ({
	Link: { template: '<a><slot /></a>' },
	usePage: () => ({ props: { auth: { user: { id: 1 } } } }),
}));
vi.mock('@/Layouts/Authenticated.vue', () => ({ default: { template: '<div><slot /></div>' } }));
vi.mock('@/Components/Chat/CommentsButton.vue', () => ({ default: { template: '<div />' } }));
vi.mock('@/Components/Chat/CommentsDrawer.vue', () => ({ default: { template: '<div />' } }));
vi.mock('@/composables/useBandRealtime', () => ({ useBandRealtime: vi.fn() }));

import RehearsalDetail from '@/Pages/Rehearsals/RehearsalDetail.vue';
import ScheduleDetail from '@/Pages/Rehearsals/ScheduleDetail.vue';

const band = { id: 1, name: 'Test Band' };
// The API sends an event's start_time as HH:mm and a schedule's default_time
// as HH:mm:ss.
const rehearsal = (start_time) => ({
	id: 5,
	is_cancelled: false,
	events: [{ id: 7, title: 'Practice', date: '2026-11-03', start_time }],
	associations: [],
});
const schedule = (rehearsals = []) => ({
	id: 2,
	name: 'Weekly',
	frequency: 'weekly',
	active: true,
	default_time: '18:30:00',
	rehearsals,
});
const text = (component, props) => mount(component, {
	props: { band, ...props },
	global: { mocks: { route } },
})
	.text()
	.replace(/\s+/g, ' ');

describe('Rehearsal start times', () => {
	it('shows the start time on the rehearsal page', () => {
		expect(text(RehearsalDetail, { schedule: schedule(), rehearsal: rehearsal('20:15') }))
			.toMatch(/Time ?8:15 PM/);
	});

	it('shows N/A for a rehearsal without a start time', () => {
		expect(text(RehearsalDetail, { schedule: schedule(), rehearsal: rehearsal(null) }))
			.toMatch(/Time ?N\/A/);
	});

	it('shows both the default time and each start time on the schedule page', () => {
		const page = text(ScheduleDetail, { schedule: schedule([rehearsal('20:15')]) });

		expect(page).toContain('6:30 PM');
		expect(page).toMatch(/Time: ?8:15 PM/);
		expect(page).not.toContain('Invalid');
	});
});
