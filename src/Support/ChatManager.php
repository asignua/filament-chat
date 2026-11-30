<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Support\References\ReferenceRegistry;
use Closure;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Runtime settings the plugin hands over when its panel registers — they are
 * also needed outside a panel request (broadcast auth, notifications built
 * in a service), so they live in a container singleton rather than on the
 * plugin instance.
 */
final class ChatManager
{
    /** @var (Closure(Builder<Model>): mixed)|null */
    public ?Closure $modifyUsersQueryUsing = null;

    /** @var (Closure(Model): string)|null */
    public ?Closure $userNameUsing = null;

    /** @var (Closure(Model): ?string)|null */
    public ?Closure $avatarUsing = null;

    /** @var (Closure(Model, ?Model, ?Conversation=): bool)|null */
    public ?Closure $hidePresenceUsing = null;

    /** @var (Closure(): mixed)|null the current tenant, for apps with their own tenancy (stancl…) */
    public ?Closure $resolveTenantUsing = null;

    /** @var (Closure(Builder<Model>, mixed): mixed)|null narrows the people query to the tenant's members */
    public ?Closure $tenantUsersUsing = null;

    /** @var (Closure(Model, string): bool)|null may the person listen on this tenant's channel */
    public ?Closure $authorizeTenantChannelUsing = null;

    public ?FilamentChatPlugin $plugin = null;

    public ?string $panelId = null;

    /**
     * Whether the messages table has `reply_to_id` — checked once per
     * application instance (see ChatConfig::repliesAvailable()); null — not yet.
     */
    public ?bool $replyColumn = null;

    /** Whether the participants table has `last_read_at` (see ChatConfig::readTimeAvailable()); null — not yet. */
    public ?bool $readTimeColumn = null;

    /** Whether `reference_id` is a string column (see ChatConfig::stringReferencesAvailable()); null — not yet. */
    public ?bool $stringReferences = null;

    /** Whether the participants table has `muted_at` (see ChatConfig::muteAvailable()); null — not yet. */
    public ?bool $muteColumn = null;

    /** Whether the presences table exists (see ChatConfig::presenceAvailable()); null — not yet. */
    public ?bool $presenceTable = null;

    /** Whether the conversations table has the tenant columns (see Tenancy::columnsAvailable()); null — not yet. */
    public ?bool $tenantColumns = null;

    public readonly ChatHooks $hooks;

    public function __construct(public readonly ReferenceRegistry $references)
    {
        $this->hooks = new ChatHooks;
    }

    /**
     * The panel the plugin is registered on; without it — the current one.
     */
    public function panel(): ?Panel
    {
        return $this->panelId !== null
            ? Filament::getPanel($this->panelId, isStrict: false)
            : Filament::getCurrentOrDefaultPanel();
    }
}
