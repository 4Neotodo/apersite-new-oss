<?php

declare(strict_types=1);

namespace Apersite\Core\Content;

use Apersite\Core\Media\MediaStorage;
use Apersite\Core\Support\Validator;

/** Independent audio identities; never enters the image/video asset namespace. */
final class MusicLibrary
{
    public const META_ID = '_aper_music_asset_id';
    public const META_ARTIST = '_aper_music_artist';
    public const OPTION = 'apersite_music_playlist';
    public const LIMIT = 50;
    private const PLAYBACK_CACHE_SECONDS = 30;

    public static function register(): void
    {
        foreach (array(self::META_ID, self::META_ARTIST) as $key) {
            register_post_meta('attachment', $key, array(
                'type' => 'string', 'single' => true, 'show_in_rest' => false,
                'sanitize_callback' => 'sanitize_text_field',
                'auth_callback' => static fn (): bool => current_user_can('manage_options'),
            ));
        }
    }

    public static function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    /** Exact matches include nonpublic/trash records so duplicates fail closed. */
    private static function matchingAttachments(string $id): array
    {
        return get_posts(array('post_type' => 'attachment', 'post_status' => array('inherit', 'publish', 'private', 'draft', 'pending', 'trash'),
            'numberposts' => -1, 'fields' => 'ids', 'meta_key' => self::META_ID, 'meta_value' => $id, 'orderby' => 'ID', 'order' => 'ASC'));
    }

    public static function findAttachmentById(string $id): int
    {
        if (! self::validId($id)) {
            return 0;
        }
        $matches = self::matchingAttachments($id);
        if (count($matches) !== 1) {
            return 0;
        }
        $post = get_post((int) $matches[0]);
        return $post instanceof \WP_Post && $post->post_type === 'attachment' && in_array($post->post_status, array('inherit', 'publish'), true) ? (int) $post->ID : 0;
    }

