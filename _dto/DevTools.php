<?php

declare(strict_types=1);

namespace ZanHosting\ZanHtml2Pdf\_dto;

/** @internal */
final readonly class DevTools
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public array $data = [],
        public string $errorMessage = '',
    ) {}

    public function isError(): bool
    {
        return $this->errorMessage !== '';
    }
}
