<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Admin\Domain\Model\AdminUser;
use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use LogicException;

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
        $this->ensureApplicable($place, $agent, $inputs, self::missingNameErrors($inputs));
        $this->placeRepo->add($place);

        [$payloads] = $this->writer->prepareChanges($place, $agent, $inputs);
        $this->writer->write($place, $agent, $payloads, []);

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
        $this->ensureApplicable($place, $agent, $inputs);

        $initialViolations = $this->writer->violationMessages($place);
        [$payloads, $changes] = $this->writer->prepareChanges($place, $agent, $inputs);
        if (0 === $changes) {
            return 0;
        }

        $this->writer->write($place, $agent, $payloads, $initialViolations);

        return $changes;
    }

    /**
     * Soft deletion: the synchro, which finds the place by its Wikidata id, doesn't bring it back.
     *
     * @throws FieldsRejectedException
     */
    public function delete(Place $place, AdminUser $adminUser, PlaceDeletionReason $reason, ?string $explanation): void
    {
        if ($place->isDeleted()) {
            throw new FieldsRejectedException(['Ce lieu est déjà supprimé.']);
        }

        $agent = $adminUser->agent;
        $initialViolations = $this->writer->violationMessages($place);
        [$payloads] = $this->writer->prepareChanges($place, $agent, [
            new AdminFieldInput(FieldPlace::STATE, PlaceState::DELETED->value),
            new AdminFieldInput(FieldPlace::DELETION_REASON, $reason->value, $explanation),
        ]);
        $this->writer->write($place, $agent, $payloads, $initialViolations, static function () use ($place): void {
            // The admin agent already deletes it, but another agent's more recent value is retained
            if (!$place->isDeleted()) {
                throw new FieldsRejectedException(['La suppression admin existe déjà, mais un autre agent donne ce lieu comme actif, plus récemment.']);
            }
        });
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
                $errors = [...$errors, ...$this->parishErrors($input)];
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
     * The communities of a place must be existing parishes.
     *
     * @return list<string>
     */
    private function parishErrors(AdminFieldInput $input): array
    {
        $label = AdminPlaceFields::label(FieldPlace::PARENT_COMMUNITIES);
        $ids = $input->relatedIds();
        $parishes = $this->communityLabeler->load($ids);
        if (count($parishes) !== count($ids)) {
            return [sprintf('« %s » : paroisse introuvable.', $label)];
        }

        $errors = [];
        foreach ($parishes as $parish) {
            if (!$parish->isParish()) {
                $errors[] = sprintf("« %s » : « %s » n'est pas une paroisse.", $label, CommunityLabeler::label($parish));
            }
        }

        return $errors;
    }

    /**
     * The admin agent gives both coordinates, or none: mixed with another agent's, a single one would misplace the place.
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
            $errors[] = '« Latitude » et « Longitude » : les deux coordonnées vont ensemble.';
        }

        return $errors;
    }
}
