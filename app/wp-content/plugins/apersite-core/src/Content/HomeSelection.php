<?php

declare(strict_types=1);

namespace Apersite\Core\Content;

use Apersite\Core\Support\Validator;

final class HomeSelection
{
    public const OPTION = 'apersite_home_featured_items';
    public const MAX_ITEMS = 20;

    /**
     * @return array<int, array{asset_id: string, album_slug: string}>
     */
    public static function get(): array
    {
        return self::sanitize(get_option(self::OPTION, array()));
    }

    /**
     * @param mixed $value
     * @return array<int, array{asset_id: string, album_slug: string}>
     */
    public static function sanitize(mixed $value): array
    {
        if (! is_array($value) || count($value) > self::MAX_ITEMS) {
            return array();
        }

        $result = array();
        $seen = array();
        foreach ($value as $item) {
            if (! is_array($item)) {
                return array();
            }

            $assetId = Validator::assetId($item['asset_id'] ?? '');
            $albumSlug = sanitize_title((string) ($item['album_slug'] ?? ''));
            if ($assetId === '' || isset($seen[$assetId])) {
                return array();
            }

            $seen[$assetId] = true;
            $result[] = array(
                'asset_id' => $assetId,
                'album_slug' => $albumSlug,
            );
        }

        return $result;
    }

    /**
     * @param array<int, array{asset_id: string, album_slug: string}> $items
     */
    public static function update(array $items): bool
    {
        $sanitized = self::sanitize($items);
        if ($items !== array() && $sanitized === array()) {
            return false;
        }

        return update_option(self::OPTION, $sanitized, false);
    }
}
