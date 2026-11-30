<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

use Asignua\FilamentChat\Models\Conversation;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Conversations scoped by panel (turned on by an add-on, {@see ChatManager::scopeConversationsByPanel()}). A
 * conversation is stamped with the panel it is started in (`panel_id`) and seen only there; one without a panel
 * (`null` — everything started before, or with the scope off) is seen in every panel.
 *
 * Only Filament's REAL current panel counts, never the first-panel fallback of {@see ChatManager::current()}: the
 * broadcast channels, file downloads and console code have no panel and act on a conversation they already hold, so
 * they are not narrowed. Without the `add_panel_to_filament_chat_conversations` migration nothing is narrowed either.
 */
final class PanelScope
{
    /**
     * Filament's current panel when it is a chat panel; null — none is current (channels, downloads, console) or it
     * has no chat.
     */
    public static function panelId(): ?string
    {
        $id = Filament::getCurrentPanel()?->getId();

        return $id !== null && app(ChatManager::class)->for($id) !== null ? $id : null;
    }

    /**
     * Narrowing is in force right now: asked for, inside a chat panel and migrated.
     */
    public static function active(): bool
    {
        return app(ChatManager::class)->panelScoped() && self::panelId() !== null && ChatConfig::panelsAvailable();
    }

    /**
     * Only the current panel's conversations and those without a panel. Untouched when the scope is not active.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    public static function scope(Builder $query): Builder
    {
        if (!self::active()) {
            return $query;
        }

        $column = $query->qualifyColumn('panel_id');

        return $query->where(fn (Builder $panel): Builder => $panel->where($column, self::panelId())->orWhereNull($column));
    }

    /**
     * The same for a raw query over the conversations table (aliased `$alias`).
     */
    public static function scopeTable(QueryBuilder $query, string $alias): QueryBuilder
    {
        if (!self::active()) {
            return $query;
        }

        return $query->where(fn (QueryBuilder $panel): QueryBuilder => $panel->where($alias.'.panel_id', self::panelId())->orWhereNull($alias.'.panel_id'));
    }

    /**
     * Write the current panel onto a new conversation.
     */
    public static function stamp(Conversation $conversation): void
    {
        if (self::active()) {
            $conversation->panel_id = self::panelId();
        }
    }

    /**
     * Whether the conversation may be seen from the current panel: always when the scope is not active or it has no
     * panel. Reads the loaded attributes only (a partial select, `Model::shouldBeStrict()`).
     */
    public static function owns(Conversation $conversation): bool
    {
        if (!self::active()) {
            return true;
        }

        $panelId = $conversation->getAttributes()['panel_id'] ?? null;

        return $panelId === null || (string) $panelId === self::panelId();
    }

    /**
     * The panel's part of a direct conversation's key: the current panel when the scope is active, else nothing.
     */
    public static function keySegment(): string
    {
        return self::active() ? (string) self::panelId() : '';
    }
}
