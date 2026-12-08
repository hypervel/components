<?php

declare(strict_types=1);

namespace Hypervel\Contracts\View;

use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\Support\MessageProvider;
use Hypervel\Contracts\Support\Renderable;
use Hypervel\Support\HtmlString;
use Stringable;

interface View extends Htmlable, Renderable, Stringable
{
    /**
     * Get the name of the view.
     */
    public function name(): string;

    /**
     * Add a piece of data to the view.
     *
     * @param array<string, mixed>|string $key
     * @return $this
     */
    public function with(string|array $key, mixed $value = null): static;

    /**
     * Add validation errors to the view.
     *
     * @param array<array-key, mixed>|MessageProvider|string $provider
     * @return $this
     */
    public function withErrors(MessageProvider|array|string $provider, string $bag = 'default'): static;

    /**
     * Get the evaluated contents of a given fragment.
     */
    public function fragment(string $fragment): HtmlString;

    /**
     * Get the evaluated contents for a given array of fragments or return all fragments.
     *
     * @param null|array<int, string> $fragments
     */
    public function fragments(?array $fragments = null): string;

    /**
     * Get the evaluated contents of a given fragment if the given condition is true.
     */
    public function fragmentIf(bool $boolean, string $fragment): string|Htmlable;

    /**
     * Get the evaluated contents for a given array of fragments if the given condition is true.
     *
     * @param null|array<int, string> $fragments
     */
    public function fragmentsIf(bool $boolean, ?array $fragments = null): string;

    /**
     * Get the array of view data.
     *
     * @return array<string, mixed>
     */
    public function getData(): array;

    /**
     * Get the data used to render the view.
     *
     * Unlike Laravel, the contract declares this method because response assertions
     * inspect rendering data, including shared values, through the view contract.
     *
     * @return array<string, mixed>
     */
    public function gatherData(): array;

    /**
     * Get the path to the view file.
     */
    public function getPath(): string;
}
