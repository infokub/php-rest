<?php

namespace Infokub\Rest\Validation;

final class ArrayField extends Field
{
    public function __construct(
        private readonly ?Field $itemField = null,
    ) {
    }

    public static function required(
        ?Field $itemField = null
    ): static {
        $field = new static($itemField);
        $field->required = true;

        return $field;
    }

    public static function optional(
        ?Field $itemField = null
    ): static {
        return new static($itemField);
    }

    protected function validateType(
        mixed $value,
        string $field
    ): void {
        if (!is_array($value)) {
            throw new ValidationError(
                $field,
                'This field must be an array.'
            );
        }
    }

    public function validate(
        mixed $value,
        string $field
    ): mixed {
        $value = parent::validate($value, $field);

        if ($value === null || $this->itemField === null) {
            return $value;
        }

        $validated = [];

        foreach ($value as $index => $item) {
            $validated[] = $this->itemField->validate(
                $item,
                sprintf('%s[%s]', $field, $index)
            );
        }

        return $validated;
    }
	
	public function itemField(): ?Field
	{
		return $this->itemField;
	}
}