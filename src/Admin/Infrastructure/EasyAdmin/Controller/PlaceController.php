<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\EasyAdmin\Controller;

use App\Admin\Application\NearbyPlacesSearch;
use App\Admin\Domain\Exception\CommunesUnavailableException;
use App\Admin\Domain\Model\Commune;
use App\Admin\Domain\Service\CommuneDirectoryInterface;
use App\FieldHolder\Community\Application\NearbyParishSearch;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Elastic\Elasticsearch\Exception\ElasticsearchException;
use Elastic\Transport\Exception\TransportException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[AdminRoute('/places', name: 'place')]
final class PlaceController extends AbstractController
{
    private const int AUTOCOMPLETE_SIZE = 20;

    public function __construct(
        private readonly CommuneDirectoryInterface $communeDirectory,
        private readonly NearbyPlacesSearch $nearbyPlacesSearch,
    ) {
    }

    /**
     * The places around a commune, grouped by parish.
     */
    #[AdminRoute('/', name: 'index', options: ['methods' => ['GET']])]
    public function index(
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
        ]);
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
     * EasyAdmin renders flash messages as HTML: they must be escaped, since they can contain user input.
     */
    private function flash(string $type, string $message): void
    {
        $this->addFlash($type, htmlspecialchars($message, ENT_QUOTES));
    }
}
