<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

enum ResponseDecoder
{
    case Json;
    case JsonLines;
    case Text;
    case Xml;
    case Stream;
    case None;
}
