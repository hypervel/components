<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Console;

use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use Hypervel\Telescope\EntryType;
use Hypervel\Tests\Telescope\FeatureTestCase;

use function range;

class ListCommandTest extends FeatureTestCase
{
    use CreatesTelescopeEntries;

    public function testListFiltersByType(): void
    {
        $this->createRequest();
        $this->createException(['message' => 'fail']);

        $output = $this->artisan('telescope:list', ['type' => 'request'])->assertSuccessful()->output();

        $this->assertStringContainsString('/test', $output);
        $this->assertStringNotContainsString('fail', $output);
        $this->assertStringContainsString('Showing 1 entry', $output);
    }

    public function testListValidatesTypeArgument(): void
    {
        $result = $this->artisan('telescope:list', ['type' => 'foobar'])->assertExitCode(1);
        $this->assertStringContainsString('Invalid entry type: foobar', $result->output());
    }

    public function testListFiltersByBatch(): void
    {
        $batchId = (string) Str::uuid();

        $this->createRequest(['uri' => '/a'], ['batch_id' => $batchId]);
        $this->createRequest(['uri' => '/b']);

        $output = $this->artisan('telescope:list', ['--batch' => $batchId])->assertSuccessful()->output();

        $this->assertStringContainsString('/a', $output);
        $this->assertStringNotContainsString('/b', $output);
    }

    public function testAFilterValueOfZeroIsAppliedInsteadOfDropped(): void
    {
        $this->createException(['message' => 'zero family'], ['family_hash' => '0']);
        $this->createException(['message' => 'other family'], ['family_hash' => 'abc']);

        $output = $this->artisan('telescope:list', ['--family' => '0'])->assertSuccessful()->output();

        $this->assertStringContainsString('zero family', $output);
        $this->assertStringNotContainsString('other family', $output);
    }

    public function testListFiltersByTag(): void
    {
        $tagged = $this->createRequest(['uri' => '/tagged']);
        $this->createRequest(['uri' => '/untagged']);

        DB::table('telescope_entries_tags')->insert(['entry_uuid' => $tagged->uuid, 'tag' => 'Auth:42']);

        $output = $this->artisan('telescope:list', ['type' => 'request', '--tag' => 'Auth:42'])->assertSuccessful()->output();

        $this->assertStringContainsString('/tagged', $output);
        $this->assertStringNotContainsString('/untagged', $output);
    }

    public function testListPagesBackwardsWithTheBeforeCursor(): void
    {
        $this->createRequest(['uri' => '/older'], ['sequence' => 1]);
        $this->createRequest(['uri' => '/newer'], ['sequence' => 2]);

        $output = $this->artisan('telescope:list', ['type' => 'request', '--before' => 2])->assertSuccessful()->output();

        $this->assertStringContainsString('/older', $output);
        $this->assertStringNotContainsString('/newer', $output);
    }

    public function testListPrintsACursorWhenThePageIsFull(): void
    {
        foreach (range(1, 3) as $sequence) {
            $this->createRequest([], ['sequence' => $sequence]);
        }

        $result = $this->artisan('telescope:list', ['type' => 'request', '--limit' => 2])->assertSuccessful();

        $this->assertStringContainsString('Showing 2 entries - Use --before=2 for next page', $result->output());

        $result = $this->artisan('telescope:list', ['type' => 'request', '--limit' => 20])->assertSuccessful();

        $this->assertStringContainsString('No more entries', $result->output());
    }

    public function testListRejectsANonPositiveLimit(): void
    {
        $this->createRequest();

        foreach (['abc', '0', '-1'] as $limit) {
            $result = $this->artisan('telescope:list', ['type' => 'request', '--limit' => $limit])->assertExitCode(1);
            $this->assertStringContainsString('The --limit option must be an integer of at least 1.', $result->output());
        }
    }

    public function testListRejectsANonPositiveBeforeCursor(): void
    {
        $this->createRequest();

        foreach (['abc', '0', '-1'] as $before) {
            $result = $this->artisan('telescope:list', ['type' => 'request', '--before' => $before])->assertExitCode(1);
            $this->assertStringContainsString('The --before option must be an integer of at least 1.', $result->output());
        }
    }

    public function testListRejectsABatchThatIsNotAUuid(): void
    {
        $this->createRequest();

        $result = $this->artisan('telescope:list', ['--batch' => 'latest'])->assertExitCode(1);

        $this->assertStringContainsString('The --batch option must be a UUID.', $result->output());
    }

    public function testListShowsWarningWhenEmpty(): void
    {
        $result = $this->artisan('telescope:list', ['type' => 'request'])->assertSuccessful();
        $this->assertStringContainsString('No entries found.', $result->output());
    }

    public function testListSummarizesMixedEntryTypesWhenNoTypeIsGiven(): void
    {
        $this->createRequest();
        $this->createEntry(EntryType::CACHE, ['type' => 'hit', 'key' => 'user:1']);

        $output = $this->artisan('telescope:list')->assertSuccessful()->output();

        $this->assertStringContainsString('Showing 2 entries', $output);
        $this->assertStringContainsString('GET /test -> 200', $output);
        $this->assertStringContainsString('hit user:1', $output);
    }

    public function testListPreservesConsoleMarkupInRecordedValues(): void
    {
        $this->createQuery(['sql' => "select * from posts where body ~ '\\<draft\\>'"]);
        $this->createEntry(EntryType::LOG, ['level' => 'info', 'message' => '<info>Synced</info> orders']);

        $result = $this->artisan('telescope:list', ['type' => 'query'])->assertSuccessful();
        $this->assertStringContainsString("select * from posts where body ~ '\\<draft\\>'", $result->output());

        $result = $this->artisan('telescope:list')->assertSuccessful();
        $this->assertStringContainsString('[info] <info>Synced</info> orders', $result->output());
    }

    public function testListOutputsJson(): void
    {
        $entry = $this->createRequest(['payload' => ['note' => '<info>Saved</info> a\>b']]);

        $json = $this->artisan('telescope:list', ['type' => 'request', '--json' => true])->assertSuccessful()->json();

        $this->assertSame($entry->uuid, $json[0]['id']);
        $this->assertSame('/test', $json[0]['content']['uri']);
        $this->assertSame(['note' => '<info>Saved</info> a\>b'], $json[0]['content']['payload']);
    }

    public function testListOutputsAnEmptyJsonArrayWhenEmpty(): void
    {
        $result = $this->artisan('telescope:list', ['type' => 'request', '--json' => true])->assertSuccessful();

        $this->assertSame([], $result->json());
    }
}