    /** Read local bytes only. This method never downloads wp_get_attachment_url. */
    public static function inspectAttachment(int $attachmentId, bool $verifyBytes = true): array|\WP_Error
    {
        $post = get_post($attachmentId);
        if (! $post instanceof \WP_Post || $post->post_type !== 'attachment' || ! in_array($post->post_status, array('inherit', 'publish'), true)) {
            return new \WP_Error('music_attachment', '音乐附件不存在或已失效。');
        }
        if ((string) get_post_meta($attachmentId, '_aper_asset_id', true) !== '' || (string) get_post_meta($attachmentId, '_aper_media_type', true) !== '') {
            return new \WP_Error('music_namespace', '不能把现有图片或视频身份登记为音乐。');
        }
        $uploads = wp_upload_dir(null, false);
        $baseDirectory = (string) ($uploads['basedir'] ?? '');
        $root = empty($uploads['error']) && ! is_link($baseDirectory) ? realpath($baseDirectory) : false;
        $supplied = get_attached_file($attachmentId, true);
        if (! is_string($supplied) || $supplied === '' || preg_match('~^[a-z][a-z0-9+.-]*://~i', $supplied)) {
            return new \WP_Error('music_path', '必须选择站点 uploads 中已上传的音频。');
        }
        $path = realpath($supplied);
        $normal = static fn (string $v): string => str_replace('\\', '/', $v);
        if (! $root || ! $path || ! is_file($path) || ! is_readable($path) || is_link($supplied)) {
            return new \WP_Error('music_path', '音乐文件不存在、不可读或是符号链接。');
        }
        $prefix = rtrim($normal($root), '/') . '/';
        $candidate = $normal($path);
        $comparePrefix = PHP_OS_FAMILY === 'Windows' ? strtolower($prefix) : $prefix;
        $comparePath = PHP_OS_FAMILY === 'Windows' ? strtolower($candidate) : $candidate;
        if (! str_starts_with($comparePath, $comparePrefix)) {
            return new \WP_Error('music_path', '音乐文件必须位于真实 uploads 根目录内。');
        }
        $relative = substr($candidate, strlen($prefix));
        $format = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $aliases = array('mp3' => array('audio/mpeg', 'audio/mp3'), 'wav' => array('audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'));
        $detected = class_exists(\finfo::class) ? (new \finfo(FILEINFO_MIME_TYPE))->file($path) : false;
        $checked = wp_check_filetype_and_ext($path, basename($path), get_allowed_mime_types());
        if (! isset($aliases[$format]) || ! in_array((string) $post->post_mime_type, $aliases[$format], true)
            || ! in_array((string) $detected, $aliases[$format], true)
            || ($checked['ext'] ?? '') !== $format || ! in_array((string) ($checked['type'] ?? ''), $aliases[$format], true)) {
            return new \WP_Error('music_mime', '只接受内容、扩展名和站点许可一致的 MP3/WAV 文件。');
        }
        $size = filesize($path);
        if (! is_int($size) || $size <= 0 || $size > wp_max_upload_size()) {
            return new \WP_Error('music_size', '音乐文件为空或超过站点上传限制。');
        }
        $storedId = (string) get_post_meta($attachmentId, self::META_ID, true);
        $sha = $verifyBytes || $storedId === '' ? hash_file('sha256', $path) : $storedId;
        if (! self::validId($sha)) {
            return new \WP_Error('music_hash', '无法读取音乐文件身份。');
        }
        if ($storedId !== '' && ($storedId !== $sha
            || (string) get_post_meta($attachmentId, '_aper_source_sha256', true) !== $sha
            || (string) get_post_meta($attachmentId, '_aper_delivery_sha256', true) !== $sha)) {
            return new \WP_Error('music_changed', '音乐文件或身份已改变，需要重新登记新附件。');
        }
        $canonicalKey = 'music/' . $sha . '/original.' . $format;
        $key = (string) get_post_meta($attachmentId, '_aper_storage_key', true);
        if ($storedId !== '' && ($key !== $canonicalKey || $relative !== $canonicalKey || Validator::storageKey($key) !== $key)) {
            return new \WP_Error('music_storage', '音乐存储标识无效。');
        }
        // Keep raw editorial values for package before-images. Sanitize only
        // the public projection, never the snapshot used for conflict checks.
        $title = (string) $post->post_title;
        return array('id' => $sha, 'attachment_id' => $attachmentId, 'title' => $title,
            'artist' => (string) get_post_meta($attachmentId, self::META_ARTIST, true),
            'mime' => $format === 'mp3' ? 'audio/mpeg' : 'audio/wav', 'format' => $format,
            'source_sha256' => $sha, 'delivery_sha256' => $sha, 'storage_key' => $canonicalKey,
            'relative_path' => $relative, 'source_filename' => $storedId !== '' ? (string) get_post_meta($attachmentId, '_aper_source_filename', true) : basename($path), 'path' => $path, 'size' => $size,
            'src' => (string) wp_get_attachment_url($attachmentId), 'valid' => true, 'error' => null);
    }

