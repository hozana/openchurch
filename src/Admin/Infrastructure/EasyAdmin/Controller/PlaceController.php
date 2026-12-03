<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\EasyAdmin\Controller;

use App\Admin\Application\AdminFieldInput;
use App\Admin\Application\AdminPlaceFields;
use App\Admin\Application\FieldOverview;
use App\Admin\Application\FieldsRejectedException;
use App\Admin\Application\NearbyPlacesSearch;
use App\Admin\Application\PlaceFieldsEditor;
use App\Admin\Application\PlaceFieldsOverview;
use App\Admin\Application\PlaceLabeler;
use App\Admin\Domain\Exception\CommunesUnavailableException;
use App\Admin\Domain\Model\Commune;
use App\Admin\Domain\Service\CommuneDirectoryInterface;
use App\Admin\Infrastructure\Symfony\Form\PlaceDeletionType;
use App\Admin\Infrastructure\Symfony\Form\PlaceFieldsType;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Community\Application\NearbyParishSearch;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Elastic\Elasticsearch\Exception\ElasticsearchException;
use Elastic\Transport\Exception\TransportException;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted('ROLE_ADMIN')]
#[AdminRoute('/places', name: 'place')]
final class PlaceController extends AbstractController
{
    use AdminFieldsControllerTrait;

    private const string RESET_CSRF_TOKEN_ID = 'admin-reset-place-field';

    private const string RESTORE_CSRF_TOKEN_ID = 'admin-restore-place';

    private const int AUTOCOMPLETE_SIZE = 20;

    public function __construct(
        private readonly CommuneDirectoryInterface $communeDirectory,
        private readonly NearbyPlacesSearch $nearbyPlacesSearch,
        private readonly PlaceRepositoryInterface $placeRepo,
        private readonly PlaceFieldsOverview $fieldsOverview,
        private readonly PlaceFieldsEditor $fieldsEditor,
    ) {
    }

    /**
     * The places around a commune, grouped by parish.
     */
    #[AdminRoute('/', name: 'index', options: ['methods' => ['GET']])]
    public function index(
        Request $request,
        #[MapQueryParameter] string $commune = '',
        #[MapQueryParameter(flags: FILTER_NULL_ON_FAILURE)] ?float $radius = null,
        #[MapQueryParameter(flags: FILTER_NULL_ON_FAILURE)] ?int $page = null,
    ): Response {
        // An unexpected radius, from an outdated link for instance, falls back to the one of the API
        $radius = in_array($radius, NearbyPlacesSearch::RADII, true) ? $radius : NearbyParishSearch::DEFAULT_RADIUS;
        $selectedCommune = null;
        $result = null;
        if ('' !== $commune) {
            try {
                $selectedCommune = $this->communeDirectory->ofCode($commune);
                if ($selectedCommune instanceof Commune) {
                    $result = $this->nearbyPlacesSearch->search($selectedCommune, $radius, $page ?? 1);
                } else {
                    $this->flash('warning', sprintf('La commune %s est inconnue.', $commune));
                }
            } catch (CommunesUnavailableException) {
                $this->flash('danger', 'La liste des communes est momentanément indisponible.');
            } catch (ElasticsearchException|TransportException) {
                $this->flash('danger', 'La recherche est momentanément indisponible.');
            }
        }

        return $this->render('@admin/place/index.html.twig', [
            'commune' => $selectedCommune,
            'radius' => $radius,
            'radii' => NearbyPlacesSearch::RADII,
            'result' => $result,
            'listState' => self::listState($request),
        ]);
    }

