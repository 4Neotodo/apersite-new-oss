<?php

declare(strict_types=1);

namespace Apersite\Core\Comments;

use Apersite\Core\Support\Validator;

final class CommentModel
{
    public const TYPE_MEDIA = 'aper_media_comment';
    public const TYPE_SITE = 'aper_site_comment';

    public static function register(): void
    {
        self::registerMeta('_aper_asset_id', 'string', array(Validator::class, 'assetId'));
        self::registerMeta('_aper_reply_to_id', 'integer', 'absint');
        self::registerMeta('_aper_moderation_reason', 'string', array(Validator::class, 'plainText'));
        self::registerMeta('_aper_fixture_id', 'string', 'sanitize_key');
        self::registerMeta('_aper_fixture_ref', 'string', 'sanitize_key');
    }

    public static function typeForScope(string $scope): string
    {
        return match ($scope) {
            'media' => self::TYPE_MEDIA,
            'site' => self::TYPE_SITE,
            default => '',
        };
    }

    private static function registerMeta(string $key, string $type, callable|string $sanitize): void
    {
        register_meta(
            'comment',
            $key,
            array(
                'type' => $type,
                'single' => true,
                'default' => $type === 'integer' ? 0 : '',
                'sanitize_callback' => $sanitize,
                'auth_callback' => static fn (): bool => current_user_can('moderate_comments'),
                'show_in_rest' => false,
            )
        );
    }
}
