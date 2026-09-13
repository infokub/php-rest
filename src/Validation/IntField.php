<?php

namespace Infokub\Rest\Validation;

final class IntField extends Field
{
    protected function normalize(
        mixed $value,
        string $field
    ): mixed {
        if (
            is_string($value)
            && filter_var($value, FILTER_VALIDATE_INT) !== false
        ) {
            return (int) $value;
        }

        return $value;
    }

    protected function validateType(
        mixed $value,
        string $field
    ): void {
        if (!is_int($value)) {
            throw new ValidationError(
                $field,
                'This field must be an integer.'
            );
        }
    }

    public function min(int $value): static
    {
        $this->constraints[] = static function (
            mixed $fieldValue,
            string $field
        ) use ($value): void {
            if ($fieldValue < $value) {
                throw new ValidationError(
                    $field,
                    sprintf(
                        'This field must be greater than or equal to %d.',
                        $value
                    )
                );
            }
        };

        return $this;
    }

    public function max(int $value): static
    {
        $this->constraints[] = static function (
            mixed $fieldValue,
            string $field
        ) use ($value): void {
            if ($fieldValue > $value) {
                throw new ValidationError(
                    $field,
                    sprintf(
                        'This field must be less than or equal to %d.',
                        $value
                    )
                );
            }
        };

        return $this;
    }

    public function in(array $values): static
    {
        $this->constraints[] = static function (
            mixed $fieldValue,
            string $field
        ) use ($values): void {
            if (!in_array($fieldValue, $values, true)) {
                throw new ValidationError(
                    $field,
                    'This field contains an invalid value.'
                );
            }
        };

        return $this;
    }
}