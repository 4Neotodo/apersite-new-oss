<?php

declare(strict_types=1);

namespace Apersite\Core\Comments;

use Apersite\Core\Schema\Migrator;
use Apersite\Core\Support\Validator;

final class CommentManager
{
    public const PLAN_SCHEMA = 'aper-comment-plan-v1';
    public const ACTIONS = array('trash', 'hide', 'untrash', 'purge');
    public const REASONS = array('spam', 'duplicate', 'abuse', 'manual');

    /**
     * @param array<string, mixed> $filters
     * @return array<int, array<string, int|string>>
     */
    public static function search(array $filters): array
    {
        $args = array(
            'status' => self::statusForQuery((string) ($filters['status'] ?? 'all')),
            'type__in' => array(CommentModel::TYPE_MEDIA, CommentModel::TYPE_SITE),
            'number' => min(500, max(1, absint($filters['limit'] ?? 100))),
            'orderby' => 'comment_ID',
            'order' => 'ASC',
        );
        $scope = (string) ($filters['scope'] ?? 'all');
        if ($scope !== 'all') {
            $type = CommentModel::typeForScope($scope);
            if ($type === '') {
                throw new \InvalidArgumentException('scope must be media, site, or all.');
            }
            unset($args['type__in']);
            $args['type'] = $type;
        }
        $assetId = Validator::assetId($filters['asset_id'] ?? '');
        if ($assetId !== '') {
            $args['meta_key'] = '_aper_asset_id';
            $args['meta_value'] = $assetId;
        }
        $ids = self::normalizeIds($filters['ids'] ?? array());
        if ($ids !== array()) {
            $args['comment__in'] = $ids;
            $args['number'] = count($ids);
        }
        $contains = trim((string) ($filters['contains'] ?? ''));
        if ($contains !== '') {
            $args['search'] = $contains;
        }

        $rows = array();
        foreach (get_comments($args) as $comment) {
            $rows[] = self::snapshot($comment);
        }

        return $rows;
    }

