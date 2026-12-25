<?php

declare(strict_types=1);

namespace Hypervel\Mail\Mailables;

use Hypervel\Support\Traits\Conditionable;

use function array_merge;
use function is_array;

class Content
{
    use Conditionable;

    /**
     * Create a new content definition.
     *
     * @param null|string $view the Blade view that should be rendered for the mailable
     * @param null|string $html The Blade view that should be rendered for the mailable. (Alternative syntax for "view".)
     * @param null|string $text the Blade view that represents the text version of the message
     * @param null|string $markdown the Blade view that represents the Markdown version of the message
     * @param array<string, mixed> $with the message's view data
     * @param null|string $htmlString the pre-rendered HTML of the message
     */
    public function __construct(
        public ?string $view = null,
        public ?string $html = null,
        public ?string $text = null,
        public ?string $markdown = null,
        public array $with = [],
        public ?string $htmlString = null
    ) {
    }

    /**
     * Set the view for the message.
     *
     * @return $this
     */
    public function view(string $view): static
    {
        // @phpstan-ignore assign.propertyType (the application names the view)
        $this->view = $view;

        return $this;
    }

    /**
     * Set the view for the message.
     *
     * @return $this
     */
    public function html(string $view): static
    {
        // @phpstan-ignore argument.type (the application names the view)
        return $this->view($view);
    }

    /**
     * Set the plain text view for the message.
     *
     * @return $this
     */
    public function text(string $view): static
    {
        // @phpstan-ignore assign.propertyType (the application names the view)
        $this->text = $view;

        return $this;
    }

    /**
     * Set the Markdown view for the message.
     *
     * @return $this
     */
    public function markdown(string $view): static
    {
        // @phpstan-ignore assign.propertyType (the application names the view)
        $this->markdown = $view;

        return $this;
    }

    /**
     * Set the pre-rendered HTML for the message.
     *
     * @return $this
     */
    public function htmlString(string $html): static
    {
        $this->htmlString = $html;

        return $this;
    }

    /**
     * Add a piece of view data to the message.
     *
     * @param array<string, mixed>|string $key
     * @return $this
     */
    public function with(array|string $key, mixed $value = null): static
    {
        if (is_array($key)) {
            $this->with = array_merge($this->with, $key);
        } else {
            $this->with[$key] = $value;
        }

        return $this;
    }
}
