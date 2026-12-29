<?php

declare(strict_types=1);

namespace Apersite\Core\Comments;

use Apersite\Core\Support\Validator;

final class CommentApi
{
    public const REST_NAMESPACE = 'aper/v1';
    public const NAME_MAX = 40;
    public const COMMENT_MAX = 1000;
    public const MIN_SUBMIT_SECONDS = 3;
    public const RATE_WINDOW_SECONDS = 60;
    public const RATE_MAX = 3;
    public const DUPLICATE_TTL_SECONDS = 300;

    public static function registerRoutes(): void
    {
        register_rest_route(
            self::REST_NAMESPACE,
            '/media/(?P<asset_id>[a-f0-9]{64})/comments',
            array(
                array(
                    'methods' => \WP_REST_Server::READABLE,
                    'callback' => array(self::class, 'listMedia'),
                    'permission_callback' => '__return_true',
                    'args' => self::listArgs(),
                ),
                array(
                    'methods' => \WP_REST_Server::CREATABLE,
                    'callback' => array(self::class, 'createMedia'),
                    'permission_callback' => '__return_true',
                ),
            )
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/comments',
            array(
                array(
                    'methods' => \WP_REST_Server::READABLE,
                    'callback' => array(self::class, 'listAll'),
                    'permission_callback' => '__return_true',
                    'args' => self::listArgs(),
                ),
                array(
                    'methods' => \WP_REST_Server::CREATABLE,
                    'callback' => array(self::class, 'createAggregate'),
                    'permission_callback' => '__return_true',
                ),
            )
        );
    }

    public static function listMedia(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $assetId = Validator::assetId($request['asset_id']);
        $attachmentId = self::attachmentForAsset($assetId);
        if ($attachmentId < 1 || (string) get_post_meta($attachmentId, '_aper_media_type', true) !== 'image') {
            return new \WP_Error('aper_media_not_found', 'The image asset does not exist.', array('status' => 404));
        }

        return self::responseForQuery(
            array(
                'status' => 'approve',
                'type' => CommentModel::TYPE_MEDIA,
                'post_id' => $attachmentId,
                'meta_key' => '_aper_asset_id',
                'meta_value' => $assetId,
            ),
            $request
        );
    }

    public static function listAll(\WP_REST_Request $request): \WP_REST_Response
    {
        return self::responseForQuery(
            array(
                'status' => 'approve',
                'type__in' => array(CommentModel::TYPE_MEDIA, CommentModel::TYPE_SITE),
            ),
            $request
        );
    }

    public static function createMedia(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $assetId = Validator::assetId($request['asset_id']);
        $attachmentId = self::attachmentForAsset($assetId);
        if ($attachmentId < 1 || (string) get_post_meta($attachmentId, '_aper_media_type', true) !== 'image') {
            return new \WP_Error('aper_media_not_found', 'The image asset does not exist.', array('status' => 404));
        }

        return self::create($request, CommentModel::TYPE_MEDIA, $attachmentId, $assetId);
    }

