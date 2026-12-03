<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Keys;

enum EcdsaCurve: string
{
    case Nistp256 = 'nistp256';
    case Nistp384 = 'nistp384';
    case Nistp521 = 'nistp521';
}
