<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Events;

use Asignua\FilamentChat\Models\Message;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Whom a message rings: dispatched after the commit when somebody is — whether or not database notifications are on.
 * A plain Laravel event for an add-on (Chat Pro's push). `$mentioned` — the members a mention rings (a muted conversation
 * included; an edit's new mentions too); `$rung` — the first-unread members, plus the people `alsoNotifyUsing()` returns.
 * User keys, never in both lists, never the author; the members' own rules, the record access and the tenant applied.
 */
final class MessageNotified
{
    use Dispatchable;

    /**
     * @param list<int|string> $mentioned
     * @param list<int|string> $rung
     */
    public function __construct(public Message $message, public array $mentioned, public array $rung) {}
}
