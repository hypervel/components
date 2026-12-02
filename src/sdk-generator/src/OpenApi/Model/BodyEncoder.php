<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

enum BodyEncoder
{
    case Json;
    case Text;
    case Xml;
    case Stream;
    case Form;
    case Multipart;
}
