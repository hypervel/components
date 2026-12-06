<?php

declare(strict_types=1);

namespace Hypervel\Tests\Contracts\Telescope;

use Hypervel\Contracts\Telescope\TelescopeTag;
use Hypervel\Tests\TestCase;

use function array_column;

class TelescopeTagTest extends TestCase
{
    public function testCasesMapToExpectedWireValues(): void
    {
        $this->assertSame([
            'Ai' => 'ai',
            'Algolia' => 'algolia',
            'ApiClient' => 'api-client',
            'Broadcasting' => 'broadcasting',
            'Image' => 'image',
            'InertiaSsr' => 'inertia-ssr',
            'Mcp' => 'mcp',
            'Meilisearch' => 'meilisearch',
            'Passport' => 'passport',
            'ReverbWebhook' => 'reverb-webhook',
            'Saloon' => 'saloon',
            'SchedulePing' => 'schedule-ping',
            'Scout' => 'scout',
            'SlackNotification' => 'slack-notification',
            'Socialite' => 'socialite',
            'Turbopuffer' => 'turbopuffer',
            'Typesense' => 'typesense',
        ], array_column(TelescopeTag::cases(), 'value', 'name'));
    }

    public function testAllCasesHaveNonEmptyDescriptions(): void
    {
        foreach (TelescopeTag::cases() as $case) {
            $description = $case->description();

            $this->assertNotSame('', $description, "Case {$case->name} has an empty description.");
        }
    }
}
