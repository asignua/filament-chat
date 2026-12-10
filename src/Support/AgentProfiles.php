<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

use Asignua\FilamentChat\Data\AgentAuthor;

/**
 * What the profile resolver answered per agent key ({@see ChatManager::agentProfile()}), for one request: the
 * container keeps one instance per request (a scoped binding, fresh on every Octane request and queued job), so a
 * renamed agent reaches a long-lived worker without a restart.
 */
final class AgentProfiles
{
    /** @var array<string, AgentAuthor|null> agent key → the resolver's answer (null: keep each message's own) */
    private array $answers = [];

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->answers);
    }

    public function get(string $key): ?AgentAuthor
    {
        return $this->answers[$key] ?? null;
    }

    public function put(string $key, ?AgentAuthor $answer): void
    {
        $this->answers[$key] = $answer;
    }

    public function flush(): void
    {
        $this->answers = [];
    }
}
