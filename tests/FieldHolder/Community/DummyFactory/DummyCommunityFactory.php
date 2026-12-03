<?php

namespace App\Tests\FieldHolder\Community\DummyFactory;

use App\Field\Domain\Enum\FieldCommunity;
use App\FieldHolder\Community\Domain\Enum\CommunityState;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use DateTimeImmutable;
use Override;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Community>
 */
final class DummyCommunityFactory extends PersistentObjectFactory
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
        return Community::class;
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

    public static function parish(?string $name = null, ?string $zipcode = null, ?CommunityState $state = null): Community
    {
        $values = array_filter([
            FieldCommunity::TYPE->value => CommunityType::PARISH->value,
            FieldCommunity::NAME->value => $name,
            FieldCommunity::CONTACT_ZIPCODE->value => $zipcode,
            FieldCommunity::STATE->value => $state?->value,
        ], static fn (?string $value): bool => null !== $value);
        $fields = [];
        foreach ($values as $fieldName => $value) {
            $fields[] = DummyFieldFactory::createOne(['name' => $fieldName, 'stringVal' => $value]);
        }

        return self::createOne(['fields' => $fields]);
    }

    /**
     * @see https://symfony.com/bundles/ZenstruckFoundryBundle/current/index.html#initialization
     */
    #[Override]
    protected function initialize(): static
    {
        return $this;
        // ->afterInstantiate(function(Community $community): void {})
    }
}
