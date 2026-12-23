<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use WeakMap;

/**
 * The work that the models of one collection share while the collection is converted to an array.
 *
 * A pass lives in the coroutine's context for the length of the outermost conversion. The methods
 * that convert a model keep Laravel's signatures, so a pass cannot be handed to them as an argument.
 *
 * What a pass holds is not refreshed while it runs. Only code that runs inside the pass, such as
 * an accessor or a resource's toArray(), could change it there, and that is not supported.
 *
 * @internal
 */
class SerializationPass implements NonCopyableContext
{
    private const string CONTEXT_KEY = '__database.model.serialization_pass';

    /**
     * Whether dates are created by the default factory, in UTC, with no test clock.
     */
    public ?bool $createsDefaultDates = null;

    /**
     * Whether dates are created by the default factory, in a zone other than UTC, with no test clock.
     */
    public ?bool $createsDefaultZoneDates = null;

    /**
     * Whether each connection stores dates in the standard format, keyed by connection name.
     *
     * Models without a connection name are left out: they follow the default connection,
     * which DB::usingConnection() can change within a pass.
     *
     * @var array<string, bool>
     */
    public array $standardDateFormats = [];

    /**
     * Whether each model class is ignoring its timestamps, keyed by class name.
     *
     * @var array<class-string, bool>
     */
    public array $ignoresTimestamps = [];

    /**
     * The arrays of the related models that have been converted.
     *
     * A WeakMap keeps no model alive and cannot confuse two models, as reused object ids could.
     *
     * @var WeakMap<Model, array<array-key, mixed>>
     */
    public WeakMap $related;

    /**
     * Whether related models are being converted ahead of their parents.
     *
     * A collection converted from inside that leaves each model to convert itself. The parents are not
     * guarded yet, so a related model that converts them would otherwise be converted again without end.
     */
    public bool $convertsRelatedModels = false;

    /**
     * The number of passes running in this worker.
     *
     * This is only a hint that lets a model converted outside any pass skip the context lookup;
     * the pass itself always comes from the calling coroutine's context. It needs no flushState():
     * run() returns it to zero, and a count that is too high costs one lookup and changes no result.
     */
    private static int $running = 0;

    /**
     * Create a new serialization pass.
     */
    public function __construct()
    {
        $this->related = new WeakMap;
    }

    /**
     * Get the pass running in the current coroutine.
     */
    public static function current(): ?self
    {
        return self::$running > 0 ? CoroutineContext::get(self::CONTEXT_KEY) : null;
    }

    /**
     * Run the callback with the current coroutine's pass, starting one when none is running.
     *
     * @template TReturn
     *
     * @param callable(self): TReturn $callback
     * @return TReturn
     */
    public static function run(callable $callback): mixed
    {
        if (($pass = self::current()) !== null) {
            return $callback($pass);
        }

        CoroutineContext::set(self::CONTEXT_KEY, $pass = new self);
        ++self::$running;

        try {
            return $callback($pass);
        } finally {
            --self::$running;
            CoroutineContext::forget(self::CONTEXT_KEY);
        }
    }
}
