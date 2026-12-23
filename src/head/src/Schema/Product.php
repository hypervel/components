<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Head\SchemaType;

#[SchemaType('Product')]
class Product extends SchemaObject
{
    /**
     * Set the product name.
     */
    public function name(string $name): static
    {
        return $this->set('name', $name);
    }

    /**
     * Set the product description.
     */
    public function description(string $description): static
    {
        return $this->set('description', $description);
    }

    /**
     * Set the product images.
     *
     * @param array<int, ImageObject|SchemaReference|string>|ImageObject|SchemaReference|string $image
     */
    public function image(string|ImageObject|SchemaReference|array $image): static
    {
        return $this->set('image', $image);
    }

    /**
     * Set the product stock-keeping unit.
     */
    public function sku(string $sku): static
    {
        return $this->set('sku', $sku);
    }

    /**
     * Set the product brand.
     */
    public function brand(Brand|Organization|SchemaReference $brand): static
    {
        return $this->set('brand', $brand);
    }

    /**
     * Set the product offers.
     *
     * @param array<int, Offer>|Offer $offers
     */
    public function offers(Offer|array $offers): static
    {
        return $this->set('offers', $offers);
    }

    /**
     * Set the product global trade item number.
     *
     * @param string $gtin a GTIN-8, -12, -13 or -14 digit string, or a GS1 Digital Link URL
     */
    public function gtin(string $gtin): static
    {
        return $this->set('gtin', $gtin);
    }

    /**
     * Set the product GTIN-8.
     */
    public function gtin8(string $gtin): static
    {
        return $this->set('gtin8', $gtin);
    }

    /**
     * Set the product GTIN-12.
     */
    public function gtin12(string $gtin): static
    {
        return $this->set('gtin12', $gtin);
    }

    /**
     * Set the product GTIN-13.
     */
    public function gtin13(string $gtin): static
    {
        return $this->set('gtin13', $gtin);
    }

    /**
     * Set the product GTIN-14.
     */
    public function gtin14(string $gtin): static
    {
        return $this->set('gtin14', $gtin);
    }

    /**
     * Set the product manufacturer part number.
     */
    public function mpn(string $mpn): static
    {
        return $this->set('mpn', $mpn);
    }

    /**
     * Set the product categories.
     *
     * @param array<int, SchemaObject|SchemaReference|string>|SchemaObject|SchemaReference|string $category
     */
    public function category(string|SchemaObject|SchemaReference|array $category): static
    {
        return $this->set('category', $category);
    }
}