    /**
     * @param array<int, int> $ids
     * @return array<string, mixed>
     */
    public static function createPlan(array $ids, string $action, string $reason, bool $allowPurge = false): array
    {
        $ids = self::normalizeIds($ids);
        if ($ids === array()) {
            throw new \InvalidArgumentException('At least one exact comment ID is required.');
        }
        if (! in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('Unsupported action.');
        }
        if (! in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('Unsupported reason.');
        }
        if ($action === 'purge' && ! $allowPurge) {
            throw new \InvalidArgumentException('A purge plan requires allow_purge=true.');
        }

        $snapshot = self::snapshotExact($ids);
        if (count($snapshot) !== count($ids)) {
            throw new \RuntimeException('Every requested comment ID must exist when the plan is frozen.');
        }

        return array(
            'schema_version' => self::PLAN_SCHEMA,
            'plan_id' => wp_generate_uuid4(),
            'created_at' => gmdate('c'),
            'query' => array('comment_ids' => $ids),
            'reason' => $reason,
            'action' => $action,
            'allow_purge' => $action === 'purge' && $allowPurge,
            'comment_ids' => $ids,
            'comments_digest' => self::digest($snapshot),
            'expected_count' => count($ids),
            'snapshot' => $snapshot,
        );
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public static function apply(array $plan, bool $confirmPurge = false): array
    {
        self::assertPlan($plan, $confirmPurge);
        $schema = Migrator::status();
        if (($schema['audit_table_exists'] ?? false) !== true) {
            throw new \RuntimeException('Refusing to mutate comments because the audit table is unavailable.');
        }
        $ids = self::normalizeIds($plan['comment_ids']);
        $before = self::snapshotExact($ids);
        if (count($before) !== (int) $plan['expected_count'] || self::digest($before) !== (string) $plan['comments_digest']) {
            throw new \RuntimeException('Plan precondition failed: comment state or count changed after freeze.');
        }

        $applied = array();
        foreach ($before as $row) {
            $commentId = (int) $row['comment_id'];
            $beforeStatus = (string) $row['status'];
            $action = (string) $plan['action'];
            $ok = match ($action) {
                'trash' => wp_trash_comment($commentId),
                'hide' => wp_set_comment_status($commentId, 'hold', true),
                'untrash' => self::restore($commentId, $beforeStatus),
                'purge' => wp_delete_comment($commentId, true),
                default => false,
            };
            if ($ok === false || is_wp_error($ok)) {
                throw new \RuntimeException("Action failed for comment {$commentId}; applied IDs: " . implode(',', $applied));
            }

            $afterComment = get_comment($commentId);
            $afterStatus = $afterComment instanceof \WP_Comment ? (string) $afterComment->comment_approved : 'deleted';
            self::audit(
                $commentId,
                $action,
                $beforeStatus,
                $afterStatus,
                (string) $plan['reason'],
                (string) $plan['plan_id'],
                array('digest' => (string) $plan['comments_digest'])
            );
            $applied[] = $commentId;
        }

        $reconciled = array();
        foreach ($ids as $commentId) {
            $comment = get_comment($commentId);
            $reconciled[] = array(
                'comment_id' => $commentId,
                'status' => $comment instanceof \WP_Comment ? (string) $comment->comment_approved : 'deleted',
            );
        }

        return array(
            'plan_id' => (string) $plan['plan_id'],
            'action' => (string) $plan['action'],
            'applied_ids' => $applied,
            'reconciled' => $reconciled,
            'audit_rows' => count($applied),
        );
    }

    /**
     * @param array<string, mixed> $plan
     */
    private static function assertPlan(array $plan, bool $confirmPurge): void
    {
        $required = array('schema_version', 'plan_id', 'action', 'reason', 'comment_ids', 'comments_digest', 'expected_count', 'snapshot');
        foreach ($required as $key) {
            if (! array_key_exists($key, $plan)) {
                throw new \InvalidArgumentException("Plan is missing {$key}.");
            }
        }
        if ($plan['schema_version'] !== self::PLAN_SCHEMA || ! is_array($plan['comment_ids']) || ! is_array($plan['snapshot'])) {
            throw new \InvalidArgumentException('Plan schema is invalid.');
        }
        if (! in_array((string) $plan['action'], self::ACTIONS, true) || ! in_array((string) $plan['reason'], self::REASONS, true)) {
            throw new \InvalidArgumentException('Plan action or reason is invalid.');
        }
        if ((string) $plan['action'] === 'purge' && (($plan['allow_purge'] ?? false) !== true || ! $confirmPurge)) {
            throw new \RuntimeException('Purge requires both allow_purge=true in the frozen plan and --confirm-purge at apply time.');
        }
        if ((int) $plan['expected_count'] !== count(self::normalizeIds($plan['comment_ids']))) {
            throw new \InvalidArgumentException('Plan expected_count does not match its exact ID list.');
        }
        if (self::digest($plan['snapshot']) !== (string) $plan['comments_digest']) {
            throw new \InvalidArgumentException('Plan file digest is invalid.');
        }
    }

    private static function restore(int $commentId, string $beforeStatus): bool|\WP_Error
    {
        if ($beforeStatus === 'trash') {
            return wp_untrash_comment($commentId);
        }

        return wp_set_comment_status($commentId, 'approve', true);
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, int|string>>
     */
    private static function snapshotExact(array $ids): array
    {
        $rows = array();
        foreach ($ids as $commentId) {
            $comment = get_comment($commentId);
            if ($comment instanceof \WP_Comment && in_array($comment->comment_type, array(CommentModel::TYPE_MEDIA, CommentModel::TYPE_SITE), true)) {
                $rows[] = self::snapshot($comment);
            }
        }

        usort($rows, static fn (array $a, array $b): int => (int) $a['comment_id'] <=> (int) $b['comment_id']);

        return $rows;
    }

    /**
     * @return array<string, int|string>
     */
    private static function snapshot(\WP_Comment $comment): array
    {
        return array(
            'comment_id' => (int) $comment->comment_ID,
            'status' => (string) $comment->comment_approved,
            'scope' => $comment->comment_type === CommentModel::TYPE_MEDIA ? 'media' : 'site',
            'asset_id' => Validator::assetId(get_comment_meta($comment->comment_ID, '_aper_asset_id', true)),
            'reply_to_comment_id' => (int) get_comment_meta($comment->comment_ID, '_aper_reply_to_id', true),
            'content_sha256' => hash('sha256', (string) $comment->comment_content),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $snapshot
     */
    private static function digest(array $snapshot): string
    {
        return 'sha256:' . hash('sha256', (string) wp_json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<int, int>
     */
    private static function normalizeIds(mixed $ids): array
    {
        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }
        if (! is_array($ids)) {
            return array();
        }
        $result = array_values(array_unique(array_filter(array_map('absint', $ids), static fn (int $id): bool => $id > 0)));
        sort($result, SORT_NUMERIC);

        return $result;
    }

    private static function statusForQuery(string $status): string
    {
        return match ($status) {
            'approve', 'hold', 'spam', 'trash' => $status,
            default => 'all',
        };
    }

    /**
     * @param array<string, mixed> $details
     */
    private static function audit(
        int $commentId,
        string $action,
        string $beforeStatus,
        string $afterStatus,
        string $reason,
        string $planId,
        array $details
    ): void {
        global $wpdb;

        $result = $wpdb->insert(
            Migrator::tableName(),
            array(
                'comment_id' => $commentId,
                'action' => $action,
                'before_status' => $beforeStatus,
                'after_status' => $afterStatus,
                'reason' => $reason,
                'actor_type' => defined('WP_CLI') && WP_CLI ? 'agent_cli' : 'administrator',
                'actor_id' => get_current_user_id() ?: null,
                'plan_id' => $planId,
                'occurred_at_gmt' => gmdate('Y-m-d H:i:s'),
                'details_json' => wp_json_encode($details, JSON_UNESCAPED_SLASHES),
            ),
            array('%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s')
        );
        if ($result !== 1) {
            throw new \RuntimeException("Unable to write audit row for comment {$commentId}.");
        }
    }
}
