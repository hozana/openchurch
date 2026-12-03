<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\EasyAdmin\Controller;

use App\Admin\Application\AdminFieldInput;
use App\Admin\Application\FieldOverview;
use App\Admin\Application\FieldsRejectedException;
use App\Admin\Domain\Model\AdminUser;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\FieldValueNormalizer;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pages where admins give values to the fields of a parish or of a place.
 *
 * @phpstan-require-extends AbstractController
 */
trait AdminFieldsControllerTrait
{
    /**
     * EasyAdmin renders flash messages as HTML: they must be escaped, since they can contain names or user input.
     */
    private function flash(string $type, string $message): void
    {
        $this->addFlash($type, htmlspecialchars($message, ENT_QUOTES));
    }

    private function adminUser(): AdminUser
    {
        $user = $this->getUser();
        if (!$user instanceof AdminUser) {
            throw new LogicException('The admin backend is only available to admin users.');
        }

        return $user;
    }

    private static function addRejectionErrors(FormInterface $form, FieldsRejectedException $e): void
    {
        foreach ($e->errors as $error) {
            $form->addError(new FormError($error));
        }
    }

    /**
     * The response a form page is rendered with: unprocessable when the submitted form has errors.
     */
    private static function formResponse(FormInterface $form): Response
    {
        return new Response(status: $form->getErrors(true)->count() > 0 ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * The edit form data: the values of the logged-in admin.
     *
     * @param list<FieldOverview> $fields
     *
     * @return array<string, array{value: string|int|float|bool|list<string>|null, explanation: ?string}>
     */
    private static function formData(array $fields): array
    {
        $data = [];
        foreach ($fields as $field) {
            if ($field->editable) {
                $data[$field->name->value] = [
                    'value' => $field->adminState->value,
                    'explanation' => $field->adminState->explanation,
                ];
            }
        }

        return $data;
    }

    /**
     * @param list<FieldCommunity|FieldPlace> $names the editable fields
     *
     * @return list<AdminFieldInput>
     */
    private static function toInputs(FormInterface $form, array $names): array
    {
        $inputs = [];
        foreach ($names as $name) {
            $fieldForm = $form->get($name->value);
            $explanation = $fieldForm->get('explanation')->getData();

            $inputs[] = new AdminFieldInput(
                $name,
                FieldValueNormalizer::normalize($fieldForm->get('value')->getData()),
                is_string($explanation) && '' !== $explanation ? $explanation : null,
            );
        }

        return $inputs;
    }
}
