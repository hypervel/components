# Domain Parser

- [Introduction](#introduction)
- [Installation](#installation)
- [Configuration](#configuration)
- [Parsing Domains](#parsing-domains)
    - [Resolving Domains](#resolving-domains)
    - [Strict Resolution](#strict-resolution)
    - [Resolving Hostnames](#resolving-hostnames)
    - [Retrieving Domain Parts](#retrieving-domain-parts)
- [International Domain Names](#international-domain-names)
- [Checking Domains and Suffixes](#checking-domains-and-suffixes)
- [Accessing the Domain Lists](#accessing-the-domain-lists)
- [Validation](#validation)
- [Updating Domain Data](#updating-domain-data)
- [Testing](#testing)

<a name="introduction"></a>
## Introduction

The Hypervel domain parser package provides a simple API for working with
domain names, the [Public Suffix List](https://publicsuffix.org/), and the
[IANA top-level-domain list](https://data.iana.org/TLD/tlds-alpha-by-domain.txt).
You may use it to find the registrable part of a hostname, inspect its suffix,
convert international domain names, or validate domain input.

The Public Suffix List describes registration and cookie boundaries. Parsing a
hostname does not perform a DNS lookup or prove that the hostname exists.
Likewise, a private suffix in the list is a boundary maintained by the list,
not a statement that a domain is safe or trusted.

<a name="installation"></a>
## Installation

You may install the package via Composer:

```shell
composer require hypervel/domain-parser
```

The package requires PHP 8.4 or later, Hypervel 0.4, and the PHP `intl`
extension. Its service provider is discovered automatically.

<a name="configuration"></a>
## Configuration

The package works without publishing its configuration. If you would like to
change how often workers check for refreshed files or when the daily update
runs, you may publish the configuration file:

```shell
php artisan vendor:publish --tag=domain-parser-config
```

The `reload_check_seconds` option controls how often a worker checks local
domain-data files for changes. The default is 300 seconds. Set
`DOMAIN_PARSER_RELOAD_CHECK_SECONDS` to change this interval.

<a name="parsing-domains"></a>
## Parsing Domains

You may type-hint `Hypervel\DomainParser\DomainParser` on a
controller method or class constructor. The service is resolved automatically
by Hypervel's service container:

```php
<?php

namespace App\Http\Controllers;

use Hypervel\DomainParser\DomainParser;

class DomainController extends Controller
{
    /**
     * Show details about a domain.
     */
    public function show(DomainParser $parser, string $hostname): array
    {
        return [
            'registrable_domain' => $parser->registrableDomain($hostname),
            'suffix' => $parser->suffix($hostname),
        ];
    }
}
```

You may also use the facade:

```php
use Hypervel\DomainParser\Facades\DomainParser;

$domain = DomainParser::registrableDomain('www.example.com');
```

<a name="resolving-domains"></a>
### Resolving Domains

The `resolve` method performs lenient Public Suffix List resolution and returns
a `Pdp\ResolvedDomainName` instance:

```php
$domain = $parser->resolve('www.shop.example.co.uk');

$domain->registrableDomain()->toString(); // example.co.uk
$domain->suffix()->toString();            // co.uk
$domain->suffix()->isKnown();             // true
```

Invalid input and hostnames with unknown suffixes do not cause `resolve` to
throw. You may inspect the returned value and suffix to decide how to handle
them.

<a name="strict-resolution"></a>
### Strict Resolution

The strict methods require a particular kind of resolvable domain:

```php
$parser->cookieDomain('www.example.com');
$parser->icannDomain('www.example.com');
$parser->privateDomain('shop.blogspot.com');
$parser->ianaDomain('www.example.com');
```

The `cookieDomain` method requires a registrable domain. The `icannDomain` and
`privateDomain` methods require the matching Public Suffix List section, while
`ianaDomain` requires a currently delegated IANA top-level domain. With PHP
Domain Parser 6.4.1, omit the trailing dot when calling `icannDomain` or
`privateDomain` with an absolute hostname.

These methods return `Pdp\ResolvedDomainName` instances and throw a
`Pdp\CannotProcessHost` exception when the input cannot meet the requested
rule.

<a name="resolving-hostnames"></a>
### Resolving Hostnames

The `resolveHostname` method validates a hostname and resolves it against the
Public Suffix List:

```php
$domain = $parser->resolveHostname('WWW.bücher.de.');

$domain->toString();                      // www.xn--bcher-kva.de
$domain->registrableDomain()->toString(); // xn--bcher-kva.de
```

The hostname is converted to lowercase IDNA ASCII and any trailing root dot is
removed. Wildcards, underscores, IP addresses, invalid labels, and complete
URLs are rejected. This includes non-standard numeric forms, such as `127.1`,
that browsers or system resolvers would treat as an IP address. Hostnames with
alphabetic unknown suffixes are accepted. Single-label hostnames are valid, but
`resolveHostname` requires a registrable domain.

If you only need the canonical hostname string, you may use the `hostname`
method:

```php
$parser->hostname('WWW.bücher.de.');
// www.xn--bcher-kva.de
```

Both methods throw a `Pdp\CannotProcessHost` exception for invalid input.

<a name="retrieving-domain-parts"></a>
### Retrieving Domain Parts

For common string values, the package provides direct helpers:

```php
$hostname = 'www.shop.example.co.uk';

$parser->registrableDomain($hostname); // example.co.uk
$parser->secondLevelDomain($hostname); // example
$parser->subdomain($hostname);         // www.shop
$parser->suffix($hostname);            // co.uk
```

The `subdomain` method returns `null` when the hostname has no subdomain:

```php
$parser->subdomain('example.com'); // null
```

These helpers use strict cookie-domain resolution, so invalid or
non-registrable values throw a `Pdp\CannotProcessHost` exception.

<a name="international-domain-names"></a>
## International Domain Names

The `toAscii` and `toUnicode` methods convert international domain names using
IDNA 2008:

```php
$parser->toAscii('www.bücher.de');
// www.xn--bcher-kva.de

$parser->toUnicode('www.xn--bcher-kva.de');
// www.bücher.de
```

All parsing methods apply the same IDNA handling automatically.

<a name="checking-domains-and-suffixes"></a>
## Checking Domains and Suffixes

The parser includes boolean methods for common checks:

```php
$parser->isDomainName('example.com');
$parser->isHostname('example.com');
$parser->hasKnownSuffix('example.com');
$parser->hasIcannSuffix('example.com');
$parser->hasIanaSuffix('example.com');
$parser->hasPrivateSuffix('shop.blogspot.com');
$parser->isTopLevelDomain('com');
```

The `isDomainName` method checks the broader syntax used for DNS names. It
accepts single-label names, wildcards, and underscore labels, which are useful
for records such as `_sip._tcp.example.com`.

The `isHostname` method checks the stricter syntax used for hostnames. It
accepts single-label names such as `localhost` and names with alphabetic
unknown suffixes, but rejects wildcards, underscores, IP addresses, invalid
labels, numeric final labels, and values that are too long. Numeric labels
elsewhere in the hostname are valid. Neither method performs a DNS lookup.

The `hasKnownSuffix` method asks the Public Suffix List for the registration or
cookie boundary. This includes private suffixes. The `hasIanaSuffix` method
instead asks whether the last label is a currently delegated IANA top-level
domain.

For example, `blog.blogspot.com` has the private Public Suffix List suffix
`blogspot.com`, while its IANA top-level domain is `com`:

```php
$parser->suffix('blog.blogspot.com');           // blogspot.com
$parser->hasPrivateSuffix('blog.blogspot.com'); // true
$parser->hasIanaSuffix('blog.blogspot.com');    // true
```

The `hasIanaSuffix` method expects a complete domain, so it returns `false` for
the bare value `com`. Use `isTopLevelDomain('com')` when the value itself is
expected to be one top-level label.

<a name="accessing-the-domain-lists"></a>
## Accessing the Domain Lists

If you need functionality offered directly by PHP Domain Parser, you may
access the live list objects:

```php
use Pdp\PublicSuffixList;
use Pdp\TopLevelDomainList;

$publicSuffixList = $parser->publicSuffixList();
$topLevelDomainList = $parser->topLevelDomainList();
```

You may also inject either interface through the service container:

```php
public function __construct(
    protected PublicSuffixList $publicSuffixList,
    protected TopLevelDomainList $topLevelDomainList,
) {
}
```

These objects continue using refreshed domain data for the lifetime of the
worker.

<a name="validation"></a>
## Validation

The package provides object validation rules for each common check:

```php
use Hypervel\DomainParser\Rules\Hostname;
use Hypervel\DomainParser\Rules\KnownSuffix;

$request->validate([
    'hostname' => [
        'required',
        new Hostname,
        new KnownSuffix,
    ],
]);
```

The available rules are:

- `DomainName` checks domain syntax.
- `Hostname` checks hostname syntax.
- `KnownSuffix` requires a known Public Suffix List suffix.
- `IcannSuffix` requires an ICANN Public Suffix List suffix.
- `IanaSuffix` requires a delegated IANA top-level domain.
- `PrivateSuffix` requires a private Public Suffix List suffix.
- `TopLevelDomain` requires one exact IANA top-level-domain label.

Use `DomainName` for DNS names that may contain wildcards or underscore labels.
Combining `Hostname` and `KnownSuffix` is useful when a hostname must also be
publicly registrable.

<a name="updating-domain-data"></a>
## Updating Domain Data

The package includes known-good Public Suffix List and IANA data, so domain
parsing works immediately after installation. To download the current official
files manually, run:

```shell
php artisan domain-parser:update
```

The scheduler runs this command daily at 04:17. Change `updates.schedule`
in `config/domain-parser.php` to choose another time, or set `updates.enabled`
to `false` to manage updates yourself. Run the scheduler on each node that
stores these files and leave `Schedule::alwaysOnOneServer()` off.

Downloaded files are stored in `storage/framework/domain-parser`. Each
application node updates its own local files. Updates are written atomically,
and an invalid or failed download does not replace the last valid data.

Your deployment must allow the application to write to
`storage/framework/domain-parser` if you want refreshed data to be stored. On a
read-only or ephemeral filesystem, the bundled data still works immediately.
Ephemeral nodes download current data again after they restart when the
scheduled command next runs.

<a name="testing"></a>
## Testing

Classes that parse domains should receive the parser through constructor or
method injection. For example, a test for a policy that allows hosts under
`example.com` can supply the parser's result directly:

```php
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Hypervel\DomainParser\DomainParser;

class DomainPolicyTest extends TestCase
{
    use VerifiesDoubles;

    public function testAllowsSubdomainsOfExampleCom(): void
    {
        $parser = Double::for(DomainParser::class)->strict();
        $parser->expects('registrableDomain')
            ->with('www.example.com')
            ->returns('example.com');

        $this->assertTrue((new DomainPolicy($parser))->allows('www.example.com'));
    }
}
```

The package does not replace DNS or HTTP calls because parsing domain data does
not make either kind of request.
