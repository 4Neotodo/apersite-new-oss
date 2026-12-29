<?php

declare(strict_types=1);

/* Standalone contract tests: no WordPress bootstrap, DB, existing uploads, or network. */
namespace Apersite\Core\Content {
    final class MusicLibrary
    {
        public const OPTION = 'apersite_music_playlist';
        public static function snapshot(): array { return $GLOBALS['music_test_target']; }
        public static function savePlaylist(array $ids): bool { $GLOBALS['music_test_target']['playlist'] = $ids; $GLOBALS['music_test_target']['playlist_exists'] = true; return true; }
        public static function findAttachmentById(string $id): int
        {
            $found = array_values(array_filter(self::snapshot()['tracks'], static fn (array $r): bool => $r['id'] === $id));
            return count($found) === 1 && $found[0]['valid'] ? $found[0]['attachment_id'] : 0;
        }
        public static function inspectAttachment(int $id, bool $verify = true): ?array
        {
            unset($verify);
            foreach (self::snapshot()['tracks'] as $row) { if ($row['attachment_id'] === $id) { return $row; } }
            return null;
        }
    }
}

namespace {
    use Apersite\Core\Content\MusicPackage;
    use Apersite\Core\Content\MusicLibrary;

    $pluginDirectory = getenv('MUSIC_PACKAGE_PLUGIN_DIR') ?: __DIR__ . '/../app/wp-content/plugins/apersite-core';
    require $pluginDirectory . '/src/Content/MusicPackage.php';
    require $pluginDirectory . '/src/Cli/MusicCommand.php';

