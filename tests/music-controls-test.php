<?php
/** Isolated WordPress semantics with the real MusicLibrary; synthetic local WAV only. */
declare(strict_types=1);

final class WP_Error
{
    public function __construct(private string $code, private string $message, private mixed $data = null) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}
final class WP_Post
{
    public function __construct(public int $ID, public string $post_title, public string $post_mime_type = 'audio/wav', public string $post_type = 'attachment', public string $post_status = 'inherit') {}
}
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function current_user_can(string $cap, int $id = 0): bool { return $GLOBALS['allow'] && ! in_array($id, $GLOBALS['denied'], true); }
function wp_verify_nonce(string $nonce, string $action): bool { return $nonce === 'valid' && $action === 'apersite_save_music'; }
function wp_slash(mixed $value): mixed { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash(mixed $value): mixed { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function sanitize_key(string $value): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
function sanitize_file_name(string $value): string { return preg_replace('/\s+/u', '-', $value); }
function register_post_meta(string $type, string $key, array $args): void { $GLOBALS['sanitizers'][$key] = $args['sanitize_callback']; $GLOBALS['metaDefaults'][$key] = $args['default'] ?? ''; }
function sanitize_meta(string $key, mixed $value, string $type, string $subtype = ''): mixed {
    return isset($GLOBALS['sanitizers'][$key]) ? ($GLOBALS['sanitizers'][$key])($value) : $value;
}
function sanitize_post_field(string $field, mixed $value, int $id, string $context): mixed {
    return $GLOBALS['titleFilter'] ? ($GLOBALS['titleFilter'])($value, $id) : $value;
}
function get_post(int $id): ?WP_Post { return $GLOBALS['posts'][$id] ?? null; }
function get_post_meta(int $id, string $key, bool $single = true): mixed {
    $values = $GLOBALS['meta'][$id][$key] ?? (array_key_exists($key, $GLOBALS['metaDefaults'] ?? array()) ? array($GLOBALS['metaDefaults'][$key]) : array());
    return $single ? ($values[0] ?? '') : $values;
}
function metadata_exists(string $type, int $id, string $key): bool { return isset($GLOBALS['meta'][$id][$key]) && $GLOBALS['meta'][$id][$key] !== array(); }
function test_write_gate(string $kind, int $id, string $key, mixed $value): bool {
    $GLOBALS['writes'][] = array($kind, $id, $key, $value);
    return ! $GLOBALS['beforeWrite'] || ($GLOBALS['beforeWrite'])($kind, $id, $key, $value) !== false;
}
function test_after_write(string $kind, int $id, string $key, mixed $value): void {
    if ($GLOBALS['afterWrite']) ($GLOBALS['afterWrite'])($kind, $id, $key, $value);
}
function update_post_meta(int $id, string $key, mixed $value, mixed $previous = ''): int|bool {
    $value = sanitize_meta($key, wp_unslash($value), 'post', 'attachment');
    if (! test_write_gate('meta', $id, $key, $value)) return false;
    $old = $GLOBALS['meta'][$id][$key] ?? array();
    if ($previous !== '' && ! in_array($previous, $old, true)) return false;
    if ($old === array($value)) return false;
    $GLOBALS['meta'][$id][$key] = array($value); test_after_write('meta', $id, $key, $value); return 1;
}
function delete_post_meta(int $id, string $key, mixed $value = ''): bool {
    if (! test_write_gate('delete_meta', $id, $key, $value)) return false;
    if ($value !== '' && ! in_array($value, get_post_meta($id, $key, false), true)) return false;
    unset($GLOBALS['meta'][$id][$key]); test_after_write('delete_meta', $id, $key, null); return true;
}
function wp_update_post(array $data, bool $error = false): int|WP_Error {
    $title = wp_unslash(sanitize_post_field('post_title', $data['post_title'], $data['ID'], 'db'));
    if (! test_write_gate('title', $data['ID'], 'post_title', $title)) return new WP_Error('db', 'Injected title failure');
    $GLOBALS['posts'][$data['ID']]->post_title = $title; test_after_write('title', $data['ID'], 'post_title', $title);
    return $GLOBALS['postResultError'] ? new WP_Error('db', 'Injected post-write error') : $data['ID'];
}
function get_option(string $key, mixed $default = false): mixed { return array_key_exists($key, $GLOBALS['options']) ? $GLOBALS['options'][$key] : $default; }
function update_option(string $key, mixed $value, bool $autoload = false): bool {
    if (! test_write_gate('option', 0, $key, $value)) return false;
    $GLOBALS['options'][$key] = $value; test_after_write('option', 0, $key, $value); return ! $GLOBALS['optionResultFalse'];
}
function delete_option(string $key): bool {
    if (! test_write_gate('delete_option', 0, $key, null)) return false;
    unset($GLOBALS['options'][$key]); test_after_write('delete_option', 0, $key, null); return true;
}
function get_posts(array $args): array {
    $ids = array();
    foreach ($GLOBALS['posts'] as $id => $post) {
        if ($post->post_type !== $args['post_type'] || ! in_array($post->post_status, $args['post_status'], true)) continue;
        if (isset($args['meta_key']) && ! metadata_exists('post', $id, $args['meta_key'])) continue;
        if (isset($args['meta_value']) && ! in_array($args['meta_value'], get_post_meta($id, $args['meta_key'], false), true)) continue;
        $ids[] = $id;
    }
    sort($ids); return $ids;
}
function wp_upload_dir(mixed $time = null, bool $create = true): array { return array('basedir' => $GLOBALS['uploads'], 'baseurl' => 'http://test.local/uploads', 'error' => false); }
function get_attached_file(int $id, bool $unfiltered = false): string|false { return metadata_exists('post', $id, '_wp_attached_file') ? $GLOBALS['uploads'].'/'.get_post_meta($id, '_wp_attached_file') : false; }
function update_attached_file(int $id, string $path): int|bool { return update_post_meta($id, '_wp_attached_file', substr($path, strlen($GLOBALS['uploads']) + 1)); }
function wp_get_attachment_url(int $id): string|false { return 'http://test.local/uploads/'.get_post_meta($id, '_wp_attached_file'); }
function get_allowed_mime_types(): array { return array('wav' => 'audio/wav', 'mp3' => 'audio/mpeg'); }
function wp_check_filetype_and_ext(string $file, string $name, array $mimes): array { $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)); return array('ext' => $ext, 'type' => $mimes[$ext] ?? false); }
function wp_max_upload_size(): int { return 1048576; }
function wp_parse_url(string $url): array|false { return parse_url($url); }
function maybe_serialize(mixed $value): string { return is_array($value) || is_object($value) ? serialize($value) : (string) $value; }
function maybe_unserialize(mixed $value): mixed {
    if (! is_string($value) || ! preg_match('/^(a|O|s|i|b|d):|^N;$/', $value)) return $value;
    $decoded = @unserialize($value, array('allowed_classes' => false)); return $decoded === false && $value !== 'b:0;' ? $value : $decoded;
}
function wp_cache_delete(int|string $id, string $group): bool { $GLOBALS['cacheDeletes'][] = array($id, $group); return true; }
function clean_post_cache(int $id): void { $GLOBALS['cacheDeletes'][] = array($id, 'posts'); }
define('ARRAY_A', 'ARRAY_A');
final class MusicControlsWpdbStub
{
    public string $postmeta = 'wp_postmeta';
    public string $posts = 'wp_posts';
    public string $options = 'wp_options';
    public string $last_error = '';
    private array $prepared = array();
    public function prepare(string $query, mixed ...$args): string {
        $token = 'query-'.count($this->prepared); $this->prepared[$token] = array($query, $args); return $token;
    }
    private function rows(string $kind, int $id, string $key): array {
        $rows = array();
        if ($kind === 'meta') {
            foreach ($GLOBALS['meta'][$id][$key] ?? array() as $index => $value) {
                $GLOBALS['metaIds'][$id][$key][$index] ??= (string) ++$GLOBALS['nextRowId'];
                $rows[] = array('row_id' => $GLOBALS['metaIds'][$id][$key][$index], 'raw_value' => maybe_serialize($value));
            }
        } elseif ($kind === 'title') {
            if (isset($GLOBALS['posts'][$id])) $rows[] = array('row_id' => (string) $id, 'raw_value' => $GLOBALS['posts'][$id]->post_title);
        } elseif (array_key_exists($key, $GLOBALS['options'])) {
            $GLOBALS['optionIds'][$key] ??= (string) ++$GLOBALS['nextRowId'];
            $rows[] = array('row_id' => $GLOBALS['optionIds'][$key], 'raw_value' => maybe_serialize($GLOBALS['options'][$key]));
        }
        return $rows;
    }
    public function get_results(string $token, string $mode): array {
        if ($GLOBALS['failRead']) { $GLOBALS['failRead'] = false; throw new RuntimeException('Injected raw read failure'); }
        [$query, $args] = $this->prepared[$token]; $this->last_error = '';
        if (str_contains($query, 'FROM wp_postmeta')) {
            $rows = $this->rows('meta', (int) $args[0], $args[1]);
            // MusicLibrary uses actual column names; Controls uses uniform aliases.
            return str_contains($query, ' AS row_id') ? $rows : array_map(static fn (array $row): array => array('meta_id' => $row['row_id'], 'meta_value' => $row['raw_value']), $rows);
        }
        if (str_contains($query, 'FROM wp_posts')) return $this->rows('title', (int) $args[0], 'post_title');
        if (str_contains($query, 'FROM wp_options')) return $this->rows('option', 0, $args[0]);
        throw new RuntimeException('Unexpected read SQL');
    }
    public function query(string $token): int|false {
        [$query, $args] = $this->prepared[$token]; $delete = str_starts_with($query, 'DELETE');
        if (str_contains($query, 'wp_postmeta')) {
            $kind = 'meta'; $column = 'meta_value';
            if ($delete) { [$rowId, $id, $key, $expected] = $args; $target = null; }
            else [$target, $rowId, $id, $key, $expected] = $args;
        } elseif (str_contains($query, 'wp_posts')) {
            $kind = 'title'; $column = 'post_title'; [$target, $id, $expected] = $args; $rowId = $id; $key = 'post_title';
        } elseif (str_contains($query, 'wp_options')) {
            $kind = 'option'; $column = 'option_value'; $id = 0;
            if ($delete) { [$rowId, $key, $expected] = $args; $target = null; }
            else [$target, $rowId, $key, $expected] = $args;
        } else throw new RuntimeException('Unexpected write SQL');
        if (! str_contains($query, 'BINARY '.$column.' = BINARY %s')) throw new RuntimeException('Missing byte-exact CAS condition');
        $GLOBALS['casWrites'][] = array($kind, $id, $key, $target, $expected, $delete);
        if ($GLOBALS['beforeCas'] && ($GLOBALS['beforeCas'])($kind, (int) $id, $key, $target) === false) return false;
        $rows = $this->rows($kind, (int) $id, $key);
        if (count($rows) !== 1 || (string) $rows[0]['row_id'] !== (string) $rowId || $rows[0]['raw_value'] !== $expected) return 0;
        if ($kind === 'meta') {
            if ($delete) unset($GLOBALS['meta'][$id][$key], $GLOBALS['metaIds'][$id][$key]);
            else $GLOBALS['meta'][$id][$key] = array(maybe_unserialize($target));
        } elseif ($kind === 'title') $GLOBALS['posts'][$id]->post_title = $target;
        elseif ($delete) unset($GLOBALS['options'][$key], $GLOBALS['optionIds'][$key]);
        else $GLOBALS['options'][$key] = maybe_unserialize($target);
        return 1;
    }
}
$wpdb = new MusicControlsWpdbStub();

