<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

enum ReferenceKind
{
    case OpenApi;
    case Schema;
    case PathItem;
    case Operation;
    case Parameter;
    case RequestBody;
    case Response;
    case Header;
    case Callback;
    case SecurityScheme;
    case Link;
    case Example;
    case MediaType;
    case Encoding;
}
