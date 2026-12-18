<?php

namespace Laravel\Telescope\Tests\Storage;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Telescope\Database\Factories\EntryModelFactory;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\EntryUpdate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\IncomingExceptionEntry;
use Laravel\Telescope\Storage\DatabaseEntriesRepository;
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

        $found = (new DatabaseEntriesRepository('testbench'))
            ->get(null, (new EntryQueryOptions)->tag($search))
            ->map(fn ($entry) => $entry->content['name'])
            ->sort()->values()->all();

        $this->assertSame($expected, $found);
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
