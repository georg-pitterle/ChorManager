<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Navigation\NavigationBuilder;
use App\Navigation\NavigationContext;
use App\Services\NameFormatterService;
use App\Util\AttachmentPreview;
use App\Util\ByteFormatter;
use Psr\Http\Message\ResponseInterface;
use Slim\Views\Twig;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Shared seams for tests that hand-build a Twig environment and render the real
 * layout instead of going through the DI container.
 */
trait TwigViewStubs
{
    /**
     * Twig-Umgebung, die das echte layout.twig rendern kann.
     *
     * Ein blankes Twig::create() reicht dafür nicht: Das Layout ruft asset_path()
     * und navigation() auf und bricht sonst schon beim Übersetzen ab. Jede Seite,
     * die auf layout.twig aufbaut - auch errors/403.twig - braucht deshalb diese
     * Umgebung statt des blanken Laders.
     */
    /**
     * Twig-Doppel, das nicht rendert, aber die Antwort unverändert durchgibt.
     *
     * Für Tests, die nur den Statuscode einer Abweisung prüfen und die Seite
     * selbst nicht brauchen. Das blanke createStub(Twig::class) gibt null
     * zurück: Seit die Sponsoring-Controller ihre 403 über errors/403.twig
     * geben (Antwort 2A aus Review-Lauf 91), kam der mit withStatus(403)
     * gesetzte Code dort nie wieder heraus und die Prüfung las 0.
     */
    protected function createPassThroughTwig(): Twig
    {
        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            static fn (ResponseInterface $response): ResponseInterface => $response
        );

        return $twig;
    }

    protected function createAppTwig(string $currentPath = '/'): Twig
    {
        $twig = new Twig(new FilesystemLoader(dirname(__DIR__, 2) . '/templates'));
        $environment = $twig->getEnvironment();

        $environment->addFilter(new TwigFilter(
            'person_name',
            static fn (mixed $person): string => (new NameFormatterService())->formatPerson($person)
        ));
        $environment->addFilter(new TwigFilter(
            'format_bytes',
            static fn (mixed $bytes): string => ByteFormatter::format((int) $bytes)
        ));
        $environment->addGlobal('session', $_SESSION);
        $environment->addGlobal('current_path', $currentPath);
        $environment->addGlobal('app_settings', []);
        $this->registerMailBadgeStub($environment);
        $this->registerAttachmentPreviewStub($environment);

        $environment->addFunction(new TwigFunction(
            'asset_path',
            static fn (string $path): string => $path
        ));
        $environment->addFunction(new TwigFunction(
            'navigation',
            static function (string $activeNav = '') use ($currentPath): array {
                $context = NavigationContext::fromSession($_SESSION, [], $currentPath, $activeNav);

                return (new NavigationBuilder())->build($context);
            }
        ));

        return $twig;
    }

    /**
     * Die Funktion, mit der Listen entscheiden, ob ein Anhang einen Vorschau-Knopf
     * bekommt. Produktiv steht sie in Dependencies.php; hier nimmt sie dieselbe Klasse,
     * damit keine zweite Liste entsteht.
     *
     * Ohne sie bricht schon das Übersetzen der Vorlage ab - templates/finances/index.twig
     * ruft sie auf. Aufgefallen ist das erst im parallelen Lauf: bis dahin hatte ein
     * anderer Test die Vorlage im selben Prozess bereits übersetzt.
     */
    protected function registerAttachmentPreviewStub(Environment $environment): void
    {
        $environment->addFunction(new TwigFunction(
            'attachment_previewable',
            static fn (?string $mimeType): bool => AttachmentPreview::isModalPreviewable((string) $mimeType)
        ));
    }

    /**
     * Register the mail-badge function that the layout's user menu calls.
     *
     * Production wires it in Dependencies.php as a function (not a global) so the
     * badge is resolved at render time rather than while Twig is constructed.
     */
    protected function registerMailBadgeStub(
        Environment $environment,
        ?int $unseenCount = null,
        ?string $externalWebmailUrl = null
    ): void {
        $environment->addFunction(new TwigFunction(
            'mail_badge',
            static fn (): array => [
                'unseen_count' => $unseenCount,
                'external_webmail_url' => $externalWebmailUrl,
            ]
        ));

        // Die Glocke steht im selben Benutzermenü; ohne Zähler blendet sie sich aus.
        $environment->addFunction(new TwigFunction(
            'notification_badge',
            static fn (): ?int => null
        ));
    }
}
