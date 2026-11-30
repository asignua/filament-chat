<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support\References;

use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The record types messages can point at, registered by the plugin
 * (`->references([...])`) or `filament-chat.references.all_resources`.
 * Empty — the chat simply has no attachments.
 *
 * "All resources" is expanded lazily, on first use: the panel may still be
 * collecting its resources when the plugin registers.
 */
final class ReferenceRegistry
{
    /** @var array<string, ReferenceType> */
    private array $types = [];

    private ?AllResources $all = null;

    private bool $expanded = false;

    /**
     * @param string|null $panelId the panel whose resources "all resources" expands to; null — the chat panel of the moment
     */
    public function __construct(public readonly ?string $panelId = null) {}

    public function register(ReferenceType|AllResources $type): void
    {
        if ($type instanceof AllResources) {
            $this->all = $type;
            $this->expanded = false;

            return;
        }

        $this->types[$type->getKey()] = $type;
    }

    public function isEmpty(): bool
    {
        return $this->all() === [];
    }

    /**
     * @return array<string, ReferenceType>
     */
    public function all(): array
    {
        if (!ChatConfig::referencesEnabled()) {
            return [];
        }

        $this->expand();

        // Records with UUID / ULID keys need the string `reference_id` (1.11); before that migration they are left out.
        $string = array_filter($this->types, fn (ReferenceType $type): bool => !$type->hasIntegerKey());

        return $string === [] || ChatConfig::stringReferencesAvailable()
            ? $this->types
            : array_diff_key($this->types, $string);
    }

    public function get(?string $key): ?ReferenceType
    {
        return $key !== null ? ($this->all()[$key] ?? null) : null;
    }

    /**
     * The type of a record; the most specific class wins (a subclass registered
     * separately beats its parent).
     */
    public function forRecord(Model $record): ?ReferenceType
    {
        $found = null;

        foreach ($this->all() as $type) {
            if ($type->matches($record) && ($found === null || is_subclass_of($type->getModel(), $found->getModel()))) {
                $found = $type;
            }
        }

        return $found;
    }

    /**
     * The type of a stored morph class (a record conversation's `subject_type`): the morph map's model or the class
     * itself; the most specific type wins, as in forRecord().
     */
    public function forMorphClass(string $morphClass): ?ReferenceType
    {
        $class = Relation::getMorphedModel($morphClass) ?? $morphClass;
        $found = null;

        foreach ($this->all() as $type) {
            if (is_a($class, $type->getModel(), true) && ($found === null || is_subclass_of($type->getModel(), $found->getModel()))) {
                $found = $type;
            }
        }

        return $found;
    }

    /**
     * @return array<string, ReferenceType>
     */
    public function forResource(string $resource): array
    {
        // A type registered without a resource (ReferenceType::make) matches every resource
        // of its model — e.g. one "geography" type for country, region and city resources.
        $model = is_subclass_of($resource, Resource::class) ? $resource::getModel() : null;

        return array_filter($this->all(), fn (ReferenceType $type): bool => $type->getResource() === $resource
            || ($type->getResource() === null && $type->getModel() === $model));
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return array_map(fn (ReferenceType $type): string => $type->getLabel(), $this->all());
    }

    /**
     * How a reference looks to the viewer (null — the signed-in person): a
     * deleted record keeps only its type, a record they may not view — the
     * type without title or link.
     *
     * @return array{type: string, label: string, url: string|null, icon: BackedEnum|string, color: string}|null
     */
    public function present(?string $key, int|string|null $id, ?Model $viewer = null): ?array
    {
        $type = $this->get($key);

        if ($type === null || $id === null) {
            return null;
        }

        return $this->presentRecord($type, $type->find($id), $viewer);
    }

    /**
     * Only the label present() would show the viewer (null — the signed-in person): the title, "No access" or
     * "Record deleted"; null for an unknown type. Skips the link, whose resource rule may need to act as the viewer.
     */
    public function label(?string $key, int|string|null $id, ?Model $viewer = null): ?string
    {
        $type = $this->get($key);

        if ($type === null || $id === null) {
            return null;
        }

        return $this->presentRecord($type, $type->find($id), $viewer, withUrl: false)['label'];
    }

    /**
     * present() for a whole feed: one query per type, one view check per
     * distinct record. Keys of the input are kept.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, array{0: string|null, 1: int|string|null}> $references
     *
     * @return array<TKey, array{type: string, label: string, url: string|null, icon: BackedEnum|string, color: string}|null>
     */
    public function presentMany(array $references): array
    {
        $ids = [];

        foreach ($references as [$key, $id]) {
            if ($id !== null && $this->get($key) !== null) {
                $ids[$key][$id] = $id;
            }
        }

        $presented = [];

        foreach ($ids as $key => $typeIds) {
            $type = $this->get($key);

            if ($type === null) {
                continue;
            }

            $records = $type->findMany(array_values($typeIds));

            foreach ($typeIds as $id) {
                $presented[$key][$id] = $this->presentRecord($type, $records->get($id));
            }
        }

        return array_map(
            fn (array $reference): ?array => $reference[1] !== null ? ($presented[$reference[0]][$reference[1]] ?? null) : null,
            $references,
        );
    }

    /**
     * @return array{type: string, label: string, url: string|null, icon: BackedEnum|string, color: string}
     */
    private function presentRecord(ReferenceType $type, ?Model $record, ?Model $viewer = null, bool $withUrl = true): array
    {
        $visible = $record !== null && $type->canView($record, $viewer);
        $url = match (true) {
            !$visible || !$withUrl => null,
            // The resource's edit/view rule asks the signed-in user — for someone else it runs as them.
            $viewer !== null => ChatUsers::actingAs($viewer, fn (): ?string => $type->getUrl($record)),
            default => $type->getUrl($record),
        };

        return [
            'type' => $type->getLabel(),
            'label' => match (true) {
                $record === null => __('filament-chat::chat.reference_deleted'),
                $visible => $type->getTitle($record),
                default => __('filament-chat::chat.reference_hidden'),
            },
            'url' => $url,
            'icon' => $type->getIcon(),
            'color' => $type->getColor(),
        ];
    }

    /**
     * Adds a type per panel resource (config `references.all_resources` or
     * AllResources from the plugin); explicit types and their models win.
     */
    private function expand(): void
    {
        if ($this->expanded) {
            return;
        }

        $this->expanded = true;
        $all = $this->all ?? (ChatConfig::allResources() ? AllResources::make() : null);

        if ($all === null) {
            return;
        }

        $panel = $this->panelId !== null ? Filament::getPanel($this->panelId, isStrict: false) : app(ChatManager::class)->panel();

        if ($panel === null) {
            return;
        }

        $except = [...$all->getExcept(), ...ChatConfig::exceptResources()];
        $models = array_map(fn (ReferenceType $type): string => $type->getModel(), $this->types);

        foreach ($panel->getResources() as $resource) {
            if (!is_subclass_of($resource, Resource::class)) {
                continue;
            }

            $model = $resource::getModel();
            $key = $resource::getSlug($panel);

            if (in_array($resource, $except, true) || in_array($model, $models, true) || isset($this->types[$key])) {
                continue;
            }

            $this->types[$key] = ReferenceType::resource($resource, $key);
        }
    }
}
