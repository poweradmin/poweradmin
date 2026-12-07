<?php

declare(strict_types=1);

namespace Poweradmin\Tests\Unit\Application\Controller;

use Poweradmin\Application\Controller\BaseController;

/**
 * Exposes the protected page title and current page setters of BaseController.
 */
class PageTitleProbeController extends BaseController
{
    public function run(): void
    {
    }

    public function title(string $title): void
    {
        $this->setPageTitle($title);
    }

    public function currentPage(string $page): void
    {
        $this->setCurrentPage($page);
    }
}
