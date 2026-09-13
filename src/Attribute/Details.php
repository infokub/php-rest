<?php

declare(strict_types=1);

namespace Infokub\Rest\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final class Details
{
    public function __construct(
        public readonly string $name,
        public readonly string $summary = ''
    ) {
    }
}