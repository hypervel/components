<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

enum AuthRequirement
{
    case Required;
    case Optional;
    case Public;
}
