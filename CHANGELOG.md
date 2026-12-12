# Changelog

All notable changes to `asignua/filament-chat` are documented here.

## v1.25.0 - 2026-12-12

- New seam for add-ons: `ChatManager::ringAgentMentions(bool|Closure)`. Off, a mention by an agent (`sendAsAgent()`) rings nobody as a mention: no mention bell, no `MessageNotified` `mentioned`, the dock reports it muted, and it no longer breaks a mute. The mention stays on the message and is highlighted. With `countAgentMessagesAsUnread(false)` as well, agents ring nobody at all; with agent messages counted as unread, the person mentioned is rung as about any message. On by default, so nothing changes.
- Upgrading: Composer bump, nothing to change.

## v1.24.0 - 2026-12-11

- New seam for add-ons: `ChatManager::countAgentMessagesAsUnread(bool|Closure)`. Off, agent messages are left out of the unread counters and badges and of the «new messages» line, and ring nobody about a new message (bell, toast, `filament-chat-incoming` reports them muted, `MessageNotified` without them, no `alsoNotifyUsing()` people). A mention by an agent still rings. On by default, so nothing changes.
- Upgrading: Composer bump, nothing to change.

## v1.23.0 - 2026-12-10

- New: agent messages, a seam for add-ons (the public API comes with Chat Pro). `ChatService::sendAsAgent()` posts under an agent identity (`Asignua\FilamentChat\Data\AgentAuthor`: key, name, avatar) with no user account and the side effects of a person's message: unread, bells, mentions, replies, broadcast. The window shows it like a person's message (name, avatar or initials, series, quote, "replying to" bar, list preview), in a direct conversation too. Rows carry `data-fchat-agent="key"`. `ChatManager::agentProfileUsing()` lets an add-on supply an agent's current name and avatar; `Message::isAgent()`, `agent()`, `authorKey()`.
- Changed: `MessageRepository::create()` now takes `?Model $author` and an optional `?AgentAuthor $agent`; app subclasses that override it must update their signature.
- Changed: listeners of `MessageSent` / `MessageNotified` that read `user_id === null` as a system message should use `$message->isSystem()` / `isAgent()`.
- Upgrading: Composer bump. The new `add_agent_to_filament_chat_messages` migration (`php artisan filament-chat:install`) is needed only for agent messages; nothing else changes without it.

## v1.22.1 - 2026-12-08

- Fix: apps that call `Date::use(CarbonImmutable::class)` got a TypeError when rendering a conversation with a history limit (`MessageRepository::lastUntil()` and `ConversationRepository::historyLimit()`). Date parameters and return types are now `Carbon\CarbonInterface`, model annotations too.
- The test suite also runs with immutable dates (extra CI step).
- Upgrading: Composer bump, nothing to change.

## v1.22.0 - 2026-12-04

- New: `MessageNotified` event: whom a message rings (mentions / first unread), also with database notifications off. `sendSystem(notify:)` closures are now also asked when bells are off, if something listens.

## v1.21.0 - 2026-12-03

- New: every system message's row carries its key — `data-fchat-system-key="chat.annonces.nouveaute"` next to `data-fchat-system` — a stable handle for your CSS.
- New: `ChatManager::renderSystemMessageUsing(fn (Message $message, Conversation $conversation, Closure $after) => …)` — an add-on draws system messages itself, inside the row; `$after()` prints the `SYSTEM_MESSAGE_AFTER` hooks where it puts them. Null — the chat's own notice. A deleted one keeps «Message deleted».
- New: `ChatManager::systemPreviewUsing(fn (Message $message, string $text): string => …)` — the one line of the list, the toast and the bell for a system message.
- Changed: a burst of messages in one conversation (within a minute) keeps one toast — the next replaces it and reads «19 new messages» — instead of one toast each. Translated into every locale.
- Docs: `SYSTEM_MESSAGE_AFTER` closures run in registration order.
- Upgrading: Composer bump. Thanks to Twinded for the request.

## v1.20.2 - 2026-12-03

- Docs: the README lists UUID / ULID keys, system messages and closing the chat for a request among the features, and the comparison with Chat Pro shows the support inbox, pins and polls and announcements. No code changes.

## v1.20.1 - 2026-12-03

