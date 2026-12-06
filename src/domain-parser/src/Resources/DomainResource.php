<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Resources;

use Pdp\ResourceUri;
use Pdp\Rules as PublicSuffixRules;
use Pdp\TopLevelDomains;
use UnexpectedValueException;

use function preg_match;
use function str_ends_with;
use function strcmp;

enum DomainResource
{
    private const string NON_COMMENT_RULE_PATTERN
        = '~^(?!\h*//)\h*\S+\h*$~m';

    private const string PUBLIC_SUFFIX_LIST_STRUCTURE_PATTERN
        = '~^// ===BEGIN ICANN DOMAINS===\R'
        . '(?<icann>.*?)'
        . '^// ===END ICANN DOMAINS===\R'
        . '.*?'
        . '^// ===BEGIN PRIVATE DOMAINS===\R'
        . '(?<private>.*?)'
        . '^// ===END PRIVATE DOMAINS===$~ms';

    private const string PUBLIC_SUFFIX_LIST_VERSION_PATTERN
        = '~^// VERSION: (?<version>\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}_UTC)$~m';

    private const string TOP_LEVEL_DOMAIN_LIST_VERSION_PATTERN
        = '~^# Version (?<version>\d{10}), Last Updated .+$~m';

    case PublicSuffixList;
    case TopLevelDomainList;

    /**
     * Get the official resource URL.
     */
    public function sourceUrl(): string
    {
        return match ($this) {
            self::PublicSuffixList => ResourceUri::PUBLIC_SUFFIX_LIST_URI,
            self::TopLevelDomainList => ResourceUri::TOP_LEVEL_DOMAIN_LIST_URI,
        };
    }

    /**
     * Get the resource filename.
     */
    public function filename(): string
    {
        return match ($this) {
            self::PublicSuffixList => 'public_suffix_list.dat',
            self::TopLevelDomainList => 'tlds-alpha-by-domain.txt',
        };
    }

    /**
     * Get the human-readable resource name.
     */
    public function displayName(): string
    {
        return match ($this) {
            self::PublicSuffixList => 'Public Suffix List',
            self::TopLevelDomainList => 'IANA top-level-domain list',
        };
    }

    /**
     * Parse and validate resource contents.
     */
    public function parse(string $contents): PublicSuffixRules|TopLevelDomains
    {
        return match ($this) {
            self::PublicSuffixList => $this->parsePublicSuffixList($contents),
            self::TopLevelDomainList => $this->parseTopLevelDomainList($contents),
        };
    }

    /**
     * Parse and validate the official Public Suffix List.
     */
    private function parsePublicSuffixList(string $contents): PublicSuffixRules
    {
        if (
            preg_match(
                self::PUBLIC_SUFFIX_LIST_STRUCTURE_PATTERN,
                $contents,
                $matches,
            ) !== 1
        ) {
            throw new UnexpectedValueException(
                'The Public Suffix List does not contain complete ICANN and PRIVATE sections.',
            );
        }

        foreach (['icann' => 'ICANN', 'private' => 'PRIVATE'] as $key => $section) {
            if (preg_match(self::NON_COMMENT_RULE_PATTERN, $matches[$key]) !== 1) {
                throw new UnexpectedValueException(
                    "The Public Suffix List contains an empty {$section} section.",
                );
            }
        }

        return PublicSuffixRules::fromString($contents);
    }

    /**
     * Parse and validate the official IANA top-level-domain list.
     */
    private function parseTopLevelDomainList(string $contents): TopLevelDomains
    {
        if (! str_ends_with($contents, "\n")) {
            throw new UnexpectedValueException(
                'The IANA top-level-domain list does not end with a newline.',
            );
        }

        $domains = TopLevelDomains::fromString($contents);

        if ($domains->isEmpty()) {
            throw new UnexpectedValueException(
                'The IANA top-level-domain list does not contain any records.',
            );
        }

        return $domains;
    }

    /**
     * Extract the sortable resource version.
     */
    public function version(string $contents): string
    {
        $pattern = match ($this) {
            self::PublicSuffixList => self::PUBLIC_SUFFIX_LIST_VERSION_PATTERN,
            self::TopLevelDomainList => self::TOP_LEVEL_DOMAIN_LIST_VERSION_PATTERN,
        };

        if (preg_match($pattern, $contents, $matches) !== 1) {
            throw new UnexpectedValueException(
                'The ' . $this->displayName()
                . ' does not contain a valid version header.',
            );
        }

        return $matches['version'];
    }

    /**
     * Determine whether one version is newer than another.
     */
    public function isNewer(string $candidate, string $reference): bool
    {
        return strcmp($candidate, $reference) > 0;
    }
}
