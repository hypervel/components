<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;

use function array_unique;
use function array_values;
use function in_array;
use function is_finite;
use function is_float;
use function preg_match;
use function sort;
use function strtolower;

class Pagination
{
    private ?int $perPageLimit = null;

    /** @var null|list<null|bool|float|int|string> */
    private ?array $terminalValues = null;

    private ?bool $stopWhenMissing = null;

    /** @var list<int> */
    private array $emptyStatuses = [];

    private bool $emptyItemsWhenMissing = false;

    /**
     * Describe one pagination protocol before its operation is normalized.
     *
     * @param array<'cursor'|'limit'|'offset'|'page'|'perPage', ?string> $parameters
     * @param list<int|string>|string $items
     * @param array<string, array{header: string}|array{path: list<int|string>|string}> $fields
     */
    private function __construct(
        private readonly PaginationStrategy $strategy,
        private readonly array $parameters,
        private readonly string|array $items,
        private array $fields = [],
        private readonly int $firstPage = 1,
        private readonly string $nextRelation = 'next',
        private readonly string $lastRelation = 'last',
    ) {
    }

    /**
     * Paginate by page number, using counts, a next relation or an empty-page ending.
     *
     * @param list<int|string>|string $items
     * @param null|list<int|string>|string $currentPage
     * @param null|list<int|string>|string $totalPages
     * @param null|list<int|string>|string $links
     */
    public static function page(
        string $pageParameter = 'page',
        ?string $perPageParameter = 'per_page',
        string|array $items = [],
        string|array|null $currentPage = null,
        string|array|null $totalPages = null,
        int $firstPage = 1,
        string|array|null $links = null,
        string $nextRelation = 'next',
    ): self {
        $fields = [];

        if ($currentPage !== null) {
            $fields['currentPage'] = ['path' => $currentPage];
        }

        if ($totalPages !== null) {
            $fields['totalPages'] = ['path' => $totalPages];
        }

        if ($links !== null) {
            $fields['hasNextLink'] = ['path' => $links];
        }

        return new self(PaginationStrategy::Page, ['page' => $pageParameter, 'perPage' => $perPageParameter], $items, $fields, $firstPage, $nextRelation);
    }

    /**
     * Paginate by result offset and limit.
     *
     * @param list<int|string>|string $items
     * @param null|list<int|string>|string $totalResults
     */
    public static function offset(
        string $offsetParameter = 'offset',
        string $limitParameter = 'limit',
        string|array $items = [],
        string|array|null $totalResults = null,
    ): self {
        return new self(
            PaginationStrategy::Offset,
            ['offset' => $offsetParameter, 'limit' => $limitParameter],
            $items,
            $totalResults === null ? [] : ['totalResults' => ['path' => $totalResults]],
        );
    }

    /**
     * Continue using the cursor supplied by each response.
     *
     * @param list<int|string>|string $items
     * @param null|list<int|string>|string $nextCursor
     * @param null|list<int|string>|string $hasMore
     */
    public static function cursor(
        string $cursorParameter = 'cursor',
        ?string $perPageParameter = 'per_page',
        string|array $items = [],
        string|array|null $nextCursor = null,
        string|array|null $hasMore = null,
    ): self {
        $fields = [];

        if ($nextCursor !== null) {
            $fields['nextCursor'] = ['path' => $nextCursor];
        }

        if ($hasMore !== null) {
            $fields['hasMore'] = ['path' => $hasMore];
        }

        return new self(
            PaginationStrategy::Cursor,
            ['cursor' => $cursorParameter, 'perPage' => $perPageParameter],
            $items,
            $fields,
        );
    }

    /**
     * Follow complete continuation URLs from the response body or plain headers.
     *
     * @param list<int|string>|string $items
     * @param null|list<int|string>|string $nextLink
     * @param null|list<int|string>|string $lastLink
     */
    public static function links(
        string|array $items = [],
        string|array|null $nextLink = null,
        string|array|null $lastLink = null,
        ?string $pageParameter = 'page',
        ?string $perPageParameter = 'per_page',
        int $firstPage = 1,
    ): self {
        $fields = [];

        if ($nextLink !== null) {
            $fields['nextLink'] = ['path' => $nextLink];
        }

        if ($lastLink !== null) {
            $fields['lastLink'] = ['path' => $lastLink];
        }

        return new self(PaginationStrategy::Links, ['page' => $pageParameter, 'perPage' => $perPageParameter], $items, $fields, $firstPage);
    }

