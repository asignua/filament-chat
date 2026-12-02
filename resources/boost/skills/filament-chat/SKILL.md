---
name: filament-chat
description: Use when installing, configuring or debugging asignua/filament-chat (team chat for Filament 5 panels) — registering the plugin, choosing who can chat, turning features on/off, making panel records attachable to messages (references, drag & drop, DiscussInChatAction), setting up real-time delivery with Reverb/Pusher or polling, or when the chat is unstyled/white on a dark panel, a dropped link "cannot be attached", a record shows "no access", "Laravel Echo cannot be found", messages arrive only after ~15 s, or /broadcasting/auth returns 403.
---

# Filament Chat (asignua/filament-chat)

Team chat inside a Filament 5 panel: direct messages, groups, @mentions, replies, avatars, editing, reactions, read
receipts, a «New messages» line, a pinnable slide-over, unread badges, bell notifications, and messages that reference
panel records. Real-time over Laravel Echo (Reverb/Pusher/Ably) or polling.

Source of truth for options: `vendor/asignua/filament-chat/config/filament-chat.php` (every key is
commented) and `README.md` in the same package. Read them before guessing.

## Install — the whole sequence

```bash
composer require asignua/filament-chat
php artisan filament-chat:install --migrate      # config + migration (+ --skill links this skill)
php artisan make:notifications-table && php artisan migrate   # only if the app has no `notifications` table
```

```php
// the panel provider
->databaseNotifications()
->plugin(FilamentChatPlugin::make())
```

Verify: open `/{panel}/chat` — the Chat page renders and a chat button sits before the user menu.

If the project commits published assets (`public/css`, `public/js`), commit
`public/css/asignua/filament-chat/filament-chat.css` too and re-run `php artisan filament:assets`
after every package upgrade.

## Decide these three things with the user

1. **Who can chat** — default is *every row of the users table*. Almost always narrow it:
   `->users(fn (Builder $q) => $q->where('is_active', true))`, or by roles
   (`->whereHas('roles', fn ($r) => $r->whereIn('name', [...]))`). Customers of another panel must
   be excluded here.
2. **Which records can be attached** — none by default. Explicit list
   (`->references([ReferenceType::resource(OrderResource::class)])`) or all resources
   (`references.all_resources = true` + `references.except = [...]` for logs/statistics).
3. **Real-time or polling** — `FILAMENT_CHAT_REALTIME=true|false` (see below).

## Configuration map

Every config key has a plugin setter; the plugin wins. Closures exist only on the plugin.

