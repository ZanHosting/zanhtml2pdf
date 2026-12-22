<?php

declare(strict_types=1);

namespace ZanHosting\ZanHtml2Pdf\_dto;

final readonly class ZanHtml2PdfResponse
{
    public function __construct(
        public string $pdfBytes = '',
        public string $errorMessage = '',
    ) {}

    public function isError(): bool
    {
        return $this->errorMessage !== '';
    }
}
