<?php

declare(strict_types=1);

namespace Poweradmin\Tests\Unit\Application\Controller;

use Poweradmin\Application\Controller\RequestHalted;

/**
 * The page title and current page a controller sets are what the page output
 * receives when it renders, so they are read there rather than from properties.
 */
class BaseControllerPageTitleTest extends SeamControllerTestCase
{
    private function controller(): PageTitleProbeController
    {
        return new PageTitleProbeController([], false, $this->environment($this->configure()));
    }

    public function testPageTitleDefaultsToEmptyString(): void
    {
        $this->controller()->render('index.html', []);

        $this->assertSame('index.html', $this->output->renderedTemplate());
        $this->assertSame('', $this->output->pageTitle);
    }

    public function testSetPageTitleReachesThePageOutput(): void
    {
        $controller = $this->controller();
        $controller->title('Edit User');
        $controller->render('index.html', []);

        $this->assertSame('Edit User', $this->output->pageTitle);
    }

    public function testSetPageTitleWithSpecialCharactersIsPassedUnescaped(): void
    {
        $controller = $this->controller();
        $controller->title('Zone: example.com (Edit) & <Records>');
        $controller->render('index.html', []);

        $this->assertSame('Zone: example.com (Edit) & <Records>', $this->output->pageTitle);
    }

    public function testSetPageTitleOverwritesPreviousValue(): void
    {
        $controller = $this->controller();
        $controller->title('First Title');
        $controller->title('Second Title');
        $controller->render('index.html', []);

        $this->assertSame('Second Title', $this->output->pageTitle);
    }

    public function testErrorPageUsesTheSetTitleAndFallsBackToError(): void
    {
        $controller = $this->controller();
        try {
            $controller->checkCondition(true, 'Nope.');
            $this->fail('checkCondition() must halt');
        } catch (RequestHalted) {
        }
        $this->assertSame('Error', $this->output->pageTitle);

        $controller->title('Edit User');
        try {
            $controller->checkCondition(true, 'Nope.');
        } catch (RequestHalted) {
        }
        $this->assertSame('Edit User', $this->output->pageTitle);
    }

    public function testSetCurrentPageReachesThePageOutputAndOverwrites(): void
    {
        $controller = $this->controller();
        $controller->currentPage('users');
        $controller->currentPage('edit_user');
        $controller->render('index.html', []);

        $this->assertSame('edit_user', $this->output->requestData['page']);
    }
}
