<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Admin\Domain\Model\AdminUser;
use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use LogicException;

/**
 * Writes the values admins give to a parish's fields, on behalf of the agent they share.
 */
final readonly class CommunityFieldsEditor
{
    public function __construct(
        private AdminFieldsWriter $writer,
        private CommunityLabeler $communityLabeler,
        private CommunityRepositoryInterface $communityRepo,
        private ParishReplacements $replacements,
    ) {
    }

    /**
     * Creates a parish, whose fields are written like those of an edit. Its type is not an input, since
     * admins can't change it: it is always a parish. The parishes it replaces are deleted along with it.
     *
     * @param list<AdminFieldInput> $inputs
     *
     * @throws FieldsRejectedException
     */
    public function create(AdminUser $adminUser, array $inputs): Community
    {
        $agent = $adminUser->agent;
        $parish = new Community();
        $replacement = $this->replacements->plan($parish, $agent, $inputs);
        $this->ensureApplicable($parish, $agent, $inputs, [...self::missingNameErrors($inputs), ...$this->replacements->errors($replacement, $agent)]);
        $this->communityRepo->add($parish);

        [$payloads] = $this->writer->prepareChanges($parish, $agent, $inputs);
        $typePayload = new AdminFieldInput(FieldCommunity::TYPE, CommunityType::PARISH->value)->toPayload(AdminFieldsWriter::SOURCE);
        $this->write($parish, $agent, [$typePayload, ...$payloads], [], $replacement);

        return $parish;
    }

    /**
     * The parishes newly designated in « replaces » are deleted, and the ones removed from it are brought back.
     *
     * @param list<AdminFieldInput> $inputs
     *
     * @return int the number of changed fields
     *
     * @throws FieldsRejectedException
     */
    public function apply(Community $parish, AdminUser $adminUser, array $inputs): int
    {
        $agent = $adminUser->agent;
        $replacement = $this->replacements->plan($parish, $agent, $inputs);
        $this->ensureApplicable($parish, $agent, $inputs, $this->replacements->errors($replacement, $agent));

        $initialViolations = $this->writer->violationMessages($parish);
        [$payloads, $changes] = $this->writer->prepareChanges($parish, $agent, $inputs);
        if (0 === $changes) {
            return 0;
        }

        $this->write($parish, $agent, $payloads, $initialViolations, $replacement);

        return $changes;
    }

    /**
     * @param list<Field>  $payloads
     * @param list<string> $initialViolations
     *
     * @throws FieldsRejectedException
     */
    private function write(Community $parish, Agent $agent, array $payloads, array $initialViolations, ParishReplacementPlan $replacement): void
    {
        $this->writer->write($parish, $agent, $payloads, $initialViolations, fn () => $this->replacements->apply($parish, $agent, $replacement));
    }

    /**
     * Checks what can be checked before changing anything: nothing has to be undone on failure.
     *
     * @param list<AdminFieldInput> $inputs
     * @param list<string>          $errors the errors already found, reported along with the ones of the inputs
     *
     * @throws FieldsRejectedException
     */
    private function ensureApplicable(Community $parish, Agent $agent, array $inputs, array $errors = []): void
    {
        foreach ($inputs as $input) {
            $name = $input->name;
            if (!$name instanceof FieldCommunity || !AdminCommunityFields::isEditable($name)) {
                throw new LogicException(sprintf('Field %s cannot be edited from the admin.', $name->value));
            }

            $label = AdminCommunityFields::label($name);
            if (null === $input->value && null !== $input->explanation && !$parish->getFieldByNameAndAgent($input->name, $agent) instanceof Field) {
                $errors[] = sprintf("« %s » : une explication ne peut accompagner qu'une valeur.", $label);
            }

            $errors = [...$errors, ...$this->relationErrors($parish, $name, $input)];
        }

        if ([] !== $errors) {
            throw new FieldsRejectedException($errors);
        }
    }

    /**
     * A parish without a name can't be told apart in the list, nor found by the search.
     *
     * @param list<AdminFieldInput> $inputs
     *
     * @return list<string>
     */
    private static function missingNameErrors(array $inputs): array
    {
        foreach ($inputs as $input) {
            if (FieldCommunity::NAME === $input->name && is_string($input->value) && '' !== trim($input->value)) {
                return [];
            }
        }

        return [sprintf('« %s » : obligatoire pour créer une paroisse.', AdminCommunityFields::label(FieldCommunity::NAME))];
    }

    /**
     * The parent of a parish must be an existing diocese, and a parish only replaces other existing parishes.
     *
     * @return list<string>
     */
    private function relationErrors(Community $parish, FieldCommunity $name, AdminFieldInput $input): array
    {
        $expectedType = self::expectedRelatedType($name);
        if (!$expectedType instanceof CommunityType || null === $input->value) {
            return [];
        }

        $label = AdminCommunityFields::label($name);
        $ids = $input->relatedIds();
        if (in_array($parish->id?->toRfc4122(), $ids, true)) {
            return [sprintf('« %s » : une paroisse ne peut pas se désigner elle-même.', $label)];
        }

        $related = $this->communityLabeler->load($ids);
        if (count($related) !== count($ids)) {
            return [sprintf('« %s » : communauté introuvable.', $label)];
        }

        $errors = [];
        foreach ($related as $community) {
            if ($expectedType->value !== $community->getMostTrustableFieldByName(FieldCommunity::TYPE)?->getValue()) {
                $errors[] = sprintf("« %s » : « %s » n'est pas %s.", $label, CommunityLabeler::label($community), self::typeName($expectedType));
            }
        }

        return $errors;
    }

    /**
     * The type of the communities a relation field points to, or null if the field is not a relation.
     */
    private static function expectedRelatedType(FieldCommunity $name): ?CommunityType
    {
        return match ($name) {
            FieldCommunity::PARENT_COMMUNITY_ID => CommunityType::DIOCESE,
            FieldCommunity::REPLACES => CommunityType::PARISH,
            default => null,
        };
    }

    private static function typeName(CommunityType $type): string
    {
        return CommunityType::DIOCESE === $type ? 'un diocèse' : 'une paroisse';
    }
}
