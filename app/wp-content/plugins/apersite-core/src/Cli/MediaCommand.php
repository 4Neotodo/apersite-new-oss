<?php

declare(strict_types=1);

namespace Apersite\Core\Cli;

use Apersite\Core\Media\MediaStorage;
use Apersite\Core\Support\Validator;

final class MediaCommand
{
    /** Show the active public media driver without exposing credentials. */
    public function status(array $args, array $assocArgs): void
    {
        unset($args, $assocArgs);
        \WP_CLI::line((string) wp_json_encode(MediaStorage::driver()->status(), JSON_UNESCAPED_SLASHES));
    }

    /** Resolve one exact object key through the active public driver. */
    public function resolve(array $args, array $assocArgs): void
    {
        $key = Validator::storageKey($args[0] ?? '');
        if ($key === '') {
            \WP_CLI::error('A valid exact object key is required.');
        }
        $native = isset($assocArgs['native']) ? (string) $assocArgs['native'] : '';
        \WP_CLI::line(MediaStorage::driver()->publicUrl($key, $native));
    }
}
