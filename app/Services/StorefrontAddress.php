<?php

namespace App\Services;

final class StorefrontAddress
{
    public static function rules(?string $parent = null): array
    {
        $required = $parent === null ? 'required' : 'required_with:'.$parent;
        $prefix = $parent === null ? '' : $parent.'.';

        return [
            $prefix.'recipient' => [$required, 'string', 'max:120'],
            $prefix.'phone' => [$required, 'string', 'regex:/^[0-9+ ()-]{7,24}$/', function ($attribute, $value, $fail): void {
                $digits = preg_replace('/\D/', '', $value);
                if (strlen($digits) < 7 || strlen($digits) > 15) {
                    $fail('Enter a valid delivery phone number.');
                }
            }],
            $prefix.'address_line' => [$required, 'string', 'max:250'],
            $prefix.'zone_id' => [$required, 'integer', 'min:1'],
        ];
    }
}
