<?php

namespace Laravel\Telescope\Storage;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class EntryQueryOptions
{
    /**
     * The batch ID that entries should belong to.
     *
     * @var string
     */
    public $batchId;

    /**
     * The tag that must belong to retrieved entries.
     *
     * @var string
     */
    public $tag;

    /**
     * The period the retrieved entries were recorded in: its first moment and the first one after it.
     *
     * @var array{0: string, 1: string}|null
     */
    public $recorded;

    /**
     * The family hash that must belong to retrieved entries.
     *
     * @var string
     */
    public $familyHash;

    /**
     * The ID that all retrieved entries should be less than.
     *
     * @var mixed
     */
    public $beforeSequence;

    /**
     * The ID that all retrieved entries should be greater than.
     *
     * @var mixed
     */
    public $afterSequence;

    /**
     * The list of UUIDs of entries tor retrieve.
     *
     * @var array|null
     */
    public $uuids;

    /**
     * The number of entries to retrieve.
     *
     * @var int
     */
    public $limit = 50;

    /**
     * Create new entry query options from the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return static
     */
    public static function fromRequest(Request $request)
    {
        return (new static)
                ->batchId($request->batch_id)
                ->uuids($request->uuids)
                ->beforeSequence($request->before)
                ->afterSequence($request->after)
                ->tag($request->tag)
                ->recorded($request->time)
                ->familyHash($request->family_hash)
                ->limit($request->take ?? 50);
    }

    /**
     * Create new entry query options for the given batch ID.
     *
     * @param  string|null  $batchId
     * @return static
     */
    public static function forBatchId(?string $batchId)
    {
        return (new static)->batchId($batchId);
    }

    /**
     * Set the batch ID for the query.
     *
     * @param  string|null  $batchId
     * @return $this
     */
    public function batchId(?string $batchId)
    {
        $this->batchId = $batchId;

        return $this;
    }

    /**
     * Set the list of UUIDs of entries to retrieve.
     *
     * @param  array|null  $uuids
     * @return $this
     */
    public function uuids(?array $uuids)
    {
        $this->uuids = $uuids;

        return $this;
    }

    /**
     * Set the ID that all retrieved entries should be less than.
     *
     * @param  mixed  $id
     * @return $this
     */
    public function beforeSequence($id)
    {
        $this->beforeSequence = $id;

        return $this;
    }

    /**
     * Set the ID that all retrieved entries should be greater than.
     *
     * @param  mixed  $id
     * @return $this
     */
    public function afterSequence($id)
    {
        $this->afterSequence = $id;

        return $this;
    }

    /**
     * Set the tag that must belong to retrieved entries.
     *
     * @param  string  $tag
     * @return $this
     */
    public function tag(?string $tag)
    {
        $this->tag = $tag;

        return $this;
    }

    /**
     * Set the time or the period the retrieved entries were recorded in, by the application's clock.
     *
     * A time stands for its whole day, hour, minute or second: "2026-03-01", "2026-03-01 13", "2026-03-01 13:32".
     * A period runs from the start of its first time to the end of its last: "2026-03-01 13:00 - 2026-03-01 15:00".
     * A time without a date is today's and the end of a period without one is on the day it starts: "13:00 - 15:00".
     *
     * @param  string|null  $time
     * @return $this
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function recorded(?string $time)
    {
        $this->recorded = null;

        if (trim((string) $time) === '') {
            return $this;
        }

        $refuse = fn ($why) => throw ValidationException::withMessages(['time' => 'The time must be '.$why]);

        $moment = '(?:(\d{4}-\d\d-\d\d)(?:[ T]+(\d{1,2}(?::\d\d){0,2}))?|(\d{1,2}(?::\d\d){0,2}))';

        if (! preg_match("/^\s*{$moment}(?:\s*-\s*{$moment})?\s*$/", $time, $written, PREG_UNMATCHED_AS_NULL)) {
            $refuse(
                'a day, an hour, a minute or a second such as "2026-03-01 13:32", '.
                'or a period such as "2026-03-01 13:00 - 15:00". Without a date it is today\'s.'
            );
        }

        // Clock readings are compared as written, so the application's time zone only decides which day today is...
        $start = function ($date, $clock) use ($refuse) {
            [$year, $month, $day] = array_map('intval', explode('-', $date));
            [$hour, $minute, $second] = array_pad(array_map('intval', explode(':', (string) $clock)), 3, 0);

            if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
                $refuse('one that exists, which "'.trim($date.' '.$clock).'" does not.');
            }

            return [
                Carbon::create($year, $month, $day, $hour, $minute, $second, 'UTC'),
                ['day', 'hour', 'minute', 'second'][$clock === null ? 0 : substr_count($clock, ':') + 1],
            ];
        };

        [$from, $unit] = $start($written[1] ?? now()->toDateString(), $written[2] ?? $written[3]);

        if (isset($written[4]) || isset($written[6])) {
            [$last, $unit] = $start($written[4] ?? $from->toDateString(), $written[5] ?? $written[6]);
        }

        $until = ($last ?? $from)->copy()->addUnit($unit, 1);

        if ($until <= $from) {
            $refuse('a period that ends after it starts.');
        }

        $this->recorded = [$from->toDateTimeString(), $until->toDateTimeString()];

        return $this;
    }

    /**
     * Set the family hash that must belong to retrieved entries.
     *
     * @param  string  $familyHash
     * @return $this
     */
    public function familyHash(?string $familyHash)
    {
        $this->familyHash = $familyHash;

        return $this;
    }

    /**
     * Set the number of entries that should be retrieved.
     *
     * @param  int  $limit
     * @return $this
     */
    public function limit(int $limit)
    {
        $this->limit = $limit;

        return $this;
    }
}
