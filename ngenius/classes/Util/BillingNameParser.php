<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius\Util;

class BillingNameParser
{
    /**
     * Splits a full billing name into first, middle and last name tokens.
     */
    public function parse(string $billingName): array
    {
        $normalizedName = trim(preg_replace('/\s+/', ' ', $billingName) ?? '');
        if ($normalizedName === '') {
            return [
                'first' => '',
                'middle' => '',
                'last' => '',
            ];
        }

        $parts = array_values(array_filter(explode(' ', $normalizedName), static function ($part) {
            return $part !== '';
        }));

        if (count($parts) === 1) {
            return [
                'first' => $this->truncateToken($parts[0]),
                'middle' => '',
                'last' => '',
            ];
        }

        $first = array_shift($parts);
        $last = array_pop($parts);
        $middle = implode(' ', $parts);

        return [
            'first' => $this->truncateToken($first),
            'middle' => $this->truncateToken($middle),
            'last' => $this->truncateToken($last),
        ];
    }

    private function truncateToken(string $value): string
    {
        $sanitized = preg_replace('/[^A-Za-z0-9 ]/', '', $value) ?? '';
        $sanitized = trim(preg_replace('/\s+/', ' ', $sanitized) ?? '');

        return substr($sanitized, 0, 35);
    }
}


