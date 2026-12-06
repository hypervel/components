<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Enums;

enum VisitAction
{
    case Skip;
    case Stop;
    case Remove;
}
