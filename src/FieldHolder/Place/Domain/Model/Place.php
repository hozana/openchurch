<?php

namespace App\FieldHolder\Place\Domain\Model;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\FieldHolder;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\Shared\Infrastructure\Doctrine\Trait\DoctrineTimestampableTrait;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Override;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity]
#[ORM\Table]
class Place extends FieldHolder
{
    use DoctrineTimestampableTrait;

    /** Validation group of the rules that only hold once all the fields of a write are applied */
    public const string WRITE_GROUP = 'place_write';

    /** Code of the violation of a second parish church, which tells it from the others */
    public const string SECOND_PARISH_CHURCH_ERROR = '0d1b0a6e-6f1c-4d0e-9a59-3c2f6c1e8b47';

    /** The bounds of the coordinates, in degrees */
    public const float MAX_LATITUDE = 90.0;

    public const float MAX_LONGITUDE = 180.0;

    /** The fields which can make a place a second parish church of a parish */
    public const array PARISH_CHURCH_FIELDS = [
        FieldPlace::IS_PARISH_CHURCH,
        FieldPlace::PARENT_COMMUNITIES,
        FieldPlace::STATE,
    ];

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    #[Groups(['places'])]
    public ?Uuid $id = null;

    /**
     * @var Collection<int, Field>
     */
    #[ORM\OneToMany(targetEntity: Field::class, mappedBy: 'place')]
    #[Groups(['places'])]
    #[Override]
    public Collection $fields;

    /**
     * @var Collection<int, Field>
     */
    #[ORM\OneToMany(targetEntity: Field::class, mappedBy: 'placeVal')]
    public Collection $fieldsAsPlaceVal;

