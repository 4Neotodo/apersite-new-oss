<?php
/** Isolated route/response/template tests. Never boot WordPress or its DB. */
declare(strict_types=1);

namespace Apersite\Core\Content {
    final class MusicLibrary
    {
        public static function playlist(): array
        {
            ++$GLOBALS['playlistCalls'];
            if ($GLOBALS['playlistThrows']) {
                throw new \RuntimeException('/private/uploads/music/read-failure.mp3');
            }
            return $GLOBALS['tracks'];
        }
    }
}
namespace Apersite\Core\Admin {
    final class EditorialControls { public static function boot(): void {} }
    final class MusicControls { public static function boot(): void {} }
}
namespace {
    final class WP_REST_Server { public const READABLE = 'GET'; }
    final class WP_REST_Request
    {
        public function __construct(public array $params = array()) {}
    }
    final class WP_REST_Response
    {
        public array $headers = array();
        public function __construct(public mixed $data, public int $status = 200) {}
        public function header(string $key, string $value): void { $this->headers[$key] = $value; }
    }
    final class WP_Error
    {
        public function __construct(public string $code, public string $message, public array $data) {}
    }
    function register_rest_route(string $namespace, string $route, array $args): void { $GLOBALS['routes'][] = array($namespace, $route, $args); }
    function __return_true(): bool { return true; }
    function add_action(string $name, mixed $callback): void { $GLOBALS['actions'][$name][] = $callback; }
    function add_filter(string $name, mixed $callback, int $priority, int $arguments): void {}
    function update_option(string $name, mixed $value, bool $autoload): void { $GLOBALS['stubWrites'][] = $name; }
    function rest_url(string $path): string { return $GLOBALS['restRoot'] . $path; }
    function wp_unique_id(string $prefix): string { return $prefix . ++$GLOBALS['uniqueId']; }
    function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
    function esc_url(string $text): string { return esc_attr($text); }
    function esc_attr_e(string $text, string $domain): void { echo esc_attr($text); }
    function esc_html_e(string $text, string $domain): void { echo esc_attr($text); }
    function check(string $name, bool $passed): void
    {
        $GLOBALS['checks'][] = array('name' => $name, 'passed' => $passed);
        if (! $passed) throw new \RuntimeException('Failed: ' . $name);
    }
    function renderPlayer(string $path): string
    {
        $args = array('tracks' => array(array('title' => 'DO_NOT_RENDER_INLINE', 'src' => 'https://untrusted.invalid/input.mp3')));
        ob_start();
        try { include $path; return (string) ob_get_contents(); } finally { ob_end_clean(); }
    }

    $pluginDir = getenv('APERSITE_TEST_PLUGIN_DIR') ?: dirname(__DIR__) . '/app/wp-content/plugins/apersite-core';
    $themeDir = dirname($pluginDir, 2) . '/themes/apersite-theme';
    $playlistCalls = 0;
    $playlistThrows = false;
    $tracks = $routes = $actions = $stubWrites = $checks = array();
    $uniqueId = 0;
    $restRoot = 'https://site.example/index.php?rest_route=/';
    $failure = null;
    define('ABSPATH', '/unused/');
    define('APERSITE_CORE_VERSION', 'test-only');
    try {
        require $pluginDir . '/src/Content/MusicApi.php';
        require $pluginDir . '/src/Plugin.php';
        \Apersite\Core\Plugin::boot();
        $callback = array(\Apersite\Core\Content\MusicApi::class, 'registerRoutes');
        check('Plugin boot registers lazy REST hook without resolving playlist', in_array($callback, $actions['rest_api_init'], true) && $playlistCalls === 0);
        $callback();
        check('Exactly one GET-only music route is registered', count($routes) === 1 && $routes[0][0] === 'aper/v1' && $routes[0][1] === '/music/playlist' && count($routes[0][2]) === 1 && $routes[0][2][0]['methods'] === 'GET');
        $definition = $routes[0][2][0];
        check('Public route permission requires no authenticated account', $definition['permission_callback'] === '__return_true' && ($definition['permission_callback'])());
        check('Route registration performs no music resolution', $playlistCalls === 0);
        $response = ($definition['callback'])(new WP_REST_Request());
        check('Empty library succeeds as an empty JSON list', $response instanceof WP_REST_Response && $response->status === 200 && $response->data === array('tracks' => array()));
        check('Playlist response is not retained by the HTTP cache', $response->headers['Cache-Control'] === 'no-store');
        $tracks = array(
            array('id' => str_repeat('a', 64), 'title' => '春夏秋冬', 'artist' => '荒木毬菜', 'src' => 'https://site.example/uploads/music/a/original.mp3', 'path' => '/private/music.mp3', 'attachment_id' => 55, 'storage_key' => 'private/key'),
            array('id' => str_repeat('b', 64), 'title' => "L' Amour", 'artist' => 'Hélène', 'src' => 'https://cdn.example/music/b/original.mp3', 'copyright' => 'must-not-project'),
        );
        $response = ($definition['callback'])(new WP_REST_Request(array('src' => 'file:///private/file', 'attachment_id' => 999, 'playlist' => 'other')));
        $expected = array_map(static fn(array $track): array => array_intersect_key($track, array_flip(array('id', 'title', 'artist', 'src'))), $tracks);
        check('Response preserves only ordered public identity/text/source fields', $response->data === array('tracks' => $expected));
        check('Request input cannot replace configured playlist records', count($response->data['tracks']) === 2 && ! str_contains(json_encode($response->data), 'file:'));
        $playlistThrows = true;
        $response = ($definition['callback'])(new WP_REST_Request());
        check('Storage exceptions produce a generic service error without paths', $response instanceof WP_Error && $response->code === 'aper_music_unavailable' && $response->data === array('status' => 503) && ! str_contains($response->message, '/private/'));
        $callsBeforeRender = $playlistCalls;
        $html = renderPlayer($themeDir . '/template-parts/music-player.php');
        check('Rendering succeeds without resolving a failing library', $playlistCalls === $callsBeforeRender && str_contains($html, 'data-music-player'));
        check('Template exposes the real permalink-aware endpoint', str_contains($html, 'data-music-endpoint="https://site.example/index.php?rest_route=/aper/v1/music/playlist"'));
        check('Template emits no inline playlist or arbitrary supplied tracks', ! str_contains($html, 'data-music-tracks') && ! str_contains($html, 'DO_NOT_RENDER_INLINE') && ! str_contains($html, 'untrusted.invalid'));
        check('Shell has honest loading status and disabled playback controls', str_contains($html, '正在加载音乐') && str_contains($html, 'data-music-play disabled') && str_contains($html, 'data-music-progress type="range" min="0" max="1000" value="0" step="1" disabled'));
        $restRoot = 'https://site.example/wp-json/';
        $secondHtml = renderPlayer($themeDir . '/template-parts/music-player.php');
        check('Pretty permalinks and unique volume panel IDs remain supported', str_contains($secondHtml, 'https://site.example/wp-json/aper/v1/music/playlist') && str_contains($html, 'id="aper-music-1-volume"') && str_contains($secondHtml, 'id="aper-music-2-volume"'));
        check('Both template renders leave music byte resolution untouched', $playlistCalls === $callsBeforeRender);
    } catch (\Throwable $error) {
        $failure = $error->getMessage();
    }
    echo json_encode(array('checks' => $checks, 'passed' => count(array_filter($checks, static fn(array $check): bool => $check['passed'])), 'failure' => $failure, 'isolated' => true, 'databaseBooted' => false), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit($failure === null ? 0 : 1);
}
