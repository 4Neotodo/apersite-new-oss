<?php

declare(strict_types=1);

namespace Apersite\Core\Media;

use Apersite\Core\Support\Validator;

final class R2Driver implements MediaStorageDriver
{
    /** @var array<int, string> */
    private array $errors = array();

    public function __construct(private readonly string $publicBaseUrl)
    {
        $parts = wp_parse_url($publicBaseUrl);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || $host === '') {
            $this->errors[] = 'R2 public base URL must be an absolute HTTPS URL.';
        }
        if ($host === 'r2.dev' || str_ends_with($host, '.r2.dev')) {
            $this->errors[] = 'r2.dev is forbidden; configure a Custom Domain.';
        }
        if (is_array($parts) && (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']))) {
            $this->errors[] = 'R2 public base URL must not contain credentials, query, or fragment.';
        }
        if (is_array($parts) && isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            $this->errors[] = 'R2 public base URL must not contain a path.';
        }
    }

    public function name(): string
    {
        return 'r2';
    }

    public function publicUrl(string $objectKey, string $nativeUrl): string
    {
        $key = Validator::storageKey($objectKey);
        if ($key === '' || $this->errors !== array()) {
            return $nativeUrl;
        }

        return rtrim($this->publicBaseUrl, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    public function status(): array
    {
        return array(
            'driver' => $this->name(),
            'ready' => $this->errors === array(),
            'public_base_url' => $this->publicBaseUrl,
            'native_url_fallback' => $this->errors !== array(),
            'errors' => $this->errors,
        );
    }
}
