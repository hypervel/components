<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

enum ValueCodec
{
    case Json;
    case Text;
    case Raw;
    case Style;
    case Rack;
}
