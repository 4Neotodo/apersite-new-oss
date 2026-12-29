<?php

declare(strict_types=1);

namespace Apersite\Core\Media;

use Apersite\Core\Support\Validator;

final class LocalFilesystemDriver implements MediaStorageDriver
{
    /** @var array<int, string> */
    private array $errors = array();

    public function __construct(private readonly string $publicBaseUrl)
    {
        if ($publicBaseUrl === '') {
            return;
        }
        $parts = wp_parse_url($publicBaseUrl);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if (! is_array($parts) || ! in_array(($parts['scheme'] ?? ''), array('http', 'https'), true) || $host === '') {
            $this->errors[] = 'Local public base URL must be an absolute HTTP(S) URL.';
        }
        if (is_array($parts) && (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']))) {
            $this->errors[] = 'Local public base URL must not contain credentials, query, or fragment.';
        }
    }

    public function name(): string
    {
        return 'local';
    }

    public function publicUrl(string $objectKey, string $nativeUrl): string
    {
        $key = Validator::storageKey($objectKey);
        if ($key === '' || $this->publicBaseUrl === '' || $this->errors !== array()) {
            return $nativeUrl;
        }

        return $this->publicBaseUrl . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    public function status(): array
    {
        return array(
            'driver' => $this->name(),
            'ready' => $this->errors === array(),
            'public_base_url' => $this->publicBaseUrl,
            'native_url_fallback' => $this->publicBaseUrl === '' || $this->errors !== array(),
            'errors' => $this->errors,
        );
    }
}
