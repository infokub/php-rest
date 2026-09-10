<?php

namespace Infokub\Rest\Validation;

use RuntimeException;

final class ValidationError extends RuntimeException
{
    public function __construct(
        public readonly string $field,
        public readonly string $reason,
    ) {
        parent::__construct(
            sprintf('%s: %s', $field, $reason)
        );
    }
}