    /**
     * Follow rel/href records in a response-body link collection.
     *
     * @param list<int|string>|string $items
     * @param list<int|string>|string $links
     */
    public static function linkRelations(
        string|array $items = [],
        string|array $links = 'links',
        ?string $pageParameter = 'page',
        ?string $perPageParameter = 'per_page',
        string $nextRelation = 'next',
        string $lastRelation = 'last',
        int $firstPage = 1,
    ): self {
        return new self(PaginationStrategy::Links, ['page' => $pageParameter, 'perPage' => $perPageParameter], $items, ['links' => ['path' => $links]], $firstPage, $nextRelation, $lastRelation);
    }

    /**
     * Follow pagination relations from the standard Link header.
     *
     * @param list<int|string>|string $items
     */
    public static function linkHeader(
        string|array $items = [],
        ?string $pageParameter = 'page',
        ?string $perPageParameter = 'per_page',
        string $nextRelation = 'next',
        string $lastRelation = 'last',
        int $firstPage = 1,
    ): self {
        return new self(PaginationStrategy::LinkHeader, ['page' => $pageParameter, 'perPage' => $perPageParameter], $items, [], $firstPage, $nextRelation, $lastRelation);
    }

    /**
     * Read the current page number from a response header instead of its body.
     */
    public function currentPageHeader(string $name): static
    {
        $this->fields['currentPage'] = ['header' => $name];

        return $this;
    }

    /**
     * Read the page count from a response header instead of its body.
     */
    public function totalPagesHeader(string $name): static
    {
        $this->fields['totalPages'] = ['header' => $name];

        return $this;
    }

    /**
     * Read the result count from a response header instead of its body.
     */
    public function totalResultsHeader(string $name): static
    {
        $this->fields['totalResults'] = ['header' => $name];

        return $this;
    }

    /**
     * Read the next cursor from a response header instead of its body.
     */
    public function nextCursorHeader(string $name): static
    {
        $this->fields['nextCursor'] = ['header' => $name];

        return $this;
    }

    /**
     * Read the next URL from a plain response header instead of its body.
     */
    public function nextLinkHeader(string $name): static
    {
        $this->fields['nextLink'] = ['header' => $name];

        return $this;
    }

    /**
     * Read the last URL from a plain response header instead of its body.
     */
    public function lastLinkHeader(string $name): static
    {
        $this->fields['lastLink'] = ['header' => $name];

        return $this;
    }

    /**
     * Set the paginator's default page size.
     */
    public function perPageLimit(int $limit): static
    {
        $this->perPageLimit = $limit;

        return $this;
    }

    /**
     * Treat the given successful response statuses as empty terminal pages.
     */
    public function emptyOn(int ...$statuses): static
    {
        $this->emptyStatuses = array_values($statuses);

        return $this;
    }

    /**
     * Read an absent item collection as empty without changing continuation rules.
     */
    public function emptyItemsWhenMissing(bool $empty = true): static
    {
        $this->emptyItemsWhenMissing = $empty;

        return $this;
    }

    /**
     * Stop when the next cursor or body/header continuation equals one of these values.
     */
    public function stopWhen(bool|float|int|string|null ...$values): static
    {
        $this->terminalValues = array_values($values);

        return $this;
    }

    /**
     * Choose whether an absent next cursor or continuation ends pagination.
     */
    public function stopWhenMissing(bool $stop = true): static
    {
        $this->stopWhenMissing = $stop;

        return $this;
    }