    public static function registerAttachment(int $attachmentId): string|\WP_Error
    {
        if (! current_user_can('manage_options') || ! current_user_can('edit_post', $attachmentId)) {
            return new \WP_Error('music_forbidden', '没有管理此音乐附件的权限。');
        }
        $record = self::inspectAttachment($attachmentId);
        if (is_wp_error($record)) {
            return $record;
        }
        $matches = self::matchingAttachments($record['id']);
        if (count($matches) > 1 || ($matches !== array() && (int) $matches[0] !== $attachmentId)) {
            return new \WP_Error('music_duplicate', '相同音乐已经登记，请选择原附件。');
        }
        // Canonical ASCII paths support original Chinese filenames while keeping
        // the existing storage-key and local/R2 publishing contracts unchanged.
        $copy = self::canonicalCopy($record);
        if (is_wp_error($copy)) {
            return $copy;
        }
        $values = array('_wp_attached_file' => $record['storage_key'], '_aper_source_sha256' => $record['id'], '_aper_delivery_sha256' => $record['id'],
            '_aper_source_filename' => $record['source_filename'], '_aper_format' => $record['format'],
            '_aper_storage_key' => $record['storage_key'], self::META_ID => $record['id']);
        $before = array();
        foreach ($values as $key => $value) {
            $before[$key] = self::registrationMetaRows($attachmentId, $key);
            if (count($before[$key]) > 1) {
                return self::registrationFailure($attachmentId, array(), $copy, '音乐元数据存在多值冲突，未开始登记。', array($key));
            }
        }
        $attempted = array();
        foreach ($values as $key => $value) {
            // WordPress sanitizers can normalize source filenames. Track the
            // exact expected stored bytes, not the unsanitized input spelling.
            $expected = (string) maybe_serialize(sanitize_meta($key, $value, 'post', 'attachment'));
            $current = self::registrationMetaRows($attachmentId, $key);
            if (count($current) === 1 && $current[0]['meta_value'] === $expected) {
                continue;
            }
            if ($current !== $before[$key]) {
                return self::registrationFailure($attachmentId, $attempted, $copy, '登记期间音乐元数据已改变，已停止保存。', array($key));
            }
            $attempted[$key] = array('before' => $before[$key], 'expected' => $expected, 'written' => null);
            $saved = $key === '_wp_attached_file' ? update_attached_file($attachmentId, $copy['path']) : update_post_meta($attachmentId, $key, wp_slash($value));
            $after = self::registrationMetaRows($attachmentId, $key);
            if (count($after) === 1 && $after[0]['meta_value'] === $expected) {
                $attempted[$key]['written'] = $after[0];
            }
            if ($saved === false || $attempted[$key]['written'] === null) {
                return self::registrationFailure($attachmentId, $attempted, $copy, '音乐登记保存或读回失败，播放列表未更新。');
            }
        }
        $verified = self::inspectAttachment($attachmentId);
        if (self::findAttachmentById($record['id']) !== $attachmentId || is_wp_error($verified)
            || $verified['path'] !== $copy['path']) {
            return self::registrationFailure($attachmentId, $attempted, $copy, '音乐登记读回不一致，未启用播放。');
        }
        return $record['id'];
    }

    /** Create/reuse verified bytes without overwriting or deleting any file. */
    private static function canonicalCopy(array $record): array|\WP_Error
    {
        $uploads = wp_upload_dir(null, false);
        $baseDirectory = (string) ($uploads['basedir'] ?? '');
        $root = empty($uploads['error']) && ! is_link($baseDirectory) ? realpath($baseDirectory) : false;
        if (! $root) {
            return new \WP_Error('music_path', 'uploads 根目录不可用。');
        }
        $directory = $root;
        foreach (array('music', $record['id']) as $part) {
            $directory .= DIRECTORY_SEPARATOR . $part;
            // A link must not redirect the destination, even inside uploads.
            if (is_link($directory) || (file_exists($directory) && ! is_dir($directory))
                || (! is_dir($directory) && ! @mkdir($directory, 0755))) {
                return new \WP_Error('music_copy', '无法安全建立音乐规范目录。');
            }
            $resolved = realpath($directory);
            if ($resolved === false || ! self::insideRoot($resolved, $root)) {
                return new \WP_Error('music_path', '音乐规范目录超出 uploads 根目录。');
            }
        }
        $target = $directory . DIRECTORY_SEPARATOR . 'original.' . $record['format'];
        $created = false;
        if (is_link($target)) {
            return new \WP_Error('music_path', '音乐规范文件不能是符号链接。');
        }
        if (! file_exists($target)) {
            $output = @fopen($target, 'x+b');
            if ($output === false) {
                return new \WP_Error('music_copy', '无法创建音乐规范副本。');
            }
            $created = true;
            $input = @fopen($record['path'], 'rb');
            $copied = $input === false ? false : stream_copy_to_stream($input, $output);
            if (is_resource($input)) {
                fclose($input);
            }
            fflush($output);
            fclose($output);
            if ($copied !== $record['size']) {
                return new \WP_Error('music_copy', '音乐副本未完整写入；原文件已保留。', array('cleanup_paths' => array($target)));
            }
        }
        clearstatcache(true, $target);
        $resolved = realpath($target);
        if ($resolved === false || is_link($target) || ! self::insideRoot($resolved, $root) || ! is_file($target)
            || hash_file('sha256', $target) !== $record['id']) {
            return new \WP_Error('music_copy', '音乐规范副本校验失败；未覆盖或删除文件。', array('cleanup_paths' => $created ? array($target) : array()));
        }
        return array('path' => $resolved, 'created' => $created);
    }

