<?php

namespace Observability\Laravel\Support;

/**
 * Classifies stack frame paths for source-context attachment.
 * Application code gets snippets; vendor / node_modules stay metadata-only.
 */
final class FramePathClassifier
{
    public function isVendor(?string $file): bool
    {
        if ($file === null || $file === '') {
            return false;
        }

        $normalized = $this->normalize($file);

        return str_contains($normalized, '/vendor/')
            || str_contains($normalized, '/node_modules/');
    }

    public function isApplication(?string $file): bool
    {
        if ($file === null || $file === '' || $this->isVendor($file)) {
            return false;
        }

        $normalized = $this->normalize($file);

        return str_contains($normalized, '/app/')
            || str_contains($normalized, '/src/')
            || str_contains($normalized, '/resources/')
            || str_contains($normalized, '/tests/')
            || str_starts_with($normalized, 'app/')
            || str_starts_with($normalized, 'src/')
            || str_starts_with($normalized, 'resources/')
            || str_starts_with($normalized, 'tests/');
    }

    public function normalize(string $file): string
    {
        return str_replace('\\', '/', $file);
    }
}