    /**
     * @var Collection<int, Field>
     */
    #[ORM\ManyToMany(targetEntity: Field::class, mappedBy: 'placesVal')]
    public Collection $fieldsAsPlacesVal;

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
        $this->fieldsAsPlaceVal = new ArrayCollection();
        $this->fieldsAsPlacesVal = new ArrayCollection();
        $this->fields = new ArrayCollection();
    }

    #[Assert\Callback()]
    public function validate(ExecutionContextInterface $context, mixed $payload): void
    {
        // Ensure cross-field constraints
        // Groups:
        // - deletion reason must be set if state is deleted
        foreach ($this->getFieldsByName(FieldPlace::STATE) as $stateField) {
            if ('deleted' === $stateField->getValue() && !$this->getFieldByNameAndAgent(FieldPlace::DELETION_REASON, $stateField->agent)) {
                $context->buildViolation('Deletion reason is mandatory when reporting a state=deleted state.')
                    ->atPath('fields')
                    ->addViolation()
                ;
            }
        }

        // Country code validation
        foreach ($this->getFieldsByName(FieldPlace::COUNTRY_CODE) as $countryCodeField) {
            if (!is_string($countryCode = $countryCodeField->getValue())) {
                continue;
            }

            if (!Countries::exists($countryCode)) {
                $context->buildViolation("Country code '{$countryCode}' is not valid.")
                    ->atPath('fields')
                    ->addViolation()
                ;
            }
        }
    }

    /**
     * A parish has a single parish church: designating another one requires to withdraw the current one first.
     *
     * The rule holds on the retained values, once all the fields of a write are applied: whatever their order, and
     * whether the write designates the place, moves it to another parish or brings it back from deletion. A value
     * that isn't retained (from a less reliable agent, for instance) doesn't make a parish church: it is accepted.
     * It is only checked when such a write happens (see FieldService), so that an existing conflict doesn't block
     * unrelated writes. A community becoming a parish isn't checked: its places are left as they are.
     */
    #[Assert\Callback(groups: [self::WRITE_GROUP])]
    public function validateSingleParishChurch(ExecutionContextInterface $context, mixed $payload): void
    {
        foreach ($this->parishChurchConflicts() as [$community, $parishChurch]) {
            $context->buildViolation(sprintf(
                'Place %s is already the parish church of parish %s: a parish has a single parish church.',
                $parishChurch->id?->toString(),
                $community->id?->toString(),
            ))
                ->atPath('fields')
                ->setCode(self::SECOND_PARISH_CHURCH_ERROR)
                ->addViolation()
            ;
        }
    }

    /**
     * The other parish churches of the parishes this place is the parish church of, along with their parish.
     *
     * @return list<array{Community, Place}>
     */
    public function parishChurchConflicts(): array
    {
        if (!$this->isParishChurch() || $this->isDeleted()) {
            return [];
        }

        $conflicts = [];
        foreach ($this->parentCommunities() as $community) {
            if (!$community->isParish()) {
                continue;
            }

            foreach (self::otherParishChurches($community, $this) as $parishChurch) {
                $conflicts[] = [$community, $parishChurch];
            }
        }

        return $conflicts;
    }

    /**
     * The active places, other than $except, that the retained values make parish churches of the community.
     *
     * @return list<Place>
     */
    private static function otherParishChurches(Community $community, self $except): array
    {
        $seen = [];
        $parishChurches = [];
        // The fields linking places, or communities, to this one: the field of $except may not be among them yet
        foreach ($community->fieldsAsCommunitiesVal as $field) {
            $place = $field->place;
            if (FieldPlace::PARENT_COMMUNITIES->value !== $field->name || !$place instanceof self || $place === $except || isset($seen[spl_object_id($place)])) {
                continue;
            }

            $seen[spl_object_id($place)] = true;
            // The field may come from an agent whose value isn't retained
            if ($place->isParishChurch() && !$place->isDeleted() && in_array($community, $place->parentCommunities(), true)) {
                $parishChurches[] = $place;
            }
        }

        return $parishChurches;
    }

    /**
     * The communities the place belongs to, according to the retained value.
     *
     * @return list<Community>
     */
    public function parentCommunities(): array
    {
        $value = $this->getMostTrustableFieldByName(FieldPlace::PARENT_COMMUNITIES)?->getValue();

        return is_array($value) ? array_values(array_filter($value, static fn (Community|Place $item): bool => $item instanceof Community)) : [];
    }

    /**
     * The retained position.
     *
     * @return array{lat: float, lon: float}|null null unless the retained coordinates are valid ones
     */
    public function location(): ?array
    {
        $latitude = $this->getMostTrustableFieldByName(FieldPlace::LATITUDE)?->getValue();
        $longitude = $this->getMostTrustableFieldByName(FieldPlace::LONGITUDE)?->getValue();
        if (!is_float($latitude) || !is_float($longitude) || abs($latitude) > self::MAX_LATITUDE || abs($longitude) > self::MAX_LONGITUDE) {
            return null;
        }

        return ['lat' => $latitude, 'lon' => $longitude];
    }

    public function isParishChurch(): bool
    {
        return true === $this->getMostTrustableFieldByName(FieldPlace::IS_PARISH_CHURCH)?->getValue();
    }

    public function isDeleted(): bool
    {
        return PlaceState::DELETED->value === $this->getMostTrustableFieldByName(FieldPlace::STATE)?->getValue();
    }

    /**
     * Whether $agent gives the deleted state, retained or not.
     */
    public function isDeletedBy(Agent $agent): bool
    {
        return PlaceState::DELETED->value === $this->getFieldByNameAndAgent(FieldPlace::STATE, $agent)?->getValue();
    }

    public function addField(Field $field): static
    {
        if (!$this->fields->contains($field)) {
            $this->fields->add($field);
            $field->place = $this;
        }

        return $this;
    }

    public function removeField(Field $field): static
    {
        // set the owning side to null (unless already changed)
        if ($this->fields->removeElement($field) && $field->place === $this) {
            $field->place = null;
        }

        return $this;
    }
}