    #[AdminRoute('/new', name: 'new', options: ['methods' => ['GET', 'POST']])]
    public function new(Request $request): Response
    {
        $form = $this->createFieldsForm([], requireName: true);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $place = $this->fieldsEditor->create($this->adminUser(), self::toInputs($form, AdminPlaceFields::editable()));
                $this->flash('success', 'Le lieu a été créé.');

                return $this->redirectToRoute('admin_place_edit', [
                    'id' => $place->id?->toRfc4122() ?? throw new LogicException('A created place has an id.'),
                ] + self::listState($request));
            } catch (FieldsRejectedException $e) {
                self::addRejectionErrors($form, $e);
            }
        }

        return $this->render('@admin/place/new.html.twig', [
            'form' => $form->createView(),
            'listState' => self::listState($request),
        ], self::formResponse($form));
    }

    #[AdminRoute('/{id}/edit', name: 'edit', options: ['methods' => ['GET', 'POST'], 'requirements' => ['id' => Requirement::UUID]])]
    public function edit(Request $request, string $id): Response
    {
        $place = $this->findPlace($id);
        $fields = $this->fieldsOverview->build($place, $this->adminUser()->agent);
        $form = $this->createFieldsForm(self::placeFormData($place, $fields));
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $changes = $this->fieldsEditor->apply($place, $this->adminUser(), self::toInputs($form, AdminPlaceFields::editable()));
                $this->flash(0 === $changes ? 'info' : 'success', 0 === $changes ? 'Aucune modification.' : sprintf('%d champ(s) enregistré(s).', $changes));

                return $this->redirectToRoute('admin_place_edit', ['id' => $id] + self::listState($request));
            } catch (FieldsRejectedException $e) {
                self::addRejectionErrors($form, $e);

                // The rejected changes were discarded: display the stored values next to the submitted ones
                return $this->renderEdit($request, $this->findPlace($id), fieldsForm: $form);
            }
        }

        return $this->renderEdit($request, $place, $fields, $form);
    }

    /**
     * Soft deletion, on behalf of the admin agent: the reason is mandatory.
     */
    #[AdminRoute('/{id}/delete', name: 'delete', options: ['methods' => ['POST'], 'requirements' => ['id' => Requirement::UUID]])]
    public function delete(Request $request, string $id): Response
    {
        $place = $this->findPlace($id);
        $form = $this->createDeletionForm($place, $request);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $reason = $form->get('reason')->getData();
            $explanation = $form->get('explanation')->getData();
            try {
                $this->fieldsEditor->delete(
                    $place,
                    $this->adminUser(),
                    $reason instanceof PlaceDeletionReason ? $reason : throw new LogicException('The form requires a reason.'),
                    is_string($explanation) && '' !== $explanation ? $explanation : null,
                );
                $this->flash('success', 'Le lieu a été supprimé.');

                return $this->redirectToRoute('admin_place_edit', ['id' => $id] + self::listState($request));
            } catch (FieldsRejectedException $e) {
                self::addRejectionErrors($form, $e);
                $place = $this->findPlace($id);
            }
        }

        return $this->renderEdit($request, $place, deletionForm: $form);
    }

    #[AdminRoute('/{id}/restore', name: 'restore', options: ['methods' => ['POST'], 'requirements' => ['id' => Requirement::UUID]])]
    public function restore(Request $request, string $id): Response
    {
        if (!$this->isCsrfTokenValid(self::RESTORE_CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $place = $this->findPlace($id);
        try {
            $this->fieldsEditor->restore($place, $this->adminUser());
            if ($place->isDeleted()) {
                $this->flash('warning', 'La suppression admin est retirée, mais un autre agent donne toujours ce lieu comme supprimé.');
            } else {
                $this->flash('success', 'Le lieu a été restauré.');
            }
        } catch (FieldsRejectedException $e) {
            $this->flash('danger', implode(' ', $e->errors));
        }

        return $this->redirectToRoute('admin_place_edit', ['id' => $id] + self::listState($request));
    }

    /**
     * Resetting a coordinate resets the other one: the admin agent gives both, or none.
     */
    #[AdminRoute('/{id}/fields/{name}/reset', name: 'reset_field', options: ['methods' => ['POST'], 'requirements' => ['id' => Requirement::UUID]])]
    public function resetField(Request $request, string $id, string $name): Response
    {
        if (!$this->isCsrfTokenValid(self::RESET_CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $fieldName = FieldPlace::tryFrom($name);
        if (null === $fieldName || !AdminPlaceFields::isEditable($fieldName)) {
            throw $this->createNotFoundException(sprintf('Field %s cannot be edited from the admin.', $name));
        }

        $names = AdminPlaceFields::resetTogether($fieldName);
        $labels = implode(' » et « ', array_map(AdminPlaceFields::label(...), $names));
        $several = count($names) > 1;
        try {
            $changes = $this->fieldsEditor->apply(
                $this->findPlace($id),
                $this->adminUser(),
                array_map(static fn (FieldPlace $name): AdminFieldInput => new AdminFieldInput($name, null), $names),
            );
            if (0 === $changes) {
                $this->flash('info', sprintf($several ? "Les champs « %s » n'avaient pas de valeur admin." : "Le champ « %s » n'avait pas de valeur admin.", $labels));
            } else {
                $this->flash('success', sprintf($several ? 'Les valeurs admin des champs « %s » ont été supprimées.' : 'La valeur admin du champ « %s » a été supprimée.', $labels));
            }
        } catch (FieldsRejectedException $e) {
            $this->flash('danger', implode(' ', $e->errors));
        }

        return $this->redirectToRoute('admin_place_edit', ['id' => $id] + self::listState($request));
    }

    /**
     * Autocomplete endpoint, in the format expected by the EasyAdmin autocomplete widget.
     */
    #[AdminRoute('/search-communes', name: 'search_communes', options: ['methods' => ['GET']])]
    public function searchCommunes(#[MapQueryParameter] string $query = ''): JsonResponse
    {
        try {
            $communes = $this->communeDirectory->search($query, self::AUTOCOMPLETE_SIZE);
        } catch (CommunesUnavailableException) {
            return new JsonResponse(['results' => [], 'next_page' => null], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new JsonResponse([
            'results' => array_map(
                static fn (Commune $commune): array => ['entityId' => $commune->code, 'entityAsString' => $commune->label()],
                $communes,
            ),
            'next_page' => null,
        ]);
    }

    /**
     * The edit page, whose forms are the given ones or new ones: a rejected form displays its errors.
     *
     * @param list<FieldOverview>|null $fields the overview of the fields, built again if not given
     */
    private function renderEdit(Request $request, Place $place, ?array $fields = null, ?FormInterface $fieldsForm = null, ?FormInterface $deletionForm = null): Response
    {
        $agent = $this->adminUser()->agent;
        $fields ??= $this->fieldsOverview->build($place, $agent);
        $fieldsForm ??= $this->createFieldsForm(self::placeFormData($place, $fields));
        // A deleted place can only be restored
        $deletionForm ??= $place->isDeleted() ? null : $this->createDeletionForm($place, $request);
        $deletionReason = $place->getMostTrustableFieldByName(FieldPlace::DELETION_REASON);
        $reasonValue = $deletionReason?->getValue();

        $response = self::formResponse($fieldsForm);
        if ($deletionForm?->isSubmitted() && !$deletionForm->isValid()) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->render('@admin/place/edit.html.twig', [
            'place' => $place,
            'placeName' => PlaceLabeler::name($place),
            'typeLabel' => PlaceLabeler::typeLabel($place),
            'location' => $place->location(),
            'isDeleted' => $place->isDeleted(),
            'deletionReason' => is_string($reasonValue) ? AdminPlaceFields::choiceLabels(FieldPlace::DELETION_REASON)[$reasonValue] ?? $reasonValue : null,
            'deletionExplanation' => $deletionReason?->explanation,
            'canRestore' => $place->isDeletedBy($agent),
            'fields' => $fields,
            'form' => $fieldsForm->createView(),
            'deletionForm' => $deletionForm?->createView(),
            'listState' => self::listState($request),
            'resetCsrfTokenId' => self::RESET_CSRF_TOKEN_ID,
            'restoreCsrfTokenId' => self::RESTORE_CSRF_TOKEN_ID,
        ], $response);
    }

    private function createDeletionForm(Place $place, Request $request): FormInterface
    {
        return $this->createForm(PlaceDeletionType::class, null, [
            'action' => $this->generateUrl('admin_place_delete', ['id' => $place->id?->toRfc4122()] + self::listState($request)),
        ]);
    }

    /**
     * @param array<string, array{value: string|int|float|bool|list<string>|null, explanation: ?string}> $data
     */
    private function createFieldsForm(array $data, bool $requireName = false): FormInterface
    {
        return $this->createForm(PlaceFieldsType::class, $data, [
            'parish_autocomplete_url' => $this->generateUrl('admin_parish_search_communities', ['type' => 'parish']),
            'require_name' => $requireName,
        ]);
    }

    /**
     * The values of the logged-in admin, but for the parish church checkbox, which shows the retained value when the
     * admin agent has none: a checkbox can't tell « no value » from « no ».
     *
     * @param list<FieldOverview> $fields
     *
     * @return array<string, array{value: string|int|float|bool|list<string>|null, explanation: ?string}>
     */
    private static function placeFormData(Place $place, array $fields): array
    {
        $data = self::formData($fields);
        $parishChurch = $data[FieldPlace::IS_PARISH_CHURCH->value] ?? ['value' => null, 'explanation' => null];
        $data[FieldPlace::IS_PARISH_CHURCH->value] = ['value' => $parishChurch['value'] ?? $place->isParishChurch(), 'explanation' => $parishChurch['explanation']];

        return $data;
    }

    private function findPlace(string $id): Place
    {
        return $this->placeRepo->ofId(Uuid::fromString($id)) ?? throw $this->createNotFoundException(sprintf('Place %s not found.', $id));
    }

    /**
     * @return array<string, string> the non-empty search parameters of the place list
     */
    private static function listState(Request $request): array
    {
        return array_filter([
            'commune' => $request->query->getString('commune'),
            'radius' => $request->query->getString('radius'),
            'page' => $request->query->getString('page'),
        ], static fn (string $value): bool => '' !== $value);
    }
}
