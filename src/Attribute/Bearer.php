<?php

declare(strict_types=1);

namespace Infokub\Rest\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final class Bearer
{
    public function __construct(
        public readonly string $handler,
        public readonly ?string $onError = null,
    ) {
    }
}