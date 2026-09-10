<?php

namespace Infokub\Rest\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final class PATCH
{
    public function __construct(
        public readonly string $path
    ) {
    }
}