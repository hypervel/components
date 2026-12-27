<?php

declare(strict_types=1);

namespace Hypervel\Tests\Data\Normalizers\JsonNormalizerTest;

use Hypervel\Data\Exceptions\CannotCreateData;
use Hypervel\Tests\Data\Fixtures\MultiData;
use Hypervel\Tests\Data\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class JsonNormalizerTest extends TestCase
{
    public function testCanCreateADataObjectFromJson(): void
    {
        $originalData = new MultiData('Hello', 'World');

        $createdData = MultiData::from($originalData->toJson());

        $this->assertEquals($originalData->all(), $createdData->all());
    }

    #[DataProvider('unreadableValues')]
    public function testWontCreateADataObjectFromAValueThatIsNotAJsonObject(mixed $value): void
    {
        $this->expectException(CannotCreateData::class);

        MultiData::from($value);
    }

    /**
     * Supply invalid JSON inputs.
     */
    public static function unreadableValues(): iterable
    {
        yield "won't create a data object from a regular string" => ['Hello World'];
        yield "won't create a data object from an integer" => [1234];
        yield "won't create a data object from a string containing only an integer" => ['1234'];
    }
}
