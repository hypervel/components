<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Telescope;

/**
 * Tags that identify the framework source of outgoing HTTP requests.
 *
 * Keeping these in contracts lets integrations tag requests without installing Telescope.
 */
enum TelescopeTag: string
{
    case Ai = 'ai';
    case Algolia = 'algolia';
    case ApiClient = 'api-client';
    case Broadcasting = 'broadcasting';
    case Image = 'image';
    case InertiaSsr = 'inertia-ssr';
    case Mcp = 'mcp';
    case Meilisearch = 'meilisearch';
    case Passport = 'passport';
    case ReverbWebhook = 'reverb-webhook';
    case Saloon = 'saloon';
    case SchedulePing = 'schedule-ping';
    case Scout = 'scout';
    case SlackNotification = 'slack-notification';
    case Socialite = 'socialite';
    case Turbopuffer = 'turbopuffer';
    case Typesense = 'typesense';

    /**
     * Human-readable description of what the tag denotes.
     *
     * Used by discovery tooling (e.g. a Telescope MCP server) to surface
     * the set of framework-emitted tags with context.
     */
    public function description(): string
    {
        return match ($this) {
            self::Ai => 'AI provider requests and remote file downloads.',
            self::Algolia => 'Scout Algolia driver.',
            self::ApiClient => 'Requests sent through the API Client.',
            self::Broadcasting => 'Pusher and Reverb broadcast API requests.',
            self::Image => 'Remote image downloads.',
            self::InertiaSsr => 'Requests to the Inertia server-side renderer.',
            self::Mcp => 'MCP client requests and OAuth exchanges.',
            self::Meilisearch => 'Scout Meilisearch driver.',
            self::Passport => 'Remote OAuth documents fetched by Passport.',
            self::ReverbWebhook => 'Outgoing Reverb webhooks.',
            self::Saloon => 'Hypervel Saloon — API integration package.',
            self::SchedulePing => 'Scheduled task pings.',
            self::Scout => 'Hypervel Scout — full-text search package.',
            self::SlackNotification => 'Slack notifications sent through the API or a webhook.',
            self::Socialite => 'Socialite provider requests.',
            self::Turbopuffer => 'Scout Turbopuffer driver.',
            self::Typesense => 'Scout Typesense driver.',
        };
    }
}
