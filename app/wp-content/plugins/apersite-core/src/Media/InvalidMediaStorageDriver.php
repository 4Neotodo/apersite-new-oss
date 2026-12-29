<?php

declare(strict_types=1);

namespace Apersite\Core\Media;

final class InvalidMediaStorageDriver implements MediaStorageDriver
{
    public function __construct(private readonly string $configuredName)
    {
    }

    public function name(): string
    {
        return $this->configuredName;
    }

    public function publicUrl(string $objectKey, string $nativeUrl): string
    {
        return $nativeUrl;
    }

    public function status(): array
    {
        return array(
            'driver' => $this->name(),
            'ready' => false,
            'public_base_url' => '',
            'native_url_fallback' => true,
            'errors' => array('APER_MEDIA_DRIVER must be local or r2.'),
        );
    }
}
