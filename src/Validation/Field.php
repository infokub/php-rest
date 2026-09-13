<?php

declare(strict_types=1);

namespace Infokub\Rest\Validation;

abstract class Field
{
    protected bool $required = false;

    protected array $constraints = [];

    protected ?string $description = null;

    public static function required(): static
    {
        $field = new static();
        $field->required = true;

        return $field;
    }

    public static function optional(): static
    {
        return new static();
    }

    public function description(string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function isRequired(): bool
    {
        return $this->required;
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

        $value = $this->normalize($value, $field);

        $this->validateType($value, $field);

        foreach ($this->constraints as $constraint) {
            $constraint($value, $field);
        }

        return $value;
    }

    protected function normalize(
        mixed $value,
        string $field
    ): mixed {
        return $value;
    }

    abstract protected function validateType(
        mixed $value,
        string $field
    ): void;
}