$plugin = getenv('APERSITE_TEST_PLUGIN_DIR') ?: dirname(__DIR__).'/app/wp-content/plugins/apersite-core';
foreach (array('Support/Validator', 'Media/MediaStorageDriver', 'Media/LocalFilesystemDriver', 'Media/R2Driver', 'Media/InvalidMediaStorageDriver', 'Media/MediaStorage', 'Content/MusicLibrary', 'Admin/MusicControls') as $class) require_once $plugin.'/src/'.$class.'.php';
use Apersite\Core\Content\MusicLibrary as Music;
use Apersite\Core\Admin\MusicControls as Controls;

$temporary = sys_get_temp_dir().'/apersite-music-controls-'.bin2hex(random_bytes(6)); mkdir($temporary);
$checks = array(); $failure = null; $sequence = 0;
$assert = static function (string $name, bool $pass) use (&$checks): void { $checks[] = array('name' => $name, 'pass' => $pass); if (! $pass) throw new RuntimeException($name); };
$error = static fn (mixed $result, string $code): bool => $result instanceof WP_Error && $result->get_error_code() === $code;
$state = static fn (): array => array('titles' => array_map(static fn (WP_Post $post): string => $post->post_title, $GLOBALS['posts']), 'meta' => $GLOBALS['meta'], 'options' => $GLOBALS['options']);
$reset = static function (bool $registered = false) use ($temporary, &$sequence): void {
    $GLOBALS['uploads'] = $temporary.'/case-'.(++$sequence); mkdir($GLOBALS['uploads']);
    foreach (array('posts', 'meta', 'options', 'writes', 'denied', 'sanitizers', 'metaDefaults', 'metaIds', 'optionIds', 'cacheDeletes', 'casWrites') as $key) $GLOBALS[$key] = array();
    $GLOBALS['nextRowId'] = 10;
    $GLOBALS['allow'] = true; $GLOBALS['beforeWrite'] = $GLOBALS['afterWrite'] = $GLOBALS['titleFilter'] = $GLOBALS['beforeCas'] = null;
    $GLOBALS['postResultError'] = $GLOBALS['optionResultFalse'] = false;
    $GLOBALS['failRead'] = false;
    Music::register();
    foreach (array('_aper_source_filename' => 'sourceFilename', '_aper_format' => 'format', '_aper_storage_key' => 'storageKey', '_aper_source_sha256' => 'assetId', '_aper_delivery_sha256' => 'assetId') as $key => $method) {
        $GLOBALS['sanitizers'][$key] = array(\Apersite\Core\Support\Validator::class, $method);
        $GLOBALS['metaDefaults'][$key] = '';
    }
    foreach (array(1, 2) as $id) {
        $GLOBALS['posts'][$id] = new WP_Post($id, 'Original \\ title '.$id);
        $name = $id === 1 ? '中文 音频.wav' : 'second.wav';
        $GLOBALS['meta'][$id] = array('_wp_attached_file' => array($name));
        $data = str_repeat(pack('v', $id), 800);
        file_put_contents($GLOBALS['uploads'].'/'.$name, 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', strlen($data)).$data);
        if ($registered && is_wp_error(Music::registerAttachment($id))) throw new RuntimeException('Fixture registration failed');
    }
    if ($registered) $GLOBALS['options'][Music::OPTION] = array(Music::inspectAttachment(1)['id'], Music::inspectAttachment(2)['id']);
    $GLOBALS['meta'][1][Music::META_ARTIST] = array('Original \\ artist');
    $GLOBALS['writes'] = array();
};
$request = static fn (): array => array('_wpnonce' => 'valid', 'music_form_present' => '1', 'tracks' => array(
    array('attachment_id' => '1', 'title' => '<b>曲目 \\ "一"</b>', 'artist' => '<i>作者 \\ 甲</i>'),
    array('attachment_id' => '2', 'title' => 'New two', 'artist' => 'Artist two')));
$laterFailure = static function (string $kind, int $id, string $key, mixed $value): bool {
    return ! ($kind === 'title' && $id === 2 && $value === 'New two');
};
try {
    $reset(); $allow = false; $assert('capability denies before writes', $error(Controls::saveRequest($request()), 'music_forbidden') && $writes === array());
    $allow = true; $input = $request(); $input['_wpnonce'] = 'bad'; $assert('nonce denies before writes', $error(Controls::saveRequest($input), 'music_nonce') && $writes === array());
    $input = $request(); unset($input['music_form_present']); $assert('missing marker cannot clear playlist', $error(Controls::saveRequest($input), 'music_form') && $writes === array());
    $denied = array(2); $assert('later attachment permission failure causes zero writes', $error(Controls::saveRequest($request()), 'music_forbidden') && $writes === array());
    $reset(); $posts[2]->post_mime_type = 'image/jpeg'; $assert('later invalid real MIME causes zero writes', $error(Controls::saveRequest($request()), 'music_mime') && $writes === array());
    $reset(true); $posts[3] = clone $posts[2]; $posts[3]->ID = 3; $meta[3] = $meta[2]; $assert('later ambiguous SHA rejects before earlier public metadata changes', $error(Controls::saveRequest($request()), 'music_duplicate') && $writes === array());
    $reset(); $meta[2][Music::META_ARTIST] = array('a', 'b'); $assert('single meta with multiple raw values rejected before writes', $error(Controls::saveRequest($request()), 'music_meta') && $writes === array());
    $reset(); $failRead = true; $assert('raw before-image read exception prevents all writes', $error(Controls::saveRequest($request()), 'music_read') && $writes === array());
    $reset(); $input = $request(); $input['tracks'][1]['artist'] = '';
    $assert('optional empty artist persists despite virtual WP metadata default', Controls::saveRequest($input) === true && metadata_exists('post', 2, Music::META_ARTIST) && get_post_meta(2, Music::META_ARTIST) === '');

    $reset(); $result = Controls::saveRequest($request());
    $assert('successful save uses actual library with slash-preserving plain text', $result === true && $posts[1]->post_title === '曲目 \\ "一"' && get_post_meta(1, Music::META_ARTIST) === '作者 \\ 甲');
    $assert('source filename oracle uses registered WordPress sanitizer', get_post_meta(1, '_aper_source_filename') === '中文-音频.wav' && is_file($uploads.'/中文 音频.wav'));
    $assert('virtual registered metadata defaults do not become physical before-images', metadata_exists('post', 1, '_aper_format') && get_post_meta(1, '_aper_format') === 'wav');
    $assert('success playlist is exact stable SHA order', get_option(Music::OPTION) === array(Music::inspectAttachment(1)['id'], Music::inspectAttachment(2)['id']));
    $assert('successful editing uses WP APIs and never recovery SQL', $casWrites === array());
    $writes = array(); $assert('repeat same save is valid', Controls::saveRequest($request()) === true);
    $assert('explicit empty request clears playlist', Controls::saveRequest(array('_wpnonce' => 'valid', 'music_form_present' => '1', 'tracks' => array())) === true && get_option(Music::OPTION) === array());

    $reset(true); $before = $state(); $beforeWrite = $laterFailure; $result = Controls::saveRequest($request());
    $assert('later title failure restores already-public earlier title and artist exactly', is_wp_error($result) && $result->get_error_data()['recovery'] === 'rolled_back' && $state() === $before);
    $reset(); $before = $state(); $beforeWrite = $laterFailure; $result = Controls::saveRequest($request());
    $assert('new registrations roll back original absent/existing metadata and absent playlist', is_wp_error($result) && $result->get_error_data()['recovery'] === 'rolled_back' && $state() === $before);
    $assert('rollback preserves originals and all verified canonical copies', is_file($uploads.'/中文 音频.wav') && is_file($uploads.'/second.wav') && count(glob($uploads.'/music/*/original.wav')) === 2 && count($result->get_error_data()['retained_files']) === 2);
    $reset(true); $before = $state(); $beforeWrite = static fn (string $kind, int $id, string $key, mixed $value): bool => ! ($kind === 'meta' && $id === 2 && $key === Music::META_ARTIST && $value === 'Artist two');
    $result = Controls::saveRequest($request()); $assert('later artist failure restores earlier and current title', is_wp_error($result) && $state() === $before);
    $reset(true); $before = $state(); $input = $request(); $input['tracks'] = array_reverse($input['tracks']);
    $beforeWrite = static fn (string $kind): bool => $kind !== 'option'; $result = Controls::saveRequest($input);
    $assert('playlist write failure restores all completed editorial changes', is_wp_error($result) && $state() === $before);
    $reset(); $before = $state(); $optionResultFalse = true; $result = Controls::saveRequest($request());
    $assert('playlist writes then reports failure restores original option absence', is_wp_error($result) && $state() === $before);
    $reset(true); $before = $state(); $afterWrite = static function (string $kind, int $id): void { if ($kind === 'title' && $id === 2) $GLOBALS['postResultError'] = true; };
    $result = Controls::saveRequest($request()); $assert('post API error after write is included in recovery', is_wp_error($result) && $state() === $before);

    $reset(true); $beforeWrite = static function (string $kind, int $id, string $key, mixed $value) use ($laterFailure): bool {
        if ($kind === 'title' && $id === 2 && $value === 'New two') $GLOBALS['posts'][1]->post_title = 'Concurrent owner value';
        return $laterFailure($kind, $id, $key, $value);
    };
    $result = Controls::saveRequest($request());
    $assert('unknown concurrent earlier title is retained with explicit partial recovery', $error($result, 'music_partial') && $posts[1]->post_title === 'Concurrent owner value' && $result->get_error_data()['unrestored_fields'][0]['reason'] === 'concurrent_or_unrecognized_value');
    $reset(true); $beforeWrite = $laterFailure; $meta[1][Music::META_ARTIST] = array('<b>Legacy illegal artist</b>'); $result = Controls::saveRequest($request());
    $assert('old metadata rejected by current sanitizer is not forced back', $error($result, 'music_partial') && get_post_meta(1, Music::META_ARTIST) === '作者 \\ 甲' && $result->get_error_data()['unrestored_fields'][0]['reason'] === 'original_value_rejected_by_sanitizer');
    $assert('partial response includes exact before-image and actionable field details', str_contains($result->get_error_message(), '附件 1 / '.Music::META_ARTIST) && in_array(array('<b>Legacy illegal artist</b>'), array_column($result->get_error_data()['before_images'], 'before'), true));
    $reset(true); $beforeWrite = $laterFailure; $beforeCas = static fn (string $kind, int $id): bool => ! ($kind === 'title' && $id === 1);
    $result = Controls::saveRequest($request()); $assert('restore failure is partial rather than false rollback success', $error($result, 'music_partial') && $posts[1]->post_title === '曲目 \\ "一"' && $result->get_error_data()['unrestored_fields'][0]['reason'] === 'restore_cas_or_readback_failed');
    $reset(true); $beforeWrite = $laterFailure; $afterWrite = static function (string $kind, int $id, string $key, mixed $value): void {
        if ($kind === 'meta' && $id === 1 && $key === Music::META_ARTIST && $value === '作者 \\ 甲') $GLOBALS['meta'][2][Music::META_ARTIST] = array('Concurrent before second row');
    };
    $result = Controls::saveRequest($request()); $assert('future-row conflict aborts without overwriting unattempted external values', is_wp_error($result) && get_post_meta(2, Music::META_ARTIST) === 'Concurrent before second row' && $posts[1]->post_title === 'Original \\ title 1');
    $reset(true); $afterWrite = static function (string $kind, int $id, string $key, mixed $value): void {
        if ($kind === 'meta' && $id === 1 && $key === Music::META_ARTIST && $value === '作者 \\ 甲') $GLOBALS['meta'][1][$key] = array('Filtered unknown value');
    };
    $result = Controls::saveRequest($request()); $assert('write success with unexpected readback cannot pass or overwrite unknown value', $error($result, 'music_partial') && get_post_meta(1, Music::META_ARTIST) === 'Filtered unknown value');
    $reset(true); $meta[2][Music::META_ARTIST] = array(''); $before = $state(); $beforeWrite = $laterFailure; $result = Controls::saveRequest($request());
    $assert('existing empty meta remains distinct from absent meta after recovery', is_wp_error($result) && $state() === $before && metadata_exists('post', 2, Music::META_ARTIST));
    $reset(); $writes = array(); $assert('empty list with absent option remains absent', Controls::saveRequest(array('_wpnonce' => 'valid', 'music_form_present' => '1')) === true && ! array_key_exists(Music::OPTION, $options) && $writes === array());
    $reset(); $before = $state(); $beforeWrite = static fn (string $kind, int $id, string $key): bool => ! ($kind === 'meta' && $id === 2 && $key === '_aper_storage_key');
    $result = Controls::saveRequest($request());
    $assert('actual Library registration failure and earlier completed row share batch recovery', is_wp_error($result) && $result->get_error_data()['recovery'] === 'rolled_back' && $state() === $before && isset($result->get_error_data()['cause_details']['attempted_meta']));
    $reset(); $sha2 = Music::inspectAttachment(2)['id']; $replacedRow = null;
    $beforeWrite = static function (string $kind, int $id, string $key) use (&$replacedRow): bool {
        if ($kind === 'meta' && $id === 2 && $key === '_aper_delivery_sha256') {
            // Another writer deletes the row Library wrote and recreates equal bytes.
            $replacedRow = $GLOBALS['metaIds'][2]['_aper_source_sha256'][0];
            unset($GLOBALS['metaIds'][2]['_aper_source_sha256']);
            return false;
        }
        return true;
    };
    $result = Controls::saveRequest($request());
    $assert('outer recovery respects Library refusal of same-value replacement meta row', $error($result, 'music_partial') && get_post_meta(2, '_aper_source_sha256') === $sha2
        && $metaIds[2]['_aper_source_sha256'][0] !== $replacedRow && in_array('_aper_source_sha256', $result->get_error_data()['cause_details']['unrestored_meta'], true)
        && $result->get_error_data()['unrestored_fields'][0]['reason'] === 'registration_recovery_refused');
    $reset(); $canonical2 = Music::inspectAttachment(2)['storage_key'];
    $beforeWrite = static function (string $kind, int $id, string $key) use ($canonical2): bool {
        if ($kind === 'meta' && $id === 2 && $key === '_aper_delivery_sha256') { $GLOBALS['meta'][2]['_aper_storage_key'] = array($canonical2); return false; }
        return true;
    };
    $result = Controls::saveRequest($request());
    $assert('Library attempted_meta excludes later unattempted field even when its external value equals target', is_wp_error($result) && get_post_meta(2, '_aper_storage_key') === $canonical2 && ! array_filter($result->get_error_data()['before_images'], static fn (array $field): bool => $field['attachment_id'] === 2 && $field['key'] === '_aper_storage_key'));
    $reset(); $canonical2 = Music::inspectAttachment(2)['storage_key'];
    $beforeWrite = static function (string $kind, int $id, string $key) use ($canonical2): bool {
        if ($kind === 'meta' && $id === 2 && $key === '_aper_delivery_sha256') { $GLOBALS['meta'][2]['_aper_storage_key'] = array($canonical2); throw new RuntimeException('Interrupted registration without receipt'); }
        return true;
    };
    $result = Controls::saveRequest($request());
    $assert('interrupted multi-field registration without receipt cannot claim ownership of later values', $error($result, 'music_partial') && get_post_meta(2, '_aper_storage_key') === $canonical2 && $posts[1]->post_title === 'Original \\ title 1');

    $reset(); $beforeWrite = static fn (string $kind): bool => $kind !== 'option';
    $beforeCas = static function (string $kind, int $id, string $key, mixed $target): bool {
        if ($kind === 'meta' && $id === 2 && $key === Music::META_ARTIST && $target === null) $GLOBALS['meta'][2][$key] = array('Concurrent just before DELETE');
        return true;
    };
    $result = Controls::saveRequest($request());
    $assert('atomic DELETE CAS retains a value changed after the final read', $error($result, 'music_partial') && get_post_meta(2, Music::META_ARTIST) === 'Concurrent just before DELETE');
    $reset(); $meta[2][Music::META_ARTIST] = array(''); $beforeWrite = static fn (string $kind): bool => $kind !== 'option';
    $beforeCas = static function (string $kind, int $id, string $key): bool {
        if ($kind === 'meta' && $id === 2 && $key === Music::META_ARTIST) $GLOBALS['meta'][2][$key] = array('artist two');
        return true;
    };
    $result = Controls::saveRequest($request());
    $assert('atomic metadata UPDATE uses binary comparison even for empty original value', $error($result, 'music_partial') && get_post_meta(2, Music::META_ARTIST) === 'artist two');
    $reset(true); $beforeWrite = $laterFailure;
    $beforeCas = static function (string $kind, int $id): bool { if ($kind === 'title' && $id === 1) $GLOBALS['posts'][1]->post_title = 'Concurrent title at CAS'; return true; };
    $result = Controls::saveRequest($request());
    $assert('atomic title CAS cannot replace a just-changed title', $error($result, 'music_partial') && $posts[1]->post_title === 'Concurrent title at CAS');
    $reset(); $optionResultFalse = true;
    $beforeCas = static function (string $kind): bool { if ($kind === 'option') $GLOBALS['options'][Music::OPTION] = array('concurrent-option'); return true; };
    $result = Controls::saveRequest($request());
    $assert('atomic playlist CAS preserves a concurrently changed option', $error($result, 'music_partial') && get_option(Music::OPTION) === array('concurrent-option'));
    $assert('recovery invalidates post metadata/title and all option cache forms', in_array(array(1, 'post_meta'), $cacheDeletes, true) && in_array(array(1, 'posts'), $cacheDeletes, true)
        && in_array(array(Music::OPTION, 'options'), $cacheDeletes, true) && in_array(array('alloptions', 'options'), $cacheDeletes, true) && in_array(array('notoptions', 'options'), $cacheDeletes, true));
    $reset(true); $beforeWrite = $laterFailure;
    $beforeCas = static function (string $kind, int $id): bool { if ($kind === 'title' && $id === 1) throw new RuntimeException('Injected SQL exception'); return true; };
    $result = Controls::saveRequest($request());
    $assert('SQL recovery exception becomes explicit partial status', $error($result, 'music_partial') && $result->get_error_data()['unrestored_fields'][0]['reason'] === 'restore_exception');
} catch (Throwable $exception) { $failure = $exception->getMessage(); }
finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    rmdir($temporary);
}
echo json_encode(array('scope' => 'Real MusicControls and MusicLibrary, isolated WP stubs including slashing/sanitizers; self-generated local WAV; no WP bootstrap or database',
    'checks' => $checks, 'failure' => $failure, 'temporaryRemoved' => ! is_dir($temporary)), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT).PHP_EOL;
exit($failure === null ? 0 : 1);
