<?php

namespace Infokub\Rest\Validation;

final class SchemaValidator
{
    /**
     * @param array<string, Field> $schema
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function validate(
        array $schema,
        array $data
    ): array {
        $validated = [];

        foreach ($schema as $field => $validator) {
            if (!$validator instanceof Field) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'Schema field "%s" must be an instance of %s.',
                        $field,
                        Field::class
                    )
                );
            }

            $value = $data[$field] ?? null;

            $validated[$field] = $validator->validate(
                $value,
                $field
            );
        }

        return $validated;
    }
}