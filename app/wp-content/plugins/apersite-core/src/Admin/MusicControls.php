<?php

declare(strict_types=1);

namespace Apersite\Core\Admin;

use Apersite\Core\Content\MusicLibrary;

final class MusicControls
{
    private const ACTION = 'apersite_save_music';

    public static function boot(): void
    {
        add_action('admin_menu', array(self::class, 'addPage'));
        add_action('admin_enqueue_scripts', array(self::class, 'enqueue'));
        add_action('admin_post_' . self::ACTION, array(self::class, 'save'));
    }

    public static function addPage(): void
    {
        add_media_page('背景音乐', '背景音乐', 'manage_options', 'apersite-music', array(self::class, 'render'));
    }

    public static function enqueue(string $hook): void
    {
        if ($hook === 'media_page_apersite-music') {
            wp_enqueue_media();
        }
    }

    /** Testable request boundary; no writes occur before complete validation. */
    public static function saveRequest(array $request): true|\WP_Error
    {
        if (! current_user_can('manage_options')) {
            return new \WP_Error('music_forbidden', '没有管理背景音乐的权限。');
        }
        $nonce = $request['_wpnonce'] ?? '';
        if (! is_string($nonce) || ! wp_verify_nonce($nonce, self::ACTION)) {
            return new \WP_Error('music_nonce', '页面已过期，请刷新后重新保存。');
        }
        if (($request['music_form_present'] ?? '') !== '1') {
            return new \WP_Error('music_form', '缺少播放列表保存标记。');
        }
        if (! empty($request['invalid_tracks'])) {
            return new \WP_Error('music_invalid', '请先移除失效条目，再保存播放列表。');
        }
        $rows = $request['tracks'] ?? array();
        if (! is_array($rows) || count($rows) > MusicLibrary::LIMIT) {
            return new \WP_Error('music_list', '播放列表最多包含 50 首音乐。');
        }
        $pending = array();
        $ids = array();
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_scalar($row['attachment_id'] ?? null)
                || ! ctype_digit((string) $row['attachment_id']) || (int) $row['attachment_id'] < 1
                || ! is_string($row['title'] ?? null) || ! is_string($row['artist'] ?? null)) {
                return new \WP_Error('music_input', '音乐条目格式无效。');
            }
            $attachment = (int) $row['attachment_id'];
            if (! current_user_can('edit_post', $attachment)) {
                return new \WP_Error('music_forbidden', '没有编辑所选附件的权限。');
            }
            $record = MusicLibrary::inspectAttachment($attachment);
            if (is_wp_error($record)) {
                return $record;
            }
            // findAttachmentById returns zero for both missing and ambiguous IDs.
            // Reject ambiguity before any earlier row can change public metadata.
            $matches = get_posts(array('post_type' => 'attachment', 'post_status' => array('inherit', 'publish', 'private', 'draft', 'pending', 'trash'),
                'numberposts' => -1, 'fields' => 'ids', 'meta_key' => MusicLibrary::META_ID, 'meta_value' => $record['id']));
            if (count($matches) > 1 || ($matches !== array() && (int) $matches[0] !== $attachment)) {
                return new \WP_Error('music_duplicate', '该音乐已登记，请从媒体库选择原附件。');
            }
            $title = sanitize_text_field($row['title']);
            $artist = sanitize_text_field($row['artist']);
            if ($title === '' || strlen($title) > 600 || strlen($artist) > 600) {
                return new \WP_Error('music_title', '请填写曲名，曲名和作者不能超过 600 字节。');
            }
            if (in_array($record['id'], $ids, true)) {
                return new \WP_Error('music_duplicate', '同一首音乐只能选择一次。');
            }
            $ids[] = $record['id'];
            $values = array('_wp_attached_file' => $record['storage_key'], '_aper_source_sha256' => $record['id'], '_aper_delivery_sha256' => $record['id'],
                '_aper_source_filename' => $record['source_filename'], '_aper_format' => $record['format'],
                '_aper_storage_key' => $record['storage_key'], MusicLibrary::META_ID => $record['id']);
            $registration = array();
            foreach ($values as $key => $value) {
                $registration[] = self::field('meta', $attachment, $key, array(sanitize_meta($key, $value, 'post', 'attachment')));
            }
            $editorial = array(self::field('title', $attachment, 'post_title', array($title)),
                self::field('meta', $attachment, MusicLibrary::META_ARTIST, array(sanitize_meta(MusicLibrary::META_ARTIST, $artist, 'post', 'attachment'))));
            foreach (array_merge($registration, $editorial) as $field) {
                if ($field['raw_before'] === null || self::decodeRows($field, $field['raw_before']) !== $field['before']) {
                    return new \WP_Error('music_read', '无法一致读取附件原始资料，请重新加载。');
                }
                if (count($field['before']) > 1) {
                    return new \WP_Error('music_meta', '附件 ' . $attachment . ' 的单值字段存在多条记录，请先处理后再保存。');
                }
            }
            $pending[] = array('attachment_id' => $attachment, 'id' => $record['id'], 'registration' => $registration, 'editorial' => $editorial,
                'files' => array('attachment_id' => $attachment, 'source_relative_path' => $record['relative_path'], 'canonical_relative_path' => $record['storage_key']));
        }
        $playlist = self::field('option', 0, MusicLibrary::OPTION, array($ids));
        if ($playlist['raw_before'] === null || count($playlist['raw_before']) > 1 || self::decodeRows($playlist, $playlist['raw_before']) !== $playlist['before']) {
            return new \WP_Error('music_read', '无法一致读取播放列表原始资料，请重新加载。');
        }
        // MusicLibrary intentionally leaves a missing empty option missing.
        if ($playlist['before'] === array() && $ids === array()) {
            $playlist['expected'] = array();
        }
        $journal = $retained = $completed = array();
        foreach ($pending as $row) {
            // All before-images were captured during preflight, not lazily after writes.
            foreach (array_merge($row['registration'], $row['editorial'], array($playlist)) as $field) {
                if (self::readField($field) !== $field['before']) {
                    return self::recover(new \WP_Error('music_conflict', '保存前资料已改变，请重新加载。'), $journal, $retained);
                }
            }
            $retained[] = $row['files'];
            $result = self::attempt($journal, $row['registration'], static function () use ($row): true|\WP_Error {
                $registered = MusicLibrary::registerAttachment($row['attachment_id']);
                return is_wp_error($registered) ? $registered : ($registered === $row['id'] ? true : new \WP_Error('music_write', '音乐登记身份读回不一致。'));
            });
            if (is_wp_error($result)) {
                return self::recover($result, $journal, $retained);
            }
            foreach ($row['editorial'] as $field) {
                $result = self::attempt($journal, array($field), static fn (): true|\WP_Error => self::writeField($field, $field['expected']));
                if (is_wp_error($result)) {
                    return self::recover($result, $journal, $retained);
                }
            }
            $completed = array_merge($completed, $row['registration'], $row['editorial']);
        }
        foreach ($completed as $field) {
            if (self::readField($field) !== $field['expected']) {
                return self::recover(new \WP_Error('music_conflict', '播放列表启用前，曲目资料已被其他操作改变。'), $journal, $retained);
            }
        }
        $result = self::attempt($journal, array($playlist), static fn (): true|\WP_Error => MusicLibrary::savePlaylist($ids));
        if (is_wp_error($result)) {
            return self::recover($result, $journal, $retained);
        }
        foreach (array_merge($completed, array($playlist)) as $field) {
            if (self::readField($field) !== $field['expected']) {
                return self::recover(new \WP_Error('music_conflict', '保存后的资料读回不一致。'), $journal, $retained);
            }
        }
        return true;
    }

    /** An empty list means absent; a one-item list preserves the exact raw value. */
    private static function field(string $kind, int $attachment, string $key, array $expected): array
    {
        $field = array('kind' => $kind, 'attachment_id' => $attachment, 'key' => $key, 'expected' => $expected);
        $field['before'] = self::readField($field);
        $field['raw_before'] = self::rawRows($field);
        return $field;
    }

    private static function readField(array $field): array
    {
        if ($field['kind'] === 'meta') {
            // Registered WP defaults are virtual values, not existing DB rows.
            return metadata_exists('post', $field['attachment_id'], $field['key'])
                ? get_post_meta($field['attachment_id'], $field['key'], false) : array();
        }
        if ($field['kind'] === 'title') {
            $post = get_post($field['attachment_id']);
            return $post instanceof \WP_Post ? array($post->post_title) : array();
        }
        $missing = new \stdClass();
        $value = get_option($field['key'], $missing);
        return $value === $missing ? array() : array($value);
    }

    /** Normal saves keep WP hooks; recovery below uses narrowly scoped SQL CAS. */
    private static function attempt(array &$journal, array $fields, callable $write): true|\WP_Error
    {
        foreach ($fields as $field) {
            if (self::readField($field) !== $field['before']) {
                return new \WP_Error('music_conflict', '写入前资料已改变：' . self::label($field));
            }
        }
        // Record attempts before invoking hooks, including writes that return an error.
        $start = count($journal);
        $journal = array_merge($journal, $fields);
        $unknownRegistrationAttempt = false;
        try {
            $result = $write();
        } catch (\Throwable $exception) {
            $result = new \WP_Error('music_write', '音乐保存过程中发生异常，请检查恢复结果。');
            // Without Library's attempted_meta receipt an interrupted multi-field
            // registration cannot prove which later keys this request wrote.
            $unknownRegistrationAttempt = count($fields) > 1;
        }
        foreach ($fields as $index => $field) {
            $journal[$start + $index]['written'] = $unknownRegistrationAttempt ? null : self::rawRows($field);
        }
        if (is_wp_error($result) && isset($result->get_error_data()['attempted_meta'])) {
            $attempted = $result->get_error_data()['attempted_meta'];
            $journal = array_merge(array_slice($journal, 0, $start), array_values(array_filter(array_slice($journal, $start),
                static fn (array $field): bool => $field['kind'] !== 'meta' || in_array($field['key'], $attempted, true))));
            // Library has the original per-write row receipt. Its refusal must
            // survive the outer batch: equal bytes on a replacement row are not ours.
            $unrestored = $result->get_error_data()['unrestored_meta'] ?? array();
            for ($index = $start; $index < count($journal); ++$index) {
                if (in_array($journal[$index]['key'], $unrestored, true)) {
                    $journal[$index]['written'] = null;
                    $journal[$index]['registration_recovery_refused'] = true;
                }
            }
        }
        if (is_wp_error($result)) {
            return $result;
        }
        foreach ($fields as $field) {
            if (self::readField($field) !== $field['expected']) {
                return new \WP_Error('music_write', '音乐字段写后读回不一致：' . self::label($field));
            }
        }
        return true;
    }

    private static function writeField(array $field, array $target, ?array $guard = null): true|\WP_Error
    {
        $current = self::readField($field);
        if ($current !== ($guard ?? $field['before'])) {
            return new \WP_Error('music_conflict', '字段在写入前再次改变：' . self::label($field));
        }
        if ($current === $target) {
            return true;
        }
        if ($field['kind'] === 'meta') {
            if ($target === array()) {
                delete_post_meta($field['attachment_id'], $field['key'], $current[0] ?? '');
            } else {
                update_post_meta($field['attachment_id'], $field['key'], wp_slash($target[0]), $current[0] ?? '');
            }
        } elseif ($field['kind'] === 'title') {
            $result = wp_update_post(wp_slash(array('ID' => $field['attachment_id'], 'post_title' => $target[0])), true);
            if (is_wp_error($result) || ! $result) {
                return new \WP_Error('music_write', '曲名保存失败。');
            }
        } elseif ($target === array()) {
            delete_option($field['key']);
        } else {
            update_option($field['key'], $target[0], false);
        }
        return self::readField($field) === $target ? true : new \WP_Error('music_write', '字段保存读回失败：' . self::label($field));
    }

    private static function label(array $field): string
    {
        return ($field['attachment_id'] ? '附件 ' . $field['attachment_id'] . ' / ' : '') . $field['key'];
    }

    /** Raw rows retain existence, duplicate detection and the exact stored bytes. */
    private static function rawRows(array $field): ?array
    {
        global $wpdb;
        if ($field['kind'] === 'meta') {
            $sql = $wpdb->prepare("SELECT meta_id AS row_id, meta_value AS raw_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $field['attachment_id'], $field['key']);
        } elseif ($field['kind'] === 'title') {
            $sql = $wpdb->prepare("SELECT ID AS row_id, post_title AS raw_value FROM {$wpdb->posts} WHERE ID = %d", $field['attachment_id']);
        } else {
            $sql = $wpdb->prepare("SELECT option_id AS row_id, option_value AS raw_value FROM {$wpdb->options} WHERE option_name = %s", $field['key']);
        }
        try {
            $rows = $wpdb->get_results($sql, ARRAY_A);
        } catch (\Throwable $exception) {
            return null;
        }
        return is_array($rows) && $wpdb->last_error === '' ? $rows : null;
    }

    private static function decodeRows(array $field, array $rows): array
    {
        return array_map(static fn (array $row): mixed => $field['kind'] === 'title' ? $row['raw_value'] : maybe_unserialize($row['raw_value']), $rows);
    }

    /** Called only for compensation: never inserts/recreates a disappeared row. */
    private static function restoreField(array $field): string
    {
        global $wpdb;
        $rows = self::rawRows($field);
        if ($rows === null || count($rows) !== 1 || $rows !== ($field['written'] ?? null)
            || self::decodeRows($field, $rows) !== $field['expected']
            || $rows[0]['raw_value'] !== ($field['kind'] === 'title' ? $field['expected'][0] : maybe_serialize($field['expected'][0]))) {
            return 'concurrent_or_unrecognized_raw_value';
        }
        $current = $rows[0];
        $original = $field['raw_before'][0] ?? null;
        if ($original !== null && (string) $original['row_id'] !== (string) $current['row_id']) {
            return 'concurrent_row_replaced';
        }
        if ($field['kind'] === 'meta') {
            $sql = $original === null
                ? $wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_id = %d AND post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s", $current['row_id'], $field['attachment_id'], $field['key'], $current['raw_value'])
                : $wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s", $original['raw_value'], $current['row_id'], $field['attachment_id'], $field['key'], $current['raw_value']);
        } elseif ($field['kind'] === 'title') {
            if ($original === null) {
                return 'original_post_missing';
            }
            $sql = $wpdb->prepare("UPDATE {$wpdb->posts} SET post_title = %s WHERE ID = %d AND BINARY post_title = BINARY %s", $original['raw_value'], $field['attachment_id'], $current['raw_value']);
        } else {
            $sql = $original === null
                ? $wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_id = %d AND option_name = %s AND BINARY option_value = BINARY %s", $current['row_id'], $field['key'], $current['raw_value'])
                : $wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_id = %d AND option_name = %s AND BINARY option_value = BINARY %s", $original['raw_value'], $current['row_id'], $field['key'], $current['raw_value']);
        }
        $affected = $wpdb->query($sql);
        if ($field['kind'] === 'meta') {
            wp_cache_delete($field['attachment_id'], 'post_meta');
        } elseif ($field['kind'] === 'title') {
            clean_post_cache($field['attachment_id']);
        } else {
            wp_cache_delete($field['key'], 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
        $after = self::rawRows($field);
        return $affected === 1 && $after === $field['raw_before'] && self::readField($field) === $field['before'] ? '' : 'restore_cas_or_readback_failed';
    }

    /** Never erase unknown concurrent values or remove either source/canonical bytes. */
    private static function recover(\WP_Error $cause, array $journal, array $retained): \WP_Error
    {
        $unrestored = array();
        foreach (array_reverse($journal) as $field) {
            try {
                $current = self::readField($field);
                $rawCurrent = self::rawRows($field);
                if ($current === $field['before'] && $rawCurrent === $field['raw_before']) {
                    continue;
                }
                $reason = '';
                if (! empty($field['registration_recovery_refused'])) {
                    $reason = 'registration_recovery_refused';
                } elseif ($current !== $field['expected']) {
                    $reason = 'concurrent_or_unrecognized_value';
                } elseif ($field['kind'] === 'meta' && $field['before'] !== array()
                    && sanitize_meta($field['key'], $field['before'][0], 'post', 'attachment') !== $field['before'][0]) {
                    $reason = 'original_value_rejected_by_sanitizer';
                } elseif ($field['kind'] === 'title' && $field['before'] !== array()
                    && wp_unslash(sanitize_post_field('post_title', wp_slash($field['before'][0]), $field['attachment_id'], 'db')) !== $field['before'][0]) {
                    $reason = 'original_value_rejected_by_sanitizer';
                } elseif (self::readField($field) !== $current) {
                    $reason = 'concurrent_value_changed_before_restore';
                } else {
                    $reason = self::restoreField($field);
                }
            } catch (\Throwable $exception) {
                $reason = 'restore_exception';
            }
            if ($reason !== '') {
                $unrestored[] = array('attachment_id' => $field['attachment_id'], 'field' => $field['key'], 'reason' => $reason);
            }
        }
        $sourceData = $cause->get_error_data();
        $message = $cause->get_error_message();
        if ($unrestored !== array()) {
            $labels = array_map(static fn (array $row): string => ($row['attachment_id'] ? '附件 ' . $row['attachment_id'] . ' / ' : '') . $row['field'] . ' (' . $row['reason'] . ')', $unrestored);
            $message .= ' 部分恢复未完成；未覆盖并发或无法原样恢复的资料。待处理：' . implode('；', $labels) . '。请勿直接重试。';
        } else {
            $message .= ' 本次已尝试的资料修改已恢复。';
        }
        $message .= ' 原上传文件与规范副本均保留。';
        return new \WP_Error($unrestored ? 'music_partial' : $cause->get_error_code(), $message,
            array('recovery' => $unrestored ? 'partial' : 'rolled_back', 'cause' => $cause->get_error_code(), 'unrestored_fields' => $unrestored,
                'before_images' => $journal, 'retained_files' => $retained,
                'cleanup_paths' => is_array($sourceData) ? ($sourceData['cleanup_paths'] ?? array()) : array(), 'cause_details' => $sourceData));
    }

    public static function save(): void
    {
        $result = self::saveRequest(wp_unslash($_POST));
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), '', array('response' => in_array($result->get_error_code(), array('music_forbidden', 'music_nonce'), true) ? 403 : 400));
        }
        wp_safe_redirect(add_query_arg(array('page' => 'apersite-music', 'saved' => '1'), admin_url('upload.php')));
        exit;
    }

    public static function render(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to manage music.', 'apersite-core'), '', array('response' => 403));
        }
        $snapshot = MusicLibrary::snapshot();
        $records = array();
        foreach ($snapshot['tracks'] as $row) {
            $records[$row['id']] = $row;
        }
        $selected = is_array($snapshot['playlist']) ? $snapshot['playlist'] : array();
        ?>
        <div class="wrap" id="aper-music-admin">
            <h1>背景音乐</h1>
            <?php if (isset($_GET['saved']) && $_GET['saved'] === '1') : ?><div class="notice notice-success"><p>播放列表已保存。</p></div><?php endif; ?>
            <p>从媒体库选择已上传的 MP3 或 WAV，填写曲名与作者，并调整播放顺序。最多 50 首；移除条目不会删除文件。</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <input type="hidden" name="music_form_present" value="1">
                <?php wp_nonce_field(self::ACTION); ?>
                <table class="widefat"><thead><tr><th>音乐</th><th>曲名</th><th>作者</th><th>顺序</th></tr></thead><tbody data-music-rows>
                <?php foreach ($selected as $order => $id) :
                    $row = is_string($id) ? ($records[$id] ?? null) : null;
                    if (! is_array($row) || empty($row['valid'])) : ?>
                    <tr data-music-invalid><td colspan="3"><input type="hidden" name="invalid_tracks[]" value="1">失效音乐：<?php echo esc_html(is_array($row) ? $row['error'] : '附件缺失或身份无效'); ?></td><td><button type="button" class="button" data-remove>移除</button></td></tr>
                    <?php else : ?>
                    <tr data-attachment="<?php echo (int) $row['attachment_id']; ?>">
                        <td><span data-filename><?php echo esc_html($row['source_filename']); ?></span><input type="hidden" name="tracks[<?php echo (int) $order; ?>][attachment_id]" data-field="attachment_id" value="<?php echo (int) $row['attachment_id']; ?>"></td>
                        <td><input type="text" name="tracks[<?php echo (int) $order; ?>][title]" data-field="title" aria-label="曲名" required value="<?php echo esc_attr($row['title']); ?>"></td>
                        <td><input type="text" name="tracks[<?php echo (int) $order; ?>][artist]" data-field="artist" aria-label="作者" value="<?php echo esc_attr($row['artist']); ?>"></td>
                        <td><button type="button" class="button" data-up>上移</button> <button type="button" class="button" data-down>下移</button> <button type="button" class="button" data-remove>移除</button></td>
                    </tr>
                    <?php endif; endforeach; ?>
                </tbody></table>
                <p><button type="button" class="button" data-add-music>从媒体库添加音乐</button></p>
                <p data-music-admin-status role="status"></p>
                <?php submit_button('保存播放列表'); ?>
            </form>
        </div>
        <script>
        (() => {
            const root = document.querySelector('#aper-music-admin'), rows = root.querySelector('[data-music-rows]'), status = root.querySelector('[data-music-admin-status]');
            const reindex = () => [...rows.children].forEach((row, index) => row.querySelectorAll('[data-field]').forEach(field => field.name = `tracks[${index}][${field.dataset.field}]`));
            root.addEventListener('click', event => {
                const row = event.target.closest('tr');
                if (!row || !rows.contains(row)) return;
                if (event.target.matches('[data-remove]')) row.remove();
                if (event.target.matches('[data-up]') && row.previousElementSibling) rows.insertBefore(row, row.previousElementSibling);
                if (event.target.matches('[data-down]') && row.nextElementSibling) rows.insertBefore(row.nextElementSibling, row);
                reindex();
            });
            root.querySelector('[data-add-music]').addEventListener('click', () => {
                const frame = wp.media({title:'选择已上传的 MP3 / WAV', button:{text:'添加到播放列表'}, library:{type:'audio'}, multiple:true});
                frame.on('select', () => {
                    for (const model of frame.state().get('selection').models) {
                        const item = model.toJSON();
                        if (rows.children.length >= 50) { status.textContent = '最多选择 50 首。'; break; }
                        if (rows.querySelector(`[data-attachment="${Number(item.id)}"]`)) continue;
                        if (!/\.(mp3|wav)$/i.test(item.filename || '')) { status.textContent = '仅支持 MP3 / WAV。'; continue; }
                        const row = document.createElement('tr'); row.dataset.attachment = String(Number(item.id));
                        const values = [['attachment_id', String(Number(item.id))], ['title', item.title || ''], ['artist', '']];
                        for (const [key,value] of values) {
                            const cell = document.createElement('td'), input = document.createElement('input');
                            input.type = key === 'attachment_id' ? 'hidden' : 'text'; input.dataset.field = key; input.value = value;
                            if (key === 'attachment_id') cell.append(document.createTextNode(item.filename || '音频'));
                            else { input.setAttribute('aria-label', key === 'title' ? '曲名' : '作者'); input.required = key === 'title'; }
                            cell.append(input); row.append(cell);
                        }
                        const actions = document.createElement('td');
                        for (const [action,label] of [['up','上移'],['down','下移'],['remove','移除']]) {
                            const button = document.createElement('button'); button.type='button';button.className='button';button.dataset[action]='';button.textContent=label;actions.append(button,document.createTextNode(' '));
                        }
                        row.append(actions);rows.append(row);
                    }
                    reindex();
                });
                frame.open();
            });
            root.querySelector('form').addEventListener('submit', event => {
                if (rows.querySelector('[data-music-invalid]')) { event.preventDefault();status.textContent='请先移除失效条目，再保存。'; }
                reindex();
            });
            reindex();
        })();
        </script>
        <?php
    }
}
