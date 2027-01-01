<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use DateTimeZone;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Configured;

use function array_any;
use function strcasecmp;
use function timezone_identifiers_list;

#[DiagnosticMetadata(group: 'environment', name: 'App timezone is valid')]
final class ApplicationTimezoneIsValid extends Diagnostic
{
    public function __construct(
        private readonly Configured $configured,
    ) {
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'missing' => Message::make(
                summary: 'The application does not have a timezone configured.',
                remediation: 'Set app.timezone to a valid PHP timezone.',
            )->link(Link::to('PHP timezone list', 'https://www.php.net/manual/en/timezones.php')),
            'valid' => 'The application has a valid timezone.',
            'backward-compatible' => Message::make(
                summary: 'The application timezone [{timezone}] only exists for backward compatibility.',
                remediation: 'Use the canonical region-based identifier instead (for example, America/New_York rather than US/Eastern, or UTC rather than GMT).',
            )->link(Link::to('PHP backward compatible timezones', 'https://www.php.net/manual/en/timezones.others.php')),
            'invalid' => Message::make(
                summary: 'The application timezone [{timezone}] is not a valid PHP timezone.',
                remediation: 'Set app.timezone to a valid PHP timezone.',
            )->link(Link::to('PHP timezone list', 'https://www.php.net/manual/en/timezones.php')),
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $timezone = $this->configured->string('app.timezone');

        if ($timezone === null) {
            return $this->fail('missing');
        }

        if ($this->isValidTimezone($timezone)) {
            return $this->pass('valid');
        }

        if ($this->isBackwardCompatibleTimezone($timezone)) {
            return $this->warn('backward-compatible', ['timezone' => $timezone]);
        }

        return $this->fail('invalid', ['timezone' => $timezone]);
    }

    /**
     * Determine whether the timezone is recognized by PHP, which ignores letter case.
     */
    private function isValidTimezone(string $timezone): bool
    {
        return array_any(timezone_identifiers_list(), static fn (string $identifier): bool => strcasecmp($identifier, $timezone) === 0);
    }

    /**
     * Determine whether the timezone is one PHP keeps only for backward compatibility.
     *
     * These identifiers work only where the system's timezone data includes them.
     * PHP recommends against them and may drop them from the IANA database.
     */
    private function isBackwardCompatibleTimezone(string $timezone): bool
    {
        return array_any(timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), static fn (string $identifier): bool => strcasecmp($identifier, $timezone) === 0);
    }
}
