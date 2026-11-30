<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\FlashMessages;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Slim\Views\Twig;
use App\Models\SponsorPackage;
use App\Policies\SponsoringPolicy;
use App\Util\AmountNormalizer;
use App\Util\BenefitList;
use App\Util\InputValidator;
use App\Util\SponsorPackageColor;
use Illuminate\Database\Capsule\Manager as Capsule;

class SponsorPackageController
{
    use FlashMessages;

    private const AMOUNT_ERROR = 'Ungültiger Mindestbetrag. Bitte eine Zahl ab 0 eingeben.';

    /**
     * SQLSTATE einer verletzten Zusicherung. Hier trifft es den eindeutigen
     * Index auf `sponsor_packages.name` aus 20261130120000.
     */
    private const DUPLICATE_KEY = '23000';

    private Twig $view;
    private SponsoringPolicy $policy;
    private LoggerInterface $logger;

    public function __construct(Twig $view, SponsoringPolicy $policy, ?LoggerInterface $logger = null)
    {
        $this->view = $view;
        $this->policy = $policy;
        $this->logger = $logger ?? new NullLogger();
    }

    public function index(Request $request, Response $response): Response
    {
        $packages = SponsorPackage::with(['benefits', 'deliverables'])->orderBy('min_amount')->get();
        ['success' => $success, 'error' => $error] = $this->takeFlash();

        return $this->view->render($response, 'sponsoring/packages/index.twig', [
            'packages' => $packages,
            'can_manage_all' => $this->policy->canManageAll(),
            'color_options' => SponsorPackageColor::options(),
            'success'  => $success,
            'error'    => $error,
            'active_nav' => 'sponsoring',
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $name = trim(InputValidator::asString($data['name'] ?? null));

        if (!$name) {
            $_SESSION['error'] = 'Name ist ein Pflichtfeld.';
            return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
        }

        // Das Feld ist optional; leer heißt "kein Mindestbetrag".
        $minAmountInput = trim(InputValidator::asString($data['min_amount'] ?? null));
        $minAmount = AmountNormalizer::normalizeNonNegative($minAmountInput === '' ? '0' : $minAmountInput);
        if ($minAmount === null) {
            $_SESSION['error'] = self::AMOUNT_ERROR;
            return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
        }

        $benefits = BenefitList::parse($data['benefits'] ?? null);
        if ($benefits['error'] !== null) {
            $_SESSION['error'] = $benefits['error'];
            return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
        }

        $deliverables = BenefitList::parse($data['deliverables'] ?? null, BenefitList::DELIVERABLE_LABELS);
        if ($deliverables['error'] !== null) {
            $_SESSION['error'] = $deliverables['error'];
            return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
        }

        try {
            Capsule::connection()->transaction(function () use ($name, $data, $minAmount, $benefits, $deliverables): void {
                $package = SponsorPackage::create([
                    'name'        => $name,
                    'description' => trim(InputValidator::asString($data['description'] ?? null)) ?: null,
                    'min_amount'  => $minAmount,
                    'color'       => SponsorPackageColor::normalize($data['color'] ?? null),
                    // Ein Häkchen im Formular setzt beide Spalten, siehe
                    // SponsorshipController::logoNeeds().
                    'needs_logo_print' => !empty($data['needs_logo']) || !empty($data['needs_logo_print']),
                    'needs_logo_online' => !empty($data['needs_logo']) || !empty($data['needs_logo_online']),
                ]);
                $this->replaceLines($package->benefits(), $benefits['items'] ?? []);
                $this->replaceLines($package->deliverables(), $deliverables['items'] ?? []);
            });
            $_SESSION['success'] = 'Paket angelegt.';
        } catch (\Exception $e) {
            // Der vergebene Name ist eine Eingabe, kein Fehler des Betriebs: Seit
            // 20261130120000 weist ihn der eindeutige Index ab (SQLSTATE 23000),
            // und die Maske sagt, was zu tun ist, statt "konnte nicht angelegt
            // werden". Wie in EventTypeController.
            if ((string) $e->getCode() === self::DUPLICATE_KEY) {
                $_SESSION['error'] = 'Ein Paket mit diesem Namen existiert bereits.';

                return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
            }

            // Wie in SponsorshipController: Der Treibertext gehört ins Protokoll,
            // der Doppelpunkt dahinter war der Rest, den sein Ausbau hinterließ.
            $this->logger->error('Creating a sponsor package failed.', [
                'event' => 'sponsor_package.create.failed',
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Das Paket konnte nicht angelegt werden.';
        }

        return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $data = (array) $request->getParsedBody();
        $name = trim(InputValidator::asString($data['name'] ?? null));

        if (!$name) {
            $_SESSION['error'] = 'Name ist ein Pflichtfeld.';
            return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
        }

        // Das Feld ist optional; leer heißt "kein Mindestbetrag".
        $minAmountInput = trim(InputValidator::asString($data['min_amount'] ?? null));
        $minAmount = AmountNormalizer::normalizeNonNegative($minAmountInput === '' ? '0' : $minAmountInput);
        if ($minAmount === null) {
            $_SESSION['error'] = self::AMOUNT_ERROR;
            return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
        }

        $benefits = BenefitList::parse($data['benefits'] ?? null);
        if ($benefits['error'] !== null) {
            $_SESSION['error'] = $benefits['error'];
            return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
        }

        $deliverables = BenefitList::parse($data['deliverables'] ?? null, BenefitList::DELIVERABLE_LABELS);
        if ($deliverables['error'] !== null) {
            $_SESSION['error'] = $deliverables['error'];
            return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
        }

        try {
            $package = SponsorPackage::findOrFail($id);
            Capsule::connection()->transaction(function () use (
                $package,
                $name,
                $data,
                $minAmount,
                $benefits,
                $deliverables
            ): void {
                $package->update([
                    'name'        => $name,
                    'description' => trim(InputValidator::asString($data['description'] ?? null)) ?: null,
                    'min_amount'  => $minAmount,
                    'color'       => SponsorPackageColor::normalize($data['color'] ?? null),
                    // Ein Häkchen im Formular setzt beide Spalten, siehe
                    // SponsorshipController::logoNeeds().
                    'needs_logo_print' => !empty($data['needs_logo']) || !empty($data['needs_logo_print']),
                    'needs_logo_online' => !empty($data['needs_logo']) || !empty($data['needs_logo_online']),
                ]);
                // Fehlt das Feld ganz, bleibt die Liste, wie sie ist.
                if ($benefits['items'] !== null) {
                    $this->replaceLines($package->benefits(), $benefits['items']);
                }
                if ($deliverables['items'] !== null) {
                    $this->replaceLines($package->deliverables(), $deliverables['items']);
                }
            });
            $_SESSION['success'] = 'Paket gespeichert.';
        } catch (ModelNotFoundException $e) {
            // Der häufigste Weg hierher: Die Seite lag offen, während jemand
            // anderes dasselbe Paket entfernt hat. Kein Betriebsfehler.
            $_SESSION['error'] = 'Das Paket wurde nicht gefunden. '
                . 'Möglicherweise wurde es bereits gelöscht.';
        } catch (\Exception $e) {
            if ((string) $e->getCode() === self::DUPLICATE_KEY) {
                $_SESSION['error'] = 'Ein anderes Paket mit diesem Namen existiert bereits.';

                return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
            }

            $this->logger->error('Updating a sponsor package failed.', [
                'event' => 'sponsor_package.update.failed',
                'sponsor_package_id' => $id,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Das Paket konnte nicht aktualisiert werden.';
        }

        return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
    }

    /**
     * Eine Vorgabe des Pakets ersetzen - Gegenleistungen oder Leistungen des
     * Sponsors. Bestehende Vereinbarungen bleiben unberührt: sie haben ihre
     * Leistungen beim Anlegen kopiert, und was ausgehandelt ist, ändert sich
     * nicht mit dem Paket.
     *
     * @param HasMany<Model, SponsorPackage> $relation
     * @param list<string> $items
     */
    private function replaceLines(HasMany $relation, array $items): void
    {
        (clone $relation)->delete();
        foreach ($items as $index => $description) {
            (clone $relation)->create(['description' => $description, 'sort_order' => $index]);
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];

        try {
            $package = SponsorPackage::findOrFail($id);
            if ($package->sponsorships()->count() > 0) {
                $_SESSION['error'] = 'Das Paket kann nicht gelöscht werden, da noch Anfragen damit verknüpft sind.';
                return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
            }
            $package->delete();
            $_SESSION['success'] = 'Paket erfolgreich gelöscht.';
        } catch (ModelNotFoundException $e) {
            $_SESSION['error'] = 'Das Paket wurde nicht gefunden. '
                . 'Möglicherweise wurde es bereits gelöscht.';
        } catch (\Exception $e) {
            $this->logger->error('Deleting a sponsor package failed.', [
                'event' => 'sponsor_package.delete.failed',
                'sponsor_package_id' => $id,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Das Paket konnte nicht gelöscht werden.';
        }

        return $response->withHeader('Location', '/sponsoring/packages')->withStatus(302);
    }
}
