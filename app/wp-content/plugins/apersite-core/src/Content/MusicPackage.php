<?php

declare(strict_types=1);

namespace Apersite\Core\Content;

use RuntimeException;
use Throwable;

/** Independent music package protocol. Never imports attachments or fetches URLs. */
final class MusicPackage
{
    public const SCHEMA = 'apersite-music-package/1.0';
    public const PLAN_SCHEMA = 'apersite-music-plan/1.0';
    public const JOURNAL_SCHEMA = 'apersite-music-journal/1.0';
    private const TRACK_FIELDS = array('id', 'attachment_id', 'title', 'artist', 'artist_exists', 'mime', 'format', 'source_sha256', 'delivery_sha256', 'storage_key', 'relative_path', 'size', 'valid', 'error');
    private $read;
    private $write;
    private bool $wordpressLock;

    /** Injectable read/write boundary keeps tests entirely outside WordPress/DB. */
    public function __construct(?callable $read = null, ?callable $write = null)
    {
        $this->wordpressLock = $read === null && $write === null;
        $this->read = $read ?? static fn (): array => MusicLibrary::snapshot();
        $this->write = $write ?? static function (array $operation): void {
            if ($operation['kind'] === 'playlist') {
                if (($operation['exists'] ?? true) === false && $operation['value'] === array()) {
                    delete_option(MusicLibrary::OPTION);
                    $result = true;
                } else {
                    $result = MusicLibrary::savePlaylist($operation['value']);
                }
            } else {
                $result = wp_update_post(wp_slash(array('ID' => $operation['attachment_id'], 'post_title' => $operation['title'])), true);
                if (! is_wp_error($result)) {
                    if (($operation['artist_exists'] ?? true) === false) {
                        delete_post_meta($operation['attachment_id'], '_aper_music_artist');
                    } else {
                        update_post_meta($operation['attachment_id'], '_aper_music_artist', wp_slash($operation['artist']));
                    }
                }
            }
            if (is_wp_error($result) || $result === 0) {
                throw new RuntimeException(is_wp_error($result) ? $result->get_error_message() : 'Metadata write failed.');
            }
        };
    }

    public static function digest(mixed $value): string
    {
        return hash('sha256', self::json(self::canonical($value)));
    }

    /** Validates exact manifest/file allowlists and every source byte. */
    public function validate(string $directory): array
    {
        $root = self::root($directory);
        $file = self::file($root, 'package.json');
        $manifest = self::decode($file, 1024 * 1024);
        self::keys($manifest, array('schema', 'tracks', 'playlist', 'audio'), 'package');
        if ($manifest['schema'] !== self::SCHEMA) {
            throw new RuntimeException('Unsupported music package schema.');
        }
        foreach (array('tracks', 'playlist', 'audio') as $list) {
            if (! is_array($manifest[$list]) || ! array_is_list($manifest[$list]) || count($manifest[$list]) > 50) {
                throw new RuntimeException('Package lists must contain at most 50 items.');
            }
        }
        $tracks = array();
        foreach ($manifest['tracks'] as $track) {
            self::keys($track, array('asset_id', 'title', 'artist'), 'track');
            $id = self::sha($track['asset_id']);
            if (isset($tracks[$id])) {
                throw new RuntimeException('Duplicate track identity.');
            }
            self::text($track['title'], 1000, false);
            self::text($track['artist'], 500, true);
            $tracks[$id] = $track;
        }
        $seen = array();
        foreach ($manifest['playlist'] as $id) {
            $id = self::sha($id);
            if (! isset($tracks[$id]) || isset($seen[$id])) {
                throw new RuntimeException('Playlist identity is absent or duplicated.');
            }
            $seen[$id] = true;
        }
        $audio = array();
        $allowedFiles = array('package.json');
        foreach ($manifest['audio'] as $item) {
            self::keys($item, array('asset_id', 'source_sha256', 'mime_type', 'bytes', 'file', 'storage_key'), 'audio');
            $id = self::sha($item['asset_id']);
            if ($item['source_sha256'] !== $id || ! isset($tracks[$id]) || isset($audio[$id])) {
                throw new RuntimeException('Audio source identity is missing, duplicated, or inconsistent.');
            }
            $extension = match ($item['mime_type']) { 'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', default => throw new RuntimeException('Only MP3/WAV audio is supported.') };
            if ($item['file'] !== 'audio/' . $id . '.' . $extension || ! is_int($item['bytes']) || $item['bytes'] < 1 || $item['bytes'] > 512 * 1024 * 1024) {
                throw new RuntimeException('Audio file must use its exact SHA filename and valid byte count.');
            }
            self::storageKey($item['storage_key']);
            $path = self::file($root, $item['file']);
            if (filesize($path) !== $item['bytes'] || hash_file('sha256', $path) !== $id || self::mime($path) !== $item['mime_type']) {
                throw new RuntimeException('Audio bytes, SHA, or detected MIME differ from manifest: ' . $item['file']);
            }
            $allowedFiles[] = $item['file'];
            $audio[$id] = $item;
        }
        if (count($audio) !== count($tracks)) {
            throw new RuntimeException('Each track must have exactly one byte-verified audio entry.');
        }
        self::checkFiles($root, $allowedFiles);
        return array('manifest' => $manifest, 'package_digest' => self::digest($manifest), 'tracks' => count($tracks), 'bytes' => array_sum(array_column($manifest['audio'], 'bytes')));
    }

