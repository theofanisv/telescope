import { mount } from '@vue/test-utils';
import axios from 'axios';
import moment from 'moment-timezone';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import Base from '../base';
import routes from '../routes';
import Exceptions from '../screens/exceptions/index.vue';
import Requests from '../screens/requests/index.vue';
import IndexScreen from './IndexScreen.vue';

describe('index screen', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('Telescope', { basePath: '/telescope' });
        vi.spyOn(axios, 'post').mockResolvedValue({ data: { entries: [], status: 'enabled' } });
    });

    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        vi.useRealTimers();
        moment.tz.setDefault();
    });

    it('sends a search with operators as one tag parameter', async () => {
        const router = createRouter({ history: createMemoryHistory(), routes });

        await router.push({ path: '/requests', query: { tag: 'a & b, c' } });

        const wrapper = mount(IndexScreen, {
            props: { resource: 'requests', title: 'Requests' },
            global: { plugins: [router], mixins: [Base] },
        });

        // The first page of entries...
        await vi.advanceTimersByTimeAsync(0);

        expect(axios.post.mock.calls[0][0]).toContain('?tag=a%20%26%20b%2C%20c&before=');

        // The poll for new entries...
        await vi.advanceTimersByTimeAsync(2500);

        expect(axios.post.mock.calls[1][0]).toContain('?tag=a%20%26%20b%2C%20c&take=1');

        wrapper.unmount();
    });

    it('sends the time with the first page, with the poll and to the address bar', async () => {
        const router = createRouter({ history: createMemoryHistory(), routes });

        await router.push({ path: '/requests', query: { time: '2026-03-01 13:32' } });

        const wrapper = mount(IndexScreen, {
            props: { resource: 'requests', title: 'Requests' },
            global: { plugins: [router], mixins: [Base] },
        });

        // The first page of entries...
        await vi.advanceTimersByTimeAsync(0);

        expect(axios.post.mock.calls[0][0]).toContain('&time=2026-03-01%2013%3A32');

        // The field stays in reach when its time finds nothing...
        expect(wrapper.find('#timeInput').element.value).toBe('2026-03-01 13:32');

        // The poll for new entries...
        await vi.advanceTimersByTimeAsync(2500);

        expect(axios.post.mock.calls[1][0]).toContain('&take=1');
        expect(axios.post.mock.calls[1][0]).toContain('&time=2026-03-01%2013%3A32');

        // Another time is typed...
        await wrapper.find('#timeInput').setValue('2026-03-01 14');
        await vi.advanceTimersByTimeAsync(500);

        expect(router.currentRoute.value.query.time).toBe('2026-03-01 14');

        wrapper.unmount();
    });

    it('says why a time was refused, stops asking, and takes the next search', async () => {
        const entry = { id: 'a', sequence: 1, family_hash: null, created_at: '2026-03-01 13:32:05', content: {} };

        axios.post.mockResolvedValue({ data: { entries: [entry], status: 'enabled' } });

        const router = createRouter({ history: createMemoryHistory(), routes });

        await router.push({ path: '/requests', query: { time: '2026-03-01' } });

        const wrapper = mount(IndexScreen, {
            props: { resource: 'requests', title: 'Requests' },
            slots: { row: '<td class="entry"></td>' },
            global: { plugins: [router], mixins: [Base] },
        });

        await vi.advanceTimersByTimeAsync(0);

        expect(wrapper.findAll('td.entry')).toHaveLength(1);

        // The reason a time could not be read takes the place of the list...
        axios.post.mockRejectedValue({ response: { status: 422, data: { message: 'The time must be a day.' } } });

        await wrapper.find('#timeInput').setValue('yesterday');
        await vi.advanceTimersByTimeAsync(500);

        expect(wrapper.text()).toContain('The time must be a day.');
        expect(wrapper.find('#timeInput').classes()).toContain('is-invalid');
        expect(wrapper.findAll('td.entry')).toHaveLength(0);

        // ...and nothing asks for that time again.
        const asked = axios.post.mock.calls.length;

        await vi.advanceTimersByTimeAsync(5000);

        expect(axios.post).toHaveBeenCalledTimes(asked);

        // Both fields stay where they are when the time is deleted, also when nothing is found without it...
        axios.post.mockResolvedValue({ data: { entries: [], status: 'enabled' } });

        await wrapper.find('#timeInput').setValue('');

        expect(wrapper.find('#timeInput').exists()).toBe(true);

        await vi.advanceTimersByTimeAsync(500);

        expect(wrapper.find('#timeInput').exists()).toBe(true);
        expect(wrapper.find('#searchInput').exists()).toBe(true);
        expect(wrapper.find('#timeInput').classes()).not.toContain('is-invalid');
        expect(wrapper.text()).not.toContain('The time must be a day.');

        // A time that comes with the address, as with the back button, shows in its field...
        await router.push({ path: '/requests', query: { time: '2026-03-01 14' } });
        await vi.advanceTimersByTimeAsync(0);

        expect(wrapper.find('#timeInput').element.value).toBe('2026-03-01 14');

        wrapper.unmount();
    });

    it('asks with the search that ran while another one is being typed', async () => {
        const router = createRouter({ history: createMemoryHistory(), routes });

        await router.push({ path: '/requests', query: { tag: 'slow', time: '2026-03-01 13:32' } });

        const wrapper = mount(IndexScreen, {
            props: { resource: 'requests', title: 'Requests' },
            global: { plugins: [router], mixins: [Base] },
        });

        await vi.advanceTimersByTimeAsync(2400);

        // Half a tag and half a time, just before the poll for new entries...
        await wrapper.find('#searchInput').setValue('sl');
        await wrapper.find('#timeInput').setValue('2026-');
        await vi.advanceTimersByTimeAsync(100);

        expect(axios.post.mock.calls[1][0]).toContain('?tag=slow&take=1');
        expect(axios.post.mock.calls[1][0]).toContain('&time=2026-03-01%2013%3A32');

        // ...and the older entries asked for before the typing is taken up.
        wrapper.vm.loadOlderEntries();

        expect(axios.post.mock.calls[2][0]).toContain('?tag=slow&before=');
        expect(axios.post.mock.calls[2][0]).toContain('&time=2026-03-01%2013%3A32');

        wrapper.unmount();
    });

    it('asks only for the entries after the newest one it shows, and for any while it shows none', async () => {
        const router = createRouter({ history: createMemoryHistory(), routes });

        await router.push({ path: '/requests', query: { tag: 'slow' } });

        const wrapper = mount(IndexScreen, {
            props: { resource: 'requests', title: 'Requests' },
            global: { plugins: [router], mixins: [Base] },
        });

        // Nothing found yet: the poll has no entry to ask after...
        await vi.advanceTimersByTimeAsync(2500);

        expect(axios.post.mock.calls[1][0]).toContain('?tag=slow&take=1');
        expect(axios.post.mock.calls[1][0]).not.toContain('after=');

        // ...and once the list has entries, it asks after its first.
        axios.post.mockResolvedValue({
            data: { status: 'enabled', entries: [{ id: 'b', sequence: 42, content: {} }, { id: 'a', sequence: 41, content: {} }] },
        });

        wrapper.vm.loadNewEntries();
        await vi.advanceTimersByTimeAsync(0);

        axios.post.mockResolvedValue({ data: { status: 'enabled', entries: [] } });
        await vi.advanceTimersByTimeAsync(2500);

        expect(axios.post.mock.calls.at(-1)[0]).toContain('?tag=slow&take=1&after=42&');

        wrapper.unmount();
    });

    it('lists every occurrence of an exception in a search by time, and one row for them without', async () => {
        const occurrence = (id, sequence) => ({
            id,
            sequence,
            family_hash: 'same',
            created_at: '2026-03-01 13:32:0' + sequence,
            content: { class: 'RuntimeException', message: 'Boom', occurrences: sequence },
        });

        axios.post.mockResolvedValue({
            data: { status: 'enabled', entries: [occurrence('c', 3), occurrence('b', 2), occurrence('a', 1)] },
        });

        const listed = async (query) => {
            const router = createRouter({ history: createMemoryHistory(), routes });

            await router.push({ path: '/exceptions', query });

            const wrapper = mount(Exceptions, {
                global: { plugins: [router], mixins: [Base], components: { 'index-screen': IndexScreen } },
            });

            await vi.advanceTimersByTimeAsync(0);

            const found = {
                rows: wrapper.findAll('td[data-timeago]').length,
                columns: wrapper.findAll('th').map((th) => th.text()),
            };

            wrapper.unmount();

            return found;
        };

        // How many times it happened by then means nothing beside each time it happened...
        expect(await listed({ time: '2026-03-01 13:32' })).toEqual({ rows: 3, columns: ['Type', 'Happened', 'Resolved', ''] });
        expect(await listed({})).toEqual({ rows: 1, columns: ['Type', '#', 'Happened', 'Resolved', ''] });
    });

    it('shows when an entry was recorded in a search by time, and how long ago without one', async () => {
        // The application's time zone, which is not that of whoever runs this test...
        moment.tz.setDefault('Pacific/Kiritimati');

        axios.post.mockResolvedValue({
            data: {
                status: 'enabled',
                entries: [
                    {
                        id: 'a',
                        sequence: 1,
                        family_hash: null,
                        created_at: '2026-03-01 13:32:05',
                        content: { method: 'GET', uri: '/', response_status: 200, duration: 5 },
                    },
                ],
            },
        });

        const happened = async (query) => {
            const router = createRouter({ history: createMemoryHistory(), routes });

            await router.push({ path: '/requests', query });

            const wrapper = mount(Requests, {
                global: { plugins: [router], mixins: [Base], components: { 'index-screen': IndexScreen } },
            });

            await vi.advanceTimersByTimeAsync(0);

            const text = wrapper.find('td[data-timeago]').text();

            wrapper.unmount();

            return text;
        };

        expect(await happened({ time: '2026-03-01 13' })).toBe('2026-03-01 13:32:05');
        expect(await happened({})).toContain('ago');
    });

    it('leaves a slash typed in the time field where it was typed', async () => {
        const router = createRouter({ history: createMemoryHistory(), routes });

        await router.push({ path: '/requests', query: { time: '2026-03-01' } });

        const wrapper = mount(IndexScreen, {
            props: { resource: 'requests', title: 'Requests' },
            global: { plugins: [router], mixins: [Base] },
            attachTo: document.body,
        });

        await vi.advanceTimersByTimeAsync(0);

        const slash = () => new KeyboardEvent('keyup', { keyCode: 191, bubbles: true });

        // Someone typing a time is not asking for the search box...
        wrapper.find('#timeInput').element.focus();
        wrapper.find('#timeInput').element.dispatchEvent(slash());

        expect(document.activeElement.id).toBe('timeInput');

        // Outside a field the slash still takes them to it...
        document.activeElement.blur();
        document.body.dispatchEvent(slash());

        expect(document.activeElement.id).toBe('searchInput');

        wrapper.unmount();
    });
});
