<?php

declare(strict_types=1);

namespace Paymos\Yii2\Dto;

/**
 * Structured HTTP & domain outcome produced by WebhookHandler::handle().
 */
final class WebhookHandlingResult
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        public readonly int $httpStatus,
        public readonly string $outcome,
        public readonly bool $accepted,
        public readonly bool $duplicate = false,
        public readonly ?string $eventId = null,
        public readonly ?string $eventType = null,
        public readonly ?string $error = null,
        public readonly array $details = []
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toResponseBody(): array
    {
        $body = [
            'received' => $this->accepted,
            'outcome' => $this->outcome,
        ];

        if ($this->duplicate) {
            $body['duplicate'] = true;
        }
        if ($this->eventId !== null && $this->eventId !== '') {
            $body['event_id'] = $this->eventId;
        }
        if ($this->eventType !== null && $this->eventType !== '') {
            $body['event_type'] = $this->eventType;
        }
        if ($this->error !== null && $this->error !== '') {
            $body['error'] = $this->error;
        }

        return $body;
    }
}
