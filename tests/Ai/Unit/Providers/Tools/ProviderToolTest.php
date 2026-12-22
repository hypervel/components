<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Unit\Providers\Tools;

use Hypervel\Ai\Providers\Tools\FileSearch;
use Hypervel\Ai\Providers\Tools\WebFetch;
use Hypervel\Ai\Providers\Tools\WebSearch;
use Hypervel\Tests\TestCase;

class ProviderToolTest extends TestCase
{
    public function testSearchToolsReindexFilteredDomainsAndStoreIds(): void
    {
        $domains = [1 => 'hypervel.org', 3 => 'php.net'];

        foreach ([new WebSearch(allowedDomains: $domains), new WebFetch(allowedDomains: $domains)] as $tool) {
            $this->assertSame(['hypervel.org', 'php.net'], $tool->allowedDomains);
            $this->assertSame(['example.com'], $tool->allow([2 => 'example.com'])->allowedDomains);
        }

        $this->assertSame(['store_1'], (new FileSearch([2 => 'store_1']))->ids());
    }
}
