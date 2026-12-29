<?php

declare(strict_types=1);

namespace Apersite\Core\Media;

use Apersite\Core\Support\Validator;

final class MediaStorage
{
    public static function driver(): MediaStorageDriver
    {
        $name = strtolower(trim((string) getenv('APER_MEDIA_DRIVER')));
        $base = self::baseUrl((string) getenv('APER_MEDIA_PUBLIC_BASE_URL'));

        if ($name === '' || $name === 'local') {
            return new LocalFilesystemDriver($base);
        }
        if ($name === 'r2') {
            return new R2Driver($base);
        }

        return new InvalidMediaStorageDriver($name);
    }

    public static function filterAttachmentUrl(string|false $url, int $postId): string|false
    {
        if (! is_string($url) || $url === '') {
            return $url;
        }
        $key = Validator::storageKey(get_post_meta($postId, '_aper_storage_key', true));

        return $key === '' ? $url : self::driver()->publicUrl($key, $url);
    }

    private static function baseUrl(string $value): string
    {
        return rtrim(trim($value), '/');
    }
}
