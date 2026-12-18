import { describe, expect, it } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import keepSearchTime from './keepSearchTime';
import routes from './routes';

describe('the time of a search', () => {
    it('stays while moving between the lists of entries', async () => {
        const router = createRouter({ history: createMemoryHistory(), routes });

        keepSearchTime(router);

        const shown = () => [router.currentRoute.value.path, router.currentRoute.value.query];

        const step = (delta) =>
            new Promise((resolve) => {
                const stop = router.afterEach(() => resolve(stop()));

                router.go(delta);
            });

        const time = '2026-03-01 13:32';

        await router.push({ path: '/requests', query: { tag: 'a', time } });

        // A list opened from the sidebar takes the time, and not the tag...
        await router.push('/queries');
        expect(shown()).toEqual(['/queries', { time }]);

        // ...as a step of its own, so the list that was left is one step back...
        await step(-1);
        expect(shown()).toEqual(['/requests', { tag: 'a', time }]);

        // The batches and the dumps have no search box to show a time in, and the time waits for the next list...
        await router.push('/batches');
        expect(shown()).toEqual(['/batches', {}]);

        await router.push('/dumps');
        expect(shown()).toEqual(['/dumps', {}]);

        await router.push('/logs');
        expect(shown()).toEqual(['/logs', { time }]);

        // An entry's own page is left as it is...
        await router.push('/logs/an-entry');
        expect(shown()).toEqual(['/logs/an-entry', {}]);

        await router.push('/jobs');
        expect(shown()).toEqual(['/jobs', { time }]);

        // A link with a search of its own is taken as it is, and the time is forgotten...
        await router.push({ path: '/events', query: { tag: 'b' } });
        expect(shown()).toEqual(['/events', { tag: 'b' }]);

        await router.push('/cache');
        expect(shown()).toEqual(['/cache', {}]);

        // A time that was cleared stays cleared...
        await router.push({ path: '/cache', query: { tag: '', time } });
        await router.push({ path: '/cache', query: { tag: '', time: '' } });
        await router.push('/requests');
        expect(shown()).toEqual(['/requests', {}]);

        // The sidebar link of the list that is shown clears its search, the time with it...
        await router.push({ path: '/requests', query: { tag: 'a', time } });
        await router.push('/requests');
        expect(shown()).toEqual(['/requests', {}]);

        await router.push('/gates');
        expect(shown()).toEqual(['/gates', {}]);

        // A step in the history shows what was there: the list as it was before the time was typed...
        await router.push({ path: '/gates', query: { tag: '', time } });
        await step(-1);
        expect(shown()).toEqual(['/gates', {}]);

        // ...also when it is reached from an entry's page, and the steps ahead stay where they were...
        await router.push('/gates/an-entry');
        await router.push({ path: '/gates', query: { time } });
        await step(-1);
        await step(-1);
        expect(shown()).toEqual(['/gates', {}]);

        await step(1);
        expect(shown()).toEqual(['/gates/an-entry', {}]);
    });
});