    /** Read-only target inspection; generated plan may be written to plan.json. */
    public function plan(string $directory): array
    {
        $package = $this->validate($directory);
        $target = $this->snapshot();
        $operations = array();
        $gaps = array();
        foreach ($package['manifest']['tracks'] as $track) {
            $matches = array_values(array_filter($target['tracks'], static fn (array $row): bool => ($row['id'] ?? '') === $track['asset_id']));
            if (count($matches) !== 1 || empty($matches[0]['valid']) || ($matches[0]['source_sha256'] ?? '') !== $track['asset_id']) {
                $gaps[] = array('asset_id' => $track['asset_id'], 'reason' => count($matches) === 0 ? 'missing_registered_attachment' : 'duplicate_or_invalid_attachment');
                continue;
            }
            $existing = $matches[0];
            if ($existing['title'] !== $track['title'] || $existing['artist'] !== $track['artist']) {
                $operations[] = array('kind' => 'metadata', 'asset_id' => $track['asset_id'], 'attachment_id' => $existing['attachment_id'], 'title' => $track['title'], 'artist' => $track['artist'], 'artist_exists' => true);
            }
        }
        if ($target['playlist'] !== $package['manifest']['playlist']) {
            $operations[] = array('kind' => 'playlist', 'value' => $package['manifest']['playlist'], 'exists' => true);
        }
        $plan = array('schema' => self::PLAN_SCHEMA, 'package_digest' => $package['package_digest'], 'target_digest' => self::digest($target), 'before' => $target, 'operations' => $operations, 'gaps' => $gaps, 'applicable' => $gaps === array(), 'attachment_creation' => false);
        $plan['plan_digest'] = self::digest($plan);
        return $plan;
    }

    public function savePlan(string $directory): array
    {
        $plan = $this->plan($directory);
        self::writeJson(self::root($directory), 'plan.json', $plan);
        return $plan;
    }

    /** Explicit entry point only. No automatic execution during registration. */
    public function apply(string $directory, string $approvedPlanDigest): array
    {
        $root = self::root($directory);
        $stored = self::decode(self::file($root, 'plan.json'), 5 * 1024 * 1024);
        self::sha($approvedPlanDigest);
        $fresh = $this->plan($directory);
        if (! hash_equals($approvedPlanDigest, (string) ($stored['plan_digest'] ?? '')) || $stored !== $fresh) {
            throw new RuntimeException('Frozen plan/package or target readback changed; generate and review a new plan.');
        }
        if (! $fresh['applicable']) {
            throw new RuntimeException('Plan has unresolved attachments; apply cannot create or guess attachments.');
        }
        return $this->execute($root, $fresh['operations'], $fresh['before'], array('action' => 'apply', 'package_digest' => $fresh['package_digest'], 'plan_digest' => $approvedPlanDigest));
    }

