<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Resources;

use LogicException;
use Pdp\Rules as PublicSuffixRules;
use Pdp\TopLevelDomains;

final readonly class LoadedDomainResource
{
    public function __construct(
        public DomainResource $resource,
        public string $path,
        public string $identity,
        public string $version,
        public PublicSuffixRules|TopLevelDomains $data,
    ) {
        if (
            ($this->resource === DomainResource::PublicSuffixList
                && ! $this->data instanceof PublicSuffixRules)
            || ($this->resource === DomainResource::TopLevelDomainList
                && ! $this->data instanceof TopLevelDomains)
        ) {
            throw new LogicException(
                'The parsed data does not match its domain resource.',
            );
        }
    }
}
