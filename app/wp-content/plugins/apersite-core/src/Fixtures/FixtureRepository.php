<?php

declare(strict_types=1);

namespace Apersite\Core\Fixtures;

use Apersite\Core\Comments\CommentModel;
use Apersite\Core\Content\ContentModel;
use Apersite\Core\Schema\Migrator;
use Apersite\Core\Support\Validator;

final class FixtureRepository
{
    private const FIXTURE_SCHEMA = 'apersite-content-fixture/1.0';

    /**
     * @return array<string, mixed>|\WP_Error
     */
    public static function load(string $path): array|\WP_Error
    {
        $fixture = self::readFixture($path);
        if (is_wp_error($fixture)) {
            return $fixture;
        }

        global $wpdb;
        $wpdb->query('START TRANSACTION');

        try {
            $fixtureId = (string) $fixture['fixture_id'];
            self::upsertTerms($fixture);

            $assetMap = array();
            foreach ($fixture['media'] as $media) {
                $attachmentId = self::upsertMedia($fixtureId, $media);
                $assetMap[(string) $media['asset_id']] = $attachmentId;
            }

            foreach ($fixture['albums'] as $album) {
                self::upsertAlbum($fixtureId, $album, $assetMap);
            }

            $commentMap = array();
            foreach ($fixture['comments'] as $comment) {
                $commentId = self::upsertComment($fixtureId, $comment, $assetMap, $commentMap);
                $commentMap[(string) $comment['fixture_ref']] = $commentId;
            }

            $wpdb->query('COMMIT');
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            wp_cache_flush();

            return new \WP_Error('apersite_fixture_load_failed', $error->getMessage());
        }

        return self::verify($path);
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    public static function verify(string $path, bool $requireSchema = true): array|\WP_Error
    {
        $fixture = self::readFixture($path);
        if (is_wp_error($fixture)) {
            return $fixture;
        }

        try {
            $fixtureId = (string) $fixture['fixture_id'];
            $schema = Migrator::status();
            $schemaInstalled = $schema['installed_version'] === Migrator::TARGET_VERSION && $schema['audit_table_exists'];
            if ($requireSchema && ! $schemaInstalled) {
                throw new \RuntimeException('Schema migration is not installed.');
            }

            $assetMap = array();
            foreach ($fixture['media'] as $media) {
                $attachmentId = self::findFixturePost('attachment', $fixtureId, (string) $media['fixture_ref']);
                self::assertMedia($attachmentId, $media);
                $assetMap[(string) $media['asset_id']] = $attachmentId;
            }

            foreach ($fixture['albums'] as $album) {
                $albumId = self::findFixturePost(ContentModel::POST_TYPE_ALBUM, $fixtureId, (string) $album['fixture_ref']);
                self::assertAlbum($albumId, $album);
            }

            $commentMap = array();
            foreach ($fixture['comments'] as $comment) {
                $commentObject = self::findFixtureComment($fixtureId, (string) $comment['fixture_ref']);
                self::assertComment($commentObject, $comment, $assetMap, $commentMap);
                $commentMap[(string) $comment['fixture_ref']] = (int) $commentObject->comment_ID;
            }

            self::assertFixtureCounts($fixtureId, count($fixture['media']), count($fixture['albums']), count($fixture['comments']));

            return array(
                'fixture_schema' => self::FIXTURE_SCHEMA,
                'fixture_id' => $fixtureId,
                'fixture_sha256' => hash_file('sha256', $path),
                'regions' => count($fixture['taxonomies']['regions']),
                'topics' => count($fixture['taxonomies']['topics']),
                'media' => count($assetMap),
                'albums' => count($fixture['albums']),
                'comments' => count($commentMap),
                'schema_installed' => $schemaInstalled,
                'verified' => true,
            );
        } catch (\Throwable $error) {
            return new \WP_Error('apersite_fixture_verify_failed', $error->getMessage());
        }
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    private static function readFixture(string $path): array|\WP_Error
    {
        $realPath = realpath($path);
        if ($realPath === false || ! is_file($realPath)) {
            return new \WP_Error('apersite_fixture_missing', 'Fixture file does not exist.');
        }

        try {
            $fixture = json_decode((string) file_get_contents($realPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return new \WP_Error('apersite_fixture_json', $error->getMessage());
        }

        if (! is_array($fixture) || ($fixture['fixture_schema'] ?? '') !== self::FIXTURE_SCHEMA) {
            return new \WP_Error('apersite_fixture_schema', 'Unsupported fixture schema.');
        }

        $fixtureId = $fixture['fixture_id'] ?? '';
        if (! is_string($fixtureId) || sanitize_key($fixtureId) !== $fixtureId || $fixtureId === '') {
            return new \WP_Error('apersite_fixture_id', 'Fixture ID must be a non-empty sanitize_key value.');
        }

        foreach (array('media', 'albums', 'comments') as $collection) {
            if (! isset($fixture[$collection]) || ! is_array($fixture[$collection])) {
                return new \WP_Error('apersite_fixture_collection', "Fixture collection {$collection} is missing.");
            }
        }

        if (! isset($fixture['taxonomies']['regions'], $fixture['taxonomies']['topics'])) {
            return new \WP_Error('apersite_fixture_taxonomy', 'Fixture taxonomy collections are missing.');
        }

        $baseDirectory = dirname($realPath);
        $seenAssets = array();
        $seenRefs = array();
        foreach ($fixture['media'] as $media) {
            if (! is_array($media)) {
                return new \WP_Error('apersite_fixture_media', 'Each media fixture must be an object.');
            }

            $ref = (string) ($media['fixture_ref'] ?? '');
            $assetId = Validator::assetId($media['asset_id'] ?? null);
            if ($ref === '' || isset($seenRefs[$ref]) || $assetId === '' || isset($seenAssets[$assetId])) {
                return new \WP_Error('apersite_fixture_media_identity', 'Media fixture refs and asset IDs must be unique and valid.');
            }
            $seenRefs[$ref] = true;
            $seenAssets[$assetId] = true;

            if (
                Validator::assetId($media['source_sha256'] ?? null) !== $assetId
                || Validator::assetId($media['delivery_sha256'] ?? null) === ''
                || Validator::mediaType($media['media_type'] ?? null) === ''
                || Validator::storageKey($media['storage_key'] ?? null) === ''
            ) {
                return new \WP_Error('apersite_fixture_media_contract', "Media fixture {$ref} violates the field contract.");
            }

            $sourcePath = (string) ($media['source_path'] ?? '');
            $sourceRealPath = realpath($baseDirectory . DIRECTORY_SEPARATOR . $sourcePath);
            $basePrefix = rtrim($baseDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if ($sourceRealPath === false || ! str_starts_with($sourceRealPath, $basePrefix)) {
                return new \WP_Error('apersite_fixture_source_path', "Media fixture {$ref} has an invalid source path.");
            }
            if (hash_file('sha256', $sourceRealPath) !== $assetId) {
                return new \WP_Error('apersite_fixture_source_hash', "Media fixture {$ref} source bytes do not match asset_id.");
            }
        }

        return $fixture;
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private static function upsertTerms(array $fixture): void
    {
        foreach ($fixture['taxonomies']['regions'] as $term) {
            self::upsertTerm(ContentModel::TAXONOMY_REGION, $term);
        }
        foreach ($fixture['taxonomies']['topics'] as $term) {
            self::upsertTerm(ContentModel::TAXONOMY_TOPIC, $term);
        }
    }

    /**
     * @param array<string, mixed> $term
     */
    private static function upsertTerm(string $taxonomy, array $term): int
    {
        $slug = sanitize_title((string) ($term['slug'] ?? ''));
        $title = Validator::plainText($term['title'] ?? '');
        if ($slug === '' || $title === '') {
            throw new \RuntimeException("Invalid {$taxonomy} fixture term.");
        }

        $existing = get_term_by('slug', $slug, $taxonomy);
        if ($existing instanceof \WP_Term) {
            $result = wp_update_term($existing->term_id, $taxonomy, array('name' => $title, 'slug' => $slug));
        } else {
            $result = wp_insert_term($title, $taxonomy, array('slug' => $slug));
        }

        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }

        return (int) $result['term_id'];
    }

    /**
     * @param array<string, mixed> $media
     */
    private static function upsertMedia(string $fixtureId, array $media): int
    {
        $ref = sanitize_key((string) $media['fixture_ref']);
        $attachmentId = self::findFixturePost('attachment', $fixtureId, $ref, false);
        $post = array(
            'ID' => $attachmentId,
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_title' => Validator::plainText($media['title'] ?? ''),
            'post_excerpt' => Validator::plainText($media['caption'] ?? ''),
            'post_content' => '',
            'post_name' => sanitize_title($ref),
            'post_mime_type' => sanitize_mime_type((string) ($media['mime_type'] ?? '')),
        );

        $result = $attachmentId > 0 ? wp_update_post($post, true) : wp_insert_post($post, true);
        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
        $attachmentId = (int) $result;

        $meta = array(
            '_aper_fixture_id' => $fixtureId,
            '_aper_fixture_ref' => $ref,
            '_aper_asset_id' => Validator::assetId($media['asset_id']),
            '_aper_source_filename' => Validator::sourceFilename($media['source_filename'] ?? ''),
            '_aper_source_sha256' => Validator::assetId($media['source_sha256']),
            '_aper_delivery_sha256' => Validator::assetId($media['delivery_sha256']),
            '_aper_media_type' => Validator::mediaType($media['media_type']),
            '_aper_width' => Validator::positiveInteger($media['width'] ?? 0),
            '_aper_height' => Validator::positiveInteger($media['height'] ?? 0),
            '_aper_format' => Validator::format($media['format'] ?? ''),
            '_aper_poster_asset_id' => Validator::assetId($media['poster_asset_id'] ?? ''),
            '_aper_storage_key' => Validator::storageKey($media['storage_key']),
            '_wp_attachment_image_alt' => Validator::plainText($media['alt'] ?? ''),
        );
        foreach ($meta as $key => $value) {
            if ($value === '') {
                delete_post_meta($attachmentId, $key);
            } else {
                update_post_meta($attachmentId, $key, $value);
            }
        }

        return $attachmentId;
    }

    /**
     * @param array<string, mixed> $album
     * @param array<string, int>   $assetMap
     */
    private static function upsertAlbum(string $fixtureId, array $album, array $assetMap): int
    {
        $ref = sanitize_key((string) ($album['fixture_ref'] ?? ''));
        $albumId = self::findFixturePost(ContentModel::POST_TYPE_ALBUM, $fixtureId, $ref, false);
        $post = array(
            'ID' => $albumId,
            'post_type' => ContentModel::POST_TYPE_ALBUM,
            'post_status' => sanitize_key((string) ($album['status'] ?? 'draft')),
            'post_title' => Validator::plainText($album['title'] ?? ''),
            'post_content' => Validator::plainText($album['description'] ?? ''),
            'post_name' => sanitize_title((string) ($album['slug'] ?? '')),
        );

        $result = $albumId > 0 ? wp_update_post($post, true) : wp_insert_post($post, true);
        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
        $albumId = (int) $result;

        $coverAssetId = Validator::assetId($album['cover_asset_id'] ?? '');
        $orderedJson = Validator::canonicalAssetList($album['ordered_asset_ids'] ?? null);
        if ($coverAssetId === '' || ! isset($assetMap[$coverAssetId]) || $orderedJson === '') {
            throw new \RuntimeException("Album fixture {$ref} has invalid asset relationships.");
        }
        foreach (json_decode($orderedJson, true) as $assetId) {
            if (! isset($assetMap[$assetId])) {
                throw new \RuntimeException("Album fixture {$ref} references an unknown asset.");
            }
        }

        update_post_meta($albumId, '_aper_fixture_id', $fixtureId);
        update_post_meta($albumId, '_aper_fixture_ref', $ref);
        update_post_meta($albumId, '_aper_cover_asset_id', $coverAssetId);
        update_post_meta($albumId, '_aper_ordered_asset_ids', $orderedJson);

        self::setTerms($albumId, ContentModel::TAXONOMY_REGION, $album['region_slugs'] ?? array());
        self::setTerms($albumId, ContentModel::TAXONOMY_TOPIC, $album['topic_slugs'] ?? array());

        return $albumId;
    }

    /**
     * @param array<string, mixed> $comment
     * @param array<string, int>   $assetMap
     * @param array<string, int>   $commentMap
     */
    private static function upsertComment(string $fixtureId, array $comment, array $assetMap, array $commentMap): int
    {
        $ref = sanitize_key((string) ($comment['fixture_ref'] ?? ''));
        $scope = (string) ($comment['scope'] ?? '');
        $commentType = CommentModel::typeForScope($scope);
        if ($ref === '' || $commentType === '') {
            throw new \RuntimeException('Fixture comment has an invalid ref or scope.');
        }

        $assetId = Validator::assetId($comment['asset_id'] ?? '');
        $postId = 0;
        if ($scope === 'media') {
            if ($assetId === '' || ! isset($assetMap[$assetId])) {
                throw new \RuntimeException("Media comment {$ref} references an unknown asset.");
            }
            $postId = $assetMap[$assetId];
        } elseif ($assetId !== '') {
            throw new \RuntimeException("Site comment {$ref} must not contain asset_id.");
        }

        $replyRef = $comment['reply_to_ref'] ?? null;
        $replyToId = 0;
        $parentId = 0;
        if (is_string($replyRef) && $replyRef !== '') {
            if (! isset($commentMap[$replyRef])) {
                throw new \RuntimeException("Comment {$ref} reply target must precede it in the fixture.");
            }
            $replyToId = $commentMap[$replyRef];
            $target = get_comment($replyToId);
            if (! $target instanceof \WP_Comment || $target->comment_type !== $commentType || (int) $target->comment_post_ID !== $postId) {
                throw new \RuntimeException("Comment {$ref} reply target violates scope or asset constraints.");
            }
            $parentId = (int) $target->comment_parent > 0 ? (int) $target->comment_parent : $replyToId;
        }

        $existing = self::findFixtureComment($fixtureId, $ref, false);
        $gmt = (string) ($comment['created_at_gmt'] ?? '');
        $data = array(
            'comment_ID' => $existing instanceof \WP_Comment ? (int) $existing->comment_ID : 0,
            'comment_post_ID' => $postId,
            'comment_author' => Validator::plainText($comment['name'] ?? ''),
            'comment_author_email' => '',
            'comment_author_url' => '',
            'comment_author_IP' => '',
            'comment_content' => Validator::plainText($comment['comment'] ?? ''),
            'comment_karma' => 0,
            'comment_approved' => (string) ($comment['status'] ?? '0'),
            'comment_agent' => '',
            'comment_type' => $commentType,
            'comment_parent' => $parentId,
            'user_id' => 0,
            'comment_date_gmt' => $gmt,
            'comment_date' => get_date_from_gmt($gmt),
        );
        if ($data['comment_author'] === '' || $data['comment_content'] === '') {
            throw new \RuntimeException("Comment {$ref} requires name and content.");
        }

        if ($existing instanceof \WP_Comment) {
            $result = wp_update_comment($data, true);
            if (is_wp_error($result) || $result === false) {
                $message = is_wp_error($result) ? $result->get_error_message() : "Unable to update comment {$ref}.";
                throw new \RuntimeException($message);
            }
            $commentId = (int) $existing->comment_ID;
        } else {
            $result = wp_insert_comment($data);
            if ($result === false || (int) $result < 1) {
                throw new \RuntimeException("Unable to insert comment {$ref}.");
            }
            $commentId = (int) $result;
        }

        update_comment_meta($commentId, '_aper_fixture_id', $fixtureId);
        update_comment_meta($commentId, '_aper_fixture_ref', $ref);
        if ($assetId !== '') {
            update_comment_meta($commentId, '_aper_asset_id', $assetId);
        } else {
            delete_comment_meta($commentId, '_aper_asset_id');
        }
        if ($replyToId > 0) {
            update_comment_meta($commentId, '_aper_reply_to_id', $replyToId);
        } else {
            delete_comment_meta($commentId, '_aper_reply_to_id');
        }

        return $commentId;
    }

    /**
     * @param array<string, mixed> $media
     */
    private static function assertMedia(int $attachmentId, array $media): void
    {
        $post = get_post($attachmentId);
        if (! $post instanceof \WP_Post || $post->post_type !== 'attachment') {
            throw new \RuntimeException('Fixture attachment is missing.');
        }

        $expectedMeta = array(
            '_aper_asset_id' => (string) $media['asset_id'],
            '_aper_source_filename' => (string) $media['source_filename'],
            '_aper_source_sha256' => (string) $media['source_sha256'],
            '_aper_delivery_sha256' => (string) $media['delivery_sha256'],
            '_aper_media_type' => (string) $media['media_type'],
            '_aper_width' => (string) $media['width'],
            '_aper_height' => (string) $media['height'],
            '_aper_format' => (string) $media['format'],
            '_aper_poster_asset_id' => (string) ($media['poster_asset_id'] ?? ''),
            '_aper_storage_key' => (string) $media['storage_key'],
            '_wp_attachment_image_alt' => (string) ($media['alt'] ?? ''),
        );
        foreach ($expectedMeta as $key => $value) {
            if ((string) get_post_meta($attachmentId, $key, true) !== $value) {
                throw new \RuntimeException("Attachment {$attachmentId} meta {$key} does not match the fixture.");
            }
        }
        if ($post->post_title !== (string) $media['title'] || $post->post_excerpt !== (string) $media['caption']) {
            throw new \RuntimeException("Attachment {$attachmentId} native fields do not match the fixture.");
        }
    }

    /**
     * @param array<string, mixed> $album
     */
    private static function assertAlbum(int $albumId, array $album): void
    {
        $post = get_post($albumId);
        if (! $post instanceof \WP_Post || $post->post_type !== ContentModel::POST_TYPE_ALBUM) {
            throw new \RuntimeException('Fixture album is missing.');
        }
        if (
            $post->post_name !== (string) $album['slug']
            || $post->post_status !== (string) $album['status']
            || $post->post_title !== (string) $album['title']
            || $post->post_content !== (string) $album['description']
        ) {
            throw new \RuntimeException("Album {$albumId} native fields do not match the fixture.");
        }

        if ((string) get_post_meta($albumId, '_aper_cover_asset_id', true) !== (string) $album['cover_asset_id']) {
            throw new \RuntimeException("Album {$albumId} cover does not match the fixture.");
        }
        $expectedOrder = Validator::canonicalAssetList($album['ordered_asset_ids']);
        if ((string) get_post_meta($albumId, '_aper_ordered_asset_ids', true) !== $expectedOrder) {
            throw new \RuntimeException("Album {$albumId} order does not match the fixture.");
        }

        self::assertTerms($albumId, ContentModel::TAXONOMY_REGION, $album['region_slugs'] ?? array());
        self::assertTerms($albumId, ContentModel::TAXONOMY_TOPIC, $album['topic_slugs'] ?? array());
    }

    /**
     * @param array<string, mixed> $comment
     * @param array<string, int>   $assetMap
     * @param array<string, int>   $commentMap
     */
    private static function assertComment(\WP_Comment $object, array $comment, array $assetMap, array $commentMap): void
    {
        $scope = (string) $comment['scope'];
        $assetId = Validator::assetId($comment['asset_id'] ?? '');
        $expectedPostId = $scope === 'media' ? ($assetMap[$assetId] ?? 0) : 0;
        $expectedReplyId = 0;
        $expectedParentId = 0;
        $replyRef = $comment['reply_to_ref'] ?? null;
        if (is_string($replyRef) && $replyRef !== '') {
            $expectedReplyId = $commentMap[$replyRef] ?? 0;
            $target = get_comment($expectedReplyId);
            $expectedParentId = $target instanceof \WP_Comment && (int) $target->comment_parent > 0
                ? (int) $target->comment_parent
                : $expectedReplyId;
        }

        if (
            $object->comment_type !== CommentModel::typeForScope($scope)
            || (int) $object->comment_post_ID !== $expectedPostId
            || $object->comment_author !== (string) $comment['name']
            || $object->comment_content !== (string) $comment['comment']
            || (string) $object->comment_approved !== (string) $comment['status']
            || (int) $object->comment_parent !== $expectedParentId
            || (string) get_comment_meta($object->comment_ID, '_aper_asset_id', true) !== $assetId
            || (int) get_comment_meta($object->comment_ID, '_aper_reply_to_id', true) !== $expectedReplyId
        ) {
            throw new \RuntimeException("Comment {$object->comment_ID} does not match the fixture.");
        }
        if ($object->comment_author_email !== '' || $object->comment_author_url !== '' || $object->comment_author_IP !== '') {
            throw new \RuntimeException("Comment {$object->comment_ID} contains disallowed identity fields.");
        }
    }

    private static function assertFixtureCounts(string $fixtureId, int $media, int $albums, int $comments): void
    {
        $actualMedia = self::countFixturePosts('attachment', $fixtureId);
        $actualAlbums = self::countFixturePosts(ContentModel::POST_TYPE_ALBUM, $fixtureId);
        $actualComments = count(
            get_comments(
                array(
                    'status' => 'all',
                    'type' => 'all',
                    'number' => 0,
                    'meta_key' => '_aper_fixture_id',
                    'meta_value' => $fixtureId,
                )
            )
        );
        if ($actualMedia !== $media || $actualAlbums !== $albums || $actualComments !== $comments) {
            throw new \RuntimeException(
                "Fixture count mismatch: media={$actualMedia}, albums={$actualAlbums}, comments={$actualComments}."
            );
        }
    }

    private static function findFixturePost(string $postType, string $fixtureId, string $ref, bool $required = true): int
    {
        $ids = get_posts(
            array(
                'post_type' => $postType,
                'post_status' => 'any',
                'posts_per_page' => 2,
                'fields' => 'ids',
                'no_found_rows' => true,
                'meta_query' => array(
                    'relation' => 'AND',
                    array('key' => '_aper_fixture_id', 'value' => $fixtureId),
                    array('key' => '_aper_fixture_ref', 'value' => $ref),
                ),
            )
        );
        if (count($ids) > 1 || ($required && count($ids) !== 1)) {
            throw new \RuntimeException("Expected exactly one {$postType} fixture {$ref}; found " . count($ids) . '.');
        }

        return count($ids) === 1 ? (int) $ids[0] : 0;
    }

    private static function findFixtureComment(string $fixtureId, string $ref, bool $required = true): ?\WP_Comment
    {
        $comments = get_comments(
            array(
                'status' => 'all',
                'type' => 'all',
                'number' => 2,
                'meta_query' => array(
                    'relation' => 'AND',
                    array('key' => '_aper_fixture_id', 'value' => $fixtureId),
                    array('key' => '_aper_fixture_ref', 'value' => $ref),
                ),
            )
        );
        if (count($comments) > 1 || ($required && count($comments) !== 1)) {
            throw new \RuntimeException("Expected exactly one comment fixture {$ref}; found " . count($comments) . '.');
        }

        return count($comments) === 1 ? $comments[0] : null;
    }

    private static function countFixturePosts(string $postType, string $fixtureId): int
    {
        $ids = get_posts(
            array(
                'post_type' => $postType,
                'post_status' => 'any',
                'posts_per_page' => -1,
                'fields' => 'ids',
                'no_found_rows' => true,
                'meta_key' => '_aper_fixture_id',
                'meta_value' => $fixtureId,
            )
        );

        return count($ids);
    }

    /**
     * @param array<int, string> $slugs
     */
    private static function setTerms(int $postId, string $taxonomy, array $slugs): void
    {
        $slugs = array_values(array_map('sanitize_title', $slugs));
        $result = wp_set_object_terms($postId, $slugs, $taxonomy, false);
        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
    }

    /**
     * @param array<int, string> $expected
     */
    private static function assertTerms(int $postId, string $taxonomy, array $expected): void
    {
        $actual = wp_get_object_terms($postId, $taxonomy, array('fields' => 'slugs'));
        if (is_wp_error($actual)) {
            throw new \RuntimeException($actual->get_error_message());
        }
        $expected = array_values(array_map('sanitize_title', $expected));
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new \RuntimeException("Post {$postId} taxonomy {$taxonomy} does not match the fixture.");
        }
    }
}
