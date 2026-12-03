<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\FieldValueNormalizer;
use App\Field\Domain\Model\Field;
use App\FieldHolder\FieldHolder;
use DateTimeInterface;

final readonly class FieldOverview
{
    /**
     * @param list<AgentValue> $values     the retained value first
     * @param AdminFieldState  $adminState the value of the admin agent, which the edit form starts from
     */
    public function __construct(
        public FieldCommunity|FieldPlace $name,
        public string $label,
        public bool $editable,
        public array $values,
        public AdminFieldState $adminState,
    ) {
    }

    /**
     * The values every agent gave to a field of a parish or of a place.
     *
     * @param array<string, string> $relatedLabels the labels of the communities or places the field can point to
     */
    public static function of(FieldHolder $holder, FieldCommunity|FieldPlace $name, string $label, bool $editable, Agent $adminAgent, array $relatedLabels = []): self
    {
        $retained = $holder->getMostTrustableFieldByName($name);
        $values = [];
        foreach ($holder->getFieldsByName($name) as $field) {
            $values[] = new AgentValue(
                agentName: $field->agent->name,
                engine: $field->engine,
                reliability: $field->reliability,
                value: self::display($field, self::isRelation($name) ? $relatedLabels : null),
                source: $field->source,
                explanation: $field->explanation,
                updatedAt: $field->updatedAt ?? $field->createdAt,
                isAdmin: $field->agent->is($adminAgent),
                isRetained: $field === $retained,
            );
        }
        usort($values, static fn (AgentValue $a, AgentValue $b): int => $b->isRetained <=> $a->isRetained);

        return new self($name, $label, $editable, $values, AdminFieldState::of($holder->getFieldByNameAndAgent($name, $adminAgent)));
    }

    /**
     * The ids of the communities and places that the values of the fields point to.
     *
     * @param list<FieldCommunity|FieldPlace> $names relation fields
     *
     * @return list<string>
     */
    public static function relatedIds(FieldHolder $holder, array $names): array
    {
        $ids = [];
        foreach ($names as $name) {
            foreach ($holder->getFieldsByName($name) as $field) {
                $ids = [...$ids, ...(array) FieldValueNormalizer::normalize($field->getValue())];
            }
        }

        return array_values(array_unique(array_filter($ids, is_string(...))));
    }

    public function hasAdminValue(): bool
    {
        return [] !== array_filter($this->values, static fn (AgentValue $value): bool => $value->isAdmin);
    }

    /**
     * Whether the field points to communities or places.
     */
    private static function isRelation(FieldCommunity|FieldPlace $name): bool
    {
        return in_array($name->getType(), ['Community', 'Community[]', 'Place', 'Place[]'], true);
    }

    /**
     * @param array<string, string>|null $relatedLabels the labels of the related ids, null if the field is no relation
     */
    private static function display(Field $field, ?array $relatedLabels): string
    {
        $value = $field->getValue();
        if ($value instanceof DateTimeInterface) {
            return $value->format('d/m/Y H:i');
        }

        $normalized = FieldValueNormalizer::normalize($value);
        if (is_bool($normalized)) {
            return $normalized ? 'oui' : 'non';
        }

        if (null !== $relatedLabels) {
            return implode(', ', array_map(
                static fn (string $id): string => $relatedLabels[$id] ?? $id,
                array_filter((array) $normalized, is_string(...)),
            ));
        }

        return is_array($normalized) ? implode(', ', $normalized) : (string) $normalized;
    }
}
