<?php

declare(strict_types=1);

namespace Apersite\Core\Cli;

use Apersite\Core\Comments\CommentManager;

final class CommentCommand
{
    /**
     * Read-only search of canonical comments.
     *
     * ## OPTIONS
     *
     * [--scope=<scope>]
     * [--status=<status>]
     * [--asset-id=<asset-id>]
     * [--contains=<text>]
     * [--ids=<ids>]
     * [--limit=<number>]
     */
    public function search(array $args, array $assocArgs): void
    {
        unset($args);
        try {
            $rows = CommentManager::search(
                array(
                    'scope' => $assocArgs['scope'] ?? 'all',
                    'status' => $assocArgs['status'] ?? 'all',
                    'asset_id' => $assocArgs['asset-id'] ?? '',
                    'contains' => $assocArgs['contains'] ?? '',
                    'ids' => $assocArgs['ids'] ?? array(),
                    'limit' => $assocArgs['limit'] ?? 100,
                )
            );
            \WP_CLI::log((string) wp_json_encode(array('count' => count($rows), 'comments' => $rows), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }

    /**
     * Freeze exact IDs and their current digest into an immutable plan file.
     *
     * ## OPTIONS
     *
     * --ids=<ids>
     * [--action=<action>]
     * --reason=<reason>
     * --file=<path>
     * [--allow-purge]
     */
    public function plan(array $args, array $assocArgs): void
    {
        unset($args);
        try {
            $plan = CommentManager::createPlan(
                explode(',', (string) ($assocArgs['ids'] ?? '')),
                (string) ($assocArgs['action'] ?? 'trash'),
                (string) ($assocArgs['reason'] ?? ''),
                isset($assocArgs['allow-purge'])
            );
            $path = (string) ($assocArgs['file'] ?? '');
            if ($path === '') {
                throw new \InvalidArgumentException('--file is required.');
            }
            self::writePlan($path, $plan);
            \WP_CLI::success("Frozen {$plan['expected_count']} exact comment IDs in {$path}; plan_id={$plan['plan_id']}");
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }

    /**
     * Apply an exact frozen plan, then reconcile and audit every ID.
     *
     * ## OPTIONS
     *
     * --file=<path>
     * [--confirm-purge]
     */
    public function apply(array $args, array $assocArgs): void
    {
        unset($args);
        try {
            $path = (string) ($assocArgs['file'] ?? '');
            if ($path === '' || ! is_readable($path)) {
                throw new \InvalidArgumentException('A readable --file is required.');
            }
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new \InvalidArgumentException('Plan JSON must be an object.');
            }
            $result = CommentManager::apply($decoded, isset($assocArgs['confirm-purge']));
            \WP_CLI::log((string) wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            \WP_CLI::success('Comment plan applied and reconciled.');
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $plan
     */
    private static function writePlan(string $path, array $plan): void
    {
        $directory = dirname($path);
        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new \RuntimeException('Plan directory must already exist and be writable.');
        }
        if (file_exists($path)) {
            throw new \RuntimeException('Refusing to overwrite an existing plan file.');
        }
        $temporary = $path . '.tmp-' . wp_generate_password(8, false, false);
        $json = (string) wp_json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        if (file_put_contents($temporary, $json, LOCK_EX) !== strlen($json) || ! rename($temporary, $path)) {
            if (file_exists($temporary)) {
                unlink($temporary);
            }
            throw new \RuntimeException('Unable to write the plan atomically.');
        }
    }
}
