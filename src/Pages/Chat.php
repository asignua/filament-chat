<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Pages;

use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Tenancy;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The chat on a full page: conversations on the left, the feed on the right.
 * The same window lives in the top-bar slide-over.
 */
class Chat extends Page
{
    /** The open conversation in the page address: `/{panel}/chat?c={ulid}`. */
    public const string QUERY_CONVERSATION = 'c';

    protected string $view = 'filament-chat::pages.chat';

    public static function icon(): string|BackedEnum
    {
        return Heroicon::OutlinedChatBubbleLeftRight;
    }

    /**
     * Not while the panel's closedUsing() closes the chat: the navigation item is gone and the page answers 403.
     */
    public static function canAccess(): bool
    {
        return !app(ChatManager::class)->closed() && parent::canAccess();
    }

    public static function getSlug(?Panel $panel = null): string
    {
        return ChatConfig::slug($panel?->getId());
    }

    public static function getNavigationIcon(): string|BackedEnum|null
    {
        $plugin = self::plugin();

        if ($plugin !== null && !$plugin->hasNavigationIcon()) {
            return null;
        }

        return $plugin?->getNavigationIcon() ?? self::icon();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return self::plugin()?->getNavigationGroup() ?? ChatConfig::navigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return ChatConfig::navigationSort();
    }

    public static function getNavigationLabel(): string
    {
        return __('filament-chat::chat.chat');
    }

    public function getTitle(): string
    {
        return __('filament-chat::chat.chat');
    }

    public static function getNavigationBadge(): ?string
    {
        $user = ChatUsers::current();

        if ($user === null) {
            return null;
        }

        $count = app(ConversationRepository::class)->unreadTotalFor($user);

        return $count > 0 ? (string) $count : null;
    }

    /**
     * @return array<int|string, int|string>|string
     */
    public static function getNavigationBadgeColor(): string|array
    {
        return self::plugin()?->getNavigationBadgeColor() ?? 'danger';
    }

    /**
     * A link to the conversation in the panel it belongs to for that person (see ChatManager::forConversation());
     * without a recipient — the first home panel.
     */
    public static function urlFor(Conversation $conversation, ?Model $recipient = null): string
    {
        $panel = app(ChatManager::class)->forConversation($conversation, $recipient)?->panelId;

        // A link into the conversation's own tenant (a bell notification outlives the tenant that is current).
        $tenant = Tenancy::columnsAvailable() ? Tenancy::modelOf($conversation) : null;

        return static::getUrl([self::QUERY_CONVERSATION => $conversation->ulid], panel: $panel, tenant: $tenant);
    }

    /**
     * The conversation from the address — handed to the window as a parameter.
     */
    public function initialConversation(): ?string
    {
        $ulid = request()->query(self::QUERY_CONVERSATION);

        return is_string($ulid) && $ulid !== '' ? $ulid : null;
    }

    /**
     * @return list<string>
     */
    public function getPageClasses(): array
    {
        return ['fchat-page'];
    }

    private static function plugin(): ?FilamentChatPlugin
    {
        return app(ChatManager::class)->state()->plugin;
    }
}
