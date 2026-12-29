<?php

declare(strict_types=1);

namespace Apersite\Core\Content;

/** Resolve public music independently of document rendering. */
final class MusicApi
{
    public const REST_NAMESPACE = 'aper/v1';

    public static function registerRoutes(): void
    {
        register_rest_route(
            self::REST_NAMESPACE,
            '/music/playlist',
            array(
                array(
                    'methods' => \WP_REST_Server::READABLE,
                    'callback' => array(self::class, 'listTracks'),
                    'permission_callback' => '__return_true',
                ),
            )
        );
    }

    public static function listTracks(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        try {
            // Library validation and its bounded playback cache remain the only
            // source of playable URLs. Request parameters cannot supply media.
            $tracks = array();
            foreach (MusicLibrary::playlist() as $track) {
                $tracks[] = array(
                    'id' => $track['id'],
                    'title' => $track['title'],
                    'artist' => $track['artist'],
                    'src' => $track['src'],
                );
            }
            $response = new \WP_REST_Response(array('tracks' => $tracks));
            $response->header('Cache-Control', 'no-store');
            return $response;
        } catch (\Throwable $error) {
            // A file/storage failure must not disclose server paths or prevent
            // the separate page request from rendering.
            return new \WP_Error('aper_music_unavailable', '音乐暂时无法加载。', array('status' => 503));
        }
    }
}
