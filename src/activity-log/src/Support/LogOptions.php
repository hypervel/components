<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Support;

use BackedEnum;
use Closure;
use Laravel\SerializableClosure\SerializableClosure;

use function get_object_vars;

class LogOptions
{
    public ?string $logName = null;

    public bool $logEmptyChanges = true;

    public bool $logFillable = false;

    public bool $logOnlyDirty = false;

    public bool $logUnguarded = false;

    /** @var list<string> */
    public array $logAttributes = [];

    /** @var list<string> */
    public array $logExceptAttributes = [];

    /** @var list<string> */
    public array $dontLogIfAttributesChangedOnly = [];

    /** @var list<string> */
    public array $attributeRawValues = [];

    public bool $refreshBeforeLogging = false;

    /** @var null|Closure(string): string */
    public ?Closure $descriptionForEvent = null;

    /**
     * Start configuring model with the default options.
     */
    public static function defaults(): self
    {
        return new self;
    }

    /**
     * Log all attributes on the model.
     */
    public function logAll(): self
    {
        return $this->logOnly(['*']);
    }

    /**
     * Log all attributes that are not listed in $guarded.
     */
    public function logUnguarded(): self
    {
        $this->logUnguarded = true;

        return $this;
    }

    /**
     * Log changes to all the $fillable attributes of the model.
     */
    public function logFillable(): self
    {
        $this->logFillable = true;

        return $this;
    }

    /**
     * Stop logging $fillable attributes of the model.
     */
    public function dontLogFillable(): self
    {
        $this->logFillable = false;

        return $this;
    }

    /**
     * Log only changes that actually changed after the update.
     */
    public function logOnlyDirty(): self
    {
        $this->logOnlyDirty = true;

        return $this;
    }

    /**
     * Only log changes to these specific attributes.
     *
     * @param list<string> $attributes
     */
    public function logOnly(array $attributes): self
    {
        $this->logAttributes = $attributes;

        return $this;
    }

    /**
     * Exclude these attributes from being logged.
     *
     * @param list<string> $attributes
     */
    public function logExcept(array $attributes): self
    {
        $this->logExceptAttributes = $attributes;

        return $this;
    }

    /**
     * Don't trigger an activity if only these attributes changed.
     *
     * @param list<string> $attributes
     */
    public function dontLogIfAttributesChangedOnly(array $attributes): self
    {
        $this->dontLogIfAttributesChangedOnly = $attributes;

        return $this;
    }

    /**
     * Don't store empty logs. Empty logs can occur when you're tracking
     * specific attributes but none of them actually changed.
     */
    public function dontLogEmptyChanges(): self
    {
        $this->logEmptyChanges = false;

        return $this;
    }

    /**
     * Allow storing empty logs.
     */
    public function logEmptyChanges(): self
    {
        $this->logEmptyChanges = true;

        return $this;
    }

    /**
     * Customize log name.
     */
    public function useLogName(BackedEnum|string|null $logName): self
    {
        $this->logName = $logName instanceof BackedEnum ? (string) $logName->value : $logName;

        return $this;
    }

    /**
     * Customize log description using callback.
     *
     * @param Closure(string): string $callback
     */
    public function setDescriptionForEvent(Closure $callback): self
    {
        $this->descriptionForEvent = $callback;

        return $this;
    }

    /**
     * Exclude these attributes from casting.
     *
     * @param list<string> $attributes
     */
    public function useAttributeRawValues(array $attributes): self
    {
        $this->attributeRawValues = $attributes;

        return $this;
    }

    /**
     * Refresh persisted values before logging.
     */
    public function refreshBeforeLogging(): self
    {
        $this->refreshBeforeLogging = true;

        return $this;
    }

    /**
     * Serialize the activity log options.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $data = get_object_vars($this);

        if ($this->descriptionForEvent !== null) {
            $data['descriptionForEvent'] = new SerializableClosure($this->descriptionForEvent);
        }

        return $data;
    }

    /**
     * Restore serialized activity log options.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        foreach ($data as $key => $value) {
            if ($key === 'descriptionForEvent' && $value instanceof SerializableClosure) {
                $value = $value->getClosure();
            }

            $this->{$key} = $value;
        }
    }
}
