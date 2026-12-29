<?php

declare(strict_types=1);

namespace Apersite\Core\Support;

final class Validator
{
    public const MAX_ORDERED_ASSETS = 1000;

    public static function assetId(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $value = strtolower(trim($value));

        return preg_match('/^[a-f0-9]{64}$/', $value) === 1 ? $value : '';
    }

    public static function canonicalAssetList(mixed $value): string
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (! is_array($decoded)) {
                return '';
            }
            $value = $decoded;
        }

        if (! is_array($value) || count($value) > self::MAX_ORDERED_ASSETS) {
            return '';
        }

        $result = array();
        foreach ($value as $candidate) {
            $assetId = self::assetId($candidate);
            if ($assetId === '' || isset($result[$assetId])) {
                return '';
            }
            $result[$assetId] = $assetId;
        }

        return (string) wp_json_encode(array_values($result), JSON_UNESCAPED_SLASHES);
    }

    public static function mediaType(mixed $value): string
    {
        return in_array($value, array('image', 'video'), true) ? (string) $value : '';
    }

    public static function positiveInteger(mixed $value): int
    {
        $integer = absint($value);

        return $integer > 0 ? $integer : 0;
    }

    public static function sourceFilename(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        return sanitize_file_name(basename(str_replace('\\', '/', $value)));
    }

    public static function format(mixed $value): string
    {
        return is_string($value) ? sanitize_key($value) : '';
    }

    public static function storageKey(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $value = trim($value);
        if (
            $value === ''
            || str_contains($value, '://')
            || str_contains($value, '\\')
            || str_starts_with($value, '/')
            || preg_match('/^[A-Za-z0-9._\/-]+$/', $value) !== 1
        ) {
            return '';
        }

        foreach (explode('/', $value) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return '';
            }
        }

        return $value;
    }

    public static function plainText(mixed $value): string
    {
        return is_string($value) ? trim(wp_strip_all_tags($value, false)) : '';
    }
}
