<?php

declare(strict_types=1);

namespace Apersite\Core\Cli;

use Apersite\Core\Schema\Migrator;

final class SchemaCommand
{
    /** Show current schema state. */
    public function status(array $args, array $assocArgs): void
    {
        unset($args, $assocArgs);
        $this->emit(Migrator::status());
    }

    /** Apply all pending schema migrations. */
    public function migrate(array $args, array $assocArgs): void
    {
        unset($args, $assocArgs);
        $this->emitResult(Migrator::migrate());
    }

    /** Roll back plugin-owned schema objects while preserving content. */
    public function rollback(array $args, array $assocArgs): void
    {
        unset($args, $assocArgs);
        $this->emitResult(Migrator::rollback());
    }

    /**
     * @param array<string, mixed>|\WP_Error $result
     */
    private function emitResult(array|\WP_Error $result): void
    {
        if (is_wp_error($result)) {
            \WP_CLI::error($result->get_error_message());
        }

        $this->emit($result);
    }

    /**
     * @param array<string, mixed> $value
     */
    private function emit(array $value): void
    {
        \WP_CLI::line((string) wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