    /** Read-only rollback proposal based on exact last recorded target state. */
    public function rollbackPlan(string $directory, string $journalName, string $approvedJournalDigest): array
    {
        $root = self::root($directory);
        self::journalName($journalName);
        $journal = self::decode(self::file($root, $journalName), 10 * 1024 * 1024);
        if (self::digest($journal) !== self::sha($approvedJournalDigest) || ($journal['schema'] ?? '') !== self::JOURNAL_SCHEMA || ($journal['action'] ?? '') !== 'apply') {
            throw new RuntimeException('Journal digest/schema/action mismatch.');
        }
        if (! in_array($journal['status'] ?? '', array('applied', 'failed'), true) || ! isset($journal['after'], $journal['before'], $journal['steps'])) {
            throw new RuntimeException('Interrupted journal needs explicit recovery inspection; automatic rollback is unavailable.');
        }
        $current = $this->snapshot();
        if (self::digest($current) !== self::digest($journal['after'])) {
            throw new RuntimeException('Target changed since journal readback; rollback refused.');
        }
        $operations = array();
        $attempted = array();
        $playlistAttempted = null;
        foreach ($journal['steps'] as $step) {
            if (($step['operation']['kind'] ?? '') === 'metadata') {
                $attempted[(int) $step['operation']['attachment_id']] = $step['operation'];
            } elseif (($step['operation']['kind'] ?? '') === 'playlist') {
                $playlistAttempted = $step['operation'];
            }
        }
        foreach ($journal['before']['tracks'] as $track) {
            if (isset($attempted[$track['attachment_id']])) {
                $now = array_values(array_filter($current['tracks'], static fn (array $row): bool => $row['attachment_id'] === $track['attachment_id']));
                $desired = $attempted[$track['attachment_id']];
                if (count($now) !== 1 || ! in_array($now[0]['title'], array($track['title'], $desired['title']), true) || ! in_array($now[0]['artist'], array($track['artist'], $desired['artist']), true) || ! in_array($now[0]['artist_exists'], array($track['artist_exists'], $desired['artist_exists']), true)) {
                    throw new RuntimeException('Attempted metadata has an unrecognized concurrent value; manual recovery required.');
                }
                $operations[] = array('kind' => 'metadata', 'asset_id' => $track['id'], 'attachment_id' => $track['attachment_id'], 'title' => $track['title'], 'artist' => $track['artist'], 'artist_exists' => $track['artist_exists']);
            }
        }
        if ($playlistAttempted && ($current['playlist'] !== $journal['before']['playlist'] || $current['playlist_exists'] !== $journal['before']['playlist_exists'])) {
            if (! in_array($current['playlist'], array($journal['before']['playlist'], $playlistAttempted['value']), true) || ! in_array($current['playlist_exists'], array($journal['before']['playlist_exists'], $playlistAttempted['exists']), true)) {
                throw new RuntimeException('Attempted playlist has an unrecognized concurrent value; manual recovery required.');
            }
            $operations[] = array('kind' => 'playlist', 'value' => $journal['before']['playlist'], 'exists' => $journal['before']['playlist_exists']);
        }
        return array('action' => 'rollback', 'source_journal' => $journalName, 'source_journal_digest' => $approvedJournalDigest, 'target_digest' => self::digest($current), 'before' => $current, 'operations' => $operations);
    }

    public function rollback(string $directory, string $journalName, string $approvedJournalDigest): array
    {
        $plan = $this->rollbackPlan($directory, $journalName, $approvedJournalDigest);
        return $this->execute(self::root($directory), $plan['operations'], $plan['before'], array('action' => 'rollback', 'source_journal' => $journalName, 'source_journal_digest' => $approvedJournalDigest));
    }

