<?php

declare(strict_types=1);

namespace Apersite\Core\Cli;

use Apersite\Core\Demo\SampleImporter;

final class DemoCommand
{
    /** Import or update the Owner-provided local acceptance samples. */
    public function import(array $args, array $assocArgs): void
    {
        unset($args);
        $this->emit(SampleImporter::import($this->source($assocArgs)));
    }

    /** Verify the imported samples and reference graph without writing. */
    public function verify(array $args, array $assocArgs): void
    {
        unset($args);
        $this->emit(SampleImporter::verify($this->source($assocArgs)));
    }

    /** @param array<string, mixed> $assocArgs */
    private function source(array $assocArgs): string
    {
        $source = $assocArgs['source'] ?? '';
        if (! is_string($source) || trim($source) === '') {
            \WP_CLI::error('The --source argument is required.');
        }

        return $source;
    }

    /** @param array<string, mixed>|\WP_Error $result */
    private function emit(array|\WP_Error $result): void
    {
        if (is_wp_error($result)) {
            \WP_CLI::error($result->get_error_message());
        }

        \WP_CLI::line((string) wp_json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
