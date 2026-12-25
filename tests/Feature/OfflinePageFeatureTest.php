<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OfflineShellAssets;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Die Offline-Seite liegt dauerhaft auf dem Gerät und ist ohne Anmeldung abrufbar. Sie
 * trägt deshalb nichts, was zu einer Person oder Sitzung gehört, und alles, was sie lädt,
 * steht in der Liste, die das Gerät mitspeichert.
 */
final class OfflinePageFeatureTest extends TestCase
{
    use TestHttpHelpers;

    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        $builder = new ContainerBuilder();
        (require dirname(__DIR__, 2) . '/src/Settings.php')($builder);
        (require dirname(__DIR__, 2) . '/src/Dependencies.php')($builder);
        $this->container = $builder->build();
        $this->container->get(Twig::class);
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        parent::tearDown();
    }

    private function page(): string
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/Routes.php')($app);
        $response = $app->handle($this->makeRequest('GET', '/offline'));

        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    public function testOfflinePageIsPublicAndCarriesNoSessionData(): void
    {
        $guestPage = $this->page();
        $this->assertStringContainsString('Offline üben', $guestPage);

        $_SESSION = [
            'user_id' => 4711,
            'user_name' => 'Vorname Geheim',
            'csrf_token' => 'token-aus-der-sitzung',
        ];

        $this->assertSame($guestPage, $this->page());
        $this->assertStringNotContainsString('csrf', $guestPage);
    }

    /** Ohne die Kennung im <body> bliebe das Material der vorigen Person auf dem Gerät. */
    public function testLayoutCarriesUserIdOnlyWhenSignedIn(): void
    {
        $twig = $this->container->get(Twig::class);
        $_SESSION = [];
        $twig->getEnvironment()->addGlobal('session', []);
        $guest = $twig->fetch('errors/404.twig');
        $this->assertStringNotContainsString('data-user-id', $guest);
        // Die Abmeldung endet auf der Anmeldeseite; dort wird das Gerät geräumt.
        $this->assertStringContainsString('/js/offline-session.js', $guest);

        $twig->getEnvironment()->addGlobal('session', ['user_id' => 4711]);
        $html = $twig->fetch('errors/404.twig');
        $this->assertStringContainsString('data-user-id="4711"', $html);
        $this->assertStringContainsString('/js/offline-session.js', $html);
    }

    public function testEveryAssetOfThePageIsPartOfTheShell(): void
    {
        $html = $this->page();
        preg_match_all('/<(?:script|img)[^>]*\ssrc="([^"]+)"/', $html, $sources);
        preg_match_all('/<link[^>]*rel="(?:stylesheet|icon|manifest)"[^>]*href="([^"]+)"/', $html, $links);
        $used = array_merge($sources[1], $links[1]);

        $this->assertGreaterThan(10, count($used));
        $this->assertSame([], array_diff($used, $this->container->get(OfflineShellAssets::class)->urls()));
    }
}
