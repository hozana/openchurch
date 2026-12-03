<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Admin\Domain\Model\AdminUser;
use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use LogicException;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Writes the values admins give to a place's fields, on behalf of the agent they share.
 */
final readonly class PlaceFieldsEditor
{
    public function __construct(
        private AdminFieldsWriter $writer,
        private CommunityLabeler $communityLabeler,
        private PlaceRepositoryInterface $placeRepo,
    ) {
    }

    /**
     * Creates a place, whose fields are written like those of an edit.
     *
     * @param list<AdminFieldInput> $inputs
     *
     * @throws FieldsRejectedException
     */
    public function create(AdminUser $adminUser, array $inputs): Place
    {
        $agent = $adminUser->agent;
        $place = new Place();
        $inputs = self::withoutUnchangedParishChurch($place, $agent, $inputs);
        $this->ensureApplicable($place, $agent, $inputs, self::missingNameErrors($inputs));
        $this->placeRepo->add($place);

        [$payloads] = $this->writer->prepareChanges($place, $agent, $inputs);
        $this->write($place, $agent, $payloads, [], new PlaceConsistency([], false));

        return $place;
    }

    /**
     * @param list<AdminFieldInput> $inputs
     *
     * @return int the number of changed fields
     *
     * @throws FieldsRejectedException
     */
    public function apply(Place $place, AdminUser $adminUser, array $inputs): int
    {
        $agent = $adminUser->agent;
        $inputs = self::withoutUnchangedParishChurch($place, $agent, $inputs);
        $this->ensureApplicable($place, $agent, $inputs);

        return $this->applyInputs($place, $agent, $inputs);
    }

    /**
     * Deletes the place on behalf of the admin agent: it leaves the API and the search of nearby parishes. Its other
     * values are kept, and the synchro, which finds it by its Wikidata id, updates it without bringing it back: a
     * human value of the highest reliability wins over the ones of the scrapers.
     *
     * @throws FieldsRejectedException
     */
    public function delete(Place $place, AdminUser $adminUser, PlaceDeletionReason $reason, ?string $explanation): void
    {
        if ($place->isDeleted()) {
            throw new FieldsRejectedException(['Ce lieu est déjà supprimé.']);
        }

        $changes = $this->applyInputs($place, $adminUser->agent, [
            new AdminFieldInput(FieldPlace::STATE, PlaceState::DELETED->value),
            new AdminFieldInput(FieldPlace::DELETION_REASON, $reason->value, $explanation),
        ]);
        if (0 === $changes) {
            // The admin agent already deletes it, but a more recent human value of another agent is retained
            throw new FieldsRejectedException(['La suppression admin existe déjà, mais un autre agent donne ce lieu comme actif, plus récemment.']);
        }
    }

    /**
     * Withdraws the deletion of the admin agent. The place stays deleted if another agent deletes it as well.
     *
     * @throws FieldsRejectedException
     */
    public function restore(Place $place, AdminUser $adminUser): void
    {
        if (!$place->isDeletedBy($adminUser->agent)) {
            throw new FieldsRejectedException(["Ce lieu n'a pas été supprimé depuis l'admin."]);
        }

        try {
            $this->applyInputs($place, $adminUser->agent, [
                new AdminFieldInput(FieldPlace::STATE, null),
                new AdminFieldInput(FieldPlace::DELETION_REASON, null),
            ]);
        } catch (FieldsRejectedException $e) {
            // The place would be a second parish church: the box can also be unchecked on it, while it is deleted
            throw new FieldsRejectedException([...$e->errors, sprintf('Ou décochez « %s » sur ce lieu avant de le restaurer.', AdminPlaceFields::label(FieldPlace::IS_PARISH_CHURCH))]);
        }
    }

    /**
     * @param list<AdminFieldInput> $inputs
     *
     * @return int the number of changed fields
     *
     * @throws FieldsRejectedException
     */
    private function applyInputs(Place $place, Agent $agent, array $inputs): int
    {
        $initialViolations = $this->writer->violationMessages($place);
        // Before prepareChanges(), which already removes the admin values set to null
        $initialConsistency = self::consistency($place);
        [$payloads, $changes] = $this->writer->prepareChanges($place, $agent, $inputs);
        if (0 === $changes) {
            return 0;
        }

        $this->write($place, $agent, $payloads, $initialViolations, $initialConsistency);

        return $changes;
    }

    /**
     * The parish church checkbox shows the retained value, which may be another agent's: submitting it unchanged
     * gives no value to the admin agent, unless it has one already or an explanation comes along.
     *
     * @param list<AdminFieldInput> $inputs
     *
     * @return list<AdminFieldInput>
     */
    private static function withoutUnchangedParishChurch(Place $place, Agent $agent, array $inputs): array
    {
        return array_map(
            static fn (AdminFieldInput $input): AdminFieldInput => FieldPlace::IS_PARISH_CHURCH === $input->name
                && $place->isParishChurch() === $input->value
                && null === $input->explanation
                && !$place->getFieldByNameAndAgent(FieldPlace::IS_PARISH_CHURCH, $agent) instanceof Field
                    ? new AdminFieldInput($input->name, null)
                    : $input,
            $inputs,
        );
    }

    /**
     * Only a change can be rejected: an existing inconsistency doesn't block unrelated writes.
     *
     * FieldService checks the single parish church on the values it writes, but the admin values set to null are
     * removed without it: removing one can make another agent's value retained, and the place a second parish church.
     *
     * @param list<Field>  $payloads
     * @param list<string> $initialViolations
     *
     * @throws FieldsRejectedException
     */
    private function write(Place $place, Agent $agent, array $payloads, array $initialViolations, PlaceConsistency $initial): void
    {
        $this->writer->write(
            $place,
            $agent,
            $payloads,
            $initialViolations,
            then: static function () use ($place, $initial): void {
                $current = self::consistency($place);
                $newConflicts = $current->newParishChurchConflicts($initial);
                if ([] !== $newConflicts) {
                    throw new FieldsRejectedException(self::parishChurchConflictErrors($newConflicts));
                }
                if ($current->isParishChurchWithoutParish && !$initial->isParishChurchWithoutParish) {
                    throw new FieldsRejectedException([sprintf("« %s » : le lieu n'est rattaché à aucune paroisse.", AdminPlaceFields::label(FieldPlace::IS_PARISH_CHURCH))]);
                }
            },
            explain: static fn (ConstraintViolationListInterface $violations): array => self::explain($place, $violations),
        );
    }

    /**
     * The messages of the violations, the one of a second parish church in terms admins can act on.
     *
     * @return list<string>
     */
    private static function explain(Place $place, ConstraintViolationListInterface $violations): array
    {
        $errors = [];
        $hasConflicts = false;
        foreach ($violations as $violation) {
            if (Place::SECOND_PARISH_CHURCH_ERROR === $violation->getCode()) {
                $hasConflicts = true;
            } else {
                $errors[] = (string) $violation->getMessage();
            }
        }

        return $hasConflicts ? [...$errors, ...self::parishChurchConflictErrors($place->parishChurchConflicts())] : $errors;
    }

    /**
     * Checks what can be checked before changing anything: nothing has to be undone on failure.
     *
     * @param list<AdminFieldInput> $inputs
     * @param list<string>          $errors the errors already found, reported along with the ones of the inputs
     *
     * @throws FieldsRejectedException
     */
    private function ensureApplicable(Place $place, Agent $agent, array $inputs, array $errors = []): void
    {
        foreach ($inputs as $input) {
            $name = $input->name;
            if (!$name instanceof FieldPlace || !AdminPlaceFields::isEditable($name)) {
                throw new LogicException(sprintf('Field %s cannot be edited from the admin.', $name->value));
            }

            if (null === $input->value && null !== $input->explanation && !$place->getFieldByNameAndAgent($name, $agent) instanceof Field) {
                $errors[] = sprintf("« %s » : une explication ne peut accompagner qu'une valeur.", AdminPlaceFields::label($name));
            }

            if (FieldPlace::PARENT_COMMUNITIES === $name) {
                $errors = [...$errors, ...$this->parishErrors($place, $agent, $input)];
            }
        }

        $errors = [...$errors, ...self::positionErrors($place, $agent, $inputs)];
        if ([] !== $errors) {
            throw new FieldsRejectedException($errors);
        }
    }

    /**
     * A place without a name can't be told apart in the lists.
     *
     * @param list<AdminFieldInput> $inputs
     *
     * @return list<string>
     */
    private static function missingNameErrors(array $inputs): array
    {
        foreach ($inputs as $input) {
            if (FieldPlace::NAME === $input->name && is_string($input->value) && '' !== trim($input->value)) {
                return [];
            }
        }

        return [sprintf('« %s » : obligatoire pour créer un lieu.', AdminPlaceFields::label(FieldPlace::NAME))];
    }

    /**
     * A place belongs to existing parishes. A deleted one can't be added, but one the admin agent already gave
     * doesn't prevent saving the place.
     *
     * @return list<string>
     */
    private function parishErrors(Place $place, Agent $agent, AdminFieldInput $input): array
    {
        $label = AdminPlaceFields::label(FieldPlace::PARENT_COMMUNITIES);
        $ids = $input->relatedIds();
        $parishes = $this->communityLabeler->load($ids);
        if (count($parishes) !== count($ids)) {
            return [sprintf('« %s » : paroisse introuvable.', $label)];
        }

        $currentIds = AdminFieldState::of($place->getFieldByNameAndAgent(FieldPlace::PARENT_COMMUNITIES, $agent))->value;
        $errors = [];
        foreach ($parishes as $parish) {
            if (!$parish->isParish()) {
                $errors[] = sprintf("« %s » : « %s » n'est pas une paroisse.", $label, CommunityLabeler::label($parish));
            } elseif ($parish->isDeleted() && (!is_array($currentIds) || !in_array($parish->id?->toRfc4122(), $currentIds, true))) {
                $errors[] = sprintf('« %s » : « %s » est supprimée.', $label, CommunityLabeler::label($parish));
            }
        }

        return $errors;
    }

    /**
     * The admin agent gives both coordinates, or none: mixed with another agent's, a single one would locate the
     * place wrongly.
     *
     * @param list<AdminFieldInput> $inputs
     *
     * @return list<string>
     */
    private static function positionErrors(Place $place, Agent $agent, array $inputs): array
    {
        $coordinates = [];
        foreach (AdminPlaceFields::POSITION as $name) {
            $coordinates[$name->value] = AdminFieldState::of($place->getFieldByNameAndAgent($name, $agent))->value;
        }
        foreach ($inputs as $input) {
            if (in_array($input->name, AdminPlaceFields::POSITION, true)) {
                $coordinates[$input->name->value] = $input->value;
            }
        }

        $errors = [];
        foreach ($coordinates as $name => $value) {
            $bound = FieldPlace::LATITUDE->value === $name ? Place::MAX_LATITUDE : Place::MAX_LONGITUDE;
            if (null !== $value && (!is_float($value) || abs($value) > $bound)) {
                $errors[] = sprintf('« %s » : un nombre de degrés entre -%d et %d est attendu.', AdminPlaceFields::label(FieldPlace::from($name)), $bound, $bound);
            }
        }

        if (1 === count(array_filter($coordinates, static fn (mixed $value): bool => null !== $value))) {
            $errors[] = sprintf(
                '« %s » et « %s » : les deux coordonnées vont ensemble.',
                AdminPlaceFields::label(FieldPlace::LATITUDE),
                AdminPlaceFields::label(FieldPlace::LONGITUDE),
            );
        }

        return $errors;
    }

    /**
     * Why the place can't be the parish church of its parishes, in terms admins can act on.
     *
     * @param list<array{Community, Place}> $conflicts the parishes and their other parish church
     *
     * @return list<string>
     */
    private static function parishChurchConflictErrors(array $conflicts): array
    {
        return array_map(
            static fn (array $conflict): string => sprintf(
                "« %s » : « %s » est déjà l'église paroissiale de « %s ». Décochez-la d'abord.",
                AdminPlaceFields::label(FieldPlace::IS_PARISH_CHURCH),
                PlaceLabeler::label($conflict[1]),
                CommunityLabeler::label($conflict[0]),
            ),
            $conflicts,
        );
    }

    private static function consistency(Place $place): PlaceConsistency
    {
        return new PlaceConsistency(
            parishChurchConflicts: $place->parishChurchConflicts(),
            isParishChurchWithoutParish: $place->isParishChurch() && !$place->isDeleted()
                && [] === array_filter($place->parentCommunities(), static fn (Community $community): bool => $community->isParish()),
        );
    }
}