    public static function createAggregate(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $replyToId = absint($request->get_param('reply_to_comment_id'));
        if ($replyToId > 0) {
            $target = get_comment($replyToId);
            if (! $target instanceof \WP_Comment || (string) $target->comment_approved !== '1') {
                return new \WP_Error('aper_reply_not_found', 'The reply target is not visible.', array('status' => 400));
            }
            if ($target->comment_type === CommentModel::TYPE_MEDIA) {
                $assetId = Validator::assetId(get_comment_meta($replyToId, '_aper_asset_id', true));
                if ($assetId === '' || self::attachmentForAsset($assetId) !== (int) $target->comment_post_ID) {
                    return new \WP_Error('aper_reply_invalid', 'The reply target has an invalid media binding.', array('status' => 400));
                }

                return self::create($request, CommentModel::TYPE_MEDIA, (int) $target->comment_post_ID, $assetId);
            }
            if ($target->comment_type !== CommentModel::TYPE_SITE) {
                return new \WP_Error('aper_reply_invalid', 'The reply target is outside the public comment model.', array('status' => 400));
            }
        }

        return self::create($request, CommentModel::TYPE_SITE, 0, '');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function listArgs(): array
    {
        return array(
            'page' => array('default' => 1, 'sanitize_callback' => 'absint'),
            'per_page' => array('default' => 50, 'sanitize_callback' => 'absint'),
        );
    }

    /**
     * @param array<string, mixed> $queryArgs
     */
    private static function responseForQuery(array $queryArgs, \WP_REST_Request $request): \WP_REST_Response
    {
        $page = max(1, absint($request->get_param('page')));
        $perPage = min(100, max(1, absint($request->get_param('per_page'))));
        $query = new \WP_Comment_Query();
        $comments = $query->query(
            array_merge(
                $queryArgs,
                array(
                    'number' => $perPage,
                    'offset' => ($page - 1) * $perPage,
                    'orderby' => 'comment_date_gmt',
                    'order' => 'DESC',
                    'no_found_rows' => false,
                )
            )
        );
        $items = array_values(array_map(array(self::class, 'present'), $comments));
        $total = (int) $query->found_comments;

        $response = new \WP_REST_Response(
            array(
                'comments' => $items,
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
            )
        );
        $response->header('X-WP-Total', (string) $total);
        $response->header('X-WP-TotalPages', (string) max(1, (int) ceil($total / $perPage)));

        return $response;
    }

    private static function create(
        \WP_REST_Request $request,
        string $commentType,
        int $postId,
        string $assetId
    ): \WP_REST_Response|\WP_Error {
        $trap = (string) $request->get_param('website');
        if (trim($trap) !== '') {
            return self::invalid('aper_comment_invalid', 'Unable to accept this comment.');
        }

        $startedAt = (float) $request->get_param('form_started_at');
        if ($startedAt > 20000000000) {
            $startedAt /= 1000;
        }
        $age = microtime(true) - $startedAt;
        if ($startedAt <= 0 || $age < self::MIN_SUBMIT_SECONDS || $age > HOUR_IN_SECONDS) {
            return self::invalid('aper_comment_timing', 'Please take a moment before submitting.');
        }

        $name = self::validatedText($request->get_param('name'), self::NAME_MAX, false);
        if (is_wp_error($name)) {
            return $name;
        }
        $content = self::validatedText($request->get_param('comment'), self::COMMENT_MAX, true);
        if (is_wp_error($content)) {
            return $content;
        }

        $urlCount = preg_match_all('~https?://|www\.~iu', $content);
        if (is_int($urlCount) && $urlCount > 2) {
            return self::invalid('aper_comment_links', 'A comment may contain at most two plain-text URLs.');
        }

        $turnstile = apply_filters(
            'apersite_validate_turnstile',
            true,
            (string) $request->get_param('turnstile_token'),
            $request
        );
        if (is_wp_error($turnstile)) {
            return $turnstile;
        }
        if ($turnstile !== true) {
            return new \WP_Error('aper_comment_challenge', 'The optional anti-abuse challenge failed.', array('status' => 403));
        }

        $replyToId = absint($request->get_param('reply_to_comment_id'));
        $parentId = 0;
        if ($replyToId > 0) {
            $reply = get_comment($replyToId);
            if (
                ! $reply instanceof \WP_Comment
                || (string) $reply->comment_approved !== '1'
                || $reply->comment_type !== $commentType
                || (int) $reply->comment_post_ID !== $postId
                || Validator::assetId(get_comment_meta($replyToId, '_aper_asset_id', true)) !== $assetId
            ) {
                return self::invalid('aper_reply_invalid', 'The reply target must be visible and in the same comment scope.');
            }
            $parentId = (int) $reply->comment_parent > 0 ? (int) $reply->comment_parent : $replyToId;
        }

        $visitorKey = self::visitorKey();
        $rateKey = 'aper_rate_' . substr($visitorKey, 0, 40);
        $now = time();
        $attempts = get_transient($rateKey);
        $attempts = is_array($attempts) ? array_values(array_filter(array_map('absint', $attempts), static fn (int $at): bool => $at > $now - self::RATE_WINDOW_SECONDS)) : array();
        if (count($attempts) >= self::RATE_MAX) {
            return new \WP_Error('aper_comment_rate_limited', 'Too many comments. Please try again shortly.', array('status' => 429));
        }

        $fingerprint = hash_hmac('sha256', $commentType . "\n" . $assetId . "\n" . $name . "\n" . $content, wp_salt('nonce'));
        $duplicateKey = 'aper_dup_' . substr($fingerprint, 0, 40);
        if (get_transient($duplicateKey) !== false) {
            return new \WP_Error('aper_comment_duplicate', 'This comment was already received.', array('status' => 409));
        }

        $initialStatus = apply_filters('apersite_public_comment_initial_status', '1', $commentType, $request);
        $initialStatus = in_array((string) $initialStatus, array('0', '1'), true) ? (string) $initialStatus : '0';
        $commentId = wp_insert_comment(
            array(
                'comment_post_ID' => $postId,
                'comment_author' => $name,
                'comment_author_email' => '',
                'comment_author_url' => '',
                'comment_author_IP' => '',
                'comment_content' => $content,
                'comment_approved' => $initialStatus,
                'comment_agent' => '',
                'comment_type' => $commentType,
                'comment_parent' => $parentId,
                'user_id' => 0,
            )
        );
        if (! is_int($commentId) || $commentId < 1) {
            return new \WP_Error('aper_comment_insert_failed', 'Unable to save the comment.', array('status' => 500));
        }

        if ($assetId !== '') {
            update_comment_meta($commentId, '_aper_asset_id', $assetId);
        }
        if ($replyToId > 0) {
            update_comment_meta($commentId, '_aper_reply_to_id', $replyToId);
        }

        $attempts[] = $now;
        set_transient($rateKey, $attempts, self::RATE_WINDOW_SECONDS);
        set_transient($duplicateKey, $commentId, self::DUPLICATE_TTL_SECONDS);

        $comment = get_comment($commentId);
        if (! $comment instanceof \WP_Comment) {
            return new \WP_Error('aper_comment_readback_failed', 'The comment could not be read back.', array('status' => 500));
        }

        return new \WP_REST_Response(
            array(
                'comment' => self::present($comment),
                'status' => $initialStatus === '1' ? 'visible' : 'pending',
            ),
            201
        );
    }

    private static function validatedText(mixed $value, int $max, bool $multiline): string|\WP_Error
    {
        if (! is_string($value) || preg_match('//u', $value) !== 1) {
            return self::invalid('aper_comment_encoding', 'Comment text must be valid UTF-8.');
        }
        if (class_exists('\Normalizer')) {
            $normalized = \Normalizer::normalize($value, \Normalizer::FORM_C);
            if (is_string($normalized)) {
                $value = $normalized;
            }
        }
        $value = str_replace(array("\r\n", "\r"), "\n", trim($value));
        if (! $multiline && str_contains($value, "\n")) {
            return self::invalid('aper_comment_name_lines', 'The name must be a single line.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) === 1) {
            return self::invalid('aper_comment_controls', 'Control characters are not allowed.');
        }
        if (wp_strip_all_tags($value, false) !== $value) {
            return self::invalid('aper_comment_html', 'HTML is not allowed.');
        }
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        if ($length < 1 || $length > $max) {
            return self::invalid('aper_comment_length', "Text must contain between 1 and {$max} characters.");
        }

        return $value;
    }

    private static function visitorKey(): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
        $agent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';

        return hash_hmac('sha256', $ip . "\n" . $agent, wp_salt('auth'));
    }

    private static function attachmentForAsset(string $assetId): int
    {
        if ($assetId === '') {
            return 0;
        }
        $ids = get_posts(
            array(
                'post_type' => 'attachment',
                'post_status' => 'any',
                'posts_per_page' => 2,
                'fields' => 'ids',
                'no_found_rows' => true,
                'meta_key' => '_aper_asset_id',
                'meta_value' => $assetId,
            )
        );

        return count($ids) === 1 ? (int) $ids[0] : 0;
    }

    /**
     * @return array<string, int|string>
     */
    public static function present(\WP_Comment $comment): array
    {
        $assetId = Validator::assetId(get_comment_meta($comment->comment_ID, '_aper_asset_id', true));
        $result = array(
            'comment_id' => (int) $comment->comment_ID,
            'name' => (string) $comment->comment_author,
            'comment' => (string) $comment->comment_content,
            'created_at' => gmdate('c', strtotime((string) $comment->comment_date_gmt . ' UTC')),
            'scope' => $comment->comment_type === CommentModel::TYPE_MEDIA ? 'media' : 'site',
            'reply_to_comment_id' => (int) get_comment_meta($comment->comment_ID, '_aper_reply_to_id', true),
        );
        if ($assetId !== '') {
            $result['asset_id'] = $assetId;
            $result['image_title'] = get_the_title((int) $comment->comment_post_ID);
            $result['image_jump_link'] = self::albumLinkForAsset($assetId);
        }

        return $result;
    }

    private static function albumLinkForAsset(string $assetId): string
    {
        $albums = get_posts(
            array(
                'post_type' => 'album',
                'post_status' => 'publish',
                'posts_per_page' => 20,
                'orderby' => array('menu_order' => 'ASC', 'ID' => 'ASC'),
                'no_found_rows' => true,
                'meta_key' => '_aper_ordered_asset_ids',
                'meta_value' => '"' . $assetId . '"',
                'meta_compare' => 'LIKE',
            )
        );
        foreach ($albums as $album) {
            $ordered = json_decode((string) get_post_meta($album->ID, '_aper_ordered_asset_ids', true), true);
            if (is_array($ordered) && in_array($assetId, $ordered, true)) {
                return (string) get_permalink($album) . '#asset-' . $assetId;
            }
        }

        return '';
    }

    private static function invalid(string $code, string $message): \WP_Error
    {
        return new \WP_Error($code, $message, array('status' => 400));
    }
}
