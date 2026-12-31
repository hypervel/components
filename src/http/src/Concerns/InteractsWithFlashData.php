<?php

declare(strict_types=1);

namespace Hypervel\Http\Concerns;

use ArgumentCountError;
use Hypervel\Database\Eloquent\Model;

use function func_num_args;

trait InteractsWithFlashData
{
    /**
     * Retrieve an old input item.
     */
    public function old(?string $key = null, mixed $default = null): mixed
    {
        // @phpstan-ignore argument.type (a model default is given with a key)
        $default = $default instanceof Model ? $default->getAttribute($key) : $default;

        return $this->hasSession() ? $this->session()->getOldInput($key, $default) : $default;
    }

    /**
     * Flash the input for the current request to the session.
     */
    public function flash(): void
    {
        $this->session()->flashInput($this->input());
    }

    /** @param array<int, string>|string $keys */
    public function flashOnly(array|string $keys): void
    {
        if (func_num_args() !== 1) {
            throw new ArgumentCountError('Pass one name or one array of names to flashOnly().');
        }

        $this->session()->flashInput($this->only($keys));
    }

    /** @param array<int, string>|string $keys */
    public function flashExcept(array|string $keys): void
    {
        if (func_num_args() !== 1) {
            throw new ArgumentCountError('Pass one name or one array of names to flashExcept().');
        }

        $this->session()->flashInput($this->except($keys));
    }

    /**
     * Flush all of the old input from the session.
     */
    public function flush(): void
    {
        $this->session()->flashInput([]);
    }
}
