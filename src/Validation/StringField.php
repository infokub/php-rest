<?php

namespace Infokub\Rest\Validation;

final class StringField extends Field
{
    protected function validateType(
        mixed $value,
        string $field
    ): void {
        if (!is_string($value)) {
            throw new ValidationError(
                $field,
                'This field must be a string.'
            );
        }
    }

    public function min(int $length): static
    {
        $this->constraints[] = static function (
            mixed $value,
            string $field
        ) use ($length): void {
            if (strlen($value) < $length) {
                throw new ValidationError(
                    $field,
                    sprintf(
                        'This field must be at least %d characters long.',
                        $length
                    )
                );
            }
        };

        return $this;
    }

    public function max(int $length): static
    {
        $this->constraints[] = static function (
            mixed $value,
            string $field
        ) use ($length): void {
            if (strlen($value) > $length) {
                throw new ValidationError(
                    $field,
                    sprintf(
                        'This field must be at most %d characters long.',
                        $length
                    )
                );
            }
        };

        return $this;
    }

    public function in(array $values): static
    {
        $this->constraints[] = static function (
            mixed $value,
            string $field
        ) use ($values): void {
            if (!in_array($value, $values, true)) {
                throw new ValidationError(
                    $field,
                    'This field contains an invalid value.'
                );
            }
        };

        return $this;
    }
}