import { mount } from '@vue/test-utils';
import axios from 'axios';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import Base from '../base';
import routes from '../routes';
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
});
