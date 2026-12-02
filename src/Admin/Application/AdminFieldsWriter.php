<?php

declare(strict_types=1);

namespace App\Admin\Application;

use ApiPlatform\Metadata\Exception\ProblemExceptionInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Agent\Domain\Model\Agent;
use App\Field\Application\FieldService;
use App\Field\Domain\Model\Field;
use App\Field\Domain\Repository\FieldRepositoryInterface;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Domain\Model\Place;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Writes the values admins give to the fields of a parish or of a place, on behalf of the agent they share: all of
 * them, or nothing if anything is rejected.
 */
final readonly class AdminFieldsWriter
{
    /** Source of the values admins give by hand */
    public const string SOURCE = 'admin';

    public function __construct(
        private FieldService $fieldService,
        private FieldRepositoryInterface $fieldRepo,
        private ValidatorInterface $validator,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Removes the admin values set to null, and turns the other changed values into payloads for FieldService.
     *
     * @param list<AdminFieldInput> $inputs
     *
     * @return array{list<Field>, int} the payloads, and the number of changed fields
     */
    public function prepareChanges(Community|Place $holder, Agent $agent, array $inputs): array
    {
        $payloads = [];
        $changes = 0;

        foreach ($inputs as $input) {
            $adminField = $holder->getFieldByNameAndAgent($input->name, $agent);

            if (null === $input->value) {
                if ($adminField instanceof Field) {
                    $this->removeField($holder, $adminField);
                    ++$changes;
                }

                continue;
            }

            if ($adminField instanceof Field && AdminFieldState::of($adminField)->equals($input->state())) {
                continue;
            }

            $payloads[] = $input->toPayload(self::SOURCE);
            ++$changes;
        }

        return [$payloads, $changes];
    }

    /**
     * Applies the payloads, checks the parish or the place, and writes everything, or nothing if anything is rejected.
     *
     * @param list<Field>                                                    $payloads
     * @param list<string>                                                   $initialViolations the violations before the changes: only new ones reject them
     * @param (Closure(): void)|null                                         $then              further changes or checks, once the payloads are applied
     * @param (Closure(ConstraintViolationListInterface): list<string>)|null $explain           turns the violations which made FieldService
     *                                                                                          reject the payloads into errors admins can act on; called
     *                                                                                          before the changes are discarded
     *
     * @throws FieldsRejectedException
     */
    public function write(Community|Place $holder, Agent $agent, array $payloads, array $initialViolations, ?Closure $then = null, ?Closure $explain = null): void
    {
        try {
            $this->fieldService->upsertFields($holder, $payloads, $agent);
            if ($then instanceof Closure) {
                $then();
            }
            $this->ensureNoNewViolation($holder, $initialViolations);
        } catch (FieldsRejectedException $e) {
            $this->discardChanges();

            throw $e;
        } catch (ValidationException $e) {
            $violations = $e->getConstraintViolationList();
            $errors = $explain instanceof Closure ? $explain($violations) : self::messages($violations);
            $this->discardChanges();

            throw new FieldsRejectedException($errors);
        } catch (ProblemExceptionInterface $e) {
            $this->discardChanges();

            throw new FieldsRejectedException([$e->getDetail() ?? $e->getTitle() ?? $e->getType()]);
        } catch (HttpExceptionInterface $e) {
            $this->discardChanges();

            throw new FieldsRejectedException([$e->getMessage()]);
        }

        $this->em->flush();
    }

    /**
     * @return list<string>
     */
    public function violationMessages(Community|Place $holder): array
    {
        return self::messages($this->validator->validate($holder));
    }

    private function removeField(Community|Place $holder, Field $field): void
    {
        // Leave the holder of $field set: the search index listeners need it to reindex the parish or the place
        $holder->fields->removeElement($field);
        $this->fieldRepo->remove($field);
    }

    /**
     * @param list<string> $initialViolations
     *
     * @throws FieldsRejectedException
     */
    private function ensureNoNewViolation(Community|Place $holder, array $initialViolations): void
    {
        $newViolations = [];
        foreach ($this->violationMessages($holder) as $violation) {
            // Compare occurrences: an admin value can break a constraint the same way another agent's does
            $key = array_search($violation, $initialViolations, true);
            if (false === $key) {
                $newViolations[] = $violation;
            } else {
                unset($initialViolations[$key]);
            }
        }

        if ([] !== $newViolations) {
            throw new FieldsRejectedException($newViolations);
        }
    }

    /**
     * Forgets the changes FieldService already made in memory, so that no later flush can write them.
     * Every entity of the request gets detached (the logged-in admin included): callers must reload
     * what they display afterwards.
     */
    private function discardChanges(): void
    {
        $this->em->clear();
    }

    /**
     * @return list<string>
     */
    public static function messages(ConstraintViolationListInterface $violations): array
    {
        return array_values(array_map(
            static fn (ConstraintViolationInterface $violation): string => (string) $violation->getMessage(),
            iterator_to_array($violations),
        ));
    }
}
