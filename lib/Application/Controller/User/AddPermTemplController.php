<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Poweradmin\Application\Controller\User;

use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Service\User\PermissionTemplateWriteService;
use Symfony\Component\Validator\Constraints as Assert;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Service\Auth\PermissionTemplateContentGuard;
use Poweradmin\Domain\Repository\PermissionTemplateRepositoryInterface;
use Poweradmin\Domain\Enum\PermissionTemplateType;

/**
 * Handles the add-permission-template form: validates the fields and creates the template with its permissions.
 */
class AddPermTemplController extends BaseController
{
    private ?PermissionTemplateRepositoryInterface $permissionTemplate = null;
    private ?PermissionTemplateWriteService $permissionTemplateWriteService = null;

    private function permissionTemplate(): PermissionTemplateRepositoryInterface
    {
        return $this->permissionTemplate ??= $this->services()->permissionTemplateRepository();
    }

    private function permissionTemplateWriteService(): PermissionTemplateWriteService
    {
        return $this->permissionTemplateWriteService ??= $this->services()->permissionTemplateWriteService();
    }

    public function run(): void
    {
        $this->checkPermission(Permission::PERM_TEMPL_PERM_ADD, _("You do not have the permission to add permission templates."));

        // Set the current page for navigation highlighting
        $this->setCurrentPage('add_perm_templ');
        $this->setPageTitle(_('Add permission template'));

        if ($this->isPost()) {
            $this->handleFormSubmission();
        } else {
            $this->showForm();
        }
    }

    private function handleFormSubmission(): void
    {
        if (!$this->validateSubmitRequest()) {
            $this->showFirstValidationError();
            return;
        }

        $request = $this->getRequest();
        $result = $this->permissionTemplateWriteService()->create($this->callerId(), $request);
        if (!$result['success']) {
            $this->setMessage('add_perm_templ', 'error', $this->translateWriteError($result['message']));
            $this->showForm();
            return;
        }

        // The raw name that was saved; the escaped copy would put entities in the audit line
        $name = $request['templ_name'] ?? '';
        $this->services()->auditService()->logPermTemplateAdd(is_string($name) ? $name : '');

        $this->setMessage('list_perm_templ', 'success', _('The permission template has been added successfully.'));
        $this->redirect('/permissions/templates');
    }

    private function showForm(): void
    {
        $this->render('add_perm_templ.html', [
            'perms_avail' => PermissionTemplateContentGuard::filterOfferedPermissions(
                $this->permissionTemplate()->getPermissionsByTemplateId(),
                $this->permissionTemplateWriteService()->callerMaySetSuperuser($this->callerId())
            ),
            'api_key_templates_allowed' => $this->permissionTemplateWriteService()->callerMaySetSuperuser($this->callerId()),
            'show_user_access_templates' => $this->config->get('permissions', 'show_user_access_templates', true),
            'show_group_access_templates' => $this->config->get('permissions', 'show_group_access_templates', true),
        ]);
    }

    private function validateSubmitRequest(): bool
    {
        $this->setValidationConstraints([
            'templ_name' => new Assert\Required([
                new Assert\NotBlank(message: sprintf(_('The %s field is required.'), 'templ_name')),
                new Assert\Length(max: 128, maxMessage: sprintf(_('The %s field must be at most %d characters.'), 'templ_name', 128)),
            ]),
            'templ_descr' => [
                new Assert\Length(max: 1024, maxMessage: sprintf(_('The %s field must be at most %d characters.'), 'templ_descr', 1024)),
            ],
            'perm_id' => [new Assert\Type('array', message: sprintf(_('The %s field must be a list.'), 'perm_id'))],
            'template_type' => new Assert\Required([
                new Assert\NotBlank(message: sprintf(_('The %s field is required.'), 'template_type')),
                new Assert\Choice(choices: PermissionTemplateType::values(), message: sprintf(_('The %s field has an invalid value.'), 'template_type')),
            ]),
        ]);

        return $this->doValidateRequest();
    }

    private function callerId(): int
    {
        return (int)$this->getUserContextService()->getLoggedInUserId();
    }

    private function translateWriteError(string $message): string
    {
        return match ($message) {
            PermissionTemplateContentGuard::CONTENT_SUPERUSER_DENIED =>
                _('Granting administrator rights in a permission template requires administrator rights.'),
            default => _('The permission template could not be added.'),
        };
    }
}
