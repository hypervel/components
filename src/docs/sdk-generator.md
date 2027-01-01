# SDK Generator

- [Introduction](#introduction)
- [Generating An SDK](#generating-an-sdk)
    - [Reviewing The Generated SDK](#reviewing-the-generated-sdk)
    - [Generating An SDK With A Coding Agent](#generating-an-sdk-with-a-coding-agent)
- [OpenAPI Sources](#openapi-sources)
    - [Multiple Sources](#multiple-sources)
    - [Correcting A Description](#correcting-a-description)
- [Regenerating An SDK](#regenerating-an-sdk)
- [Configuring An SDK](#configuring-an-sdk)
    - [Configuring API URLs](#configuring-api-urls)
    - [Selecting Operations](#selecting-operations)
    - [Grouping Resources](#grouping-resources)
    - [Customizing Names](#customizing-names)
    - [Configuring Parameters](#configuring-parameters)
    - [Operation Variants](#operation-variants)
    - [Customizing Generated Classes](#customizing-generated-classes)
- [Using An SDK](#using-an-sdk)
- [Data Objects](#data-objects)
- [Request Bodies](#request-bodies)
- [Form Inputs](#form-inputs)
- [Customizing Types](#customizing-types)
    - [Native Types And Rule Scope](#native-types-and-rule-scope)
    - [Enums And Discriminators](#enums-and-discriminators)
    - [Dates](#dates)
    - [External Types](#external-types)
- [Authentication](#authentication)
    - [Overriding Requirements](#overriding-requirements)
    - [OAuth Flows](#oauth-flows)
- [Responses](#responses)
    - [Provider Failures](#provider-failures)
    - [Streaming Responses](#streaming-responses)
- [Pagination](#pagination)
- [Testing](#testing)

<a name="introduction"></a>
## Introduction

The SDK generator creates Hypervel Saloon SDKs from OpenAPI descriptions and a
PHP definition. Generated SDKs use the framework's requests, authentication,
responses and pagination. For handwritten integrations, you may use Saloon
directly or the lighter API client package.

The generator requires PHP 8.5. It runs without an application container, so
you may use it in applications, packages and package monorepos.

The generator reads Swagger 2.0 and OpenAPI 3.0 and 3.1 descriptions in JSON or
YAML. It also accepts OpenAPI 3.2 descriptions using the supported 3.1 features
and the `QUERY` method. Other 3.2 additions, such as `in: querystring` parameters and
device authorization flows, are not supported. Callbacks and webhooks describe
inbound calls and do not generate client requests.

Generation reports unsupported features in selected operations and the schemas
they use. It does not validate an entire description against an OpenAPI
meta-schema or turn schema validation rules into a runtime validator.

<a name="generating-an-sdk"></a>
## Generating An SDK

Install the generator as a development dependency:

```shell
composer require --dev hypervel/sdk-generator
```

Keep each SDK's definition, Composer metadata and OpenAPI files together:

```text
cloud/
    composer.json
    sdk.php
    resources/openapi/openapi.yaml
    src/
    generated/
```

The `sdk.php` file returns a definition. Relative paths resolve from this file,
not your current working directory. Only run definitions you trust: this file
executes PHP code.

```php
<?php

use Hypervel\SdkGenerator\SdkDefinition;

return SdkDefinition::make(
    source: 'resources/openapi/openapi.yaml',
    namespace: 'App\\Cloud',
);
```

Map that namespace to handwritten classes first, followed by generated classes
in the component's `composer.json`:

```json
{
    "autoload": {
        "psr-4": {
            "App\\Cloud\\": ["src/", "generated/"]
        }
    },
    "require": {
        "php": "^8.5",
        "hypervel/data": "^0.4",
        "hypervel/saloon": "^0.4",
        "hypervel/support": "^0.4"
    }
}
```

The generator reports additional direct dependencies required by your selected
features, such as PSR streams or cookie parameters. It checks the component's
metadata, not an enclosing monopackage, and never rewrites Composer files.

Keep a `SOURCE.md` beside the source description with its official URL, retrieval
date and upstream revision, tag or ETag when available. Update it whenever you
replace the snapshot, and link to it from the SDK's guide. The retrieval date
records when you obtained the files, not when the provider last changed them.

Run the standalone command from any directory:

```shell
vendor/bin/hypervel-sdk generate path/to/cloud/sdk.php
```

You may pass several definitions or directories containing `sdk.php`. With no
arguments, the command uses `sdk.php` in the current directory. No Artisan
application is needed.

<a name="reviewing-the-generated-sdk"></a>
### Reviewing The Generated SDK

Review every generated file before publishing the SDK. Check names, resource
grouping, types, request and response shapes, and documentation. Where the API
description is unclear, consult the provider's documentation and maintained
official SDKs, including their tests.

Refine the SDK through its definition, then regenerate and test the affected
behavior. Use source corrections for errors in the description, configuration
for naming and API behavior, and class customizers for PHP-specific changes.
See [Regenerating An SDK](#regenerating-an-sdk) for generated-file ownership.
Successful generation and static analysis do not replace this review.

Keep non-obvious correction reasons in patch descriptions or brief `sdk.php`
comments. Use a Notes section in `SOURCE.md` for supporting evidence, links and
update caveats. Keep these notes current rather than retaining audit history.

<a name="generating-an-sdk-with-a-coding-agent"></a>
### Generating An SDK With A Coding Agent

When asking a coding agent to build or update a provider SDK, give it one SDK to complete and the following steps.

1. **Prepare the package and pin the source.** For an existing SDK, read its definition, guide, tests and source notes first. For a new SDK, set up the package layout and Composer autoloading described above. Obtain the official OpenAPI description, its referenced files and required license notices. Record the source URL, retrieval date and available revision in `SOURCE.md`, and set `OpenApiSource::revision()` when a revision is available. Cover the snapshot's operations and record a reason for each exclusion. On updates, recheck existing patches and remove any corrections the provider has already made.
2. **Generate a working SDK.** Configure authentication, base URLs, operation selection, request and response formats, types, pagination and any necessary variants. Check questionable contracts against provider documentation, implementation or maintained first-party SDK tests. For example, a `page` parameter tells you what the caller can send. Check a documented response before deciding where the list of items lives. Keep the provider snapshot intact and express verified corrections as asserted `SpecPatch` changes in `sdk.php`. Generate the actual package.
3. **Verify the functional SDK.** Exercise common workflows through the generated classes with Saloon fakes. Derive expected requests and responses from provider evidence. Cover authentication, serialization, response conversion, pagination and custom behavior where applicable, including credential isolation across accounts. Link a guide from the SDK's README explaining supported operations, usage and limitations. Validate the Composer metadata, check formatting, run static analysis over the generated classes, run the affected tests and check for drift with `vendor/bin/hypervel-sdk generate --check path/to/sdk.php`. Review and commit the working baseline before tuning the API.
4. **Audit the caller's experience.** Review every generated file, the SDK definition and handwritten support. Trace common workflows from the connector call to the returned value. Check resource grouping and discoverability, class and method names, properties, parameters, enum cases, types and signatures, omitted and nullable values, wire formats, pagination and documentation. Inspect shared generated code and handwritten support for repeated work, unnecessary complexity, memory growth and mutable state shared across coroutines. Collect findings before editing and check uncertain behavior against provider evidence.
5. **Tune the API and regenerate.** Address findings that improve correctness or make a specific workflow easier. Preserve meaningful provider terminology. Apply naming, grouping and type changes in the definition, use class customizers where needed, and keep handwritten support in `src/`. Regeneration replaces `generated/`. If a defect belongs to the generator, report it with a minimal example or contribute a fix with a focused regression test. Regenerate and inspect the diff for each affected SDK.
6. **Verify the finished package.** Update examples and focused tests for changed behavior, repeat the baseline checks and review the final diff. For a new SDK or changed dependencies or autoloading, verify installation in a clean Composer project. Keep correction reasons in `sdk.php`, supporting evidence and update caveats in `SOURCE.md`, and caller-facing limitations in the provider guide.

<a name="openapi-sources"></a>
## OpenAPI Sources

Keep a pinned provider description, its referenced files and required license
notices under the SDK's directory. The generator reads `.json`, `.yaml` and `.yml` files locally; it
does not download descriptions or references. Use `OpenApiSource` to give a
source a stable key and record its revision:

```php
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\SdkDefinition;

$source = OpenApiSource::file('resources/openapi/openapi.yaml')
    ->key('cloud')
    ->revision('v2.4.0');

$definition = SdkDefinition::make($source, namespace: 'App\\Cloud');
```

The revision identifies the provider snapshot; `info.version` in the description
identifies its API version. Neither sets the SDK's Composer release version.

Relative references resolve within the entry document's directory by default.
Use `root('resources/openapi')` when a nested entry needs access to sibling
directories. For an absolute reference URI, map it to a local document:

```php
$source->alias(
    'https://api.example.com/schemas/common.json',
    'resources/openapi/common.json',
);
```

Paths supplied to these configuration methods resolve from `sdk.php`. Sources,
reference roots, aliases and patch targets must stay inside the SDK component,
outside generated output, and cannot use symlinks. References support JSON
Pointers and, for modern schemas, `$id` and `$anchor` resolution. An alias maps
a document URI without its fragment; references can still select fragments.

YAML sources must contain one YAML 1.2 document. Merge keys and aliases are
supported; duplicate keys, cycles, custom tags and parser warnings are rejected.
Quote keys whose spelling would change during conversion, such as `007` or
`0xC8`. Canonical numeric and boolean keys such as `200`, `1.0` and `true` are
accepted. JSON uses PHP's decoder, which keeps the last duplicate object member.
Neither format accepts non-finite numbers. Diagnostics include the source file
and pointer, with line and column information for YAML errors when available.

OpenAPI 3.1 and 3.2 descriptions may declare JSON Schema 2020-12 using
`https://json-schema.org/draft/2020-12/schema` or its `http://` equivalent.
Unsupported schema dialects need an exact schema or pointer type mapping, or an
asserted source correction after checking that the replacement is appropriate.

<a name="multiple-sources"></a>
### Multiple Sources

Use `source` to combine descriptions, assigning each a distinct key:

```php
$definition->source(
    OpenApiSource::file('resources/billing/openapi.json')
        ->key('billing')
        ->namespace('Billing'),
);
```

The optional namespace places that source's generated types beneath the SDK
namespace. The first source supplies the connector's default API URL. Other
sources must share it or explicitly allow URL overrides as described below.
Compatible named models may share a class; conflicting models need separate
names or namespaces. Configuration methods with a `source` argument can target
one source by its key.

All sources share one connector. If two sources in different PHP namespaces
both expose an `Items` resource, give one of them a distinct name in the
`naming()` callback. For example, `$names->resource('Items', 'BillingItemsResource', source: 'billing')`
lets callers use `$cloud->items()` and `$cloud->billingItems()` on the same connector.

<a name="correcting-a-description"></a>
### Correcting A Description

When a description disagrees with the provider's API, use `SpecPatch` instead
of editing the snapshot. Each correction records its reason and checks the
source before generation:

```php
use Hypervel\SdkGenerator\Definition\SpecPatch;

$source->patch(SpecPatch::replace(
    pointer: '/components/schemas/User/properties/id/type',
    expected: 'string',
    value: 'integer',
    description: 'The API returns user IDs as integers.',
));
```

`SpecPatch::add` requires the target to be absent. `replace` and `remove` require
the expected value to match, so a provider update cannot silently invalidate
the correction. For example, these corrections apply to an OpenAPI 3.0 source:

```php
$source->patch(SpecPatch::add(
    '/components/schemas/User/properties/name/nullable',
    true,
    'The API returns null when a user has no display name.',
));

$source->patch(SpecPatch::remove(
    '/components/schemas/User/required',
    expected: ['name'],
    description: 'The API permits requests without a display name.',
), file: 'resources/openapi/users.json');
```

Use `move` to relocate an object member without repeating its contents:

```php
$source->patch(SpecPatch::move(
    from: '/paths/~1users~1search/post',
    to: '/paths/~1users~1search/get',
    description: 'The search endpoint uses GET.',
));
```

The source must exist and the destination must be absent. Both parents must
already exist and be objects. A move cannot target the document root, an array
member, or a child of the source being moved.

The optional `file` selects a local document instead of the entry document.
Pointers use JSON Pointer escaping: `~1` for `/` and `~0` for `~`. PHP lists
represent JSON arrays; use `(object) []` for an empty JSON object. Corrections
apply in order before normalization and are recorded in the manifest. Later
pointer-based policies address the corrected document.

<a name="regenerating-an-sdk"></a>
## Regenerating An SDK

Commit the definition, provider files and `generated` directory together. Keep
your own classes in `src`; generated classes are replaced on regeneration.
To update an SDK, replace its provider snapshot and review the differences:

```shell
vendor/bin/hypervel-sdk generate path/to/cloud --dry-run --diff
vendor/bin/hypervel-sdk generate path/to/cloud
```

The `.hypervel-sdk.json` manifest records source revisions, input hashes and
generated-file hashes. Regeneration refuses edited, missing or untracked files
in an owned output directory. Move intended customizations to `src` or the SDK
definition, or explicitly remove the generated tree before regenerating it.
Do not edit generated files or run formatters over them.

Use `--check` in CI to detect drift without writing files. It exits with `0`
when output matches, `1` when valid output differs, and `2` when generation or
ownership validation fails. `--dry-run` succeeds when generation is valid,
even if output would change.

For a focused diagnosis, `--only='list*'` narrows the definition's selection by
original operation ID, including those operations' variants. It never installs
output and cannot be combined with `--check`. Unused policy and naming checks
are skipped, while checks for the selected operations still run. Its diff omits
the manifest and unselected file deletions; shared names can differ from a full
generation.

All definitions are staged and validated before the first replacement. Each
output directory is then replaced separately, with its previous contents
restored if installation fails. An earlier successful replacement remains in
place if a later one fails. A process interrupted between directory renames can
leave a hidden `.generated.hypervel-sdk-backup` sibling; restore it or explicitly
remove it before running again, following the command's error message.

<a name="configuring-an-sdk"></a>
## Configuring An SDK

The following examples configure the `$definition` returned by `sdk.php`.
Use original source operation IDs and schema names in configuration, not their
generated PHP names. Rules that match no eligible target fail generation with
a diagnostic, helping you find stale settings after a provider update.
An operation without an ID uses its method and path, such as `GET /users`.

To choose another generated directory, call `output('client')` and update the
second Composer autoload path to match. The directory must be dedicated to
generated files and remain inside the SDK component.

<a name="configuring-api-urls"></a>
### Configuring API URLs

By default, the connector uses the first usable absolute HTTP(S) server URL in
the primary description. If none is available, callers must supply `baseUrl`.
You may choose a particular entry from OpenAPI's `servers` array and supply its
declared variables:

```php
use Hypervel\SdkGenerator\Definition\ConnectorConfiguration;

$definition->connector('CloudConnector', function (ConnectorConfiguration $connector): void {
    $connector->server(1, variables: ['region' => 'eu']);
});
```

Indexes start at zero. Unspecified variables use their declared defaults.
Alternatively, use `baseUrl('https://api.example.com/v2')` for a fixed default,
or `withoutDefaultBaseUrl()` to require callers to supply the URL.

Use `origin('https://api.example.com')` to resolve relative server URLs.
Operation-level server declarations require `allowBaseUrlOverride()` and take
precedence over the connector's URL, including a URL supplied by its caller.
The same permission is needed when another source uses a different API URL.
Selecting a root server does not select entries in operation-level server lists.
Only HTTP(S) URLs are supported, not Unix-socket or WebSocket schemes.

The connector callback also accepts `connection`, `header`, `query` and `option`
for static defaults. Keep tenant credentials and other request-specific values
out of the definition; pass them to connector or request instances at runtime.

<a name="selecting-operations"></a>
### Selecting Operations

All operations are included by default, including deprecated operations. Use
`operations` to select the part of an API you need:

```php
use Hypervel\SdkGenerator\Definition\OperationSelection;

$definition->operations(function (OperationSelection $operations): void {
    $operations->includeTags('Users', 'Teams')
        ->excludeOperations('delete*')
        ->excludeDeprecated();
});
```

The corresponding `include` and `exclude` methods accept operations, tags,
methods, paths and source keys: `includeOperations`, `includeTags`,
`includeMethods`, `includePaths` and `includeSources`. Operation IDs and paths
support `*` wildcards; the other selectors match exactly. HTTP methods accept
Saloon's `Method` enum or case-sensitive strings such as `GET`.

Values within a category are alternatives; configured categories must all
match. Exclusions win over inclusions. Use `includeExtension('x-stability',
'stable')` or `excludeExtension` to match an extension's exact value.
For other criteria, a `where` callback receives read-only operation metadata
after these filters:

```php
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;

$definition->operations(function (OperationSelection $operations): void {
    $operations->where(fn (OperationMetadata $operation): bool =>
        ! str_contains($operation->path, '/preview/')
    );
});
```

Metadata includes the source key, path, method, operation ID, tags, deprecation
and extensions. Excluding an operation avoids loading its request and response
schemas. Keep a reason alongside deliberate exclusions in the definition,
particularly for operations that need an unsupported transport.

<a name="grouping-resources"></a>
### Grouping Resources

Operations normally use their first tag as their resource. Untagged operations
use the first literal path segment, or `Root` when none exists. You may choose
another declared tag with `primaryTag('listUsers', 'Accounts')`, or expose each
operation under every declared tag with `allTags()`.

For a custom hierarchy, return a `ResourcePath` from the grouping callback:

```php
use Hypervel\SdkGenerator\Definition\Grouping;
use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;

$definition->grouping(function (Grouping $grouping): void {
    $grouping->resolveUsing(fn (OperationMetadata $operation): ?ResourcePath =>
        in_array('Invoices', $operation->tags, true)
            ? ResourcePath::make('Billing', 'Invoices')
            : null
    );
});
```

This creates a resource hierarchy accessed through `$cloud->billing()->invoices()`.
Return null to keep ordinary grouping. Each argument is one literal label;
slashes in a label do not create additional levels.

<a name="customizing-names"></a>
### Customizing Names

Use the definition's `naming()` callback to rename schemas, operations, resources
and properties. Schema names are bases: the generator adds `Input`, `Data` or
`Form` where needed.

Inline schemas within reusable schemas or parameters take their names from that
component and their location, not the first operation that uses them. Other
inline schemas use the operation name and their request or response location.

```php
use Hypervel\SdkGenerator\Definition\Naming;

$definition->naming(function (Naming $names): void {
    $names->schema('server_record', 'Server');
    $names->operation('servers_list', 'ListServers');
    $names->resource('Servers', 'ServerResource');
    $names->property('server_record', 'public_ip', 'publicAddress');
});
```

For source-based naming, `Naming::resolveUsing()` accepts a callback with
`string $name`, `NameKind $kind`, `SourceNode $source` and optional
`array $constraints` arguments. Return a PHP identifier, or `null` to keep the
default. Exact overrides take precedence. The constraints are read-only
`SourceTarget` values for other schemas contributing to the same value, so a
composed shape can have its own name. Other names and form roots receive an
empty list.

Naming overrides accept an optional source key. Operation overrides also accept
`path` and `method` when the same operation ID is reused at several routes.
For a nested resource, pass its path to `resource`, such as
`resource(ResourcePath::make('Billing', 'Invoices'), 'InvoiceResource')`.
Renaming a property never changes its wire name. Conflicting generated names
fail rather than silently replacing a class or field.

<a name="configuring-parameters"></a>
### Configuring Parameters

Use `ParameterMapping` to fix a declared parameter's wire value, omit it, or
require callers to supply it:

```php
use Hypervel\SdkGenerator\Definition\ParameterMapping;

$definition->parameters('listEvents', ParameterMapping::make()
    ->exclude('watch', in: 'query')
    ->fixed('api_version', '2026-01', in: 'header')
    ->required('tenant', in: 'query'));
```

Fixed parameters are sent without constructor arguments. Supply decoded wire
values, not DTOs or external value objects; the declared encoding still applies.
Excluded parameters have no generated input and are not sent. Required parameters
become required constructor arguments. These policies leave the source description
unchanged and apply before the retained parameters' schemas are compiled.

Names must match declared parameters. Supply `in` when a name appears in several
locations, and `source` on `parameters` to qualify an operation in a multi-source
SDK. Conflicting bindings and excluded path parameters fail generation.

<a name="operation-variants"></a>
### Operation Variants

Use `variant` when one operation needs additional named request methods, such
as a watch mode or a different body format. The ordinary operation remains
available:

```php
use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Definition\ResponseMapping;

$definition->variant('listEvents', OperationVariant::make('WatchEvents')
    ->fixedParameter('watch', true, in: 'query')
    ->accept('application/x-ndjson')
    ->response(ResponseMapping::make()->jsonLines())
    ->withoutPagination());
```

This example requires an API that declares the watch parameter and media type
and returns newline-delimited JSON. Fixed parameters disappear from the variant's
constructor. Supply decoded wire values, not DTOs or external value objects;
the parameter's encoding still applies. Use `in` when a name appears in more
than one parameter location.

Variants inherit the ordinary parameter mapping unless they supply their own
`parameters(ParameterMapping::make()...)`, which replaces it entirely. The
`fixedParameter` convenience method also creates a variant-owned mapping. Bindings
always target the original declarations, so a variant can restore an input that
the ordinary operation excludes.

Variants inherit the operation's policies. `requestMedia` chooses a body
format, `accept` chooses response media, and `response` replaces the response
policy. Use `withoutPagination` when the variant does not use the ordinary
pagination protocol. `streaming` alone returns a raw stream unless an explicit
decoder such as `jsonLines` is configured.

<a name="customizing-generated-classes"></a>
### Customizing Generated Classes

Use typed configuration for API semantics and naming. When you need a PHP-specific
change, `customizeClasses` receives each generated artifact before it is printed
and validated:

```php
use Nette\PhpGenerator\ClassType;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;

$definition->customizeClasses(function (GeneratedType $generated): void {
    if ($generated->kind() !== ArtifactKind::Authentication) {
        return;
    }

    $type = $generated->type();

    if ($type instanceof ClassType) {
        $type->getMethod('bearer')->setComment('Authenticate using a personal access token.');
    }
});
```

This example assumes the SDK has a generated `bearer` authentication helper.
`type()` exposes the Nette class or enum, while `namespace()` exposes its imports.
Use `kind`, `operationId`, `schemaId`, `variant` or `source` to select artifacts.
Callbacks run in registration order. They may edit members, traits, interfaces,
attributes and documentation, but cannot change an artifact's assigned name or
path or emit extra files.

To override an inherited method, mark it with `addAttribute(\Override::class)`.
Unmarked name collisions and overrides of final parent methods are rejected.

<a name="using-an-sdk"></a>
## Using An SDK

Create a connector with the credentials for the account you want to access,
then call its resource methods:

```php
use App\Cloud\CloudConnector;
use Hypervel\Saloon\Http\Auth\TokenAuthenticator;

$cloud = new CloudConnector(
    authenticator: new TokenAuthenticator($tenant->api_key),
);

$users = $cloud->users()->listUsers()->dto();
```

The connector requires authentication when all selected operations require it.
For APIs with public or optional operations, the authenticator is optional;
entirely public SDKs omit that constructor argument. An explicitly public
operation suppresses the connector's authenticator; an optional-auth operation
uses it when provided. Keep connectors with tenant credentials separate rather
than sharing one instance between tenants.

You may pass `baseUrl` to choose another server. It is required when the
description and definition do not supply an absolute API URL. Resource methods
return Saloon responses, so headers, status codes and the original response
remain available alongside the typed DTO.

For request-level customization, construct a request directly:

```php
use App\Cloud\Requests\Users\ListUsers;

$request = new ListUsers;
$request->withHeader('X-Tenant', $tenant->id);

$response = $cloud->send($request);
```

Use resource methods or `new` for generated requests, not container resolution:
required constructor arguments represent values the caller must supply.

To use a named Hypervel HTTP connection, configure it in the SDK definition:

```php
use Hypervel\SdkGenerator\Definition\ConnectorConfiguration;

$definition->connector('CloudConnector', function (ConnectorConfiguration $connector): void {
    $connector->connection('cloud');
    $connector->header('User-Agent', 'my-cloud-sdk');
    $connector->query('api-version', '2026-01');
    $connector->option('timeout', 30);
});
```

Connector query values provide defaults for missing parameters. A value encoded by the operation takes precedence, including repeated values. An explicit call to `withQueryParameters()` can override either value.

Connection reuse belongs to Hypervel's transport and does not require sharing
credential-bearing connectors. See the [Saloon documentation](/docs/{{version}}/saloon)
for connections, middleware, retries, caching and test fakes.

<a name="data-objects"></a>
## Data Objects

Generated models extend `Hypervel\Data\Data`. You may construct them directly
or use the Data package's application-facing factories and transformations:

```php
use App\Cloud\Data\UserInput;

$user = new UserInput(name: 'John');

$attributes = $user->toArray();
```

Only input-only models have mutable wire properties. Response models, including
those shared with identical input shapes, use readonly properties. When request
and response fields differ, the SDK provides separate `UserInput` and `UserData`
classes.
Fields marked `readOnly` are excluded from inputs; `writeOnly` fields are excluded
from outputs.

Generated PHPDoc includes descriptions from the API. Common HTML formatting is
removed and entities are decoded, while paragraphs and code spans are retained.
Long descriptions are shortened. Double quotes appear as `&quot;` so unmatched
quotes in provider prose cannot disrupt PHPDoc type parsing.

When a request accepts several object shapes, pass the data class for the shape
you want to send. A required discriminator field defaults to its tag when that
class permits only one value. Response object alternatives need a discriminator
or an explicit type mapping; an object-or-null response needs neither. A union
may also accept scalars alongside a typed object, such as a string ID or an
inline configuration object. One list, tuple or map alternative may accompany
scalars; its members retain their declared types and conversion. Lists may also
accompany typed objects. Maps may accompany input data classes, but not response
object alternatives. Multiple array-backed alternatives need an explicit type
mapping because PHP arrays cannot reliably distinguish them.

This also applies to a direct `type: [object, array]` declaration when the object
would be generated as a map. Responses can use an explicit `array` mapping;
requests need `mixed` or an external converter to resolve the ambiguity.

### Omitted And Null Values

Optional input fields default to `Hypervel\Data\Optional`. Leaving a field
omitted differs from supplying `null`; the SDK sends an explicit null only
when the field permits it. False, zero, empty strings and empty lists are
retained in JSON bodies. Style-based query, header, cookie and form parameters
omit empty collections; required path parameters reject them. An explicit null
in a supported style-based parameter is sent as an empty value rather than omitted.

An absent optional response field becomes null. A required response field must
be present, even when its value may be null. Provider defaults are not inserted
into missing fields.

### Bracketed Arrays

Some APIs expect repeated array names such as `ids[]=1&ids[]=2`. Enable this
convention for exploded query arrays and repeated form fields:

```php
$definition->bracketedArrays();
```

Scalar values, non-exploded arrays, object fields and JSON bodies keep their
ordinary encoding. For a repeated multipart upload, give each `MultipartValue`
the final field name, such as `files[]`.

### Provider Representations

The generated `toWire` method returns the provider's representation. It uses
the original field names, converts nested models and enums, and preserves the
difference between JSON objects and lists:

```php
$payload = $user->toWire();
```

Application transformations such as `only`, `except`, name mapping and date
formatting do not change this representation. By default, date-time values retain
their offset and microseconds; finer response fractions are truncated to PHP's
microsecond precision. Additional properties are kept in an
`additionalProperties` array; they cannot replace a declared field or restore
a field excluded from requests.

Generated responses use `fromWire` rather than Data's `from` factory. When
calling it directly, supply decoded object members and their JSON Pointer:

```php
use App\Cloud\Data\UserData;

$user = UserData::fromWire(
    ['id' => 42, 'name' => 'John'],
    '/user',
);
```

Nested decoded objects should remain `stdClass` values and arrays should remain
lists. `fromWire` reports missing or incompatible values through the SDK's
`HydrationException`, including the field's pointer. Its pointer argument is
required, so ordinary one-payload calls to Data's `from` method keep using
application conversion.

Objects without fixed fields and with allowed additional properties become PHP
maps; arrays become lists. Schema-aware wire conversion preserves that distinction
even for empty values and numeric
object keys. For unconstrained values, use `stdClass` when an empty or list-like
value must be sent as an object.

<a name="request-bodies"></a>
## Request Bodies

The generator chooses a declared request format, preferring JSON, URL-encoded
forms, multipart, XML, text, then other media. You may set preferences for an
operation or an operation-ID pattern:

```php
$definition->requestMedia('updateUser', 'application/merge-patch+json');
$definition->requestMedia('upload*', 'multipart/form-data');
```

Exact operation rules take precedence over patterns. A pattern skips operations
without a compatible body, but must match at least one. Conflicting patterns
need an exact rule. A description that supplies only a media range, such as
`*/*`, needs a concrete request format covered by that range. Preferences do
not add formats that the API does not declare.

JSON bodies use generated wire conversion for objects, lists and scalar roots.
An omitted optional body sends no body or generated Content-Type; explicit null
sends JSON `null`. Application Data settings do not change the bytes sent.
Use the generated constructor's body argument rather than `withData`, which is
not a merge API for these JSON bodies.

Text and XML bodies accept the corresponding generated scalar or raw string
input. XML does not use a schema-aware serializer. Raw bodies accept strings
or PSR streams. To expose several formats as separate methods, define an
[operation variant](#operation-variants) for each additional format.

<a name="form-inputs"></a>
## Form Inputs

Form requests use generated Data classes such as `UploadForm`. Their `toQuery`
or `toParts` method produces URL-encoded fields or Saloon multipart values.
Optional fields use `Optional`, just like JSON inputs. Empty repeated fields
produce no pairs or parts; a form with no supplied fields remains a present form.

For APIs that parse forms with Ruby's Rack conventions, opt in to bracketed
object fields and empty-list clearing:

```php
$definition->rackForms();
```

This encodes objects as `settings[name]=value`, scalar lists as `tags[]=value`,
and empty lists as `tags=`. Explicit field encodings and file uploads remain
unchanged. Dynamic object maps accept associative PHP arrays, including nested
maps. This option does not change query parameters.

Object lists need a common required scalar property. The generator sends that
property first in every row so Rack keeps the rows separate; nullable values
are allowed. Use JSON for container alternatives, lists of lists, or object
lists without such a property. Nested files are not supported. Additional
fields may contain scalars, objects and scalar lists, but cannot introduce
object lists without a declared row schema.

Raw multipart fields accept strings, PSR streams or `MultipartValue` instances.
File arrays accept a list of those values. Use `MultipartValue` to supply a
filename or part headers:

```php
use App\Cloud\Data\UploadForm;
use Hypervel\Saloon\Data\MultipartValue;

$form = new UploadForm(
    image: new MultipartValue('image', $stream, 'image.png'),
);

$parts = $form->toParts();
```

The part's name must match its field name. When the description declares part
headers, the form also provides an array such as `imageHeaders`. Caller-supplied
part headers override that array and generated defaults, regardless of casing.
Required headers are checked only for parts that are sent.

Binary and encoded uploads are sent unchanged. The SDK does not base64-encode
them or infer a transfer header. If a provider requires base64 content with a
transfer header, pass the encoded bytes and header together:

```php
$image = new MultipartValue('image', $encodedImage, headers: [
    'Content-Transfer-Encoding' => 'base64',
]);
```

This header is deprecated for `multipart/form-data` and is normally unnecessary
over HTTP. Raw URL-encoded fields accept strings containing the provider's
representation; the form method applies URL encoding for you.

<a name="customizing-types"></a>
## Customizing Types

Use the definition's `types` callback to choose enum behavior or map a provider
type to an application value object:

```php
use App\Cloud\Identifier;
use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\TypeMapping;

$definition->types(static function (TypeMapping $types): void {
    $types->enum('Status', EnumMode::Open);

    $types->schema('Identifier', ExternalType::make(Identifier::class)
        ->hydrateUsing(Identifier::class, 'fromString')
        ->serializeUsing('toString'));
});
```

<a name="native-types-and-rule-scope"></a>
### Native Types And Rule Scope

Use native type names for values that do not need an adapter:

```php
$definition->types(function (TypeMapping $types): void {
    $types->schema('OpaqueSettings', 'mixed');
    $types->pointer('/components/schemas/User/properties/id', 'string');
    $types->format('int-or-string', 'int|string');
    $types->extension('x-kubernetes-int-or-string', true, 'int|string');
});
```

Rules match exactly, in this order: pointer, schema name, extension value,
format, then defaults. Pointer rules can specify `file` and `source`; without
`file`, they target entry documents. Schema rules can specify `source` too.
Within a category, an explicit file and source qualification take precedence
over their unqualified equivalents. Competing extension matches are an error,
not resolved by registration order.

Native mappings change the accepted wire type without coercing strings to
numbers. An `array` mapping requires a known object or array schema; `mixed`
preserves arbitrary decoded JSON values. An exact schema or pointer mapping
can replace unsupported schema interpretation. Format and extension rules
cannot hide unsupported structure or an unknown dialect. Rules inside a mapped
object are unused because the mapping owns that value's conversion.

<a name="enums-and-discriminators"></a>
### Enums And Discriminators

String and integer enums use PHP backed enums in Native mode by default and
reject unknown values. Open mode returns a known enum case when possible and
retains an unknown string or integer. Scalar mode uses the underlying PHP values
without checking membership. String-valued `x-extensible-enum` declarations
default to Open mode when there is no closed `enum` declaration.

To choose a default for all declared enums in an SDK, use `defaultEnumMode`:

```php
$types->defaultEnumMode(EnumMode::Open);
$types->enum('FixedProtocol', EnumMode::Native);
```

Explicit `enum` and `enumAt` rules take precedence. This setting does not change
the defaults for constant-only schemas or `x-extensible-enum` declarations.

An Open policy on an enum whose `oneOf` or `anyOf` arms repeat its values applies
to the combined set; independently configured Open arms are not merged.

Inline enum descriptions stay on their fields or parameters. A naming callback
may give equivalent enums the same name to share their declaration. Named schema
enums keep their own descriptions and deprecation metadata, which must also agree
before sharing.

Use `enumAt` for an inline enum, with the same pointer, file and source scope
as `pointer`:

```php
$types->enumAt('/components/schemas/User/properties/status', EnumMode::Open);
```

Enum members outside PHP's integer range require Scalar mode or an explicit
type mapping. Scalar mode does not add support for oversized runtime integers;
use a mapping when your application needs to handle those values. Large numeric
limits and other source metadata are preserved without rounding.

When a named object union needs an explicit discriminator mapping, configure
the wire property and its value-to-schema map:

```php
$types->discriminator('Event', 'kind', [
    'created' => 'CreatedEvent',
    'deleted' => '#/components/schemas/DeletedEvent',
]);
```

Targets are source schema names or references, not generated PHP class names.
The generator checks the tag before hydrating a response and when serializing
the selected input type. It does not guess ambiguous response shapes by trying
each data class.

<a name="dates"></a>
### Dates

Date and date-time fields use `Hypervel\Support\CarbonImmutable` by default.
When a provider needs another request date representation, use `dateFormat`
or `dateTimeFormat` in the same callback. These PHP format strings affect wire
serialization, not response parsing or application transformations:

```php
$types->dateFormat('Y/m/d');
$types->dateTimeFormat('Y-m-d\TH:i:sP');
```

To use another date class, map the `date` or `date-time` format to an external
type with the conversions the provider needs.

<a name="external-types"></a>
### External Types

External mappings need both a public static hydration method and an instance
or static serialization method. A mapped type from another package also needs
`providedBy('vendor/package')`, and that package must appear in the SDK's
Composer requirements. Handwritten classes under the SDK namespace need no
additional package declaration.

An adapter owns the nested values it receives. Object-taking factories receive
the original `stdClass`; array-taking factories for object schemas receive its
members. Nested objects remain objects in either case.

For a static serializer, pass its class and method to
`serializeUsing(IdentifierCodec::class, 'serialize')`. Hydration receives one
wire value; static serialization receives the mapped object. Instance
serialization takes no arguments. The generator validates callable signatures
without executing them, then emits calls in the SDK. Keep adapters safe to use
concurrently when SDKs run in coroutine applications.

<a name="authentication"></a>
## Authentication

The generated `Authentication` class provides named factories for the API's
supported security schemes. Each factory accepts credentials when you call it
and returns a Saloon authenticator:

```php
use App\Cloud\Authentication;

$authenticator = Authentication::apiKey($key);
```

Helper names come from the description's scheme names. Basic, bearer, digest,
API-key and certificate authentication use Saloon's existing classes.
OAuth and OpenID Connect token helpers accept an access token; they do not
perform discovery or acquire credentials.

When an API requires multiple schemes together, the factory also provides a
combined helper. For example, schemes named `apiKey` and `bearer` produce:

```php
$authenticator = Authentication::apiKeyAndBearer(
    Authentication::apiKey($key),
    Authentication::bearer($token),
);
```

Combined helpers accept existing authenticators, including handwritten ones.
The SDK does not choose between alternative authentication methods or request
OAuth scopes automatically. Other HTTP authentication schemes, including NTLM,
require a handwritten Saloon authenticator and any transport middleware they need.

Some Swagger 2.0 and OpenAPI 3.0 descriptions list permissions under bearer or
API-key authentication. The generator accepts and retains these lists as metadata,
as it does for OpenAPI 3.1 roles. They do not change how credentials are sent.

<a name="overriding-requirements"></a>
### Overriding Requirements

If the description omits authentication requirements, configure them explicitly:

```php
use Hypervel\SdkGenerator\Definition\Authentication;
use Hypervel\SdkGenerator\Definition\AuthRequirement;

$definition->authentication(function (Authentication $authentication): void {
    $authentication->defaultRequirement(AuthRequirement::Required);
    $authentication->operation('getStatus', AuthRequirement::Public);
});
```

The default replaces root requirements while retaining explicit operation
requirements. `operation` overrides a particular operation; `Optional` allows
an authenticator without requiring one, while `Public` suppresses it. These
settings do not create a security scheme or choose credentials: callers still
pass a Saloon authenticator.

Use `scheme('apiKey', name: 'accessKey')` to include and name a declared scheme's
helper, including one needed only by handwritten code. Authentication rules
accept an optional `source` key when an SDK combines descriptions.

<a name="oauth-flows"></a>
### OAuth Flows

Declared authorization-code and client-credentials flows have separate
connectors under `OAuth`. Pass credentials when constructing the connector,
then use Saloon's grant methods:

```php
use App\Cloud\OAuth\ProviderAuthorizationCodeConnector;

$oauth = new ProviderAuthorizationCodeConnector(
    clientId: $clientId,
    clientSecret: $clientSecret,
    redirectUri: 'https://app.example.com/callback',
);

$authorization = $oauth->authorizationUrl(
    [ProviderAuthorizationCodeConnector::READ_ITEMS],
);
```

The class name comes from the security scheme and flow. Scopes are available
as string constants, but are requested only when you pass them to a grant
method. Flows with relative endpoints accept `baseUrl`, defaulting to the
description's server. It is required when the description has no absolute
server URL. Relative endpoints resolve against this URL using RFC 3986; retain
a trailing slash when the base includes a directory path. Absolute endpoints
remain unchanged. Fixed-server flows with only absolute endpoints omit this
parameter.

You may select which acquisition flows to generate and choose HTTP Basic
client authentication instead of form credentials:

```php
use Hypervel\SdkGenerator\Definition\Authentication;
use Hypervel\SdkGenerator\Definition\OAuthFlow;

$definition->authentication(static function (Authentication $authentication): void {
    $authentication->oauth('provider', [OAuthFlow::ClientCredentials]);
    $authentication->clientCredentialsBasicAuth('provider');
});
```

Passing an empty flow list omits acquisition connectors while retaining token
authentication. OAuth connectors do not inherit the API connector's
authenticator, headers or request options. See the
[Saloon OAuth documentation](/docs/{{version}}/saloon#oauth2) for state,
PKCE, token exchange and refresh usage.

<a name="responses"></a>
## Responses

Generated requests select the response by its status and media type. DTOs may
be objects, lists, scalar values or null for a response without content. To
extract a JSON envelope, configure its path:

```php
use Hypervel\SdkGenerator\Definition\ResponseMapping;

$definition->response('listUsers', ResponseMapping::make()->path('data.users'));
```

Use an array of literal segments for names containing dots, such as
`path(['data', 'user.list'])`. Missing envelope members produce a
`HydrationException`; they are not treated as empty results. `defaultResponse`
applies a policy across operations, while an operation's `response` policy
replaces it.

By default, conversion covers declared successful statuses and the `default`
response. Exact statuses take precedence over ranges, then `default`, even
when a declaration was excluded from conversion. An excluded match is rejected,
not handled by a less-specific branch. Use `statuses(200, '2XX', 'default')` to
select declared branches; it cannot invent a missing response.
HEAD responses and exact 204, 205 and 304 responses return null without decoding
their bodies. An API with no described success or default response returns a
raw stream unless you configure a response policy.

Use `media` to choose a declared response format and `type` to override the
extracted value's conversion without changing other uses of its schema:

```php
$definition->response('getUser', ResponseMapping::make()
    ->media('application/json')
    ->path('user')
    ->type('array'));
```

Here, `user` must have a known object or array schema. An override cannot invent
missing intermediate envelope fields. `path([])` selects the whole body;
`path('')` selects an empty-name member. `noContent()` returns null without
consuming the body and cannot be combined with a decoded path or type.

JSON and `+json` responses preserve object/list kinds. Text responses pass a
string through the configured conversion without parsing it as JSON; XML
responses return `SimpleXMLElement`. Other raw responses expose a PSR stream.
Typed decoding from a range-only media declaration needs a concrete media
choice. For undescribed JSON or JSON-lines responses, supply both a concrete
media type and an explicit `type`, including `mixed` when intentionally untyped.

To preserve JSON integers larger than PHP can represent, enable
`bigIntegersAsStrings` for the response:

```php
$definition->response('getCertificate', ResponseMapping::make()->bigIntegersAsStrings());
```

Oversized integer tokens become decimal strings; smaller integers remain `int`.
Map affected fields to a compatible type such as `int|string`. This applies to
JSON, JSON-lines and pagination decoding, not request serialization or non-JSON
bodies. It is disabled by default; pass `false` to disable it again.

Some APIs return a different Content-Type from the format requested in Accept.
Use `servedAs` to match that response header without changing the selected
schema or decoder:

```php
$definition->response('getContent', ResponseMapping::make()
    ->media('application/vnd.github.object+json')
    ->servedAs('application/json'));
```

The request still sends the selected vendor type in Accept. `servedAs` accepts
one or more concrete media types, such as `servedAs('text/plain', 'application/octet-stream')`,
not ranges. Call it without arguments to restore ordinary media matching.
It does not change other operations.

<a name="provider-failures"></a>
### Provider Failures

Saloon's ordinary status-based failure behavior remains the default. When a
provider reports failures differently, add a response subclass under the SDK's
handwritten `src/` directory:

```php
namespace App\Cloud;

use Hypervel\Saloon\Exceptions\Request\RequestException;
use Hypervel\Saloon\Http\Response;

/** @extends Response<mixed> */
class CloudResponse extends Response
{
    /**
     * Determine whether the provider reported a failure.
     */
    public function failed(): bool
    {
        return $this->header('X-Provider-Error') === 'true' || parent::failed();
    }

    /**
     * Create the provider's request exception.
     */
    protected function newRequestException(): RequestException
    {
        return new ProviderException($this);
    }
}
```

Here, `ProviderException` is a handwritten subclass of Saloon's
`RequestException`. Select the response class in the definition:

```php
use App\Cloud\CloudResponse;

$definition->defaultResponse(
    ResponseMapping::make()->response(CloudResponse::class),
);
```

The custom response retains generated DTO conversion. To generate a typed error
body as well, explicitly include its declared status with `statuses(200, 422)`.
No exception classes are generated merely because an API describes errors.

<a name="streaming-responses"></a>
### Streaming Responses

Raw streams return a PSR `StreamInterface`. For newline-delimited JSON, select
`ResponseMapping::make()->jsonLines()` to receive a lazy generator of typed
records. Other framing formats may use parser methods on a handwritten response
subclass. Streaming requests disable response caching; leave fixture recording
off for them because recording consumes the body.

To return an operation's body unchanged, configure a stream mapping:

```php
$definition->response('downloadArchive', ResponseMapping::make()->stream());
```

Without media preferences, this retains all declared representations. A
`media` preference narrows them. For raw streams only, an absent Content-Type is
treated as `application/octet-stream` and must still match the selected media.
Decoded responses retain their normal media checks. Stream and JSON-lines mappings enable streaming
transport automatically. You may also classify transport explicitly:

```php
use Hypervel\SdkGenerator\Definition\Transport;

$definition->transport('downloadArchive', Transport::StreamingResponse);
```

An automatic response policy then becomes a raw stream policy.
`Transport::UpgradedConnection` reports an unsupported operation
rather than implementing an upgraded connection. Exclude that operation and
provide a separate transport when needed.

For transport configuration and PHP stream fallback requirements, see
[Streaming Responses](/docs/{{version}}/http-client#streaming-responses).

<a name="pagination"></a>
## Pagination

OpenAPI does not define a pagination protocol. Configure the parameter names
and response fields used by each provider:

```php
use Hypervel\SdkGenerator\Definition\Pagination;

$definition->pagination('listUsers', Pagination::page(
    pageParameter: 'page',
    perPageParameter: 'per_page',
    items: 'data.users',
    totalPages: 'meta.pages',
));
```

Pagination rules accept an exact operation ID or a `*` pattern. Patterns skip
operations whose source shape does not fit, but must match at least one; exact
rules report incompatible operations. Item paths are relative to the original
response body, not an envelope selected for the request's DTO.

If a provider returns a separate successful status for an empty result, use
`emptyOn` to end pagination without reading its body or continuation fields:

```php
$definition->pagination('listContributors', Pagination::linkHeader()->emptyOn(204));
```

Each code must match a selected response. This only changes pagination;
the request's ordinary response DTO remains unchanged.

Use the generated request with the connector's `paginate` method, or call the
request's `paginate` method to retain its precise item type in static analysis:

```php
$users = (new ListUsers)->paginate($cloud)->items();

foreach ($users as $user) {
    // Work with each generated user DTO.
}
```

`Pagination::offset`, `cursor`, `links`, `linkRelations` and `linkHeader` support other protocols.
For example, a cursor API may return the next cursor beside its items:

```php
$definition->pagination('listEvents', Pagination::cursor(
    cursorParameter: 'after',
    perPageParameter: 'limit',
    items: 'events',
    nextCursor: 'next_cursor',
)->perPageLimit(100));
```

For body links, use `Pagination::links(items: 'users', nextLink: 'links.next')`.
For an RFC Link header, use `Pagination::linkHeader(items: 'users')`; its
`nextRelation` and `lastRelation` arguments default to `next` and `last`.
For a body containing an array of `rel` and `href` objects, use:

```php
$definition->pagination('listProducts', Pagination::linkRelations(
    items: 'products',
    links: 'links',
    perPageParameter: 'page_size',
));
```

Only `next` and `last` relations are followed; override `nextRelation` and
`lastRelation` for other names. Body relation names are case-sensitive. An absent
next relation ends pagination, and malformed selected links fail. The source must
declare the link collection and its string `rel` and `href` fields.

Some numbered APIs return links only to indicate that another page exists.
Use `Pagination::page(items: 'products', links: 'links')` to advance the original
request's page parameter while a `next` relation exists. This preserves its filters
and body instead of following the link URL. Set `nextRelation` for another name.
This mode reads only `rel`, cannot be combined with page-count controls, and
does not support pooled pagination.

Body paths accept the same literal-segment arrays as response mappings. Use
`currentPageHeader`, `totalPagesHeader`, `totalResultsHeader`, `nextCursorHeader`,
`nextLinkHeader` or `lastLinkHeader` to read controls from headers instead of the
body. Pagination values use the parameter's declared encoding.

The items path may select a list or a map whose values share an item schema.
Maps cannot contain fixed fields alongside those items. Item iteration yields
values with sequential keys; use the page's response DTO when you need the
original map keys. Apply custom type adapters to individual items, not the
whole collection.

Missing item collections normally fail. For APIs that omit the collection when
it is empty, opt in with `emptyItemsWhenMissing()`. Present null or malformed
values still fail, and continuation controls still determine whether to request
another page. This does not change the ordinary response DTO.

Page and offset strategies without continuation controls stop at an empty page.
Offset pagination requires a page size, supplied by `perPageLimit` in the
definition or on the paginator. Configure `offset` with the query names
`offsetParameter` and `limitParameter`, the `items` path and an optional
`totalResults` path. Page-based APIs can set `firstPage: 0`; `currentPage` requires
`totalPages`. Set `perPageParameter: null` where the provider has no size parameter.

Cursor pagination stops at a missing next field, null or an empty string by
default; zero and false remain valid cursors.
`stopWhen` replaces the terminal values, and `stopWhenMissing(false)` makes a
missing field an error.
For APIs that return a separate continuation flag, pass its body path to
`Pagination::cursor` using `hasMore: 'has_more'`. The flag must be a boolean;
false ends pagination without reading the next cursor.

Link strategies follow provider URLs using Saloon's URI checks and query
replacement. Use `pageParameter: null` for unnumbered links. Pooling requires
independently numbered pages and the provider's last-page information.
Body or plain-header links stop when the next value is missing or null; an empty
URL is invalid. Links may change the path, but must retain the current scheme,
host and port and must not contain user information.

<a name="testing"></a>
## Testing

Test the committed SDK through Saloon's fakes, without live credentials or API
calls. In a Hypervel application test, or a Testbench test with
`SaloonServiceProvider`, supply a response for a generated request and inspect
the DTO and outgoing HTTP request:

```php
use App\Cloud\CloudConnector;
use App\Cloud\Requests\Users\ListUsers;
use Hypervel\Saloon\Http\Auth\TokenAuthenticator;
use Hypervel\Saloon\Http\Faking\MockClient;
use Hypervel\Saloon\Http\Faking\MockResponse;

$cloud = new CloudConnector(new TokenAuthenticator('test-token'));
$mock = new MockClient([
    ListUsers::class => new MockResponse(
        body: '{"data":{"users":[{"id":42,"name":"John"}]}}',
        headers: ['Content-Type' => 'application/json'],
    ),
]);

$response = $cloud->send(new ListUsers, $mock);

$this->assertSame(42, $response->dto()[0]->id);
$this->assertSame('Bearer test-token', $response->toPsrRequest()->getHeaderLine('Authorization'));
$mock->assertSentCount(1);
```

This example assumes the `data.users` response mapping shown above and a list
of user objects. Match fixtures to the provider's real response shape. Test
important request bytes, response conversion, pagination and custom behavior,
including separate connectors with different tenant credentials. See
[Saloon testing](/docs/{{version}}/saloon#testing) for further assertions.

Keep routine SDK tests focused on the committed classes; they do not need to
regenerate the full API. Run static analysis over every generated file and
`hypervel-sdk generate --check path/to/sdk.php` separately after definition,
source or generator changes. Test inherited Data application features in a
bootstrapped Hypervel application with the Data provider; generation itself
needs only Composer autoloading.
