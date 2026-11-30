<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Data;

use Asignua\FilamentChat\Support\ChatManager;

/**
 * A message payload: text and, optionally, a registered record it is about.
 * Half a reference (a type without an id or an unknown type) is dropped whole.
 * `allowEmpty` — the body may be empty without a reference (an extension adds the
 * content some other way, e.g. attachments).
 */
final readonly class MessageData
{
    public function __construct(
        public string $body,
        public ?string $referenceType = null,
        public int|string|null $referenceId = null,
        public ?string $replyTo = null,
        public bool $allowEmpty = false,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $body = $data['body'] ?? null;
        $type = $data['reference_type'] ?? null;
        $id = $data['reference_id'] ?? null;
        $replyTo = $data['reply_to'] ?? null;

        $reference = is_string($type) ? app(ChatManager::class)->state()->references->get($type) : null;
        $type = $reference !== null ? $type : null;
        // A whole number, or a UUID / ULID when the referenced model has a string key.
        $id = $reference?->key($id);
        $complete = $type !== null && $id !== null;

        return new self(
            body: is_string($body) ? trim($body) : '',
            referenceType: $complete ? $type : null,
            referenceId: $complete ? $id : null,
            replyTo: is_string($replyTo) && $replyTo !== '' ? $replyTo : null,
            allowEmpty: ($data['allow_empty'] ?? false) === true,
        );
    }
}
