<?php

declare(strict_types=1);

namespace Apersite\Core\Media;

interface MediaStorageDriver
{
    public function name(): string;

    public function publicUrl(string $objectKey, string $nativeUrl): string;

    /** @return array<string, mixed> */
    public function status(): array;
}
