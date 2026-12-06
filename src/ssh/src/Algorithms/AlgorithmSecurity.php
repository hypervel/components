<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Algorithms;

enum AlgorithmSecurity: string
{
    case Modern = 'modern';
    case Legacy = 'legacy';
    case Insecure = 'insecure';
}
