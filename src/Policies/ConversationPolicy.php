<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Policies;

use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\PanelScope;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Support\Tenancy;
use Illuminate\Database\Eloquent\Model;

/**
 * A conversation is seen by its members only — admins included. Whoever left
 * a group sees the history up to leaving but cannot write. A group's title and
 * members are managed by its creator. Who may view and write into a record
 * conversation is decided by an add-on when it registered a resolver
 * ({@see RecordAccess}); without one its participants, as in a group.
 */
class ConversationPolicy
{
    /** Ability: write into the conversation. */
    public const string SEND = 'send';

    /** Ability: leave a group or a record conversation. */
    public const string LEAVE = 'leave';

    /** Ability: mute / unmute the conversation for oneself. */
    public const string MUTE = 'mute';

    /** Ability: start (or reopen) a direct conversation — `Gate::allows('startDirect', [Conversation::class, $other])`. */
    public const string START_DIRECT = 'startDirect';

    public function __construct(private readonly ConversationRepository $conversations) {}

    public function viewAny(Model $user): bool
    {
        return true;
    }

    public function view(Model $user, Conversation $conversation): bool
    {
        if (!Tenancy::owns($conversation) || !PanelScope::owns($conversation)) {
            return false;
        }

        return RecordAccess::decides($conversation)
            ? RecordAccess::allows($conversation, $user, RecordAccess::VIEW)
            : $this->conversations->participant($conversation, $user) !== null;
    }

    public function create(Model $user): bool
    {
        return true;
    }

    /**
     * Whether `$user` may start a direct conversation — with `$other`, or at all (null: whether to offer «New
     * conversation»). Always yes here; a host says no with `Gate::before()` or a policy of its own, and
     * ChatService::startDirect() asks it for every caller.
     */
    public function startDirect(Model $user, ?Model $other = null): bool
    {
        return true;
    }

    public function send(Model $user, Conversation $conversation): bool
    {
        if (!Tenancy::owns($conversation) || !PanelScope::owns($conversation)) {
            return false;
        }

        // May write into a record conversation: joins it on writing (ChatService::send()).
        return RecordAccess::decides($conversation)
            ? RecordAccess::allows($conversation, $user, RecordAccess::SEND)
            : $this->isActiveMember($user, $conversation) && app(ChatManager::class)->mayPost($user, $conversation);
    }

    public function update(Model $user, Conversation $conversation): bool
    {
        return $conversation->isGroup()
            && Keys::same($conversation->created_by_user_id, $user->getKey())
            && $this->send($user, $conversation);
    }

    public function leave(Model $user, Conversation $conversation): bool
    {
        return $conversation->isMultiParty() && $this->stays($user, $conversation);
    }

    public function mute(Model $user, Conversation $conversation): bool
    {
        return ChatConfig::mute() && $this->stays($user, $conversation);
    }

    private function isActiveMember(Model $user, Conversation $conversation): bool
    {
        return $this->conversations->participant($conversation, $user)?->isActive() ?? false;
    }

    /**
     * Leaving and muting: an active member. Where the resolver decides, one who may still view it — a read-only
     * participant (may view, not write) still mutes or leaves; elsewhere the `send` rule, which is exactly that.
     */
    private function stays(Model $user, Conversation $conversation): bool
    {
        // A member a read-only conversation does not let write ({@see ChatManager::mayPostUsing()}) still leaves and mutes it.
        if (!RecordAccess::decides($conversation)) {
            return Tenancy::owns($conversation) && PanelScope::owns($conversation) && $this->isActiveMember($user, $conversation);
        }

        return Tenancy::owns($conversation) && PanelScope::owns($conversation)
            && RecordAccess::allows($conversation, $user, RecordAccess::VIEW)
            && $this->isActiveMember($user, $conversation);
    }

    /**
     * Conversations are not deleted: they belong to several people.
     */
    public function delete(Model $user, Conversation $conversation): bool
    {
        return false;
    }
}
