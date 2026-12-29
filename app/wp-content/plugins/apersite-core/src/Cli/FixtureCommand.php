<?php

declare(strict_types=1);

namespace Apersite\Core\Cli;

use Apersite\Core\Fixtures\FixtureRepository;

final class FixtureCommand
{
    /** Load or update the deterministic G2 fixture. */
    public function load(array $args, array $assocArgs): void
    {
        unset($args);
        $this->emitResult(FixtureRepository::load($this->requiredFile($assocArgs)));
    }

    /** Verify the deterministic G2 fixture without writing. */
    public function verify(array $args, array $assocArgs): void
    {
        unset($args);
        $allowUnmigrated = array_key_exists('allow-unmigrated', $assocArgs);
        $this->emitResult(FixtureRepository::verify($this->requiredFile($assocArgs), ! $allowUnmigrated));
    }

    /**
     * @param array<string, mixed> $assocArgs
     */
    private function requiredFile(array $assocArgs): string
    {
        $file = $assocArgs['file'] ?? '';
        if (! is_string($file) || $file === '') {
            \WP_CLI::error('The --file argument is required.');
        }

        return $file;
    }

    /**
     * @param array<string, mixed>|\WP_Error $result
     */
    private function emitResult(array|\WP_Error $result): void
    {
        if (is_wp_error($result)) {
            \WP_CLI::error($result->get_error_message());
        }

        \WP_CLI::line((string) wp_json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