    /** Export active playlist only; bytes come solely from validated uploads. */
    public function export(string $directory): array
    {
        if (file_exists($directory) || str_contains($directory, '://')) {
            throw new RuntimeException('Export requires a new local directory.');
        }
        $snapshot = $this->snapshot();
        if ($this->wordpressLock && ! current_user_can('manage_options')) {
            throw new RuntimeException('Export requires an authenticated music administrator (--user).');
        }
        $tracks = array();
        $audio = array();
        $sources = array();
        foreach ($snapshot['playlist'] as $id) {
            $attachment = MusicLibrary::findAttachmentById((string) $id);
            $item = $attachment > 0 ? MusicLibrary::inspectAttachment($attachment, true) : null;
            if (! is_array($item) || empty($item['valid']) || $item['id'] !== $id) {
                throw new RuntimeException('Cannot export missing/invalid playlist identity.');
            }
            if ($this->wordpressLock && ! current_user_can('edit_post', $attachment)) {
                throw new RuntimeException('Export requires permission to read/manage each selected attachment.');
            }
            $mime = self::mime($item['path']);
            $file = 'audio/' . self::sha($id) . ($mime === 'audio/mpeg' ? '.mp3' : '.wav');
            $tracks[] = array('asset_id' => $id, 'title' => $item['title'], 'artist' => $item['artist']);
            $audio[] = array('asset_id' => $id, 'source_sha256' => $id, 'mime_type' => $mime, 'bytes' => (int) $item['size'], 'file' => $file, 'storage_key' => $item['storage_key']);
            $sources[$file] = $item['path'];
        }
        if (! mkdir($directory, 0700, true)) {
            throw new RuntimeException('Cannot create export directory.');
        }
        $root = self::root($directory);
        if ($sources !== array() && ! mkdir($root . '/audio', 0700)) {
            throw new RuntimeException('Cannot create audio directory.');
        }
        foreach ($sources as $relative => $source) {
            $stream = fopen($root . '/' . $relative, 'x+b');
            $input = fopen($source, 'rb');
            if ($stream === false || $input === false) {
                throw new RuntimeException('Cannot open verified export source/destination.');
            }
            try {
                if (stream_copy_to_stream($input, $stream) === false) {
                    throw new RuntimeException('Export copy failed.');
                }
            } finally {
                fclose($input);
                fclose($stream);
            }
        }
        self::writeJson($root, 'package.json', array('schema' => self::SCHEMA, 'tracks' => $tracks, 'playlist' => $snapshot['playlist'], 'audio' => $audio));
        $verified = $this->validate($root);
        if (self::digest($this->snapshot()) !== self::digest($snapshot)) {
            throw new RuntimeException('Target changed during export; do not use partial export.');
        }
        return $verified;
    }

