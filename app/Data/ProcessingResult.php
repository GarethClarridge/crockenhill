<?php

declare(strict_types=1);

namespace App\Data;

readonly class ProcessingResult
{
    /**
     * @param  array<string, mixed>|null  $details
     */
    public function __construct(
        public bool $success,
        public string $processingId,
        public string $message,
        public ?string $statusUrl = null,
        public ?string $errorCode = null,
        public ?array $details = null,
        public bool $existingRun = false,
    ) {}

    /**
     * @param  array<string, mixed>|null  $details
     */
    public static function success(
        string $processingId,
        string $message,
        ?string $statusUrl = null,
        ?array $details = null
    ): self {
        return new self(
            success: true,
            processingId: $processingId,
            message: $message,
            statusUrl: $statusUrl,
            details: $details
        );
    }

    /**
     * The file is already known, so nothing was started: this is the run that has it.
     */
    public static function existingRun(string $processingId, string $message, ?string $statusUrl = null): self
    {
        return new self(
            success: true,
            processingId: $processingId,
            message: $message,
            statusUrl: $statusUrl,
            existingRun: true,
        );
    }

    public static function failure(
        string $processingId,
        string $message,
        string $errorCode
    ): self {
        return new self(
            success: false,
            processingId: $processingId,
            message: $message,
            errorCode: $errorCode
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'success' => $this->success,
            'message' => $this->message,
            'processing_id' => $this->processingId,
        ];

        if ($this->statusUrl) {
            $data['status_url'] = $this->statusUrl;
        }

        if ($this->existingRun) {
            $data['existing_run'] = true;
        }

        if ($this->errorCode) {
            $data['error_code'] = $this->errorCode;
        }

        if ($this->details) {
            $data['details'] = $this->details;
        }

        return $data;
    }
}
