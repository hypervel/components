<?php

declare(strict_types=1);

namespace Hypervel\Notifications\Slack\BlockKit\Elements;

use Hypervel\Notifications\Slack\Contracts\ElementContract;
use InvalidArgumentException;
use LogicException;

use function is_null;
use function mb_strlen;

class ImageElement implements ElementContract
{
    /**
     * The URL of the image to be displayed.
     *
     * Maximum length for this field is 3000 characters.
     */
    protected string $url;

    /**
     * A plain-text summary of the image. This should not contain any markup.
     */
    protected ?string $altText;

    /**
     * Create a new image element instance.
     */
    public function __construct(string $url, ?string $altText = null)
    {
        if (mb_strlen($url, 'UTF-8') > 3000) {
            throw new InvalidArgumentException('Maximum length for the url field is 3000 characters.');
        }

        $this->url = $url;
        $this->altText = $altText;
    }

    /**
     * Set the alt text for the image.
     */
    public function alt(string $altText): static
    {
        $this->altText = $altText;

        return $this;
    }

    /**
     * Get the instance as an array.
     */
    public function toArray(): array
    {
        if (is_null($this->altText)) {
            throw new LogicException('Alt text is required for an image element.');
        }

        return [
            'type' => 'image',
            'image_url' => $this->url,
            'alt_text' => $this->altText,
        ];
    }
}