    private function execute(string $root, array $operations, array $before, array $context): array
    {
        $lockPath = $root . '/.apply.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Package lock cannot be a symbolic link.');
        }
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('This package already has an active apply/rollback.');
        }
        $name = 'journal-' . bin2hex(random_bytes(16)) . '.json';
        $journal = array_merge(array('schema' => self::JOURNAL_SCHEMA, 'status' => 'prepared', 'before' => $before, 'after' => $before, 'steps' => array()), $context);
        $expected = $before;
        $lockToken = bin2hex(random_bytes(16));
        $journal['operation_lock_token'] = $lockToken;
        $ownsWordPressLock = false;
        try {
            if ($this->wordpressLock) {
                if (! current_user_can('manage_options')) {
                    throw new RuntimeException('Apply/rollback requires an authenticated music administrator (--user).');
                }
                foreach ($operations as $operation) {
                    $ids = $operation['kind'] === 'metadata' ? array($operation['attachment_id']) : array_map(MusicLibrary::findAttachmentById(...), $operation['value']);
                    foreach ($ids as $attachment) {
                        if ($attachment <= 0 || ! current_user_can('edit_post', $attachment)) {
                            throw new RuntimeException('Apply/rollback lacks permission or a valid exact attachment.');
                        }
                    }
                }
                if (! add_option('apersite_music_package_operation_lock', $lockToken, '', false)) {
                    throw new RuntimeException('Another music package operation, or its unrecovered lock, exists on this target.');
                }
                $ownsWordPressLock = true;
            }
            if (self::digest($this->snapshot()) !== self::digest($before)) {
                throw new RuntimeException('Target changed before operation lock acquisition.');
            }
            if (isset($context['package_digest']) && $this->validate($root)['package_digest'] !== $context['package_digest']) {
                throw new RuntimeException('Package changed before operation lock acquisition.');
            }
            self::writeJson($root, $name, $journal);
            foreach ($operations as $operation) {
                $actual = $this->snapshot();
                if (self::digest($actual) !== self::digest($expected)) {
                    throw new RuntimeException('Target changed before the next operation.');
                }
                $desired = self::project($expected, $operation);
                $journal['status'] = 'applying';
                $journal['steps'][] = array('operation' => $operation, 'before' => $actual, 'desired' => $desired, 'status' => 'prepared');
                $step = count($journal['steps']) - 1;
                self::writeJson($root, $name, $journal);
                ($this->write)($operation);
                $after = $this->snapshot();
                $journal['steps'][$step]['after'] = $after;
                $journal['after'] = $after;
                if (self::digest($after) !== self::digest($desired)) {
                    throw new RuntimeException('Post-write readback differs from exact intended state.');
                }
                $journal['steps'][$step]['status'] = 'verified';
                $expected = $after;
                self::writeJson($root, $name, $journal);
            }
            $journal['status'] = 'applied';
        } catch (Throwable $error) {
            $journal['status'] = 'failed';
            $journal['error'] = $error->getMessage();
            try {
                $journal['after'] = $this->snapshot();
            } catch (Throwable $readError) {
                $journal['status'] = 'recovery_required';
                $journal['readback_error'] = $readError->getMessage();
            }
        } finally {
            try {
                self::writeJson($root, $name, $journal);
            } finally {
                if ($ownsWordPressLock && get_option('apersite_music_package_operation_lock') === $lockToken) {
                    delete_option('apersite_music_package_operation_lock');
                }
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        return array('status' => $journal['status'], 'journal' => $name, 'journal_digest' => self::digest($journal), 'record' => $journal);
    }

    private function snapshot(): array
    {
        $value = ($this->read)();
        if (! is_array($value) || ! is_array($value['playlist'] ?? null) || ! is_array($value['tracks'] ?? null)) {
            throw new RuntimeException('Invalid target snapshot.');
        }
        $tracks = array();
        foreach ($value['tracks'] as $track) {
            if ($this->wordpressLock) {
                $track['artist_exists'] = metadata_exists('post', (int) $track['attachment_id'], '_aper_music_artist');
            }
            $row = array();
            foreach (self::TRACK_FIELDS as $field) {
                $row[$field] = $track[$field] ?? null;
            }
            $tracks[] = $row;
        }
        usort($tracks, static fn (array $a, array $b): int => [$a['id'], $a['attachment_id']] <=> [$b['id'], $b['attachment_id']]);
        $sentinel = new \stdClass();
        $exists = $this->wordpressLock ? get_option(MusicLibrary::OPTION, $sentinel) !== $sentinel : ($value['playlist_exists'] ?? true);
        return array('playlist' => $value['playlist'], 'playlist_exists' => $exists, 'tracks' => $tracks);
    }

    private static function project(array $snapshot, array $operation): array
    {
        if ($operation['kind'] === 'playlist') {
            $snapshot['playlist'] = $operation['value'];
            $snapshot['playlist_exists'] = $operation['exists'] ?? true;
            return $snapshot;
        }
        foreach ($snapshot['tracks'] as &$track) {
            if ($track['attachment_id'] === $operation['attachment_id'] && $track['id'] === $operation['asset_id']) {
                $track['title'] = $operation['title'];
                $track['artist'] = $operation['artist'];
                $track['artist_exists'] = $operation['artist_exists'] ?? true;
                unset($track);
                return $snapshot;
            }
        }
        throw new RuntimeException('Exact target attachment identity disappeared.');
    }

    private static function root(string $directory): string
    {
        if ($directory === '' || str_contains($directory, '://') || is_link($directory)) {
            throw new RuntimeException('A real local package directory is required.');
        }
        $root = realpath($directory);
        if ($root === false || ! is_dir($root)) {
            throw new RuntimeException('Package directory does not exist.');
        }
        return rtrim(str_replace('\\', '/', $root), '/');
    }

    private static function file(string $root, string $relative): string
    {
        self::storageKey($relative);
        $path = $root;
        foreach (explode('/', $relative) as $part) {
            $path .= '/' . $part;
            if (is_link($path)) {
                throw new RuntimeException('Symlinks are forbidden in packages.');
            }
        }
        $real = realpath($path);
        if ($real === false || ! is_file($real) || ! str_starts_with(str_replace('\\', '/', $real), $root . '/')) {
            throw new RuntimeException('Package file is missing or outside its root: ' . $relative);
        }
        return $real;
    }

    private static function checkFiles(string $root, array $allowed): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $entry) {
            $relative = substr(str_replace('\\', '/', $entry->getPathname()), strlen($root) + 1);
            if ($entry->isLink() || ($entry->isDir() && $relative !== 'audio')) {
                throw new RuntimeException('Unknown directory or symbolic link in package.');
            }
            if ($entry->isDir()) {
                continue;
            }
            if (! in_array($relative, $allowed, true) && ! in_array($relative, array('plan.json', '.apply.lock'), true) && preg_match('/^journal-[a-f0-9]{32}\.json$/D', $relative) !== 1) {
                throw new RuntimeException('File outside exact package allowlist: ' . $relative);
            }
        }
    }

    private static function decode(string $file, int $maxBytes): array
    {
        if (filesize($file) > $maxBytes) {
            throw new RuntimeException('JSON file exceeds bounded package size.');
        }
        $value = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new RuntimeException('JSON object is required.');
        }
        return $value;
    }

    private static function writeJson(string $root, string $name, array $value): void
    {
        if (! in_array($name, array('package.json', 'plan.json'), true)) {
            self::journalName($name);
        }
        $path = $root . '/' . $name;
        if (is_link($path)) {
            throw new RuntimeException('Refusing to replace symlink.');
        }
        $temporary = $root . '/.write-' . bin2hex(random_bytes(12));
        $stream = fopen($temporary, 'x+b');
        if ($stream === false) {
            throw new RuntimeException('Cannot create journal temporary file.');
        }
        try {
            $bytes = self::json($value) . "\n";
            if (fwrite($stream, $bytes) !== strlen($bytes) || ! fflush($stream)) {
                throw new RuntimeException('Cannot durably write package operation record.');
            }
            if (function_exists('fsync') && ! fsync($stream)) {
                throw new RuntimeException('Cannot sync package operation record.');
            }
        } finally {
            fclose($stream);
        }
        if (! rename($temporary, $path)) {
            throw new RuntimeException('Cannot replace package operation record.');
        }
    }

    private static function keys(mixed $value, array $expected, string $label): void
    {
        if (! is_array($value)) {
            throw new RuntimeException($label . ' must be an object.');
        }
        $keys = array_keys($value);
        sort($keys);
        sort($expected);
        if ($keys !== $expected) {
            throw new RuntimeException($label . ' has missing or unknown fields.');
        }
    }

    private static function sha(mixed $id): string
    {
        if (! is_string($id) || preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) {
            throw new RuntimeException('Expected lowercase SHA-256 identity/digest.');
        }
        return $id;
    }

    private static function text(mixed $value, int $bytes, bool $empty): void
    {
        if (! is_string($value) || trim($value) !== $value || (! $empty && $value === '') || strlen($value) > $bytes || preg_match('//u', $value) !== 1 || strip_tags($value) !== $value || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException('Metadata must be bounded, trimmed, plain UTF-8 text.');
        }
    }

    private static function storageKey(mixed $value): void
    {
        if (! is_string($value) || preg_match('~^[A-Za-z0-9._/-]+$~D', $value) !== 1) {
            throw new RuntimeException('Only safe relative storage keys are allowed.');
        }
        foreach (explode('/', $value) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new RuntimeException('Relative key contains an unsafe segment.');
            }
        }
    }

    private static function mime(string $path): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        return match ($mime) { 'audio/mpeg' => 'audio/mpeg', 'audio/wav', 'audio/x-wav', 'audio/vnd.wave' => 'audio/wav', default => throw new RuntimeException('Source bytes are not recognized MP3/WAV audio.') };
    }

    private static function journalName(string $name): void
    {
        if (preg_match('/^journal-[a-f0-9]{32}\.json$/D', $name) !== 1) {
            throw new RuntimeException('An exact journal basename is required.');
        }
    }

    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }
            return array_map(self::canonical(...), $value);
        }
        return $value;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