    /**
     * Validate and snapshot pagination settings before checking source applicability.
     */
    public function freeze(string $definition): PaginationConfiguration
    {
        $parameters = [];

        foreach ($this->parameters as $role => $name) {
            if ($name === null) {
                continue;
            }

            if ($name === '' || in_array($name, $parameters, true)) {
                throw new InvalidDefinitionException("Pagination parameter names in [{$definition}] must be nonempty and distinct.");
            }

            $parameters[$role] = $name;
        }

        if ($this->firstPage < 0 || ($this->perPageLimit !== null && $this->perPageLimit <= 0)) {
            throw new InvalidDefinitionException("Pagination in [{$definition}] needs a nonnegative first page and a positive page size.");
        }

        if ($this->perPageLimit !== null && ! isset($parameters['perPage']) && ! isset($parameters['limit'])) {
            throw new InvalidDefinitionException("A pagination page size in [{$definition}] requires a per-page or limit parameter.");
        }

        if (isset($this->fields['hasNextLink']) && (isset($this->fields['currentPage']) || isset($this->fields['totalPages']))) {
            throw new InvalidDefinitionException("Next-relation page pagination in [{$definition}] cannot be combined with page-count fields.");
        }

        if (isset($this->fields['links']) && (isset($this->fields['nextLink']) || isset($this->fields['lastLink']))) {
            throw new InvalidDefinitionException("Body link relations in [{$definition}] cannot be combined with nextLink or lastLink fields.");
        }

        $allowedFields = match ($this->strategy) {
            PaginationStrategy::Page => ['hasNextLink', 'currentPage', 'totalPages'],
            PaginationStrategy::Offset => ['totalResults'],
            PaginationStrategy::Cursor => ['nextCursor', 'hasMore'],
            PaginationStrategy::Links => ['links', 'nextLink', 'lastLink'],
            PaginationStrategy::LinkHeader => [],
        };
        $fields = [];

        foreach ($this->fields as $role => $field) {
            if (! in_array($role, $allowedFields, true)) {
                throw new InvalidDefinitionException("Pagination field [{$role}] in [{$definition}] does not apply to [{$this->strategy->name}].");
            }

            if (isset($field['header'])) {
                if (! preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $field['header'])) {
                    throw new InvalidDefinitionException("Invalid pagination header [{$field['header']}] in [{$definition}].");
                }

                $fields[$role] = ['header' => $field['header']];
            } else {
                $fields[$role] = ['path' => BodyPath::normalize($field['path'], $definition)];
            }
        }

        $nextField = match ($this->strategy) {
            PaginationStrategy::Cursor => 'nextCursor',
            PaginationStrategy::Links => isset($fields['links']) ? null : 'nextLink',
            default => null,
        };

        if ($nextField !== null && ! isset($fields[$nextField])) {
            throw new InvalidDefinitionException("Pagination in [{$definition}] requires a [{$nextField}] body path or header.");
        }

        if (isset($fields['currentPage']) && ! isset($fields['totalPages'])) {
            throw new InvalidDefinitionException("A current-page field in [{$definition}] requires a total-pages field.");
        }

        if ($nextField === null && ($this->terminalValues !== null || $this->stopWhenMissing !== null)) {
            throw new InvalidDefinitionException("Pagination termination values in [{$definition}] apply only to cursors and body/header continuation URLs.");
        }

        $terminalValues = $this->terminalValues ?? ($this->strategy === PaginationStrategy::Cursor ? [null, ''] : [null]);

        foreach ($terminalValues as $value) {
            if (is_float($value) && ! is_finite($value)) {
                throw new InvalidDefinitionException("Pagination termination values in [{$definition}] must be finite.");
            }
        }

        $nextRelation = $this->strategy === PaginationStrategy::LinkHeader ? strtolower($this->nextRelation) : $this->nextRelation;
        $lastRelation = $this->strategy === PaginationStrategy::LinkHeader ? strtolower($this->lastRelation) : $this->lastRelation;

        foreach ($this->emptyStatuses as $status) {
            if ($status < 200 || $status >= 300) {
                throw new InvalidDefinitionException("Empty pagination statuses in [{$definition}] must be successful 2xx codes.");
            }
        }

        $emptyStatuses = array_values(array_unique($this->emptyStatuses));
        sort($emptyStatuses, SORT_NUMERIC);

        if (($this->strategy === PaginationStrategy::LinkHeader || isset($fields['links']))
            && ($nextRelation === '' || $lastRelation === '' || $nextRelation === $lastRelation
                || preg_match('/[\x00-\x20\x7F]/', $nextRelation . $lastRelation))) {
            throw new InvalidDefinitionException("Pagination Link relations in [{$definition}] must be distinct, nonempty values without whitespace or control characters.");
        }

        if (isset($fields['hasNextLink']) && ($nextRelation === '' || preg_match('/[\x00-\x20\x7F]/', $nextRelation))) {
            throw new InvalidDefinitionException("Pagination next relation in [{$definition}] must be nonempty without whitespace or control characters.");
        }

        return new PaginationConfiguration(
            $this->strategy,
            $parameters,
            BodyPath::normalize($this->items, $definition),
            $fields,
            $this->firstPage,
            $this->perPageLimit,
            $terminalValues,
            $this->stopWhenMissing ?? true,
            $nextRelation,
            $lastRelation,
            $emptyStatuses,
            $this->emptyItemsWhenMissing,
        );
    }
}