- Fixed: markup a `FEED_BEFORE` render hook returns sat in a plain wrapper, so a sticky bar in it (Chat Pro's pinned messages) scrolled away with the feed. The wrapper is now `display: contents`, and the bar stays at the top of the feed.

## v1.20.0 - 2026-12-02

- Fixed: a conversation the person may read but not write in (a record conversation that `canWriteInRecordConversationsUsing()` or `lost_access: read_only` makes read-only) said «You left this group — read only.» in place of the composer. Only whoever did leave a group reads that now; everyone else reads the new `read_only_hint` («Read only.», in every language).
- Fixed: a record conversation's subtitle ended on «Organisation ·» when no member followed the record type; the dot now shows only before something.
- New seams for add-ons (Chat Pro 1.17): `ChatManager::mayPostUsing(fn (Model $user, Conversation $conversation): bool)` makes a conversation read-only for some members (no composer, reactions or edits; `ChatService::send()` and `react()` refuse them; leaving and muting still work; system messages and record conversations are not asked) and `ChatManager::mayPost()`; `ChatService::sendSystem(..., inTransaction:)` runs a closure in the system message's transaction; `ChatHook::SYSTEM_MESSAGE_AFTER` renders under a system message's text.
- Upgrading: Composer bump. If you override the `left_hint` translation, add `read_only_hint` as well. Thanks to Twinded for the reports.

## v1.19.0 - 2026-12-02

- New: `->closedUsing(fn (): bool)` per panel closes the chat for the current request (an admin acting in a panel on someone's behalf). While it says true the navigation item is gone and the page answers 403; the dock, the top-bar button, «Discuss in chat» and the real-time listener are not rendered; `ChatWindow` and `ChatDock` refuse every request (403); the person's broadcast channels are refused (outside any panel: when any chat panel is closed). `ChatManager::closed(?string $panelId)` for add-ons.
- Upgrading: Composer bump only. Thanks to Twinded for the idea.

## v1.18.1 - 2026-12-02

- Fixed: a deleted system message (Chat Pro) was still rendered as its notice; the window now shows «Message deleted» in its place.

## v1.18.0 - 2026-12-02

- New: every bell (new message, mention) carries its message's and conversation's ulids in its data (`chat_message`, `chat_conversation`; constants on `NewMessageNotification`), so an add-on removes the bell of a deleted message by them, whatever the language or the names. Bells sent before 1.18 have none.
- New: `sendSystem(notify:)` takes a closure, asked for each member about to be rung — fn (Model $member, Message $message): bool — before the bell is decided: false, no bell (send your own e-mail, mark the conversation read); true, the usual rule.
- New: `messages.system_locales` — a system message also stores its text in these locales (`system.texts`), so search finds it in them, not only in the app's locale.
- Upgrading: Composer bump only. Thanks to Twinded for the reports.

## v1.17.0 - 2026-12-02

- New: window seam `ChatWindow::conversationList(Model $user): Collection` — the conversations the list shows (by default the person's own, filtered by the search box); an add-on's inbox overrides it.

## v1.16.0 - 2026-12-02

- New: system messages. `ChatService::sendSystem($conversation, $key, $params = [], notify: true)` stores a message with no author, a translation key and its parameters (new optional migration `add_system_to_filament_chat_messages`). The window shows it as a centred notice in each reader's language; the list, the bell and the toast show its text, from «System» (new string `system_author` in all 47 languages). It counts as unread and rings like any first unread message; nobody joins by it or can edit it. The body keeps the text in the app's locale, for search and exports. `Message::isSystem()`, `systemText()`, `authorName()`.
- Upgrading: Composer bump; publish and run the new migration only if you send system messages. Thanks to Twinded for the idea.

## v1.15.0 - 2026-12-02

- Fixed: a bell (new message, mention) was built in the sender's context: with several chat panels it named the author as the sender's panel does (its `userName()`), not the recipient's. It is now built in the recipient's panel (`ChatManager::asRecipient()`, also for add-ons). The language was already the recipient's when the user model implements `HasLocalePreference`.
- Fixed: a group's title in a bell came from the stored `title`, not `Conversation::titleFor($recipient)`, so a model that translates titles was bypassed there.
- Fixed: `->navigationIcon(null)` fell back to the default icon; it now leaves the item without one.
- New: `ChatService::startDirect()` asks the Gate for `ConversationPolicy::START_DIRECT` (`startDirect`, with the other person) and throws `error_cannot_start` (new string in all 47 languages) on a no; asked without a person, it hides «New conversation». Always yes by default, so nothing changes until your Gate says no.
- New: `Conversation::titlesMatching(string $word, Model $viewer)` — a model that translates titles returns the stored titles whose shown title contains the word, and the conversation search finds them.
- New: `->navigationBadgeColor()` for the unread badge (`danger` by default).
- Upgrading: Composer bump only. Thanks to Twinded for the reports.

## v1.14.0 - 2026-12-01

- New: the `MessageEdited` event (`$message`, `$editor`, `$previousBody`), dispatched by `ChatService::edit()` after the commit — for audit logs.
- New: extension seam `ChatManager::alsoNotifyUsing(fn (Conversation $conversation, Message $message, Collection $members): iterable)` for add-ons (Chat Pro): people beyond the members to ring about a message in a record conversation. The chat keeps only those `RecordAccess` lets be notified and of the conversation's tenant, never the author or a member; they get the bell for every message they are returned for, and do not join. The stock chat sets none.

## v1.13.1 - 2026-12-01

- Fixed: two first messages into a record conversation at once (MySQL, PostgreSQL): the sender who committed last was never rung about the other's message, because each read the members before the other's join had committed. Sends into a record conversation now lock its row before joining (`ConversationRepository::lockForWriting()`), so they take turns; the row was already locked later in the same transaction, so nothing waits longer than before.
- Fixed: taking a reaction back in a record conversation made someone who had left it a participant again. Only adding a reaction joins.
- Fixed: `RecordAccess::deniedIds()` is remembered per current panel too, since the add-on judges in the panel the person opens the conversation in.
- Tests: the group test with a missing member uses a UUID in the UUID mode (PostgreSQL refused the integer).

## v1.13.0 - 2026-12-01

- New: extension seam `ChatManager::hideReadReceiptsUsing(fn (Model $reader, Model $viewer, Conversation $conversation): bool)` for add-ons (Chat Pro). A reader it hides from a viewer is not counted in that viewer's read status: no ✓✓ and no name in the hint (in a group the others decide "read by all"; in a direct conversation the message stays "sent"), and the viewer gets no socket event of that read. `ReadStatus::for()` takes the viewer and the conversation as optional third and fourth arguments. The stock chat sets no rule; nothing changes without an add-on.

## v1.12.0 - 2026-12-01

- New: several panels, as a foundation for Chat Pro. The chat's settings (users, references, hooks, colour, slug, avatar and name closures, tenancy) are kept per panel (`PanelChat`, `ChatManager::state()` / `for()` / `withPanel()`); `FilamentChatPlugin::register()` no longer writes into `config('filament-chat.*')`. The free chat stays on one panel: the first registered keeps it and a later one is ignored with a logged warning unless an add-on calls `ChatManager::allowMultiplePanels()` (Chat Pro does).
- New: `panels.home` and `Chat::urlFor($conversation, ?$recipient)`: a link opens the current panel when it is a chat panel the person (the recipient, or the signed-in user without one) may chat in and can access (`canAccessPanel()`); otherwise the first `panels.home` panel they fit (then registration order); if none fits, the first home panel; with `scopeConversationsByPanel()` a conversation stamped with a panel always opens there. `ChatManager::forConversation()` returns that panel.
- New: the private chat channels are authorised against every chat panel's guard.
- New: optional migration `add_panel_to_filament_chat_conversations` (nullable `panel_id`; `ChatConfig::panelsAvailable()`) for add-ons that keep each panel's conversations to that panel (`ChatManager::scopeConversationsByPanel()`). A conversation with no panel is seen in every panel.
- New: the Record conversation type (`ConversationType::Record`) and the optional migration `add_subject_to_filament_chat_conversations` (`subject_type`, `subject_id` as a string, a unique `subject_key` — a SHA-256 hex of record, tenant and panel; `ChatConfig::subjectsAvailable()`). One conversation per record (one started before `scopeConversationsByPanel()` stays the record's in every panel); its title comes from the record's reference type (`ReferenceType::title()` / `getTitle`), its icon from `getIcon()` (fallback `heroicon-m-link`); the title is shown only to someone who may view the record. Without Chat Pro its participants can read and write in it, like in a group; Chat Pro adds creating it and letting everyone who may see the record in.
- New: extension seams. `ChatManager::recordAccessUsing()` with the `RecordAccess` abilities `VIEW` / `SEND` / `LIST` / `NOTIFY` (list, unread counters, bell, toasts and socket events respect them); `ChatManager::mentionablesUsing()` (people to "@" in a record conversation, looked up as one types); window seams `draftConversation()`, `persistDraft()`, `mentionsRemote()`, `mentionCandidates()`, `addressValue()`, `navigateTo()`; `ConversationRepository::draftForSubject()` / `createForSubject()`; `ChatManager::scopeConversationsByPanel()`.
- New: `ChatUsers::actingAs($user, $callback)` runs code as a person on the guard Filament reads, so a resource's `canView()` answers for them outside a request. Acting as the signed-in person just runs the callback; a real swap fires `Authenticated` on a session guard, and on the restore only when there was a previous user (a guest is restored with `forgetUser()`, no event); token and request guards fire nothing, so host `Authenticated` listeners (last-login stamps etc.) run during title checks for another person.
- New: `ReferenceType::canView($record, ?$user)` answers for another person; bell and toast titles of a record conversation are checked against the recipient.
- Changed: `visibleUsing()` closures receive the person as a second argument (`?Model`, null for a guest); a one-parameter closure keeps working.
- Fixed: Back / Forward on the Chat page opens the conversation in the address again (or goes back to the list); the address is the window's `$address`, no longer `$conversation`, which is now `#[Locked]` (changed on the server only): browser code or a test that set `$conversation` fails — extensions open a conversation with `open($ulid)` and keep their own address state through the `addressValue()` / `navigateTo()` seams.
- Changed: the dock tells the page about a stored draft (`filament-chat-opened`), and "@" in a record conversation switches between the member list and a remote search per keystroke.
- Deprecated: the `ChatManager` properties `$plugin`, `$panelId`, `$references`, `$hooks`, `$modifyUsersQueryUsing`, `$userNameUsing`, `$avatarUsing`, `$hidePresenceUsing`, `$resolveTenantUsing`, `$tenantUsersUsing`, `$authorizeTenantChannelUsing`. They proxy to the current panel in 1.12 and 1.13 and go away no earlier than 2.0; use `ChatManager::state()` / `for($panelId)`.
- Upgrading: nothing is required for one panel, except for code that wrote `ChatWindow::$conversation` from the browser (see the Back / Forward line). Re-run `vendor:publish --tag=filament-chat-migrations` and `migrate` only for the two new optional migrations.

## v1.11.1 - 2026-12-01

- Fixed: key normalization. `Keys::normalize()` turned any all-digit string shorter than 19 characters into an int and refused 19-digit ones, so a 19-digit (snowflake) integer key was refused, a zero-padded string key ("000123") named record 123, a numeric key of a string-keyed model ("42") was sent to the database as an int (an error on PostgreSQL: `character varying = integer`), and a stored `reference_id` of "0" read back as null. Now `normalize()` makes an int only of the canonical form of an integer within PHP_INT_MAX ("42", "0"; not "042") and keeps every other string as is; the new model-aware `Keys::forModel()` / `Keys::forType()` (used by `ChatUsers::key()` / `keys()` and `ReferenceType::key()`) gives an int only for an integer-keyed model and keeps a string key a string. `Keys::pair()` orders only canonical integers numerically, so "000123" and "123" no longer share a direct conversation; the `direct_key` of integer users is unchanged ("2:10").
- Note: a direct conversation between string-keyed users whose key was zero-padded ("000123") had got a wrong `direct_key` in 1.11.0 (it named user 123); such a pair now gets a new, correct conversation.

## v1.11.0 - 2026-11-30

- New: UUID / ULID user keys. The migrations take the `user_id` / `created_by_user_id` column type from the user model (`HasUuids`, `HasUlids`, any string key, or integer as before), and the code no longer casts a person's key to int: direct conversations, groups, mentions and their bell, editing one's own message, reactions, read receipts, presence, "Discuss in chat" and the people pickers all work with string keys. Existing installs keep their integer columns; nothing to do for them. Thanks to Twinded for the detailed report (#4).
- New: records with UUID / ULID keys can be referenced. `reference_id` is a string column in new installs; existing installs get it with the new optional migration `change_reference_id_to_string_on_filament_chat_messages` (keeps the ids; does nothing on a string column). Without it such models are left out of the references as before, and registering one explicitly no longer throws. `$message->reference_id` still returns an int for integer keys.
- New: mute a conversation. A 🔕 button in the conversation header (direct and group); a muted conversation sends no bell for new messages and no toast, and is left out of the total unread count (navigation, dock button, browser tab); in the list it shows a 🔕 and a gray count. A mention still rings. Per person, stored in the new nullable `muted_at` on the participants (migration `add_muted_at_to_filament_chat_participants`); without it the button is hidden and nothing changes (`ChatConfig::muteAvailable()`). Off with `features.mute` / `->mute(false)`.
- New: `filament-chat-incoming` carries `muted` (an add-on that plays a sound should stay silent); `ConversationPolicy::MUTE` ability, `ChatService::setMuted()`, `ConversationRepository::setMuted()` / `isMuted()` / `mutedConversationIds()`.
- New: `Support\Keys` — compares and normalizes keys that may be integers or strings (`same()`, `normalize()`, `many()`, `pair()`); `ReferenceType::key()` and `ChatUsers::key()` accept only keys that fit the model (a stray string never reaches an integer column).
- Changed: user and record keys are typed `int|string` instead of `int` (`GroupData::$memberIds`, `MessageData::$referenceId`, `ChatWindow::attach()`, `ReadStatus::for()`, `ChatText::toHtml()`, `Mentions`, `RecordUrlResolver::resolve()` …). Extensions that passed ints keep working.
- Fixed: the `add_last_read_at_to_filament_chat_participants` migration fell back to the table name `conversation_participants` instead of `chat_participants` when `tables.participants` was missing from a published config.
- Tests: the suite also runs with UUID user keys (`FILAMENT_CHAT_TEST_USER_KEY=uuid`, an extra CI job).

## v1.10.0 - 2026-11-24

- Requires Filament ^5.12 (was ^5.11.2): Filament 5.12 reworked the table rendering and the panel render hooks, so the test suite now targets that shape only. Stay on v1.9.0 for Filament 5.11.

## v1.9.0 - 2026-11-10

- Requires Filament ^5.11.2; replaced deprecated Filament API calls: `Notifications::pullNotificationsFromSession()` -> `pullNotifications()` (1, test only).
- Laravel 13 deprecations: the workbench panel uses `PreventRequestForgery` (with a `VerifyCsrfToken` fallback for Laravel 12). Laravel 12 is still supported.

## v1.8.1 - 2026-11-03
- Fixed: in real-time mode events sent while the websocket was down (or the tab hidden for long) were lost until the 60 s badge poll, and the open conversation never caught up. Now, after a real reconnect of the Echo pusher connection, and when a tab comes back after being hidden longer than the poll interval, the open conversation and the unread badge refresh once. Nothing is bound without Echo / a pusher connector; handlers unbind when the component leaves the DOM. Reading is still not marked while the tab or window is hidden.

## v1.8.0 - 2026-11-01
- New: multi-tenancy. With `$panel->tenant(...)` (or `->tenantScoped()` / `->resolveTenantUsing()` for your own tenancy) conversations, the people to write to, unread counters, presence ("N online"), bell links and the real-time channels are kept per tenant; a person in two tenants sees two separate chats, and the same pair has one direct conversation per tenant. Opt out with `->tenantScoped(false)`; `->tenantUsers()` and `->authorizeTenantChannelUsing()` for custom tenancies; config `tenancy.enabled` / `tenancy.members_relation`.
- New: fifth migration `add_tenant_to_filament_chat_conversations` (nullable `tenant_type` / `tenant_id` on conversations, indexed). Without it nothing changes and a warning is logged when tenancy is on. Re-run `vendor:publish --tag=filament-chat-migrations` and `migrate`. Conversations that exist already have no tenant and are visible only while scoping is off.
- New: `ChatUpdated` gets an optional `tenant` argument; with it the event goes to `filament-chat.tenant.{tenant}.user.{key}`. `Support\Tenancy` is the one place that knows (scope, stamp, channel key); `ConversationRepository::query()` is scoped, so extensions that read through it are too.
- Security (review): the chat now **fails closed**. On a panel page with tenancy but no tenant in the address (profile, tenant registration, MFA setup) nothing of any tenant is shown or writable: no dock/button/echo/tab badge, `ConversationRepository::query()` and the unread counters return nothing, people lists are empty, policies and `ChatService` refuse (`Tenancy::closed()`); only code with nobody signed in (console, queue) is unscoped. Adding someone from outside the tenant to a group or a direct conversation is refused. People notified of a message are limited to those who still belong to the conversation's tenant.
- New: `Tenancy::forTenant($tenant, fn)` and `Tenancy::unscoped(fn)` for host code that calls the chat services outside a tenant route (a signed-in request with no tenant is "closed", see above). `unscoped()` now also ignores the panel's tenant and the `resolveTenantUsing` resolver, so a download or channel auth decides strictly by the conversation's own tenant.
- Fixed: notifying members read the whole users table when the tenant had no `members` relation; it now asks about the recipients only.
- Fixed: with `Model::shouldBeStrict()` and no tenant migration every real-time event was silently dropped (`MissingAttributeException`); the tenant columns are only read when loaded.
- Changed: an own tenancy (plain key or a model without `members`) needs `->tenantUsers()` and `->authorizeTenantChannelUsing()`; without them people / tenant channels are closed instead of open. A `members` relation is used only when it returns the chat's user model.
- Fixed (hardening): `ConversationPolicy` / `MessagePolicy` refuse a conversation of another tenant.

## v1.7.0 - 2026-10-25
- New: presence. A green dot on avatars of people who are online (conversation list), "Online" / "Last seen 5 minutes ago" under the name of a direct conversation, "N online" in a group header. Works with real-time and polling alike: the dock's badge poll and the window render stamp `last_seen_at`, throttled in the cache (`presence.heartbeat_seconds`, 30). Online = seen within `presence.online_seconds` (90).
- New: config `presence.*` and `tables.presences`; plugin `->presence()`, `->presenceOnlineSeconds()` and `->hidePresenceUsing(fn ($person, $viewer) => …)` (privacy hook).
- New: fourth migration `create_filament_chat_presences_table` (`chat_presences`: `user_id` primary key, `last_seen_at`). Without it the chat works as before, without dots. Re-run `vendor:publish --tag=filament-chat-migrations` and `migrate`.
- Hardening: the group "N online" counts only the open group's active members; someone who left a group sees no presence in it; `hidePresenceUsing` gets the conversation as a third argument; the window's heartbeat re-renders only when a dot or text changed and never while hidden; the table check is cached across requests and a failing heartbeat is logged, not thrown; the throttle key includes the user model; `->presenceHeartbeatSeconds()` and a boot warning for an `online_seconds` that makes people flicker; the unused `last_seen_at` index is gone.
- New: translations `online`, `last_seen`, `online_count` in all 47 languages. The window polls every `polling.badge` seconds for the heartbeat when it is not polled otherwise.

## v1.6.0 - 2026-10-25

- Added: right-to-left support (Persian…). With Filament's `dir="rtl"` the dock slides in from the other side, own and others' bubbles, avatars, timestamps and badges mirror, and the direction-bound icons (back, send, reply) flip. Message bodies, quotes, previews and the composer carry `dir="auto"`, so a Latin message in an RTL panel (and the reverse) renders right. LTR output is unchanged apart from that attribute. The built CSS gains two `rtl:` utilities.
- Tests: a guard keeps physical `left`/`right` utilities out of the views.
- Added: Persian (`fa`) translation, contributed by NavidEvx in #2.
- Added: 36 interface languages — `bg bs ca cs da el et eu fi ga hr hu is lb lt lv mk mt nb pt ro sk sl sq sr_Latn sr_Cyrl sv` and `be kk ky tg tk uz az hy ka` (dates keep working through Carbon; day/month order follows each language's custom, numeric where month-name case would be wrong).
- Fixed: Filament 5.10 lets `HasName::getFilamentName()` return `Htmlable`; such a user name no longer throws a `TypeError` (the chat goes through `Filament::getUserName()`, plain text).
- Fixed (tests only): `NotificationEscapingTest` read the toast the way Filament 5.9 stored it; since Filament 5.10 a sent notification waits in `NotificationMailbox` until the response flushes it. The test now flushes the mailbox and pulls from it. The plugin code is unchanged: the toast is still sent with `Notification::send()`, and the title and body are still escaped.

## v1.5.0 - 2026-10-13

- Fixed: messages listed or found for a conversation carry it (`setRelation`) — an extension reading `$message->conversation` in a hook no longer lazy-loads per message (a crash under `Model::preventLazyLoading()`).
- New: `ChatService::changed($conversation)` — an extension tells the members to re-render a conversation (marks on a picture…); no message, no bell.
- New: browser event `filament-chat-incoming` (`ChatDock::EVENT_INCOMING`, `{conversation, message, open}`) on a new message from someone else — for a sound or a desktop notification; without a socket, when the polled counter grows. Independent of `notifications.toasts`.
- New: `conversation_participants.last_read_at` — when the person last read the conversation. Third migration `add_last_read_at_to_filament_chat_participants`; without it the chat works as before (`ChatConfig::readTimeAvailable()`).

## v1.4.2 - 2026-10-12

- Fixed: the "New direct" and group member selects opened empty ("Start typing to search…") — nobody to pick until you typed. They now open with the first 20 people (`ChatUsers::PRELOAD`), sorted by `user.search_columns` in their order, and, when there are more, a hint under the field: "Showing the first 20 of N — start typing a name to find the others." Search on the server is unchanged. New keys `people_preload_hint` in every language (a **published** translation needs it).

## v1.4.1 - 2026-10-09

- Fixed: the composer lost Enter-to-send (including Ctrl/Cmd+Enter) and auto-grow in v1.4.0. A double quote inside a JS comment of its inline Alpine object ended the `x-data` attribute, so Alpine never built the component. A test now parses every inline Alpine object of the window as the browser does. A **published** `livewire/chat-window` view copied from v1.4.0 has the same bug: remove the double quotes from the comment in the composer `x-data`.

## v1.4.0 - 2026-10-08

- Fixed (CSS): the stylesheet emitted bare utilities (`.hidden`, `.flex`, `.bg-white` …) after the panel's theme and overrode the host's `hidden lg:block`, `dark:bg-gray-900` and similar on its own pages. Utilities are now scoped under `.fchat-scope`; the window root, the slide-over wrapper and the Chat page carry it, and the window root and the dock button use plain `.fchat` / `.fchat-dock-button` rules. A **published** `pages/chat` or `hooks/dock-panel` view needs the `fchat-scope` wrapper.
- Fixed: an unsent draft followed you into the next conversation and could be sent to the wrong person; it is cleared on a conversation change and on "back".
- Fixed: a browser tab in the background no longer marks messages as read (`visibilitychange` → `ChatWindow::setDocumentHidden()`); a tab opened in the background (middle-click on a link, a pinned dock) is reported hidden by the window's `x-init`. Until a report arrives the tab counts as visible, so a **published** `livewire/chat-window` view without the hook keeps the old behaviour (marks read) instead of never marking anything. To get the new behaviour, a published view's root needs: the `fchat-scope` class (next to `fchat`), `x-data`, `x-init="if (document.hidden) $wire.setDocumentHidden(true)"` and `x-on:visibilitychange.document="$wire.setDocumentHidden(document.hidden)"`.
- Performance: a read pointer move is broadcast only to the authors of the messages it passed (and the reader's own tabs), not to every member; with read receipts off only to the reader. The dock button skips the re-render for somebody else's read (`ChatUpdated::$reader`, set only on read events).
- Fixed: in SPA mode (`->spa()`) the pinned slide-over kept covering the page after the first navigation — the `fchat-pinned` class is re-applied.
- Fixed: `->realtime()` on the plugin now decides whether the private channel and `/broadcasting/auth` are registered (they were decided before the panel was built). The route and the channel use the panel's auth guard; Echo takes the URL of an existing `broadcasting.auth` route.
- Hardening: `attach()` takes only a record the person may view; `send()` re-checks it; `referenceType` / `referenceId` are `#[Locked]`.
- Fixed: Enter that confirms an IME candidate no longer sends the message; text can be dragged into the composer again (only links are taken as record references); Escape that closes a modal or dropdown no longer closes the slide-over.
- Fixed: links no longer swallow trailing punctuation, escaped quotes or angle brackets.
- Fixed: with `groups(false)` the "Manage group" button is hidden; with `mentions(false)` mentions in old messages are not highlighted. README states that existing groups keep working.
- Fixed: `ChatUpdated` waits for the commit of a caller's outer transaction (`ShouldDispatchAfterCommit`).
- Performance: the "New direct" and group member selects search on the server (50 results) instead of loading the whole users table (`ChatUsers::search()`, `ChatUsers::labels()`). The conversation list itself is still unbounded.

- Fixed: the conversation list ignored `->avatarUsing()` for direct conversations — it drew the person through `<x-filament-panels::avatar.user>`, i.e. the panel's avatar provider. It now uses the same URL as the feed, the @ list and the member line, and shows initials when the closure returns null.

## v1.3.0 - 2026-10-06

Extension seams for add-on packages; the chat itself does not change (README, Extending).

- `FilamentChatPlugin::windowComponent()` / `ui.window_component`: mount a subclass of `ChatWindow` on the Chat page and in the slide-over.
- Render hooks: the `ChatHook` enum (`SIDEBAR_BEFORE`, `HEADER_ACTIONS`, `FEED_BEFORE`, `MESSAGE_BODY_AFTER`, `MESSAGE_MENU`, `COMPOSER_BEFORE`, `COMPOSER_TOOLS`, `COMPOSER_AFTER`) and `FilamentChatPlugin::renderHook()`; markup renders inside the Livewire component.
- Protected methods on `ChatWindow`: `canSendWithoutBody()`, `beforeMessageCommit()`, `afterMessageSent()`, `modifyMessagesQuery()`, `isMessageTombstone()` (new string `message_deleted` in all ten languages). `MessageData::$allowEmpty` / `allow_empty` and `ChatService::send(…, ?Closure $inTransaction)` back them.
- `ChatWindow::openMessage()` opens the message's conversation first, so a search result can lead to another conversation.
- New event `Events\MessageSent` (not broadcast), dispatched after the commit.
- `MessageRepository` reads take an optional trailing `?Closure $scope`; new `findByUlid()`. If your app rebinds the repository and overrides these methods, add the parameter.
- A message model with `SoftDeletes` (an add-on's subclass of `models.message`) is supported: deleted messages are not unread.
- The composer dispatches browser events `filament-chat-typing` and `filament-chat-paste`.
- `ChatWindow::conversationChanged(?string $from, ?string $to)` seam; `openMessage()` no longer scrolls to the unread line when it opens another conversation (the jump to the message wins); `saveEdit()` refuses a message that became a tombstone; the list preview of a group you left no longer applies `modifyMessagesQuery()` (a soft-deleted last message drops out, like for everyone else).
- **Compatibility:** `ChatService::send()` has a new optional fourth parameter `?Closure $inTransaction` (an override must accept it); `MessageRepository` reads have a new trailing `?Closure $scope`. A **published** `pages/chat.blade.php` still mounts the stock window (it ignores `ui.window_component`), and a **published** `chat-window` view has none of the hook places — re-publish or merge them to use add-ons.
- The slide-over mounts the window through `@livewire(ChatConfig::windowComponent(), …)` instead of `<livewire:filament-chat.chat-window>` — a published copy of `hooks/dock-panel` keeps working with the stock window; update it to pick up `window_component`.

## v1.2.2 - 2026-10-05

- Fix: references to models with a UUID/ULID string key were stored under a wrong integer id or silently dropped. "All resources" now skips such models, and registering one explicitly throws an `InvalidArgumentException` naming it (README, Record references).
- `ChatService::updateGroup()` refuses to work with groups turned off, like `createGroup()`. README: group management in `ChatService` does not authorize the caller — check `ConversationPolicy` (`update`, `leave`) first.
- Hardening: `ChatWindow::$limit` is `#[Locked]` — the browser could set any page size and make every render and poll load the whole conversation. Marking as read now fetches only the newest message id (`MessageRepository::latestId()`), not the loaded page.
- Performance: the feed loads the records its messages reference in one query per type (it used to run a query and a view check per message on every render and poll). New `ReferenceRegistry::presentMany()` and `ReferenceType::findMany()`; the `chat-window` view now gets `$messageReferences` keyed by message id — a published copy of the view keeps working, but update it to use that variable to get the speed-up.
- Fix: a member added back to a group got every message written while they were away as unread. Coming back now works like joining: the read pointer moves to the latest message. The history itself stays visible, as for any new member (README, Conversations).
- Security: the bell and the "Reply" toast showed the message text, the sender name and the group title as HTML (Filament's sanitizer keeps links, images and inline styles), so a message could place an invisible full-screen link or a tracking image in the recipient's panel. They are now escaped and shown as plain text, as in the feed. `NewMessageNotification::title()` returns an escaped string; the new `NewMessageNotification::body()` gives the escaped preview.

## v1.2.1

- Fix: the install migration read `filament-chat.user_model`, a key the config never defined, so a custom `users.model` was ignored and the chat tables' user foreign keys pointed at `auth.providers.users.model`'s table. It now reads `filament-chat.users.model`. Apps that already ran the migration are unaffected unless their chat users live in a different table than the auth model — then check the foreign keys.

## v1.2.0

- Replies: quote a message, jump to the original (loads earlier messages if needed). New migration `add_reply_to_filament_chat_messages` — see "Upgrading from 1.1". Switch: `features.replies` / `->replies()`.
- Without the new migration 1.2 keeps working; replies stay off until you run it (the package checks for the `reply_to_id` column).
- If your app rebinds `MessageRepository` and overrides `create()`, add the new trailing `?int $replyToId = null` parameter.
- Avatars in group feeds (last message of a series), the @ list and the member line; `->avatarUsing()`; switch `features.avatars` / `->avatars()`.
- «New messages» line where the unread part starts; the feed opens there.
- Fix: the @ list showed only the first six members.
- Fix: the conversation list previewed messages written after a member left a group; now only up to leaving.
- Translations for the new strings in all ten languages.

## v1.1.1

- Author email updated in `composer.json`.

## v1.1.0

- Translations: German, Spanish, French, Italian, Dutch, Polish, Brazilian Portuguese and Turkish
  (in addition to English and Ukrainian); a test keeps every language in step with the English keys.
- Repository: GitHub Actions pinned to commit SHAs, Dependabot (with a 7-day cooldown), `SECURITY.md`.
- README: Plumb score badge.

## v1.0.1

- Author name corrected: Mykhailo Hladchenko.

## v1.0.0

- First stable release, published on Packagist and in the Filament plugin catalog.
- README: screenshots, badges.
- Repository files (`art/`, tests, workbench, tooling) are no longer shipped with `composer require`.

## v0.1.1

- A reference type registered without a resource (`ReferenceType::make()`) resolves dropped links
  of every resource of its model.
- The private channel is authorised only for people one can write to (`->users()`): an archived
  or deactivated account stops receiving events.

## v0.1.0

- Direct messages and groups (title, members, leave; the creator manages).
- @mentions with autocomplete; a mention always notifies.
- Editing own messages (configurable window), "edited" mark.
- Reactions (six emoji, one per person), read receipts ✓ / ✓✓.
- Chat page, top-bar button with a slide-over that can be pinned as a split screen.
- Unread counters: navigation badge, top-bar badge, browser tab title and favicon.
- Real-time delivery over Laravel Echo (Reverb / Pusher), polling fallback.
- Database notification on the first unread message of a conversation.
- Record references: register resources, attach by picker, drag-and-drop of a record link
  or "Attach current"; `DiscussInChatAction` for record pages.
- `references.authorize` (`policy` / `resource` / `false`) and `ReferenceType::visibleUsing()`.
- One config for everything (`users`, `features`, `messages`, `references`, `realtime`, `polling`,
  `notifications`, `ui`, `models`, `tables`); every key has a plugin setter.
- Feature switches: groups, reactions, mentions, read receipts, editing.
- Real-time switch `FILAMENT_CHAT_REALTIME`; the plugin creates Echo itself from the broadcasting
  connection (`realtime.echo = plugin|filament|host`), browser address `FILAMENT_CHAT_WS_*`,
  `/broadcasting/auth` registered when missing, a separate broadcasting connection.
- `references.all_resources` / `except` and `ReferenceType::allResources()`; a dropped link of a
  resource that is not referenceable names it.
- `filament-chat:install` (config, migration, `--migrate`, `--skill`); an agent skill and Laravel
  Boost guidelines.
- The stylesheet is linked after the panel theme.
- English and Ukrainian translations.
