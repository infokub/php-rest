<?php

namespace Infokub\Rest\Validation;

use DateTimeImmutable;
use DateTimeInterface;
use Exception;

final class DateField extends Field
{
    protected function validateType(
        mixed $value,
        string $field
    ): void {
        if (!is_string($value)) {
            throw new ValidationError(
                $field,
                'This field must be a date string.'
            );
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $value
        );

        $errors = DateTimeImmutable::getLastErrors();

        if (
            $date === false ||
            ($errors !== false && (
                $errors['warning_count'] > 0 ||
                $errors['error_count'] > 0
            )) ||
            $date->format('Y-m-d') !== $value
        ) {
            throw new ValidationError(
                $field,
                'This field must be a valid date in YYYY-MM-DD format.'
            );
        }
    }

    public function min(string|DateTimeInterface $value): static
    {
        $date = $this->parseDate($value);

        $this->constraints[] = static function (
            mixed $fieldValue,
            string $field
        ) use ($date): void {
            $current = DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $fieldValue
            );

            if ($current < $date) {
                throw new ValidationError(
                    $field,
                    'This date is too early.'
                );
            }
        };

        return $this;
    }

    public function max(string|DateTimeInterface $value): static
    {
        $date = $this->parseDate($value);

        $this->constraints[] = static function (
            mixed $fieldValue,
            string $field
        ) use ($date): void {
            $current = DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $fieldValue
            );

            if ($current > $date) {
                throw new ValidationError(
                    $field,
                    'This date is too late.'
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

    private function parseDate(
        string|DateTimeInterface $value
    ): DateTimeInterface {
        if ($value instanceof DateTimeInterface) {
            return $value;
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $value
        );

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new Exception(
                sprintf('Invalid date constraint: %s', $value)
            );
        }

        return $date;
    }
}