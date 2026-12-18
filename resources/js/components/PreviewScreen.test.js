import { flushPromises, mount } from '@vue/test-utils';
import axios from 'axios';
import moment from 'moment-timezone';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import Base from '../base';
import routes from '../routes';
import PreviewScreen from './PreviewScreen.vue';

describe('preview screen', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        moment.tz.setDefault();
    });

    it("links an entry's time to the entries of its minute by the application's clock", async () => {
        // A zone that neither a developer's machine nor a build server is likely to be in, so that a time read
        // by the browser's clock would show...
        vi.stubGlobal('Telescope', { basePath: '/telescope', timezone: 'Asia/Tokyo' });
        moment.tz.setDefault('Asia/Tokyo');

        vi.spyOn(axios, 'get').mockResolvedValue({
            data: { entry: { id: 'an-entry', created_at: '2026-03-01 13:32:59', tags: [], content: {} }, batch: [] },
        });

        const router = createRouter({ history: createMemoryHistory(), routes });

        const linksOf = async (resource) => {
            const wrapper = mount(
                {
                    components: { PreviewScreen },
                    data: () => ({ entry: null, batch: null }),
                    template: `<preview-screen title="Preview" resource="${resource}" id="an-entry" />`,
                },
                { global: { plugins: [router], mixins: [Base] } }
            );

            await flushPromises();

            const links = wrapper.findAll('a').map((link) => router.resolve(link.attributes('href')));

            wrapper.unmount();

            return links.map((link) => [link.path, link.query]);
        };

        expect(await linksOf('queries')).toEqual([['/queries', { time: '2026-03-01 13:32' }]]);

        // The batches show no search, so a batch's time stays text...
        expect(await linksOf('batches')).toEqual([]);
    });
});
