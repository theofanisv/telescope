<?php

namespace Laravel\Telescope\Storage;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Laravel\Telescope\Database\Factories\EntryModelFactory;

class EntryModel extends Model
{
    use HasFactory;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'telescope_entries';

    /**
     * The name of the "updated at" column.
     *
     * @var string
     */
    const UPDATED_AT = null;

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'content' => 'json',
    ];

    /**
     * The primary key for the model.
     *
     * @var string
     */
    protected $primaryKey = 'uuid';

    /**
     * The "type" of the auto-incrementing ID.
     *
     * @var string
     */
    protected $keyType = 'string';

    /**
     * Prevent Eloquent from overriding uuid with `lastInsertId`.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * Scope the query for the given query options.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $type
     * @param  \Laravel\Telescope\Storage\EntryQueryOptions  $options
     * @param  bool  $each
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithTelescopeOptions($query, $type, EntryQueryOptions $options, $each = false)
    {
        $this->whereType($query, $type)
                ->whereBatchId($query, $options)
                ->whereTag($query, $options, $each)
                ->whereRecorded($query, $options)
                ->whereFamilyHash($query, $options)
                ->whereBeforeSequence($query, $options)
                ->filter($query, $options);

        return $query;
    }

    /**
     * Scope the query for the given type.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $type
     * @return $this
     */
    protected function whereType($query, $type)
    {
        $query->when($type, function ($query, $type) {
            return $query->where('type', $type);
        });

        return $this;
    }

    /**
     * Scope the query for the given batch ID.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  \Laravel\Telescope\Storage\EntryQueryOptions  $options
     * @return $this
     */
    protected function whereBatchId($query, EntryQueryOptions $options)
    {
        $query->when($options->batchId, function ($query, $batchId) {
            return $query->where('batch_id', $batchId);
        });

        return $this;
    }

    /**
     * Scope the query for the given tags.
     *
     * An "&" separates the tags an entry must all have and a "," separates alternatives: "a & b, c".
     * A "!" in front of a tag asks for the entries without it: "a & !b".
     * A "*" in a tag stands for any text, and a tag with a "/" is a request's path, or a part of one unless it
     * starts with the "/" or a "*": "Auth:4*", "/orders/12", "orders/12".
     *
     * Asked for the entries that have a tag, a database may start from the tag and visit every entry that
     * has it. With $each, for a search among a few entries, each of them is asked whether it has the tag.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  \Laravel\Telescope\Storage\EntryQueryOptions  $options
     * @param  bool  $each
     * @return $this
     */
    protected function whereTag($query, EntryQueryOptions $options, $each = false)
    {
        $query->when($options->tag, function ($query, $tag) use ($each) {
            $tagged = function ($tags) use ($query, $each) {
                // A tag with a "/" is a part of a path, or the start of a tag, unless it starts with the "/" or a "*"...
                $part = fn ($tag) => str_contains($tag, '/') && ! in_array($tag[0], ['/', '*']);

                [$like, $tags] = collect($tags)->partition(fn ($tag) => str_contains($tag, '*') || $part($tag));

                // ...and a "*" stands for any text.
                $like = $like
                    ->flatMap(fn ($tag) => $part($tag) ? ['/*'.$tag.'*', $tag.'*'] : [$tag])
                    ->map(fn ($tag) => strtr($tag, ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![', '*' => '%']));

                $having = fn ($query) => $query
                    ->select('entry_uuid')
                    ->from('telescope_entries_tags')
                    ->where(function ($query) use ($tags, $like) {
                        $query->whereIn('tag', $tags->all());

                        $like->each(fn ($pattern) => $query->orWhereRaw("tag like ? escape '!'", [$pattern]));
                    });

                if ($each || $like->isEmpty()) {
                    return $having;
                }

                // A database cannot tell how many tags are like a pattern. Expecting many, it reads the entries one by
                // one until it has a page of them: all of them when few match. So the entries that match are looked
                // up first and named to it, unless they are many...
                $uuids = $having($query->getQuery()->newQuery())->limit(1001)->pluck('entry_uuid');

                return $uuids->count() > 1000 ? $having : $uuids->all();
            };

            // Among a few entries, each of them is asked whether it has the tags or not...
            $where = fn ($query, $tags, $not = false) => $each
                ? $query->orWhere(fn ($query) => $tagged($tags)($query)
                    ->select($query->raw('count(*)'))
                    ->whereColumn('entry_uuid', 'telescope_entries.uuid'), $not ? '=' : '>', 0)
                : $query->whereIn('uuid', $tagged($tags), 'or', $not);

            collect(explode('&', $tag))
                ->map(function ($group) {
                    return collect(explode(',', $group))->map(fn ($tag) => trim($tag))->filter(fn ($tag) => ltrim($tag, '! ') !== '');
                })
                ->filter->isNotEmpty()
                ->each(function ($tags) use ($query, $where) {
                    [$without, $with] = $tags->partition(fn ($tag) => $tag[0] === '!');

                    $query->where(function ($query) use ($with, $without, $where) {
                        $query->when($with->isNotEmpty(), fn ($query) => $where($query, $with->all()));

                        $without->each(fn ($tag) => $where($query, [ltrim($tag, '! ')], true));
                    });
                });

            return $query;
        });

        return $this;
    }

    /**
     * Scope the query for the time or the period the entries were recorded in.
     *
     * The entries are listed by sequence and a period is found by time. Its lowest and highest
     * sequence are looked up first, so that the database reads no entry outside them for the list.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  \Laravel\Telescope\Storage\EntryQueryOptions  $options
     * @return $this
     */
    protected function whereRecorded($query, EntryQueryOptions $options)
    {
        $query->when($options->recorded, function ($query, $recorded) {
            $within = fn ($query) => $query
                ->where('created_at', '>=', $recorded[0])
                ->where('created_at', '<', $recorded[1]);

            $sequences = $within($query->getQuery()->newQuery()->from($this->getTable()))
                ->selectRaw('min(sequence) as lowest, max(sequence) as highest')
                ->first();

            return $within($query)->whereBetween('sequence', [$sequences->lowest, $sequences->highest]);
        });

        return $this;
    }

    /**
     * Scope the query for the given type.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  \Laravel\Telescope\Storage\EntryQueryOptions  $options
     * @return $this
     */
    protected function whereFamilyHash($query, EntryQueryOptions $options)
    {
        $query->when($options->familyHash, function ($query, $hash) {
            return $query->where('family_hash', $hash);
        });

        return $this;
    }

    /**
     * Scope the query for the given pagination options.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  \Laravel\Telescope\Storage\EntryQueryOptions  $options
     * @return $this
     */
    protected function whereBeforeSequence($query, EntryQueryOptions $options)
    {
        $query->when($options->beforeSequence, function ($query, $beforeSequence) {
            return $query->where('sequence', '<', $beforeSequence);
        });

        $query->when($options->afterSequence, function ($query, $afterSequence) {
            return $query->where('sequence', '>', $afterSequence);
        });

        return $this;
    }

    /**
     * Scope the query for the given display options.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  \Laravel\Telescope\Storage\EntryQueryOptions  $options
     * @return $this
     */
    protected function filter($query, EntryQueryOptions $options)
    {
        if ($options->familyHash || $options->tag || $options->recorded || $options->batchId) {
            return $this;
        }

        $query->where('should_display_on_index', true);

        return $this;
    }

    /**
     * Get the current connection name for the model.
     *
     * @return string
     */
    public function getConnectionName()
    {
        return config('telescope.storage.database.connection');
    }

    /**
     * Create a new factory instance for the model.
     *
     * @return \Illuminate\Database\Eloquent\Factories\Factory
     */
    public static function newFactory()
    {
        return EntryModelFactory::new();
    }
}