| Need | Config key | Plugin |
|---|---|---|
| who can be written to | — | `->users(fn (Builder $q) => …)` |
| display name | `users.name_attribute` | `->userName(fn ($u) => …)` |
| conversation search columns | `users.search_columns` | — |
| private channel key (hide ids) | `users.broadcast_key` (e.g. `ulid`) | — |
| avatars / replies | `features.avatars` / `features.replies` | `->avatars(false)` / `->replies(false)` |
| avatar URL (null = initials) | — (default: Filament's avatar provider) | `->avatarUsing(fn ($u): ?string => …)` |
| groups / reactions / mentions / ✓✓ | `features.groups` / `.reactions` / `.mentions` / `.read_receipts` | `->groups(false)` … `->readReceipts(false)` |
| mute a conversation (per person; a mention still rings) | `features.mute` | `->mute(false)` |
| presence (online dot, last seen), online window | `presence.enabled` / `.online_seconds` / `.heartbeat_seconds` | `->presence(false)`, `->presenceOnlineSeconds(120)`, `->hidePresenceUsing(fn ($person, $viewer): bool => …)` |
| editing, time window | `features.editing.enabled` / `.window` (minutes) | `->editing(true, 15)` |
| page size, max length | `messages.page_size` / `.max_length` | — |
| references on/off, visibility | `references.enabled` / `.authorize` | `->authorizeReferences('resource')` |
| all resources referenceable | `references.all_resources` / `.except` | `ReferenceType::allResources()->except([...])` |
| real-time | `realtime.enabled` / `.connection` / `.echo` / `.client.*` | `->realtime(true)` |
| polling seconds | `polling.conversation` / `.badge` | — |
| bell / toasts | `notifications.database` / `.toasts` | — |
| dock, pin, tab badge | `ui.dock` / `.pinnable` / `.tab_badge` | `->dock(false)` / `->pinnable(false)` / `->tabBadge(false)` |
| colour, slug, navigation | `ui.color` / `.slug` / `.navigation.*` | `->color()` / `->slug()` / `->navigationGroup()` / `->navigationSort()` / `->navigationIcon()` (null — none) / `->navigationBadgeColor()` |
| own models / table names | `models.*` / `tables.*` | — (change tables BEFORE migrating) |

## UUID / ULID keys and upgrading to 1.11

- User models with `HasUuids` / `HasUlids` (or any string key) work: the migrations take the
  `user_id` column type from the user model. Set `users.model` BEFORE the first migrate. An install
  from before 1.11 keeps integer columns.
- Records with UUID / ULID keys can be referenced: `reference_id` is a string. On an install from
  before 1.11, run the new `change_reference_id_to_string_on_filament_chat_messages` migration;
  until then such models are silently not offered.
- Mute needs `add_muted_at_to_filament_chat_participants`; without it the 🔕 button is hidden.
- Both: `php artisan vendor:publish --tag=filament-chat-migrations && php artisan migrate`.
- Compare keys with `Asignua\FilamentChat\Support\Keys::same($a, $b)`, never `(int)` casts.

## Upgrading from 1.1

1.2 adds the second migration `add_reply_to_filament_chat_messages` (`reply_to_id`, replies):
`php artisan vendor:publish --tag=filament-chat-migrations && php artisan migrate` (or
`filament-chat:install --migrate`; a 1.0/1.1 migration already published is left untouched). With
renamed/own tables add `reply_to_id` (nullable FK to the messages table, nullOnDelete) by hand.
Without the new migration 1.2 keeps working, but replies stay off until you run it (the package
checks for the `reply_to_id` column).
Switching `features.replies` off keeps stored quotes visible. Avatars and the «New messages» line
need no migration.

## Record references

- `ReferenceType::resource(XResource::class)` takes label, icon, title, URL (edit page if the user
  may edit, else view page) and picker search (globally searchable attributes) from the resource.
  Key = snake model basename (`order`) — it is stored in `messages.reference_type`; never change it.
- `ReferenceType::make('key', Model::class)->label()->icon()->color()->title(fn)->url(fn)->search(fn)
  ->searchColumns([...])->visibleUsing(fn)` for models without a resource or special rules.
- `all_resources`: key = resource slug. Renaming a slug orphans old references ("record deleted").
- Attaching: picker (🔗), drag & drop of any link to a record page, "Attach current" in the slide-over.
- `DiscussInChatAction::make()` — header or row action on record pages; visible only for
  referenceable records.

### The policy trap (most common support question)

`references.authorize` decides who sees a referenced record:

| value | rule | model WITHOUT a policy |
|---|---|---|
| `'policy'` (default) | `Gate::allows('view', $record)` | hidden — cannot be attached |
| `'resource'` | `Resource::canView($record)` (Filament's rule) | visible |
| `false` | none | visible |

Filament shows resources whose models have no policy, but Laravel's Gate denies undefined
abilities. Symptom: the record is in the panel, a drop says it cannot be attached / shows "no
access". Fix: add a policy (`view` → true for read-only resources) **or** set `'resource'`. Ask the
user which — a new policy changes the resource's own authorisation.

## Upgrading to 1.12 — several panels, record conversations

- Free = **one chat panel**: the first registered keeps it, a later panel registering the plugin is ignored with a log warning unless Chat Pro
  (`allowMultiplePanels()`) is installed. Settings are per panel; `config('filament-chat.*')` no longer mirrors the
  plugin setters — read `ChatConfig`. `ChatManager` properties (`$hooks`, `$references`, `$plugin` …) are deprecated
  proxies to the current panel (kept for 1.12/1.13) — use `->state()` / `->for($panelId)`.
- Links: `Chat::urlFor($conversation, $recipient)` picks the current chat panel if the recipient may chat there and can access it, else
  the first fitting `panels.home` panel (config `panels.home` = panel ids), else the first home panel; a panel-scoped
  conversation always opens in its own panel.
- Two optional migrations of this package (single-panel hosts need neither; Chat Pro uses them):
  `add_panel_to_filament_chat_conversations` (panel scope) and `add_subject_to_filament_chat_conversations` (record conversations); checks
  `ChatConfig::panelsAvailable()` / `subjectsAvailable()`. Publish with `vendor:publish --tag=filament-chat-migrations`, then migrate.
- Record conversations (one per record, Pro) work in free as a group titled by the record (via references; "No access"
  to those who may not view it); participants can read and write.
- Seams: `ChatManager::recordAccessUsing()` (`RecordAccess::VIEW/SEND/LIST/NOTIFY`), `mentionablesUsing()`,
  window `draftConversation()` / `persistDraft()` / `mentionsRemote()`, `ReferenceType::canView($record, ?$user)`,
  `ChatUsers::actingAs()` (a real swap fires `Authenticated` on a session guard, so host listeners run). `visibleUsing` closures get the user (`?Model`) as a 2nd argument.

## Real-time

| `FILAMENT_CHAT_REALTIME` | behaviour |
|---|---|
| `false` | polling: open conversation 15 s, badge 60 s |
| `true` | instant delivery over Echo; toasts on any page |
| unset | on if the default broadcaster is reverb/pusher/ably |

Reverb, minimal:

```bash
php artisan install:broadcasting --reverb
# .env: BROADCAST_CONNECTION=reverb, FILAMENT_CHAT_REALTIME=true
php artisan reverb:start
```

- `realtime.echo = 'plugin'` (default): the plugin creates `window.Echo` from Filament's bundled
  `window.EchoFactory`, configured from the broadcasting connection. Nothing to build. An existing
  `window.Echo` is left alone. `'host'` = the app's own bundle provides Echo; `'filament'` =
  `filament.broadcasting.echo`.
- Browser address: `FILAMENT_CHAT_WS_HOST` / `_PORT` / `_SCHEME`; empty = the page's host/protocol,
  port 443/80. Docker: PHP publishes to `REVERB_HOST=reverb:8080`, the browser to the published
  port. Production: nginx `location ^~ /app/ { proxy_pass http://reverb:8080; … Upgrade … }` and
  leave the three empty.
- `/broadcasting/auth` is registered by the package when missing (`realtime.register_auth_route`).
- Events are `ShouldBroadcastNow` (no queue). Payload = ulids only; components re-read via policies.
- Channel: `private-filament-chat.user.{broadcast_key}`.

Verify in the browser console: `window.Echo.connector.pusher.connection.state === 'connected'`, then
send a message from another user (tinker: `app(ChatService::class)->send(...)`) — it must appear
without reload within a second.

## Hosts that are not a plain panel

- **A package owns the PanelProvider** (a CMS): no place to call `->plugin()`. `boot()` is too late
  (routes exist). Register while the panel registers:

  ```php
  // AppServiceProvider::register()
  $this->app->resolving(PanelRegistry::class, fn (PanelRegistry $r) =>
      $r->get('panel-id', isStrict: false)?->plugin(FilamentChatPlugin::make()));
  ```

  Check with `php artisan route:list --path=chat`.
- **Custom theme (Vite)**: nothing to add. The chat CSS is linked in `STYLES_AFTER`, after the theme.
  Do not add `@source` for the package.
- **Several panels**: register the free chat on one (a second is ignored with a warning); several need Chat Pro.

## Writing messages from code

Always through `Asignua\FilamentChat\Services\ChatService` (membership checks, mentions, broadcast,
notifications) — never `Message::create()`:

```php
$chat = app(ChatService::class);
$c = $chat->startDirect($from, $to);                 // or ->createGroup(new GroupData('Title', [$id, ...]), $creator)
$chat->sendSystem($c, 'moderation.published', ['title' => $t]); // no author, shown in each reader's language (migration add_system_…)
// startDirect() asks Gate 'startDirect' (ConversationPolicy::START_DIRECT) with $to — a Gate::before() no blocks it
$chat->send($c, $from, MessageData::fromArray(['body' => 'Hi @Olga Green', 'reference_type' => 'order', 'reference_id' => 42]));
$chat->send($c, $to, MessageData::fromArray(['body' => 'Done', 'reply_to' => $message->ulid])); // a reply; a message of another conversation is dropped
$chat->edit($c, $message, $author, 'New text');
$chat->react($c, $message, $user, Reaction::Like);
```

Mentions are recognised server-side by member names (`@Olga Green`), longest name first; e-mail
addresses are not mentions.

## Extending (add-on packages)

Don't fork the window: `FilamentChatPlugin::windowComponent(Sub::class)` (a `ChatWindow` subclass),
`->renderHook(ChatHook::X, fn (ChatWindow $window, array $context) => …)` (markup renders inside the
Livewire component, so `wire:click` hits the subclass), protected overrides `canSendWithoutBody()`,
`beforeMessageCommit()`, `afterMessageSent()`, `modifyMessagesQuery()`, `isMessageTombstone()`,
public `openMessage($ulid)`, event `Events\MessageSent`. A `models.message` subclass may use
`SoftDeletes`. Full table in the README, «Extending».

## Troubleshooting

| Symptom | Check |
|---|---|
| chat unstyled / white on a dark panel | `php artisan filament:assets`; committed stale `public/css/asignua/…` |
| "X cannot be attached to messages" | resource not referenceable → register it or `all_resources` |
| record shows only its type / "no access" | the policy trap above |
| "Laravel Echo cannot be found" | realtime on, `realtime.echo` = host/filament without Echo on the page |
| messages after ~15 s | realtime off, or socket unreachable: browser network tab → ws URL; `FILAMENT_CHAT_WS_*` |
| messages missed while offline | fixed in 1.8.1: a real reconnect (pusher `state_change` → `connected` after a drop, not the first connect) or a tab hidden longer than the poll interval refreshes once (`partials/reconnect.blade.php`) |
| 403 `/broadcasting/auth` | not logged in on `web`; custom guard → register `Broadcast::routes()` with that guard and set `register_auth_route` false |
| no bell | `->databaseNotifications()`, `notifications` table, `Notifiable` trait |
| bell in the wrong language | the user model implements `HasLocalePreference` (bells are built per recipient: their panel, their locale, `titleFor()`) |
| Chat page 404 on a package-built panel | plugin added in `boot()` — move to `resolving(PanelRegistry)` in `register()` |
| toast/slide-over does not open in an automated browser | a hidden tab stalls `requestAnimationFrame` (Alpine transitions) — not a bug |

## Don't

- Don't edit `vendor/asignua/filament-chat`; override via config, plugin setters, model subclasses.
- Don't change a reference key or a resource slug used as a key without migrating
  `messages.reference_type`.
- Don't add audit logging to messages/reactions/participants — it exposes private conversations
  to whoever reads the audit log. Audit conversations via a model subclass +
  `GroupMembersChanged`.
- Don't run `migrate:fresh` in a host project to "reset" the chat; roll back the chat migration only.
