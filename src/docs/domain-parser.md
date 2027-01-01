# Domain Parser

Use `Hypervel\DomainParser\DomainParser` to find the registrable part of a hostname, read its suffix, convert international names and validate domain input against the [Public Suffix List](https://publicsuffix.org/) and the [IANA top-level-domain list](https://data.iana.org/TLD/tlds-alpha-by-domain.txt).

## Key rules

- Inject `Hypervel\DomainParser\DomainParser`. One instance serves the whole worker and always reads the current list data.
- Parsing never makes a DNS or HTTP request. It does not prove a hostname exists, and a private suffix in the list is a boundary, not a statement that the domain is trusted.
- Methods that return a part of a domain throw `Pdp\CannotProcessHost` for input that cannot meet the rule. The `is*` and `has*` checks return `false` instead, and `resolve()` returns an unknown result.
- Failing to load list data is not an input error. A call that needs a list lets that failure through, including `resolve()` and the suffix checks that tolerate invalid names.
- All methods apply IDNA 2008 handling to international names.
- Validation rules take the parser as their first argument.
- **Performance.** The lists load on first use and stay in memory. A worker checks the files for changes at most once every `reload_check_seconds`, 300 by default. Zero checks on every lookup.

Install the package with `composer require hypervel/domain-parser`. It needs the `intl` extension and registers its provider automatically. Bundled list data works immediately. Publish `config/domain-parser.php` with `php artisan vendor:publish --tag=domain-parser-config`.

## Choose a call

| Need | Call | Invalid or unsuitable input |
| --- | --- | --- |
| A part as a string | `registrableDomain()`, `secondLevelDomain()`, `subdomain()`, `suffix()` | Throws `CannotProcessHost` |
| A canonical hostname string | `hostname()` | Throws |
| A validated hostname with its parts | `resolveHostname()` | Throws |
| A domain that must have a particular kind of suffix | `cookieDomain()`, `icannDomain()`, `privateDomain()`, `ianaDomain()` | Throws |
| A lenient lookup to inspect yourself | `resolve()` | Returns an unknown result |
| A yes or no answer | `isDomainName()`, `isHostname()`, `isTopLevelDomain()`, `hasKnownSuffix()`, `hasIcannSuffix()`, `hasIanaSuffix()`, `hasPrivateSuffix()` | Returns `false` |
| Checked request input | The rules in `Hypervel\DomainParser\Rules` | Adds a validation error |

The resolving methods return `Pdp\ResolvedDomainName`.

## Read the parts of a domain

```php
use Hypervel\DomainParser\DomainParser;

final readonly class ShowDomainController
{
    public function __construct(private DomainParser $parser)
    {
    }

    /**
     * @return array{registrable_domain: string, suffix: string}
     */
    public function __invoke(string $hostname): array
    {
        $domain = $this->parser->resolveHostname($hostname);

        return [
            'registrable_domain' => $domain->registrableDomain()->toString(),
            'suffix' => $domain->suffix()->toString(),
        ];
    }
}
```

Resolve once and read each part from the result when you need more than one. The string methods below each run their own lookup.

```php
$hostname = 'api.store.example.com.au';

$this->parser->registrableDomain($hostname);    // example.com.au
$this->parser->secondLevelDomain($hostname);    // example
$this->parser->subdomain($hostname);            // api.store
$this->parser->suffix($hostname);               // com.au

$this->parser->subdomain('example.com.au');     // null
```

These four require a registrable domain, so a bare suffix such as `com.au` or an invalid value throws.

## Validate and canonicalize a hostname

```php
$this->parser->hostname('Mail.Münster.DE.'); // mail.xn--mnster-3ya.de
$this->parser->hostname('db.internal');      // db.internal

$domain = $this->parser->resolveHostname('Mail.Münster.DE.');
$domain->registrableDomain()->toString();    // xn--mnster-3ya.de
```

Both lowercase the name, convert it to IDNA ASCII and drop a trailing root dot. They reject wildcards, underscores, IP addresses including numeric forms such as `127.1`, invalid labels and complete URLs. A hostname with an alphabetic unknown suffix is accepted. `hostname()` accepts a single label such as `localhost`. `resolveHostname()` also requires a registrable domain.

## Require a kind of suffix

```php
$this->parser->cookieDomain('team.github.io');  // a registrable domain, suffix github.io
$this->parser->privateDomain('team.github.io'); // a private section suffix, github.io
$this->parser->icannDomain('team.github.io');   // an ICANN section suffix, io
$this->parser->ianaDomain('team.github.io');    // a delegated IANA top-level domain, io
```

The two lists answer different questions. `github.io` is a private suffix in the Public Suffix List, and the IANA top-level domain of the same name is `io`.

With PHP Domain Parser 6.4.1, omit the trailing dot when calling `icannDomain()` or `privateDomain()` with an absolute hostname.

## Inspect input that may not parse

```php
$domain = $this->parser->resolve('db.internal');

$domain->suffix()->isKnown();             // false
$domain->registrableDomain()->toString(); // db.internal
```

`resolve()` does not throw for a name it cannot parse. Invalid input gives an empty result, and an unknown suffix still yields parts. Check `suffix()->isKnown()` before trusting them.

| Check | True for |
| --- | --- |
| `isDomainName()` | DNS name syntax. Accepts single labels, wildcards and underscore labels such as `_sip._tcp.example.com`. |
| `isHostname()` | Hostname syntax. Accepts single labels and alphabetic unknown suffixes. Rejects wildcards, underscores, IP addresses, a numeric final label and names that are too long. |
| `hasKnownSuffix()` | A suffix in the Public Suffix List, private section included. |
| `hasIcannSuffix()`, `hasPrivateSuffix()` | A suffix in that section of the Public Suffix List. |
| `hasIanaSuffix()` | A complete domain whose last label is a delegated IANA top-level domain. Returns `false` for the bare value `io`. |
| `isTopLevelDomain()` | One exact IANA top-level label, such as `io`. |

## Convert international names

```php
$this->parser->toAscii('münchen.example.de');          // xn--mnchen-3ya.example.de
$this->parser->toUnicode('xn--mnchen-3ya.example.de'); // münchen.example.de
```

## Validate request input

Pass the injected parser to each rule.

```php
use Hypervel\DomainParser\DomainParser;
use Hypervel\DomainParser\Rules\Hostname;
use Hypervel\DomainParser\Rules\KnownSuffix;

public function __invoke(Request $request, DomainParser $parser): Response
{
    $request->validate([
        'hostname' => ['required', new Hostname($parser), new KnownSuffix($parser)],
    ]);

    // ...
}
```

| Rule | Requires |
| --- | --- |
| `DomainName` | DNS name syntax, wildcards and underscore labels allowed |
| `Hostname` | Hostname syntax |
| `KnownSuffix` | A Public Suffix List suffix |
| `IcannSuffix` | An ICANN section suffix |
| `PrivateSuffix` | A private section suffix |
| `IanaSuffix` | A delegated IANA top-level domain |
| `TopLevelDomain` | One exact IANA top-level label |

Combine `Hostname` and `KnownSuffix` when a hostname must also be publicly registrable.

## Use the lists directly

For anything PHP Domain Parser offers that the service does not wrap, inject `Pdp\PublicSuffixList` or `Pdp\TopLevelDomainList`, or read them from `$parser->publicSuffixList()` and `$parser->topLevelDomainList()`. These objects keep following refreshed data for the worker's lifetime.

## Keep the list data current

```shell
php artisan domain-parser:update
```

- The scheduler runs this command daily at 04:17. Set a cron expression in `DOMAIN_PARSER_UPDATES_SCHEDULE` to change the time, or set `DOMAIN_PARSER_UPDATES_ENABLED=false` and run the command yourself.
- Files are stored per node in `storage/framework/domain-parser`. Run the scheduler on every node that stores them and leave `Schedule::alwaysOnOneServer()` off.
- Updates are written atomically. A failed or invalid download keeps the last valid data.
- On a read-only or ephemeral filesystem the bundled data still works. An ephemeral node downloads current data again the next time the command runs after a restart.
- `DOMAIN_PARSER_UPDATES_ENABLED` must be a boolean and `DOMAIN_PARSER_RELOAD_CHECK_SECONDS` a non-negative integer. A malformed value stops the worker at boot and names the variable.

## Test code that parses domains

Use the real parser. In an application test, resolve it from the container. It reads local list files only, so nothing reaches the network.

```php
use Hypervel\DomainParser\DomainParser;

public function testAllowsSubdomainsOfExampleCom(): void
{
    $policy = new DomainPolicy($this->app->make(DomainParser::class));

    $this->assertTrue($policy->allows('www.example.com'));
}
```