    function is_wp_error(mixed $value): bool { return false; }
    function current_user_can(string $capability, int $id = 0): bool { unset($capability, $id); return $GLOBALS['music_test_can_manage'] ?? true; }
    function wp_slash(mixed $value): mixed { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
    function wp_update_post(array $post, bool $returnError = false): int
    {
        unset($returnError);
        foreach ($GLOBALS['music_test_target']['tracks'] as &$track) { if ($track['attachment_id'] === $post['ID']) { $track['title'] = stripslashes($post['post_title']); } }
        return $post['ID'];
    }
    function update_post_meta(int $id, string $key, mixed $value): bool
    {
        if ($key !== '_aper_music_artist') { throw new RuntimeException('Unexpected metadata mutation.'); }
        foreach ($GLOBALS['music_test_target']['tracks'] as &$track) { if ($track['attachment_id'] === $id) { $track['artist'] = stripslashes($value); $track['artist_exists'] = true; } }
        return true;
    }
    function metadata_exists(string $type, int $id, string $key): bool
    {
        unset($type, $key);
        foreach ($GLOBALS['music_test_target']['tracks'] as $track) { if ($track['attachment_id'] === $id) { return $track['artist_exists'] ?? true; } }
        return false;
    }
    function delete_post_meta(int $id, string $key): bool
    {
        unset($key);
        foreach ($GLOBALS['music_test_target']['tracks'] as &$track) { if ($track['attachment_id'] === $id) { $track['artist'] = ''; $track['artist_exists'] = false; } }
        return true;
    }
    function add_option(string $key, mixed $value, string $unused = '', bool $autoload = false): bool
    {
        unset($unused, $autoload);
        if (array_key_exists($key, $GLOBALS['music_test_options'])) { return false; }
        $GLOBALS['music_test_options'][$key] = $value;
        return true;
    }
    function get_option(string $key, mixed $default = false): mixed
    {
        if ($key === MusicLibrary::OPTION) { return $GLOBALS['music_test_target']['playlist_exists'] ? $GLOBALS['music_test_target']['playlist'] : $default; }
        return $GLOBALS['music_test_options'][$key] ?? $default;
    }
    function delete_option(string $key): bool
    {
        if ($key === MusicLibrary::OPTION) { $GLOBALS['music_test_target']['playlist'] = array(); $GLOBALS['music_test_target']['playlist_exists'] = false; }
        else { unset($GLOBALS['music_test_options'][$key]); }
        return true;
    }
    final class WP_CLI
    {
        public static array $lines = array();
        public static function line(string $line): void { self::$lines[] = $line; }
        public static function error(string $message): never { throw new RuntimeException($message); }
    }

    $root = sys_get_temp_dir() . '/apersite-music-package-test-' . bin2hex(random_bytes(8));
    mkdir($root, 0700, true);
    $tests = array();
    $GLOBALS['music_test_options'] = array();
    $wav = 'RIFF' . pack('V', 36 + 1600) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16) . 'data' . pack('V', 1600) . str_repeat("\0", 1600);
    $id = hash('sha256', $wav);
    $baseManifest = array('schema' => MusicPackage::SCHEMA, 'tracks' => array(array('asset_id' => $id, 'title' => 'New title', 'artist' => 'New artist')), 'playlist' => array($id), 'audio' => array(array('asset_id' => $id, 'source_sha256' => $id, 'mime_type' => 'audio/wav', 'bytes' => strlen($wav), 'file' => 'audio/' . $id . '.wav', 'storage_key' => '2026/09/own-test.wav')));
    $counter = 0;
    $make = function (?array $manifest = null, ?string $bytes = null) use ($root, $wav, $baseManifest, &$counter): string {
        $dir = $root . '/case-' . ++$counter;
        mkdir($dir . '/audio', 0700, true);
        $manifest ??= $baseManifest;
        file_put_contents($dir . '/audio/' . hash('sha256', $bytes ?? $wav) . '.wav', $bytes ?? $wav);
        file_put_contents($dir . '/package.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        return $dir;
    };
    $row = function (string $path, int $attachment = 27) use ($id, $wav): array {
        return array('id' => $id, 'attachment_id' => $attachment, 'title' => 'Old title', 'artist' => 'Old artist', 'artist_exists' => true, 'mime' => 'audio/wav', 'format' => 'wav', 'source_sha256' => $id, 'delivery_sha256' => $id, 'storage_key' => 'local/other-environment.wav', 'relative_path' => 'local/other-environment.wav', 'size' => strlen($wav), 'src' => 'http://local.invalid/only-test.wav', 'valid' => true, 'error' => '', 'path' => $path);
    };
    $test = function (string $name, callable $run) use (&$tests): void {
        try { $run(); $tests[] = array('name' => $name, 'pass' => true); }
        catch (Throwable $error) { $tests[] = array('name' => $name, 'pass' => false, 'error' => $error->getMessage()); }
    };
    $assert = function (bool $condition, string $message = 'Assertion failed'): void { if (! $condition) { throw new RuntimeException($message); } };
    $reject = function (callable $run, string $text = '') use ($assert): void {
        try { $run(); } catch (Throwable $e) { $assert($text === '' || str_contains($e->getMessage(), $text), 'Wrong rejection: ' . $e->getMessage()); return; }
        throw new RuntimeException('Expected rejection did not occur.');
    };
    $reset = function (string $dir, int $attachment = 27) use ($row, $id): void {
        $GLOBALS['music_test_target'] = array('playlist' => array(), 'playlist_exists' => false, 'tracks' => array($row($dir . '/audio/' . $id . '.wav', $attachment)));
        $GLOBALS['music_test_options'] = array();
        $GLOBALS['music_test_can_manage'] = true;
    };
    try {
        $test('validate byte-verified WAV without target or DB writes', function () use ($make, $assert): void {
            $calls = 0;
            $package = new MusicPackage(function () use (&$calls): array { ++$calls; return array(); }, function () use (&$calls): void { ++$calls; });
            $valid = $package->validate($make());
            $assert($valid['tracks'] === 1 && $calls === 0 && strlen($valid['package_digest']) === 64);
        });
        $test('strict path and field allowlist rejects remote paths and unknown metadata', function () use ($make, $baseManifest, $reject): void {
            foreach (array('../outside.wav', '/outside.wav', 'https://example.test/a.wav', 'audio\\x.wav') as $path) {
                $manifest = $baseManifest; $manifest['audio'][0]['file'] = $path;
                $reject(fn () => (new MusicPackage())->validate($make($manifest)), 'exact SHA');
            }
            $manifest = $baseManifest; $manifest['tracks'][0]['rights_confirmed'] = true;
            $reject(fn () => (new MusicPackage())->validate($make($manifest)), 'unknown fields');
        });
        $test('identity duplicates, unknown playlist id, unsafe key and HTML fail closed', function () use ($make, $baseManifest, $reject, $id): void {
            $variants = array();
            $m = $baseManifest; $m['playlist'][] = $id; $variants[] = $m;
            $m = $baseManifest; $m['playlist'] = array(str_repeat('a', 64)); $variants[] = $m;
            $m = $baseManifest; $m['tracks'][] = $m['tracks'][0]; $variants[] = $m;
            $m = $baseManifest; $m['audio'][0]['storage_key'] = '../server'; $variants[] = $m;
            $m = $baseManifest; $m['tracks'][0]['title'] = '<b>Title</b>'; $variants[] = $m;
            foreach ($variants as $manifest) { $reject(fn () => (new MusicPackage())->validate($make($manifest))); }
        });
        $test('actual bytes reject MIME spoof, byte mismatch and changed SHA', function () use ($make, $baseManifest, $reject, $id): void {
            $bytes = 'This is not a WAV.';
            $m = $baseManifest; $fake = hash('sha256', $bytes); $m['tracks'][0]['asset_id'] = $fake; $m['playlist'] = array($fake); $m['audio'][0]['asset_id'] = $fake; $m['audio'][0]['source_sha256'] = $fake; $m['audio'][0]['bytes'] = strlen($bytes); $m['audio'][0]['file'] = 'audio/' . $fake . '.wav';
            $reject(fn () => (new MusicPackage())->validate($make($m, $bytes)), 'recognized');
            $dir = $make(); file_put_contents($dir . '/audio/' . $id . '.wav', 'different');
            $reject(fn () => (new MusicPackage())->validate($dir), 'differ');
        });
        $test('extra files and symlink escape are refused', function () use ($make, $reject, $id, $root): void {
            $dir = $make(); file_put_contents($dir . '/unlisted.json', '{}');
            $reject(fn () => (new MusicPackage())->validate($dir), 'allowlist');
            $dir = $make(); $audio = $dir . '/audio/' . $id . '.wav'; rename($audio, $root . '/outside.wav');
            if (! symlink($root . '/outside.wav', $audio)) { throw new RuntimeException('Symlink test unavailable, not silently passed.'); }
            $reject(fn () => (new MusicPackage())->validate($dir), 'Symlink');
        });
        $test('missing duplicate and invalid targets are plan gaps and cannot apply', function () use ($make, $reset, $assert, $reject): void {
            foreach (array('missing', 'duplicate', 'invalid') as $kind) {
                $dir = $make(); $reset($dir);
                if ($kind === 'missing') { $GLOBALS['music_test_target']['tracks'] = array(); }
                elseif ($kind === 'duplicate') { $duplicate = $GLOBALS['music_test_target']['tracks'][0]; $duplicate['attachment_id'] = 99; $GLOBALS['music_test_target']['tracks'][] = $duplicate; }
                else { $GLOBALS['music_test_target']['tracks'][0]['valid'] = false; }
                $package = new MusicPackage(); $plan = $package->savePlan($dir);
                $assert(! $plan['applicable'] && count($plan['gaps']) === 1);
                $reject(fn () => $package->apply($dir, $plan['plan_digest']), 'unresolved');
            }
        });
        $test('stable SHA resolves changed attachment ID and source key without rewriting paths', function () use ($make, $reset, $assert): void {
            $dir = $make(); $reset($dir, 9401); $package = new MusicPackage(); $plan = $package->savePlan($dir);
            $assert($plan['operations'][0]['attachment_id'] === 9401 && $plan['applicable']);
            $result = $package->apply($dir, $plan['plan_digest']);
            $assert($result['status'] === 'applied' && $GLOBALS['music_test_target']['tracks'][0]['storage_key'] === 'local/other-environment.wav');
            $assert(count($result['record']['steps']) === 2 && $GLOBALS['music_test_options'] === array());
        });
        $test('frozen target and package changes reject before any writes', function () use ($make, $reset, $reject): void {
            $dir = $make(); $reset($dir); $p = new MusicPackage(); $plan = $p->savePlan($dir);
            $GLOBALS['music_test_target']['tracks'][0]['artist'] = 'Concurrent edit';
            $reject(fn () => $p->apply($dir, $plan['plan_digest']), 'changed');
            $reset($dir); $manifest = json_decode(file_get_contents($dir . '/package.json'), true); $manifest['tracks'][0]['title'] = 'Unreviewed'; file_put_contents($dir . '/package.json', json_encode($manifest));
            $reject(fn () => $p->apply($dir, $plan['plan_digest']), 'changed');
        });
        $test('administrator permission checked before metadata or lock mutations', function () use ($make, $reset, $assert): void {
            $dir = $make(); $reset($dir); $p = new MusicPackage(); $plan = $p->savePlan($dir);
            $GLOBALS['music_test_can_manage'] = false; $run = $p->apply($dir, $plan['plan_digest']);
            $assert($run['status'] === 'failed' && $GLOBALS['music_test_target']['tracks'][0]['title'] === 'Old title' && $GLOBALS['music_test_options'] === array());
        });
        $test('WordPress unslash preserves literal backslashes and quotes through apply/rollback', function () use ($make, $reset, $baseManifest, $assert): void {
            $manifest = $baseManifest; $manifest['tracks'][0]['title'] = 'New \\ track "title"'; $manifest['tracks'][0]['artist'] = "O'Artist \\ group";
            $dir = $make($manifest); $reset($dir); $GLOBALS['music_test_target']['tracks'][0]['title'] = 'Old \\ raw'; $GLOBALS['music_test_target']['tracks'][0]['artist'] = 'Old "quoted" \\ artist';
            $p = new MusicPackage(); $plan = $p->savePlan($dir); $run = $p->apply($dir, $plan['plan_digest']);
            $assert($run['status'] === 'applied' && $GLOBALS['music_test_target']['tracks'][0]['title'] === $manifest['tracks'][0]['title']);
            $restored = $p->rollback($dir, $run['journal'], $run['journal_digest']);
            $assert($restored['status'] === 'applied' && $GLOBALS['music_test_target']['tracks'][0]['title'] === 'Old \\ raw' && $GLOBALS['music_test_target']['tracks'][0]['artist'] === 'Old "quoted" \\ artist');
        });
        $test('wrong plan digest and edited plan content cannot apply', function () use ($make, $reset, $reject): void {
            $dir = $make(); $reset($dir); $p = new MusicPackage(); $plan = $p->savePlan($dir);
            $reject(fn () => $p->apply($dir, str_repeat('0', 64)), 'Frozen');
            $plan['operations'][0]['attachment_id'] = 777; file_put_contents($dir . '/plan.json', json_encode($plan));
            $reject(fn () => $p->apply($dir, $plan['plan_digest']), 'Frozen');
        });
        $test('incremental journal restores only metadata and playlist with exact target guard', function () use ($make, $reset, $assert, $reject): void {
            $dir = $make(); $reset($dir); $p = new MusicPackage(); $plan = $p->savePlan($dir); $run = $p->apply($dir, $plan['plan_digest']);
            $proposal = $p->rollbackPlan($dir, $run['journal'], $run['journal_digest']); $assert(count($proposal['operations']) === 2);
            $restored = $p->rollback($dir, $run['journal'], $run['journal_digest']);
            $assert($restored['status'] === 'applied' && $GLOBALS['music_test_target']['playlist'] === array() && $GLOBALS['music_test_target']['tracks'][0]['title'] === 'Old title');
            $reject(fn () => $p->rollbackPlan($dir, $run['journal'], $run['journal_digest']), 'Target changed');
        });
        $test('partial write exception retains before-image and is safely recoverable', function () use ($make, $reset, $assert): void {
            $dir = $make(); $reset($dir); $writes = 0;
            $p = new MusicPackage(fn (): array => $GLOBALS['music_test_target'], function (array $op) use (&$writes): void { ++$writes; $GLOBALS['music_test_target']['tracks'][0]['title'] = $op['title']; throw new RuntimeException('Injected artist write failure'); });
            $plan = $p->savePlan($dir); $failed = $p->apply($dir, $plan['plan_digest']);
            $assert($failed['status'] === 'failed' && $writes === 1 && $failed['record']['steps'][0]['before']['tracks'][0]['title'] === 'Old title');
            $recovery = new MusicPackage(); $done = $recovery->rollback($dir, $failed['journal'], $failed['journal_digest']);
            $assert($done['status'] === 'applied' && $GLOBALS['music_test_target']['tracks'][0]['title'] === 'Old title');
        });
        $test('rollback restores absent artist meta and absent playlist option, not empty replacement rows', function () use ($make, $reset, $assert): void {
            $dir = $make(); $reset($dir); $GLOBALS['music_test_target']['tracks'][0]['artist'] = ''; $GLOBALS['music_test_target']['tracks'][0]['artist_exists'] = false;
            $p = new MusicPackage(); $plan = $p->savePlan($dir); $run = $p->apply($dir, $plan['plan_digest']);
            $assert($run['status'] === 'applied' && $GLOBALS['music_test_target']['playlist_exists']);
            $restored = $p->rollback($dir, $run['journal'], $run['journal_digest']);
            $assert($restored['status'] === 'applied' && ! $GLOBALS['music_test_target']['playlist_exists'] && ! $GLOBALS['music_test_target']['tracks'][0]['artist_exists']);
        });
        $test('unrecognized concurrent metadata is not overwritten by rollback', function () use ($make, $reset, $assert, $reject): void {
            $dir = $make(); $reset($dir);
            $p = new MusicPackage(fn (): array => $GLOBALS['music_test_target'], function (): void { $GLOBALS['music_test_target']['tracks'][0]['title'] = 'Third party value'; });
            $plan = $p->savePlan($dir); $failed = $p->apply($dir, $plan['plan_digest']); $assert($failed['status'] === 'failed');
            $reject(fn () => $p->rollbackPlan($dir, $failed['journal'], $failed['journal_digest']), 'unrecognized');
        });
        $test('global lock refuses second package and preserves the first owner token', function () use ($make, $reset, $assert): void {
            $dir = $make(); $reset($dir); $p = new MusicPackage(); $plan = $p->savePlan($dir);
            $GLOBALS['music_test_options']['apersite_music_package_operation_lock'] = 'existing-owner';
            $run = $p->apply($dir, $plan['plan_digest']);
            $assert($run['status'] === 'failed' && $GLOBALS['music_test_target']['tracks'][0]['title'] === 'Old title' && get_option('apersite_music_package_operation_lock') === 'existing-owner');
        });
        $test('export round-trip contains only active SHA metadata and verified audio', function () use ($make, $reset, $assert, $root, $id): void {
            $dir = $make(); $reset($dir); $GLOBALS['music_test_target']['playlist'] = array($id); $GLOBALS['music_test_target']['playlist_exists'] = true; $p = new MusicPackage();
            $exported = $p->export($root . '/exported'); $json = file_get_contents($root . '/exported/package.json');
            $assert($exported['tracks'] === 1 && ! str_contains($json, 'attachment_id') && ! str_contains($json, 'http://') && ! str_contains($json, '"path"'));
            $assert($exported['manifest']['audio'][0]['storage_key'] === 'local/other-environment.wav');
        });
        $test('CLI requires explicit apply/export and rejects unknown options or URL directories', function () use ($make, $reset, $reject): void {
            $dir = $make(); $reset($dir); $cli = new \Apersite\Core\Cli\MusicCommand();
            $reject(fn () => $cli->apply(array($dir), array()), 'explicit --apply');
            $reject(fn () => $cli->export(array($dir), array()), 'explicit --export');
            $reject(fn () => $cli->validate(array($dir), array('server-fetch' => true)), 'Unknown');
            $reject(fn () => $cli->validate(array('https://example.test/package'), array()), 'local package');
        });
        $test('empty package safely plans playlist clear without attachment creation', function () use ($make, $reset, $assert, $id): void {
            $dir = $make(); $reset($dir); $GLOBALS['music_test_target']['playlist'] = array($id); $GLOBALS['music_test_target']['playlist_exists'] = true;
            unlink($dir . '/audio/' . $id . '.wav'); file_put_contents($dir . '/package.json', json_encode(array('schema' => MusicPackage::SCHEMA, 'tracks' => array(), 'playlist' => array(), 'audio' => array())));
            $p = new MusicPackage(); $plan = $p->savePlan($dir); $assert($plan['applicable'] && ! $plan['attachment_creation'] && count($plan['operations']) === 1);
            $run = $p->apply($dir, $plan['plan_digest']); $assert($run['status'] === 'applied' && $GLOBALS['music_test_target']['playlist'] === array() && count($GLOBALS['music_test_target']['tracks']) === 1);
        });
    } finally {
        $resolved = str_replace('\\', '/', (string) realpath($root));
        $temporary = rtrim(str_replace('\\', '/', (string) realpath(sys_get_temp_dir())), '/') . '/';
        if ($resolved !== '' && str_starts_with($resolved, $temporary . 'apersite-music-package-test-')) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $file) { if ($file->isLink() || $file->isFile()) { unlink($file->getPathname()); } else { rmdir($file->getPathname()); } }
            rmdir($root);
        }
    }
    echo json_encode(array('suite' => 'music-package-isolated', 'tests' => $tests, 'passed' => count(array_filter($tests, static fn (array $test): bool => $test['pass'])), 'total' => count($tests), 'scope' => 'Generated WAV bytes and in-memory MusicLibrary/WP stubs; no WordPress bootstrap, DB writes, existing audio, network, or upload.'), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    exit(count(array_filter($tests, static fn (array $test): bool => ! $test['pass'])) === 0 ? 0 : 1);
}