    private static function insideRoot(string $path, string $root): bool
    {
        $prefix = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $candidate = str_replace('\\', '/', $path);
        return str_starts_with(PHP_OS_FAMILY === 'Windows' ? strtolower($candidate) : $candidate,
            PHP_OS_FAMILY === 'Windows' ? strtolower($prefix) : $prefix);
    }

    /** Raw row identity/bytes are used only by the registration recovery path. */
    private static function registrationMetaRows(int $attachmentId, string $key): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC",
            $attachmentId, $key
        ), ARRAY_A);
    }

    private static function registrationFailure(int $attachmentId, array $attempted, array $copy, string $message, array $conflicts = array()): \WP_Error
    {
        global $wpdb;
        $unrestored = $conflicts;
        foreach (array_reverse($attempted, true) as $key => $attempt) {
            $current = self::registrationMetaRows($attachmentId, $key);
            if ($current === $attempt['before']) {
                continue;
            }
            if (count($current) !== 1 || $attempt['written'] === null || $current[0] !== $attempt['written']) {
                $unrestored[] = $key;
                continue;
            }
            $row = $attempt['written'];
            // Recovery alone uses conditional SQL: WordPress's value-based
            // delete first selects IDs, leaving a race before its later DELETE.
            // Compare the exact row ID and bytes atomically; never touch new rows
            // or a concurrent value, including a case-only difference.
            if ($attempt['before'] === array()) {
                $query = $wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_id = %d AND post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s",
                    (int) $row['meta_id'], $attachmentId, $key, $row['meta_value']);
            } else {
                $query = $wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s",
                    $attempt['before'][0]['meta_value'], (int) $row['meta_id'], $attachmentId, $key, $row['meta_value']);
            }
            $affected = $wpdb->query($query);
            wp_cache_delete($attachmentId, 'post_meta');
            if ($affected !== 1 || self::registrationMetaRows($attachmentId, $key) !== $attempt['before']) {
                $unrestored[] = $key;
            }
        }
        $unrestored = array_values(array_unique($unrestored));
        return new \WP_Error('music_write', $message . ($unrestored ? ' 存在冲突或未恢复字段，请检查故障记录。' : ' 本次尝试的元数据已恢复。'),
            array('attachment_id' => $attachmentId, 'attempted_meta' => array_keys($attempted), 'unrestored_meta' => $unrestored,
                'cleanup_paths' => $copy['created'] ? array($copy['path']) : array()));
    }

    public static function savePlaylist(array $ids): true|\WP_Error
    {
        if (! current_user_can('manage_options')) {
            return new \WP_Error('music_forbidden', '没有管理播放列表的权限。');
        }
        if (count($ids) > self::LIMIT || ! array_is_list($ids)) {
            return new \WP_Error('music_list', '播放列表最多 50 首，且必须是有序列表。');
        }
        $ordered = array();
        foreach ($ids as $id) {
            if (! self::validId($id)) {
                return new \WP_Error('music_id', '播放列表包含无效音乐身份。');
            }
            $attachment = self::findAttachmentById($id);
            $record = $attachment ? self::inspectAttachment($attachment) : new \WP_Error('music_missing', '音乐附件失效或身份重复。');
            if (is_wp_error($record)) {
                return $record;
            }
            if (! current_user_can('edit_post', $attachment) || sanitize_text_field($record['title']) === '') {
                return new \WP_Error('music_track', '音乐标题不能为空，且需要附件编辑权限。');
            }
            if (! in_array($id, $ordered, true)) {
                $ordered[] = $id;
            }
        }
        if (get_option(self::OPTION, array()) !== $ordered && ! update_option(self::OPTION, $ordered, false)) {
            return new \WP_Error('music_write', '播放列表保存失败。');
        }
        return true;
    }

    /** Public projection contains no private paths or environment-specific IDs. */
    public static function playlist(): array
    {
        $ids = get_option(self::OPTION, array());
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > self::LIMIT) {
            return array();
        }
        $result = array();
        foreach (array_unique(array_filter($ids, array(self::class, 'validId'))) as $id) {
            $attachment = self::findAttachmentById($id);
            $record = $attachment ? self::inspectForPlayback($attachment) : null;
            if (! is_array($record) || sanitize_text_field($record['title']) === '') {
                continue;
            }
            $status = MediaStorage::driver()->status();
            if (! $status['ready'] || ! self::publicUrlAllowed($record['src'], $status)) {
                continue;
            }
            $result[] = array('id' => $record['id'], 'title' => sanitize_text_field($record['title']),
                'artist' => sanitize_text_field($record['artist']), 'src' => $record['src']);
        }
        return $result;
    }

    /** Only public playback uses this bounded cache; all editorial/package
     * inspection still runs inspectAttachment(..., true) over the full bytes.
     * A same-stat content replacement is rechecked within at most 30 seconds.
     */
    private static function inspectForPlayback(int $attachmentId): array|\WP_Error
    {
        $record = self::inspectAttachment($attachmentId, false);
        if (is_wp_error($record)) {
            return $record;
        }
        $fingerprint = self::playbackFingerprint($record);
        $cachePath = false;
        try {
            $cachePath = self::playbackCachePath($record);
            if ($fingerprint !== false && $cachePath !== false && self::playbackCacheMatches($cachePath, $fingerprint)) {
                return $record;
            }
        } catch (\Throwable $exception) {
            $cachePath = false;
        }
        $verified = self::inspectAttachment($attachmentId, true);
        if (is_wp_error($verified)) {
            return $verified;
        }
        $after = self::playbackFingerprint($verified);
        if ($fingerprint === false || $after === false || $fingerprint !== $after) {
            return new \WP_Error('music_changed', '音乐文件在校验过程中改变，请重新加载。');
        }
        if ($cachePath !== false) {
            try {
                self::writePlaybackCache($cachePath, $fingerprint);
            } catch (\Throwable $exception) {
                // Cache availability never invalidates a completed full check.
            }
        }
        return $verified;
    }

    private static function playbackFingerprint(array $record): string|false
    {
        clearstatcache(true, $record['path']);
        $stat = @stat($record['path']);
        if (! is_array($stat) || $stat['size'] !== $record['size']) {
            return false;
        }
        // Including the projection and identity metadata invalidates a cache hit
        // after editorial/storage changes as well as ordinary filesystem writes.
        return hash('sha256', serialize(array($record, array_intersect_key($stat,
            array_flip(array('dev', 'ino', 'size', 'mtime', 'ctime', 'mode'))))));
    }

    private static function playbackCachePath(array $record): string|false
    {
        $temporary = realpath(sys_get_temp_dir());
        if ($temporary === false) {
            return false;
        }
        $site = (string) (wp_upload_dir(null, false)['basedir'] ?? '');
        $owner = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'php';
        // A CLI user must not create a private directory that prevents FPM's
        // different OS user from benefiting from its own validated cache.
        $directory = $temporary . DIRECTORY_SEPARATOR . 'apersite-music-validation-' . substr(hash('sha256', $site . "\0" . $owner), 0, 20);
        if (is_link($directory) || (file_exists($directory) && ! is_dir($directory))
            || (! is_dir($directory) && ! @mkdir($directory, 0700))) {
            return false;
        }
        clearstatcache(true, $directory);
        if (is_link($directory) || realpath($directory) !== $directory
            || (PHP_OS_FAMILY !== 'Windows' && ((fileperms($directory) & 0077) !== 0
                || (function_exists('posix_geteuid') && fileowner($directory) !== posix_geteuid())))) {
            return false;
        }
        $key = hash('sha256', $record['attachment_id'] . "\0" . $record['path'] . "\0" . $record['id']);
        return $directory . DIRECTORY_SEPARATOR . $key . '.json';
    }

    private static function playbackCacheMatches(string $path, string $fingerprint): bool
    {
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path) || ! is_readable($path)) {
            return false;
        }
        $size = @filesize($path);
        if (! is_int($size) || $size < 1 || $size > 512) {
            return false;
        }
        $bytes = @file_get_contents($path, false, null, 0, 513);
        $entry = is_string($bytes) ? json_decode($bytes, true) : null;
        if (! is_array($entry) || array_keys($entry) !== array('schema', 'fingerprint', 'verified_at')
            || $entry['schema'] !== 1 || $entry['fingerprint'] !== $fingerprint
            || (! is_float($entry['verified_at']) && ! is_int($entry['verified_at']))) {
            return false;
        }
        $age = microtime(true) - $entry['verified_at'];
        return $age >= 0 && $age < self::PLAYBACK_CACHE_SECONDS;
    }

    private static function writePlaybackCache(string $path, string $fingerprint): void
    {
        if (is_link($path) || (file_exists($path) && ! is_file($path))) {
            return;
        }
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(8));
        $stream = @fopen($temporary, 'x+b');
        if ($stream === false) {
            return;
        }
        @chmod($temporary, 0600);
        $bytes = json_encode(array('schema' => 1, 'fingerprint' => $fingerprint, 'verified_at' => microtime(true)));
        $written = is_string($bytes) && fwrite($stream, $bytes) === strlen($bytes) && fflush($stream);
        fclose($stream);
        if (! $written || ! @rename($temporary, $path)) {
            @unlink($temporary);
        }
    }

    private static function publicUrlAllowed(string $url, array $status): bool
    {
        $base = (string) ($status['public_base_url'] ?? '');
        if ($base === '') {
            $base = (string) (wp_upload_dir(null, false)['baseurl'] ?? '');
        }
        $parts = wp_parse_url($url);
        $expected = wp_parse_url($base);
        return is_array($parts) && is_array($expected) && in_array($parts['scheme'] ?? '', array('http', 'https'), true)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment'])
            && strtolower((string) ($parts['host'] ?? '')) === strtolower((string) ($expected['host'] ?? ''))
            && ($parts['scheme'] ?? '') === ($expected['scheme'] ?? '') && ($parts['port'] ?? null) === ($expected['port'] ?? null)
            && str_starts_with((string) ($parts['path'] ?? ''), rtrim((string) ($expected['path'] ?? ''), '/') . '/');
    }

    /** Read-only administrative/package inventory. Invalid rows remain visible. */
    public static function snapshot(): array
    {
        $tracks = array();
        foreach (get_posts(array('post_type' => 'attachment', 'post_status' => array('inherit', 'publish', 'private', 'draft', 'pending', 'trash'),
            'numberposts' => -1, 'fields' => 'ids', 'meta_key' => self::META_ID, 'orderby' => 'ID', 'order' => 'ASC')) as $attachment) {
            $id = (string) get_post_meta((int) $attachment, self::META_ID, true);
            $record = self::inspectAttachment((int) $attachment);
            if (is_wp_error($record) || self::findAttachmentById($id) !== (int) $attachment) {
                $record = array('id' => $id, 'attachment_id' => (int) $attachment, 'valid' => false,
                    'error' => is_wp_error($record) ? $record->get_error_message() : '音乐身份重复或失效。');
            } else {
                unset($record['path']);
            }
            $tracks[] = $record;
        }
        return array('playlist' => get_option(self::OPTION, array()), 'tracks' => $tracks);
    }
}
