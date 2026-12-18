<?php

namespace Laravel\Telescope\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Telescope\Console\Concerns\FormatsOutput;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Storage\EntryQueryOptions;
use Laravel\Telescope\Telescope;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'telescope:list')]
class ListCommand extends Command
{
    use FormatsOutput;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'telescope:list
        {type? : Entry type (omit or pass an invalid type to list the valid ones)}
        {--tag= : Filter by tags (\'a & b\' has both, \'a, b\' has either, \'!a\' lacks it, \'a*\' starts with a, \'/users/5\' is a request\'s path, \'users/5\' a part of one)}
        {--time= : Filter by time (\'2026-03-01 13:32\' is that minute, \'13:00 - 15:00\' a period of today)}
        {--batch= : Filter by batch ID}
        {--family= : Filter by family hash}
        {--limit=20 : Max entries to show}
        {--before= : Pagination cursor (sequence ID)}
        {--json : Output entries as JSON}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'List Telescope entries';

    /**
     * Execute the console command.
     *
     * @param  \Laravel\Telescope\Contracts\EntriesRepository  $storage
     * @return int|void
     */
    public function handle(EntriesRepository $storage)
    {
        return Telescope::withoutRecording(function () use ($storage) {
            $type = $this->argument('type');

            if ($type && ! $this->ensureValidEntryTypes($type)) {
                return 1;
            }

            if (! ctype_digit((string) $this->option('limit')) || ($limit = (int) $this->option('limit')) < 1) {
                $this->error('The --limit option must be a positive integer.');

                return 1;
            }

            try {
                $options = $this->queryOptions($limit);
            } catch (ValidationException $e) {
                $this->error($e->getMessage());

                return 1;
            }

            $entries = collect($storage->get($type, $options));

            if ($this->option('json')) {
                $this->line($this->jsonBlock($entries->all()));

                return;
            }

            if ($entries->isEmpty()) {
                $this->warn('No entries found.');

                return;
            }

            [$headers, $row] = $this->tableColumns($type);

            $this->table($headers, $entries->map($row)->all());

            $nextPage = $entries->count() >= $limit
                ? "Use --before={$entries->last()->sequence} for next page"
                : 'No more entries';

            $this->info('Showing '.$entries->count().' '.Str::plural('entry', $entries->count())." - {$nextPage}");
        });
    }

    /**
     * Build the entry query options from the command's options.
     *
     * @param  int  $limit
     * @return \Laravel\Telescope\Storage\EntryQueryOptions
     */
    protected function queryOptions(int $limit): EntryQueryOptions
    {
        return (new EntryQueryOptions)
            ->tag($this->option('tag'))
            ->recorded($this->option('time'))
            ->batchId($this->option('batch'))
            ->familyHash($this->option('family'))
            ->beforeSequence($this->option('before'))
            ->limit($limit);
    }

    /**
     * Format when an entry was recorded: as its clock reading in a search by time, as its age otherwise.
     *
     * @param  \Carbon\CarbonInterface  $date
     * @return string
     */
    protected function humanTime($date): string
    {
        return $this->option('time') ? $date->toDateTimeString() : $date->diffForHumans();
    }

    /**
     * Get the table headers and row formatter for the given entry type.
     *
     * @param  string|null  $type
     * @return array{0: string[], 1: \Closure}
     */
    protected function tableColumns(?string $type): array
    {
        return match ($type) {
            EntryType::REQUEST => [
                ['UUID', 'Method', 'URI', 'Status', 'Duration', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    $this->colorMethod($entry->content['method'] ?? ''),
                    Str::limit($entry->content['uri'] ?? '', 40),
                    $this->colorStatus((int) ($entry->content['response_status'] ?? 0)),
                    $this->unit($entry->content['duration'] ?? null, 'ms'),
                    $this->humanTime($entry->createdAt),
                ],
            ],
            EntryType::QUERY => [
                ['UUID', 'SQL', 'Time', 'Slow', 'Connection', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    Str::limit($entry->content['sql'] ?? '', 60),
                    $this->unit($entry->content['time'] ?? null, 'ms'),
                    ! empty($entry->content['slow']) ? '<fg=red>Yes</>' : 'No',
                    $entry->content['connection'] ?? '',
                    $this->humanTime($entry->createdAt),
                ],
            ],
            EntryType::EXCEPTION => [
                ['UUID', 'Class', 'Message', 'Occurrences', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    class_basename($entry->content['class'] ?? ''),
                    Str::limit($entry->content['message'] ?? '', 50),
                    $entry->content['occurrences'] ?? 1,
                    $this->humanTime($entry->createdAt),
                ],
            ],
            EntryType::JOB => [
                ['UUID', 'Name', 'Queue', 'Status', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    class_basename($entry->content['name'] ?? ''),
                    $entry->content['queue'] ?? '',
                    $this->colorJobStatus($entry->content['status'] ?? ''),
                    $this->humanTime($entry->createdAt),
                ],
            ],
            EntryType::CACHE => [
                ['UUID', 'Action', 'Key', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    $this->colorCacheAction($entry->content['type'] ?? ''),
                    Str::limit($entry->content['key'] ?? '', 50),
                    $this->humanTime($entry->createdAt),
                ],
            ],
            EntryType::LOG => [
                ['UUID', 'Level', 'Message', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    $this->colorLevel($entry->content['level'] ?? ''),
                    Str::limit($entry->content['message'] ?? '', 60),
                    $this->humanTime($entry->createdAt),
                ],
            ],
            EntryType::MAIL => [
                ['UUID', 'Mailable', 'Subject', 'To', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    class_basename($entry->content['mailable'] ?? ''),
                    Str::limit($entry->content['subject'] ?? '', 40),
                    Str::limit(implode(', ', array_keys($entry->content['to'] ?? [])), 30),
                    $this->humanTime($entry->createdAt),
                ],
            ],
            EntryType::COMMAND => [
                ['UUID', 'Command', 'Exit Code', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    Str::limit($entry->content['command'] ?? '', 50),
                    $entry->content['exit_code'] ?? '',
                    $this->humanTime($entry->createdAt),
                ],
            ],
            EntryType::CLIENT_REQUEST => [
                ['UUID', 'Method', 'URI', 'Status', 'Duration', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    $this->colorMethod($entry->content['method'] ?? ''),
                    Str::limit($entry->content['uri'] ?? '', 40),
                    isset($entry->content['response_status']) ? $this->colorStatus((int) $entry->content['response_status']) : 'N/A',
                    $this->unit($entry->content['duration'] ?? null, 'ms'),
                    $this->humanTime($entry->createdAt),
                ],
            ],
            default => [
                ['UUID', 'Type', 'Summary', 'Created'],
                fn ($entry) => [
                    $this->shortUuid($entry->id),
                    $entry->type,
                    $this->summarizeEntry($entry),
                    $this->humanTime($entry->createdAt),
                ],
            ],
        };
    }
}
