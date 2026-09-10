<?php

namespace Infokub\Rest\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final class Headers
{
    public function __construct(
        public readonly array $schema,
        public readonly ?string $onError = null,
    ) {
    }
}