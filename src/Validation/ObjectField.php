<?php

namespace Infokub\Rest\Validation;

final class ObjectField extends Field
{
    /**
     * @param array<string, Field> $schema
     */
    public function __construct(
        private readonly array $schema = [],
        bool $required = false,
    ) {
        $this->required = $required;
    }

    /**
     * @param array<string, Field> $schema
     */
    public static function required(array $schema = []): static
    {
        return new static(
            schema: $schema,
            required: true
        );
    }

    /**
     * @param array<string, Field> $schema
     */
    public static function optional(array $schema = []): static
    {
        return new static(
            schema: $schema,
            required: false
        );
    }

    protected function validateType(
        mixed $value,
        string $field
    ): void {
        if (!is_array($value)) {
            throw new ValidationError(
                $field,
                'This field must be an object.'
            );
        }
    }

    public function validate(
        mixed $value,
        string $field
    ): mixed {
        $value = parent::validate($value, $field);

        if ($value === null) {
            return null;
        }

        $validator = new SchemaValidator();

        return $validator->validate(
            $this->schema,
            $value
        );
    }
	
	public function schema(): array
	{
		return $this->schema;
	}
}