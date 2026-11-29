<?php

namespace Exceedone\Exment\Services\Document;

/**
 * A PDF made from a layout: its content, its pages, its file name and its SHA-256 (kept with the
 * document, so it can be checked later that a copy is the same).
 */
class DocumentPdf
{
    public function __construct(
        public readonly string $content,
        public readonly int $pages,
        public readonly string $fileName,
        public readonly string $font,
        public readonly bool $fontFallback = false,
    ) {
    }

    public function sha256(): string
    {
        return hash('sha256', $this->content);
    }

    public function size(): int
    {
        return strlen($this->content);
    }
}
