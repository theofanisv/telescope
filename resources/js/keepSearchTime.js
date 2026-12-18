/**
 * Keep the time of a search while moving between the lists of entries.
 */
export default function (router) {
    let time = '';

    router.beforeEach((to, from) => {
        // A list with a time field is a route with an entry's page beside it. The batches show no search...
        if (to.matched.length < 2 || to.params.id || to.name === 'batches') {
            return;
        }

        // A list opened from the sidebar has no search of its own, and takes the time of the list shown before it.
        // The list that is shown already is taken as it is, so its own link clears it. So is a step back or forward
        // in the history, which the address has taken before the router is asked: it shows what was there...
        if (
            time &&
            to.path !== from.path &&
            !Object.keys(to.query).length &&
            to.fullPath !== router.options.history.location
        ) {
            return { path: to.path, query: { time } };
        }

        time = to.query.time || '';
    });
}
