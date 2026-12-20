<?php

namespace Laravel\Telescope\Tests\Storage;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Telescope\Database\Factories\EntryModelFactory;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\EntryUpdate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\IncomingExceptionEntry;
use Laravel\Telescope\Storage\DatabaseEntriesRepository;
use Laravel\Telescope\Storage\EntryModel;
use Laravel\Telescope\Storage\EntryQueryOptions;
use Laravel\Telescope\Tests\FeatureTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class DatabaseEntriesRepositoryTest extends FeatureTestCase
{
    public static function tagSearchProvider()
    {
        return [
            'One tag' => ['a', ['ab', 'ac']],
            'Any of the tags' => ['a, d', ['ab', 'ac', 'd']],
            'All of the tags' => ['a & b', ['ab']],
            'All of the tags with a doubled operator' => ['a && b', ['ab']],
            'A tag and any of two others' => ['a & b, c', ['ab', 'ac']],
            'Any of two tags and another' => ['b, c & a', ['ab', 'ac']],
            'Tags no entry has together' => ['a & d', []],
            'A tag with a space inside' => ['x y & a', ['ab']],
            'A trailing comma' => ['a, ', ['ab', 'ac']],
            'A trailing operator and comma' => ['a & , ', ['ab', 'ac']],
            'A leading operator' => [' & a', ['ab', 'ac']],
            'Without a tag' => ['!a', ['bc', 'blank', 'd', 'none']],
            'A tag without another' => ['a & ! x y', ['ac']],
            'Without either tag' => ['!a & !d', ['bc', 'blank', 'none']],
            'Without one tag or without another' => ['!b, !c', ['ab', 'ac', 'blank', 'd', 'none']],
            'Without one of two tags, and another' => ['!b, !c & a', ['ab', 'ac']],
            'A tag, or without another' => ['d, !b', ['ac', 'blank', 'd', 'none']],
            'A trailing exclamation mark' => ['!a & !', ['bc', 'blank', 'd', 'none']],
        ];
    }

    /**
     * @dataProvider tagSearchProvider
     */
    #[DataProvider('tagSearchProvider')]
    public function test_get_filters_by_a_tag_search($search, $expected)
    {
        $entries = [
            'ab' => ['a', 'b', 'x y'],
            'ac' => ['a', 'c'],
            'bc' => ['b', 'c'],
            'd' => ['d'],
            'blank' => [''],
            'none' => [],
        ];

        $sequence = 0;

        foreach ($entries as $name => $tags) {
            $entry = EntryModelFactory::new()->create(['sequence' => ++$sequence, 'content' => ['name' => $name]]);

            DB::table('telescope_entries_tags')->insert(array_map(function ($tag) use ($entry) {
                return ['entry_uuid' => $entry->uuid, 'tag' => $tag];
            }, $tags));
        }

        $names = fn ($entries) => $entries->map(fn ($entry) => $entry->content['name'])->sort()->values()->all();

        $this->assertSame($expected, $names((new DatabaseEntriesRepository('testbench'))->get(null, (new EntryQueryOptions)->tag($search))));

        // ...and the same entries when each one is asked for its own tags, as the newest of a type are.
        $this->assertSame($expected, $names(EntryModel::on('testbench')->withTelescopeOptions(null, (new EntryQueryOptions)->tag($search), true)->get()));
    }

    public static function patternSearchProvider()
    {
        $all = ['deeper', 'home', 'lookalike', 'model', 'none', 'order', 'other', 'payment', 'slashtag'];

        return [
            'A tag that starts with the text' => ['order:123*', ['order', 'payment']],
            'A tag that ends with the text' => ['*:200', ['home', 'order', 'other']],
            'A tag with slashes, whole' => ['/api/shop-orders/999', ['other']],
            'A slash alone' => ['/', ['home']],
            'A tag with slashes, by its start' => ['/api/shop-*', ['deeper', 'order', 'other', 'payment']],
            'A tag with slashes, by its end' => ['*/123456', ['order']],
            'A tag with slashes, by a part of it' => ['*orders/1*', ['order']],
            'A part of a tag with a slash, without a star' => ['orders/123', []],
            'A tag with a slash, by its start without a star' => ['jobs/night', []],
            'A tag with a slash, whole' => ['jobs/nightly', ['slashtag']],
            'Without a whole tag that no entry has' => ['/* & !-payments/', ['deeper', 'home', 'order', 'other', 'payment']],
            'Without the tags like a pattern with slashes' => ['/* & !*-payments/*', ['deeper', 'home', 'order', 'other']],
            'Without the tags like a pattern' => ['!order:*', ['deeper', 'home', 'lookalike', 'model', 'none', 'slashtag']],
            'A pattern or a tag' => ['*:404, App\Models\User:1', ['model', 'payment']],
            'A pattern no tag is like' => ['nothing*', []],
            'Without a pattern no tag is like' => ['!nothing*', $all],
            'A backslash is itself' => ['App\Models\User*', ['model']],
            'An underscore, a percent and an exclamation mark are themselves' => ['a_b%c!d[*', ['model']],
        ];
    }

    /**
     * @dataProvider patternSearchProvider
     */
    #[DataProvider('patternSearchProvider')]
    public function test_get_filters_by_a_search_with_a_pattern($search, $expected)
    {
        $entries = [
            'order' => ['/api/shop-orders/123456', 'order:123456', 'status:200'],
            'payment' => ['/api/shop-payments/123456/pay', 'order:123456', 'status:404'],
            'other' => ['/api/shop-orders/999', 'order:999', 'status:200'],
            'deeper' => ['/api/shop-orders/999/items'],
            'home' => ['/', 'status:200'],
            'model' => ['App\Models\User:1', 'a_b%c!d[e]'],
            // Each of its tags is one of those above with a single character changed...
            'lookalike' => ['App\Models\Usher:2', 'axb%c!d[e]', 'a_bxc!d[e]', 'a_b%cd[e]'],
            'slashtag' => ['jobs/nightly'],
            'none' => [],
        ];

        $sequence = 0;

        foreach ($entries as $name => $tags) {
            $entry = EntryModelFactory::new()->create(['sequence' => ++$sequence, 'content' => ['name' => $name]]);

            DB::table('telescope_entries_tags')->insert(array_map(function ($tag) use ($entry) {
                return ['entry_uuid' => $entry->uuid, 'tag' => $tag];
            }, $tags));
        }

        // Telescope's entries are often kept apart from the application's own connection...
        config(['database.connections.application' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        config(['database.default' => 'application']);

        $names = fn ($entries) => $entries->map(fn ($entry) => $entry->content['name'])->sort()->values()->all();

        $this->assertSame($expected, $names((new DatabaseEntriesRepository('testbench'))->get(null, (new EntryQueryOptions)->tag($search))));

        // ...and the same entries when each one is asked for its own tags, as the newest of a type are.
        $this->assertSame($expected, $names(EntryModel::on('testbench')->withTelescopeOptions(null, (new EntryQueryOptions)->tag($search), true)->get()));
    }

    public function test_a_pattern_that_more_entries_match_than_are_looked_up_finds_them_all()
    {
        EntryModelFactory::new()->create(['sequence' => 1, 'content' => ['name' => 'other']]);

        collect(range(2, 1003))->chunk(100)->each(function ($sequences) {
            $entries = $sequences->map(fn ($sequence) => [
                'sequence' => $sequence,
                'uuid' => (string) Str::uuid(),
                'batch_id' => (string) Str::uuid(),
                'type' => 'request',
                'content' => '{"name":"bulk"}',
                'created_at' => now(),
            ]);

            DB::table('telescope_entries')->insert($entries->all());

            DB::table('telescope_entries_tags')->insert($entries->map(fn ($entry) => [
                'entry_uuid' => $entry['uuid'],
                'tag' => 'bulk:'.$entry['sequence'],
            ])->all());
        });

        $names = fn ($search) => (new DatabaseEntriesRepository('testbench'))
            ->get(null, (new EntryQueryOptions)->tag($search)->limit(2000))
            ->map(fn ($entry) => $entry->content['name'])
            ->countBy()->all();

        $listed = fn () => last(DB::connection('testbench')->getQueryLog())['query'];

        DB::connection('testbench')->enableQueryLog();

        $this->assertSame(['bulk' => 1002], $names('bulk:*'));
        $this->assertStringContainsString(' like ', $listed());
        $this->assertSame(['other' => 1], $names('!bulk:*'));

        // ...while the few that a narrower pattern matches are named to the database, without the pattern.
        $this->assertSame(['bulk' => 15], $names('bulk:10*'));
        $this->assertStringNotContainsString(' like ', $listed());
    }

    public function test_a_tag_is_searched_among_the_newest_thousand_entries_of_its_type_first()
    {
        // Of 1005 requests the newest thousand are those from 6 on. Three older ones and the two newest have the tag...
        collect(range(1, 1005))->chunk(100)->each(fn ($sequences) => DB::table('telescope_entries')->insert(
            $sequences->map(fn ($sequence) => [
                'sequence' => $sequence,
                'uuid' => (string) Str::uuid(),
                'batch_id' => (string) Str::uuid(),
                'type' => 'request',
                'content' => '[]',
                'created_at' => now(),
            ])->all()
        ));

        DB::table('telescope_entries_tags')->insert(
            DB::table('telescope_entries')->whereIn('sequence', [1, 2, 3, 1004, 1005])->pluck('uuid')->map(fn ($uuid) => ['entry_uuid' => $uuid, 'tag' => 'x'])->all()
        );

        DB::connection('testbench')->enableQueryLog();

        // ...and a search gives the entries it found, and whether it went on to search among all the entries.
        $search = function ($options, $type = 'request') {
            DB::connection('testbench')->flushQueryLog();

            return [
                (new DatabaseEntriesRepository('testbench'))->get($type, $options->tag('x'))->map(fn ($entry) => (int) $entry->sequence)->all(),
                collect(DB::connection('testbench')->getQueryLog())->contains(fn ($query) => str_contains($query['query'], '"uuid" in (select')),
            ];
        };

        $options = fn () => new EntryQueryOptions;

        $this->assertSame([[1005, 1004], false], $search($options()->limit(2)));
        $this->assertSame([[1005, 1004, 3], true], $search($options()->limit(3)));
        $this->assertSame([[1005, 1004, 3, 2, 1], true], $search($options()->limit(-1)));

        // A page of older entries looks among the thousand before it...
        $this->assertSame([[1004], false], $search($options()->limit(1)->beforeSequence(1005)));
        $this->assertSame([[3], false], $search($options()->limit(1)->beforeSequence(1003)));
        $this->assertSame([[3, 2], true], $search($options()->limit(2)->beforeSequence(1004)));

        // ...and when all the entries after another are among the thousand, what those hold is all there is.
        $this->assertSame([[1005], false], $search($options()->limit(5)->afterSequence(1004)));
        $this->assertSame([[1005, 1004], false], $search($options()->limit(5)->afterSequence(5)));
        $this->assertSame([[1005, 1004], true], $search($options()->limit(5)->afterSequence(4)));
        $this->assertSame([[1005, 1004], false], $search($options()->limit(2)->afterSequence(2)));

        // A search by time has its own bounds, and a tag search lists the earlier occurrences of an exception.
        $this->assertSame([[1005, 1004], true], $search($options()->limit(2)->recorded(now()->format('Y-m-d'))));

        // A list without a search stays the one query it was.
        DB::connection('testbench')->flushQueryLog();
        (new DatabaseEntriesRepository('testbench'))->get('request', $options()->limit(2));
        $this->assertCount(1, DB::connection('testbench')->getQueryLog());

        DB::table('telescope_entries')->update(['type' => EntryType::EXCEPTION]);
        DB::table('telescope_entries')->where('sequence', 1005)->update(['should_display_on_index' => false]);

        $this->assertSame([[1005], true], $search($options()->limit(1), EntryType::EXCEPTION));
    }

    public static function timeSearchProvider()
    {
        $all = ['stored late', 'today', 'midnight', 'evening', 'after', 'end', 'start', 'before', 'noon', 'stored early'];

        return [
            'A day' => ['2026-03-01', ['stored late', 'evening', 'after', 'end', 'start', 'before', 'noon']],
            'An hour' => ['2026-03-01 13', ['stored late', 'after', 'end', 'start', 'before']],
            'A minute' => ['2026-03-01 13:32', ['stored late', 'end', 'start']],
            'A second' => ['2026-03-01 13:32:59', ['end']],
            'A minute with a T' => ['2026-03-01T13:32', ['stored late', 'end', 'start']],
            'A period ends with its last minute' => ['2026-03-01 13:33 - 2026-03-01 15:00', ['evening', 'after']],
            'A period that ends on the day it starts' => ['2026-03-01 13:33 - 15:00', ['evening', 'after']],
            'A period between an hour and a minute' => ['2026-03-01 13 - 13:32', ['stored late', 'end', 'start', 'before']],
            'A period of days' => ['2026-03-01 - 2026-03-02', $all],
            'A minute of today' => ['10:15', ['today', 'stored early']],
            'Hours of today' => ['00 - 10', ['today', 'midnight', 'stored early']],
            'Hours written with one digit' => ['9 - 10', ['today', 'stored early']],
            'A day without entries' => ['2026-03-03', []],
            'A minute and a tag' => ['2026-03-01 13:32', ['start'], 'a'],
            'No time' => [' ', $all],
        ];
    }

    /**
     * @dataProvider timeSearchProvider
     */
    #[DataProvider('timeSearchProvider')]
    public function test_get_filters_by_a_time_search($time, $expected, $tag = null)
    {
        Carbon::setTestNow('2026-03-02 11:00:00');

        // The first was stored before entries of an earlier time and the last after entries of a later one...
        $entries = [
            'stored early' => '2026-03-02 10:15:30',
            'noon' => '2026-03-01 12:00:00',
            'before' => '2026-03-01 13:31:59',
            'start' => '2026-03-01 13:32:00',
            'end' => '2026-03-01 13:32:59',
            'after' => '2026-03-01 13:33:00',
            'evening' => '2026-03-01 15:00:30',
            'midnight' => '2026-03-02 00:00:00',
            'today' => '2026-03-02 10:15:00',
            'stored late' => '2026-03-01 13:32:30',
        ];

        $sequence = 0;

        foreach ($entries as $name => $recordedAt) {
            $entry = EntryModelFactory::new()->create([
                'sequence' => ++$sequence, 'created_at' => $recordedAt, 'content' => ['name' => $name],
            ]);

            if (in_array($name, ['start', 'evening'])) {
                DB::table('telescope_entries_tags')->insert(['entry_uuid' => $entry->uuid, 'tag' => 'a']);
            }
        }

        // Telescope's entries are often kept apart from the application's own connection...
        config(['database.connections.application' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        config(['database.default' => 'application']);

        $found = (new DatabaseEntriesRepository('testbench'))
            ->get(null, (new EntryQueryOptions)->tag($tag)->recorded($time))
            ->map(fn ($entry) => $entry->content['name'])
            ->all();

        $this->assertSame($expected, $found);
    }

    public static function unreadableTimeProvider()
    {
        return [
            'Words' => ['yesterday'],
            'A day that does not exist' => ['2026-02-30'],
            'An hour past the day' => ['2026-03-01 24'],
            'A minute past the hour' => ['13:60'],
            'A second past the minute' => ['13:00:60'],
            'A month' => ['2026-03'],
            'A period without an end' => ['13:00 -'],
            'A period that ends before it starts' => ['2026-03-01 15:00 - 2026-03-01 13:00'],
            'A period that ends as it starts' => ['13:01 - 13:00'],
            'A time among tags' => ['2026-03-01 13:32 & slow'],
        ];
    }

    /**
     * @dataProvider unreadableTimeProvider
     */
    #[DataProvider('unreadableTimeProvider')]
    public function test_an_unreadable_time_is_refused($time)
    {
        $this->expectException(ValidationException::class);

        (new EntryQueryOptions)->recorded($time);
    }

    public function test_a_time_is_read_by_the_applications_clock()
    {
        $zone = date_default_timezone_get();

        // Half past one at night on the 2nd in Athens, while it is still the 1st in UTC...
        date_default_timezone_set('Europe/Athens');
        Carbon::setTestNow(Carbon::parse('2026-03-01 23:30:00', 'UTC'));

        try {
            $this->assertSame(
                ['2026-03-02 01:15:00', '2026-03-02 01:16:00'],
                (new EntryQueryOptions)->recorded('01:15')->recorded
            );

            // A reading stays as it is written, also in the hour that clock skipped at the end of March...
            $this->assertSame(
                ['2026-03-29 02:00:00', '2026-03-29 03:31:00'],
                (new EntryQueryOptions)->recorded('2026-03-29 02:00 - 03:30')->recorded
            );
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function test_a_time_search_lists_the_earlier_occurrences_of_an_exception()
    {
        $occurrence = ['type' => EntryType::EXCEPTION, 'family_hash' => 'same'];

        EntryModelFactory::new()->create($occurrence + [
            'sequence' => 1, 'created_at' => '2026-03-01 13:32:10', 'should_display_on_index' => false, 'content' => ['name' => 'earlier'],
        ]);
        EntryModelFactory::new()->create($occurrence + [
            'sequence' => 2, 'created_at' => '2026-03-02 09:00:00', 'content' => ['name' => 'latest'],
        ]);

        $found = fn ($options) => (new DatabaseEntriesRepository('testbench'))
            ->get(EntryType::EXCEPTION, $options)
            ->map(fn ($entry) => $entry->content['name'])
            ->all();

        $this->assertSame(['latest'], $found(new EntryQueryOptions));
        $this->assertSame(['earlier'], $found((new EntryQueryOptions)->recorded('2026-03-01 13:32')));
    }

    public function test_find_entry_by_uuid()
    {
        $entry = EntryModelFactory::new()->create();

        $repository = new DatabaseEntriesRepository('testbench');

        $result = $repository->find($entry->uuid)->jsonSerialize();

        $this->assertSame($entry->uuid, $result['id']);
        $this->assertSame($entry->batch_id, $result['batch_id']);
        $this->assertSame($entry->type, $result['type']);
        $this->assertSame($entry->content, $result['content']);

        // Why is sequence always null? DatabaseEntriesRepository::class#L60
        $this->assertNull($result['sequence']);
    }

    public function test_update()
    {
        $entry = EntryModelFactory::new()->create();

        $repository = new DatabaseEntriesRepository('testbench');

        $result = $repository->find($entry->uuid)->jsonSerialize();

        $failedUpdates = $repository->update(collect([
            new EntryUpdate($result['id'], $result['type'], ['content' => ['foo' => 'bar']]),
            new EntryUpdate('missing-id', $result['type'], ['content' => ['foo' => 'bar']]),
        ]));

        $this->assertCount(1, $failedUpdates);
        $this->assertSame('missing-id', $failedUpdates->first()->uuid);
    }

    public function test_a_tag_that_is_already_stored_does_not_cost_an_entry_its_other_tags()
    {
        $repository = new DatabaseEntriesRepository('testbench');

        $tags = fn ($entry) => DB::table('telescope_entries_tags')->where('entry_uuid', $entry->uuid)->orderBy('tag')->pluck('tag')->all();

        // Two tags that are one to the database, as "Login" and "login" are where it ignores case...
        $entry = (new IncomingEntry([]))->batchId((string) Str::uuid())->type(EntryType::JOB);
        $entry->tags = ['b', 'a', 'a'];

        $other = (new IncomingEntry([]))->batchId($entry->batchId)->type(EntryType::LOG)->tags(['c']);

        $repository->store(collect([$entry, $other]));

        $this->assertSame([['a', 'b'], ['c']], [$tags($entry), $tags($other)]);

        $repository->update(collect([(new EntryUpdate($entry->uuid, EntryType::JOB, []))->addTags(['d', 'b'])]));

        $this->assertSame(['a', 'b', 'd'], $tags($entry));
    }

    public function test_prune_orders_deletes_to_avoid_deadlocks()
    {
        EntryModelFactory::new()->create(['created_at' => now()->subDays(2)]);

        $deletes = [];

        DB::listen(function ($query) use (&$deletes) {
            if (str_starts_with($query->sql, 'delete')) {
                $deletes[] = $query->sql;
            }
        });

        (new DatabaseEntriesRepository('testbench'))->prune(now()->subDay(), false);

        $this->assertNotEmpty($deletes);

        foreach ($deletes as $sql) {
            $this->assertStringContainsString('order by', $sql);
        }
    }

    public function test_clear_orders_deletes_to_avoid_deadlocks()
    {
        EntryModelFactory::new()->create();

        DB::table('telescope_monitoring')->insert([
            ['tag' => 'one'],
            ['tag' => 'two'],
        ]);

        $deletes = [];

        DB::listen(function ($query) use (&$deletes) {
            if (str_starts_with($query->sql, 'delete')) {
                $deletes[] = $query->sql;
            }
        });

        (new DatabaseEntriesRepository('testbench'))->clear();

        $this->assertNotEmpty($deletes);

        foreach ($deletes as $sql) {
            $this->assertStringContainsString('order by', $sql);
        }
    }

    public function test_store_binary_content()
    {
        $batchId = Str::uuid();
        $exception = new \Exception('message');

        $entries = collect([
            (new IncomingEntry(['message' => gzcompress('message')]))->batchId($batchId)->type(EntryType::LOG),
            (new IncomingExceptionEntry($exception, [
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'message' => gzcompress($exception->getMessage()),
            ]))->batchId($batchId)->type(EntryType::EXCEPTION),
        ]);

        $repository = new DatabaseEntriesRepository('testbench');

        $repository->store($entries);

        $entries->each(function ($entry) {
            $this->assertDatabaseMissing('telescope_entries', [
                'uuid' => $entry->uuid,
                'content' => false,
            ]);
        });
    }
}
