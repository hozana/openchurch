<?php

namespace App\Tests\FieldHolder\Place\DummyFactory;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldEngine;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Override;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * @extends PersistentObjectFactory<Place>
 */
final class DummyPlaceFactory extends PersistentObjectFactory
{
    /**
     * @see https://symfony.com/bundles/ZenstruckFoundryBundle/current/index.html#factories-as-services
     *
     * @todo inject services if required
     */
    public function __construct()
    {
    }

    public static function class(): string
    {
        return Place::class;
    }

    /**
     * @see https://symfony.com/bundles/ZenstruckFoundryBundle/current/index.html#model-factories
     *
     * @return array<string, mixed>
     */
    protected function defaults(): array
    {
        return [
            'createdAt' => DateTimeImmutable::createFromMutable(self::faker()->dateTime()),
        ];
    }

    /**
     * A place written all at once, as an API write does: it is indexed with all its fields.
     *
     * @param array{float, float}  $position latitude, longitude
     * @param list<Community>      $parents
     * @param array<string, mixed> $values   indexed by field name
     */
    public static function located(array $position, array $parents = [], array $values = [], string $reliability = FieldReliability::LOW): Place
    {
        return self::withValues([
            FieldPlace::LATITUDE->value => $position[0],
            FieldPlace::LONGITUDE->value => $position[1],
            FieldPlace::PARENT_COMMUNITIES->value => $parents,
            ...$values,
        ], $reliability);
    }

    /**
     * @param array<string, mixed> $values indexed by field name: a list of communities for the parent communities
     */
    public static function withValues(array $values, string $reliability = FieldReliability::LOW): Place
    {
        return self::createOne(['fields' => self::fields($values, ['reliability' => $reliability])]);
    }

    /**
     * The values of another agent, written all at once.
     *
     * @param array<string, mixed> $values see withValues()
     */
    public static function addValues(Place $place, array $values, string $reliability): void
    {
        flush_after(static function () use ($place, $values, $reliability): void {
            foreach (self::fields($values, ['reliability' => $reliability]) as $field) {
                $place->addField($field);
            }
        });
    }

    /**
     * @param array<string, mixed> $values     see withValues()
     * @param array<string, mixed> $attributes of each field
     *
     * @return list<Field>
     */
    private static function fields(array $values, array $attributes): array
    {
        $fields = [];
        foreach ($values as $fieldName => $value) {
            $name = FieldPlace::from($fieldName);
            $fields[] = DummyFieldFactory::createOne([
                'name' => $fieldName,
                Field::getPropertyName($name) => FieldPlace::PARENT_COMMUNITIES === $name && is_array($value) ? new ArrayCollection($value) : $value,
                ...$attributes,
            ]);
        }

        return $fields;
    }

    /**
     * A place with the name and the values the agent gives, as a scraper.
     *
     * @param array<string, mixed> $values indexed by field name
     */
    public static function scraped(Agent $agent, string $name, array $values = []): Place
    {
        return self::createOne(['fields' => self::fields([FieldPlace::NAME->value => $name, ...$values], [
            'agent' => $agent,
            'engine' => FieldEngine::SCRAPER,
            'reliability' => FieldReliability::HIGH,
        ])]);
    }

    /**
     * @see https://symfony.com/bundles/ZenstruckFoundryBundle/current/index.html#initialization
     */
    #[Override]
    protected function initialize(): static
    {
        return $this;
        // ->afterInstantiate(function(Place $place): void {})
    }
}
