<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Scout\Fixtures\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Searchable;
use Hypervel\Tenancy\Concerns\TenantScoped;

class TenantScoutDocument extends Model
{
    use Searchable;
    use TenantScoped;

    protected ?string $table = 'tenant_scout_documents';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'title',
        'category',
    ];

    public bool $timestamps = false;

    /**
     * Return the application's searchable document.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => (string) $this->getKey(),
            ...$this->only(['title', 'category']),
        ];
    }

    /**
     * Return the Typesense collection schema.
     *
     * @return array<string, mixed>
     */
    public function typesenseCollectionSchema(): array
    {
        return [
            'fields' => [
                ['name' => 'id', 'type' => 'string'],
                ['name' => 'title', 'type' => 'string'],
                ['name' => 'category', 'type' => 'string', 'facet' => true],
            ],
        ];
    }

    /**
     * Return the Typesense query parameters.
     *
     * @return array<string, mixed>
     */
    public function typesenseSearchParameters(): array
    {
        return [
            'query_by' => 'title',
        ];
    }
}
