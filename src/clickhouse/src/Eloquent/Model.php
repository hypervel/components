<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Eloquent;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Builder as BaseBuilder;
use Hypervel\Database\Eloquent\HasBuilder;
use Hypervel\Database\Eloquent\Model as BaseModel;
use LogicException;

use function explode;
use function in_array;

class Model extends BaseModel
{
    /** @use HasBuilder<Builder<static>> */
    use HasBuilder;

    // @phpstan-ignore hypervel.legacyModelProperty (#[WithoutIncrementing] would override a subclass's $incrementing = true)
    public bool $incrementing = false;

    // @phpstan-ignore hypervel.legacyModelProperty (#[Table] would override a subclass's $keyType = 'int')
    protected string $keyType = 'string';

    protected ?string $insertTable = null;

    protected static string $builder = Builder::class;

    /**
     * Use the configured ClickHouse connection unless the model selects another.
     */
    public function getConnectionName(): ?string
    {
        return parent::getConnectionName()
            ?? Container::getInstance()->make(Repository::class)->string('clickhouse.default');
    }

    /**
     * Get the separate insert destination, or null to use the model's table.
     */
    public function getInsertTable(): ?string
    {
        return $this->insertTable;
    }

    /**
     * Set the separate insert destination, or restore the model's table with null.
     */
    public function setInsertTable(?string $table): static
    {
        $this->insertTable = $table;

        return $this;
    }

    /**
     * Create a model instance retaining its insert destination.
     */
    public function newInstance(array $attributes = [], bool $exists = false): static
    {
        return parent::newInstance($attributes, $exists)->setInsertTable($this->insertTable);
    }

    /**
     * Normalize storage dates without changing public casts or model attributes.
     *
     * Used by model persistence and the cast-aware bulk insert path.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public function prepareAttributesForDatabase(array $attributes): array
    {
        $casts = $this->getCasts();
        $dates = $this->getDates();

        foreach ($attributes as $key => $value) {
            if ($value === null || $value instanceof Expression) {
                continue;
            }

            $cast = explode(':', $casts[$key] ?? '', 2)[0];

            if (in_array($cast, ['date', 'immutable_date'], true)) {
                $attributes[$key] = $this->asDateTime($value)->format('Y-m-d');
            } elseif (in_array($cast, ['datetime', 'immutable_datetime'], true) || in_array($key, $dates, true)) {
                $attributes[$key] = $this->asDateTime($value)->toImmutable()->utc()->format('Y-m-d\TH:i:s.uP');
            }
        }

        return $attributes;
    }

    /**
     * Prepare insert attributes without changing the model's public values.
     */
    protected function getAttributesForInsert(): array
    {
        return $this->prepareAttributesForDatabase(parent::getAttributesForInsert());
    }

    /**
     * Prepare changed attributes without changing the model's public values.
     */
    protected function getDirtyForUpdate(): array
    {
        return $this->prepareAttributesForDatabase(parent::getDirtyForUpdate());
    }

    /**
     * Insert through the normal model lifecycle using an application-assigned key.
     */
    protected function performInsert(BaseBuilder $query): bool
    {
        if ($this->getIncrementing()) {
            throw new LogicException('ClickHouse does not generate insert IDs. Disable incrementing and assign the key before inserting.');
        }

        return parent::performInsert($query);
    }
}
