<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\Grouping;
use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\Tests\TestCase;
use LogicException;

class GroupingTest extends TestCase
{
    public function testFreezeRetainsPoliciesWithoutExecutingCallbacks(): void
    {
        $resolver = static function (OperationMetadata $operation): ?ResourcePath {
            throw new LogicException('Do not invoke while freezing.');
        };
        $builder = (new Grouping)->allTags()->primaryTag('listPets', 'Pets')->resolveUsing($resolver);
        $configuration = $builder->freeze('/sdk/sdk.php');
        $builder->allTags(false)->primaryTag('listOther', 'Other')->resolveUsing(static fn (): ?ResourcePath => null);

        $this->assertTrue($configuration->allTags);
        $this->assertSame(['listPets' => 'Pets'], $configuration->primaryTags);
        $this->assertSame($resolver, $configuration->resolver);
        $this->assertSame('/sdk/sdk.php', $configuration->definition);
    }

    public function testDuplicatePrimaryTagRulesFailBeforeReadingSources(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Duplicate primary-tag rule for [listPets]');

        (new Grouping)->primaryTag('listPets', 'Pets')->primaryTag('listPets', 'Animals')->freeze('/sdk/sdk.php');
    }
}
