<?php

declare(strict_types=1);

namespace OCA\Assinafy\Domain;

use OCA\Assinafy\Exception\AssinafyException;

final class Quote
{
    /** @param array<array-key, mixed> $estimate */
    public static function fingerprint(array $estimate): string
    {
        if (
            !is_bool($estimate['has_sufficient_resources'] ?? null)
            || !is_int($estimate['documents'] ?? null)
            || !is_bool($estimate['needs_extra_document'] ?? null)
            || !is_array($estimate['breakdown'] ?? null)
            || !array_is_list($estimate['breakdown'])
        ) {
            throw new AssinafyException('Assinafy returned an invalid cost estimate.', 502, 'invalid_response');
        }

        $extra = self::number($estimate['extra_document_cost'] ?? null);
        $breakdown = [];
        foreach ($estimate['breakdown'] as $line) {
            if (
                !is_array($line)
                || !is_string($line['code'] ?? null)
                || !is_string($line['name'] ?? null)
                || !is_int($line['quantity'] ?? null)
            ) {
                throw new AssinafyException('Assinafy returned an invalid cost estimate.', 502, 'invalid_response');
            }
            $breakdown[] = [
                $line['code'],
                $line['name'],
                self::number($line['quantity']),
                self::number($line['cost'] ?? null),
                self::number($line['unit_cost'] ?? null),
            ];
        }
        sort($breakdown);

        $payload = [
            self::number($estimate['documents']),
            self::number($estimate['total_credits'] ?? null),
            self::number($estimate['credits'] ?? null),
            $estimate['needs_extra_document'],
            $estimate['needs_extra_document'] ? $extra : 0,
            $breakdown,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function number(mixed $value): float
    {
        if (!is_int($value) && !is_float($value) || !is_finite((float) $value) || $value < 0) {
            throw new AssinafyException('Assinafy returned an invalid cost estimate.', 502, 'invalid_response');
        }

        return (float) $value;
    }
}
