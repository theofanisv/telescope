<?php

namespace Laravel\Telescope\Tests\Http;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Testing\TestResponse;
use Laravel\Telescope\Database\Factories\EntryModelFactory;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\Http\Middleware\Authorize;
use Laravel\Telescope\Storage\EntryModel;
use Laravel\Telescope\Tests\FeatureTestCase;
use Orchestra\Testbench\Http\Middleware\VerifyCsrfToken;
use PHPUnit\Framework\Assert as PHPUnit;
use PHPUnit\Framework\Attributes\DataProvider;

class RouteTest extends FeatureTestCase
{
    /** {@inheritdoc} */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([Authorize::class, VerifyCsrfToken::class, ValidateCsrfToken::class, PreventRequestForgery::class]);

        $this->registerAssertJsonExactFragmentMacro();
    }

    public static function telescopeIndexRoutesProvider()
    {
        return [
            'Mail' => ['/telescope/telescope-api/mail', EntryType::MAIL],
            'Exceptions' => ['/telescope/telescope-api/exceptions', EntryType::EXCEPTION],
            'Dumps' => ['/telescope/telescope-api/dumps', EntryType::DUMP],
            'Logs' => ['/telescope/telescope-api/logs', EntryType::LOG],
            'Notifications' => ['/telescope/telescope-api/notifications', EntryType::NOTIFICATION],
            'Jobs' => ['/telescope/telescope-api/jobs', EntryType::JOB],
            'Events' => ['/telescope/telescope-api/events', EntryType::EVENT],
            'Cache' => ['/telescope/telescope-api/cache', EntryType::CACHE],
            'Queries' => ['/telescope/telescope-api/queries', EntryType::QUERY],
            'Models' => ['/telescope/telescope-api/models', EntryType::MODEL],
            'Request' => ['/telescope/telescope-api/requests', EntryType::REQUEST],
            'Commands' => ['/telescope/telescope-api/commands', EntryType::COMMAND],
            'Schedule' => ['/telescope/telescope-api/schedule', EntryType::SCHEDULED_TASK],
            'Redis' => ['/telescope/telescope-api/redis', EntryType::REDIS],
            'Client Requests' => ['/telescope/telescope-api/client-requests', EntryType::CLIENT_REQUEST],
        ];
    }

    /**
     * @dataProvider telescopeIndexRoutesProvider
     */
    #[DataProvider('telescopeIndexRoutesProvider')]
    public function test_route($endpoint, $entryType)
    {
        $this->post($endpoint)
            ->assertSuccessful()
            ->assertJsonStructure(['entries' => []]);
    }

    /**
     * @dataProvider telescopeIndexRoutesProvider
     */
    #[DataProvider('telescopeIndexRoutesProvider')]
    public function test_simple_list_of_entries($endpoint, $entryType)
    {
        $entry = EntryModelFactory::new()->create(['type' => $entryType]);

        $this->post($endpoint)
            ->assertSuccessful()
            ->assertJsonExactFragment($entry->uuid, 'entries.0.id')
            ->assertJsonExactFragment($entryType, 'entries.0.type')
            ->assertJsonExactFragment($entry->sequence, 'entries.0.sequence')
            ->assertJsonExactFragment($entry->batch_id, 'entries.0.batch_id');
    }

    public function test_list_of_entries_recorded_at_a_time()
    {
        $then = EntryModelFactory::new()->create(['type' => EntryType::REQUEST, 'created_at' => '2026-03-01 13:32:10']);
        EntryModelFactory::new()->create(['type' => EntryType::REQUEST, 'created_at' => '2026-03-01 13:33:00']);

        $this->post('/telescope/telescope-api/requests?time='.urlencode('2026-03-01 13:32'))
            ->assertSuccessful()
            ->assertJsonCount(1, 'entries')
            ->assertJsonExactFragment($then->uuid, 'entries.0.id');
    }

    public function test_list_of_entries_stored_after_another()
    {
        [$first, $second, $third] = EntryModelFactory::new()->count(3)->create(['type' => EntryType::REQUEST])->sortBy('sequence')->values();

        $this->post('/telescope/telescope-api/requests?after='.$second->sequence)
            ->assertSuccessful()
            ->assertJsonCount(1, 'entries')
            ->assertJsonExactFragment($third->uuid, 'entries.0.id');
    }

    public function test_an_entry_to_ask_after_that_is_beyond_the_newest_one_is_ignored()
    {
        $newest = EntryModelFactory::new()->count(2)->create(['type' => EntryType::REQUEST])->sortBy('sequence')->last();

        // An entry beyond the newest one is of tables that were made again since: all they hold is new...
        $this->post('/telescope/telescope-api/requests?take=1&after='.($newest->sequence + 1))
            ->assertSuccessful()
            ->assertJsonCount(1, 'entries')
            ->assertJsonExactFragment($newest->uuid, 'entries.0.id');

        // ...while the newest one itself has nothing after it. The request above was recorded too.
        $this->post('/telescope/telescope-api/requests?take=1&after='.EntryModel::query()->max('sequence'))
            ->assertSuccessful()
            ->assertJsonCount(0, 'entries');
    }

    public function test_an_unreadable_time_is_a_validation_error()
    {
        $this->postJson('/telescope/telescope-api/requests?time=yesterday')
            ->assertStatus(422)
            ->assertJsonValidationErrors('time')
            ->assertJsonPath('message', fn ($message) => str_starts_with($message, 'The time must be'));
    }

    private function registerAssertJsonExactFragmentMacro()
    {
        $assertion = function ($expected, $key) {
            $jsonResponse = $this->json();

            PHPUnit::assertEquals(
                $expected,
                $actualValue = data_get($jsonResponse, $key),
                "Failed asserting that [$actualValue] matches expected [$expected].".PHP_EOL.PHP_EOL.
                json_encode($jsonResponse)
            );

            return $this;
        };

        TestResponse::macro('assertJsonExactFragment', $assertion);
    }

    public function test_mail_preview_is_sandboxed()
    {
        $entry = EntryModelFactory::new()->create([
            'type' => EntryType::MAIL,
            'content' => ['html' => '<script>alert(document.domain)</script>'],
        ]);

        $this->get("/telescope/telescope-api/mail/{$entry->uuid}/preview")
            ->assertSuccessful()
            ->assertHeader('Content-Security-Policy', 'sandbox allow-popups allow-popups-to-escape-sandbox')
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('<script>alert(document.domain)</script>', false);
    }

    public function test_named_route()
    {
        $this->assertEquals(
            url(config('telescope.path')),
            route('telescope')
        );
    }
}
