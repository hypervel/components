<?php

namespace ModelPropertyMutatorAndCasting;

use Hypervel\Database\Eloquent\Casts\Attribute;

class Address
{
    public function __construct(
        public string $lineOne,
        public string $lineTwo,
    ) {}
}

class ModelPropertyMutatorAndCastingInClass extends \Hypervel\Database\Eloquent\Model
{
    /**
     * @return Attribute<Address,Address>
     */
    protected function address(): Attribute
    {
        return Attribute::make(
            // @TODO: Restore the array hint once PHPStan preserves explicit mixed when intersecting equal arrays.
            get: fn(mixed $value, $attributes) => new Address(
                $attributes['address_line_one'],
                $attributes['address_line_two'],
            ),
            set: fn(Address $value) => [
                'address_line_one' => $value->lineOne,
                'address_line_two' => $value->lineTwo,
            ],
        );
    }
}
