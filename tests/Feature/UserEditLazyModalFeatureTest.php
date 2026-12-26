<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * The edit modal is no longer rendered once per user (which bloated the /users
 * response beyond nginx's FastCGI buffer). Instead a single reusable modal shell
 * loads its form fragment lazily from GET /users/{id}/edit-form.
 */
final class UserEditLazyModalFeatureTest extends TestCase
{
    private function read(string $relativePath): string
    {
        $source = file_get_contents(dirname(__DIR__) . '/../' . $relativePath);
        $this->assertIsString($source, $relativePath . ' must be readable');

        return $source;
    }

    public function testJavascriptLazyLoadsTheFragment(): void
    {
        $js = $this->read('public/js/users.js');

        $this->assertStringContainsString('/edit-form', $js);
        $this->assertStringContainsString('js-edit-user', $js);
        // vg-checkbox handling must be delegated so it works on injected markup.
        $this->assertStringContainsString("addEventListener('change'", $js);
    }

    public function testScriptsBlockIsNotNestedInsideContentBlock(): void
    {
        // Regression: when {% block scripts %} was nested inside {% block content %},
        // Twig emitted users.js twice (once inline, once via the layout placeholder).
        // The doubled DOMContentLoaded handler fetched the read-and-clear edit fragment
        // twice, so the second (now stateless) response wiped the validation message.
        $twig = $this->read('templates/users/manage.twig');

        $endContent = strpos($twig, '{% endblock content %}');
        $scriptsBlock = strpos($twig, '{% block scripts %}');

        $this->assertNotFalse($endContent);
        $this->assertNotFalse($scriptsBlock);
        $this->assertGreaterThan(
            $endContent,
            $scriptsBlock,
            'The scripts block must live at top level (after endblock content), not nested inside it.'
        );
    }
}
