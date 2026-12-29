<?php

declare(strict_types=1);

namespace Apersite\Core\Cli;

use Apersite\Core\Content\MusicPackage;
use Throwable;

/** Local, explicit music migration operations; never creates/uploads attachments. */
final class MusicCommand
{
    /** Validate exact package files and audio bytes. No target writes. */
    public function validate(array $args, array $assocArgs): void
    {
        $this->run(function () use ($args, $assocArgs): array {
            $this->options($assocArgs, array());
            return (new MusicPackage())->validate($this->directory($args));
        });
    }

    /** Read target and write only the local, reviewable package/plan.json. */
    public function plan(array $args, array $assocArgs): void
    {
        $this->run(function () use ($args, $assocArgs): array {
            $this->options($assocArgs, array());
            return (new MusicPackage())->savePlan($this->directory($args));
        });
    }

    /** Apply the exact reviewed plan: --apply --plan-sha256=<digest>. */
    public function apply(array $args, array $assocArgs): void
    {
        $this->run(function () use ($args, $assocArgs): array {
            $this->options($assocArgs, array('apply', 'plan-sha256'));
            $this->explicit($assocArgs, 'apply');
            return (new MusicPackage())->apply($this->directory($args), (string) ($assocArgs['plan-sha256'] ?? ''));
        });
    }

    /** Export active playlist plus byte-verified uploads into a new directory. */
    public function export(array $args, array $assocArgs): void
    {
        $this->run(function () use ($args, $assocArgs): array {
            $this->options($assocArgs, array('export'));
            $this->explicit($assocArgs, 'export');
            return (new MusicPackage())->export($this->directory($args));
        });
    }

    /** Review rollback, or explicitly execute with --apply and journal digest. */
    public function rollback(array $args, array $assocArgs): void
    {
        $this->run(function () use ($args, $assocArgs): array {
            $this->options($assocArgs, array('journal', 'journal-sha256', 'apply'));
            $package = new MusicPackage();
            $directory = $this->directory($args);
            $journal = (string) ($assocArgs['journal'] ?? '');
            $digest = (string) ($assocArgs['journal-sha256'] ?? '');
            if (array_key_exists('apply', $assocArgs)) {
                $this->explicit($assocArgs, 'apply');
                return $package->rollback($directory, $journal, $digest);
            }
            return $package->rollbackPlan($directory, $journal, $digest);
        });
    }

    private function run(callable $operation): void
    {
        try {
            $result = $operation();
            \WP_CLI::line((string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            if (isset($result['status']) && $result['status'] !== 'applied') {
                \WP_CLI::error('Music operation did not complete; preserve the emitted journal and inspect its readback before recovery.');
            }
        } catch (Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }

    private function directory(array $args): string
    {
        if (count($args) !== 1 || ! is_string($args[0]) || $args[0] === '' || str_contains($args[0], '://')) {
            throw new \RuntimeException('Supply exactly one operator-selected local package directory, never a URL.');
        }
        return $args[0];
    }

    private function options(array $options, array $allowed): void
    {
        foreach (array_keys($options) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new \RuntimeException('Unknown music operation option: ' . $key);
            }
        }
    }

    private function explicit(array $options, string $flag): void
    {
        if (($options[$flag] ?? null) !== true) {
            throw new \RuntimeException('This operation requires explicit --' . $flag . '.');
        }
    }
}
