<?php

namespace App\Http;

use Illuminate\Validation\ValidationException;

final class ProductUnits
{
    public static function conversions(object|string|null $value): array
    {
        if (is_object($value)) {
            return (array) $value;
        }
        if (is_string($value)) {
            return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        }

        return [];
    }

    public static function factor(string $unit, string $baseUnit, array $conversions, string $field): int|float
    {
        if ($unit === $baseUnit) {
            return 1;
        }
        if (! array_key_exists($unit, $conversions)) {
            throw ValidationException::withMessages([$field => "The {$unit} unit is not configured for this product."]);
        }

        return (float) $conversions[$unit];
    }

    public static function quantity(int|float|string $quantity, int|float $factor): int|float
    {
        $converted = round((float) $quantity * (float) $factor, 3);

        return $converted === (float) (int) $converted ? (int) $converted : $converted;
    }

    public static function validateConversions(array $conversions, string $baseUnit, string $field): void
    {
        foreach ($conversions as $unit => $factor) {
            if (! is_string($unit) || preg_match('/\A[a-z][a-z0-9_-]{0,23}\z/', $unit) !== 1
                || $unit === $baseUnit || ! is_numeric($factor) || (float) $factor <= 1
                || (float) $factor > 1000000 || round((float) $factor, 3) !== (float) $factor
                || ($baseUnit === 'piece' && floor((float) $factor) !== (float) $factor)) {
                throw ValidationException::withMessages([
                    $field => 'Each package unit must have a unique lowercase name and a valid base-unit quantity.',
                ]);
            }
        }
    }
}
