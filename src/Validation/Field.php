<?php

namespace Infokub\Rest\Validation;

abstract class Field
{
    protected bool $required = false;

    protected array $constraints = [];

    public static function required(): static
    {
        $type = new static();
        $type->required = true;

        return $type;
    }

    public static function optional(): static
    {
        return new static();
    }

    public function validate(mixed $value, string $field): mixed
    {
        if ($value === null) {
            if ($this->required) {
                throw new ValidationError(
                    $field,
                    'This field is required.'
                );
            }

            return null;
        }

        $this->validateType($value, $field);

        foreach ($this->constraints as $constraint) {
            $constraint($value, $field);
        }

        return $value;
    }

    abstract protected function validateType(
        mixed $value,
        string $field
    ): void;
}