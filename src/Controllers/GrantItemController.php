<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\FlashMessages;
use App\Persistence\GrantPersistence;
use App\Queries\GrantQuery;
use App\Services\Grants\GrantItemAssignmentException;
use App\Services\Grants\GrantItemInUseException;
use App\Util\DuplicateKeyError;
use App\Util\InputValidator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Views\Twig;

/**
 * Einstellungsseite „Posten für Förderungen“: Posten-Liste und Zuordnung der Kassabuch-Gruppen.
 */
class GrantItemController
{
    use FlashMessages;

    private const REDIRECT = '/grants/items';
    private const NAME_MAX = 100;

    private LoggerInterface $logger;

    public function __construct(
        private readonly Twig $view,
        private readonly GrantQuery $query,
        private readonly GrantPersistence $persistence,
        ?LoggerInterface $logger = null
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function index(Request $request, Response $response): Response
    {
        ['success' => $success, 'error' => $error] = $this->takeFlash();

        return $this->view->render($response, 'grants/items.twig', [
            'items' => $this->query->items(),
            'active_items' => $this->query->items(true),
            'used_item_ids' => $this->query->usedItemIds(),
            'groups' => $this->query->groupsWithItems(),
            'success' => $success,
            'error' => $error,
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $name = $this->name($request);
        $nameError = $this->nameError($name);
        if ($nameError !== null) {
            $_SESSION['error'] = $nameError;

            return $this->back($response);
        }

        try {
            $this->persistence->createItem($name);
            $_SESSION['success'] = 'Posten angelegt.';
        } catch (\Exception $e) {
            if (DuplicateKeyError::matches($e)) {
                $_SESSION['error'] = 'Ein Posten mit diesem Namen existiert bereits.';
            } else {
                $this->logger->error('Creating a grant item failed.', [
                    'event' => 'grant_item.create.failed',
                    'exception' => $e,
                ]);
                $_SESSION['error'] = 'Der Posten konnte nicht angelegt werden.';
            }
        }

        return $this->back($response);
    }

    /** @param array<string, string> $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $name = $this->name($request);
        $nameError = $this->nameError($name);
        if ($nameError !== null) {
            $_SESSION['error'] = $nameError;

            return $this->back($response);
        }

        $data = (array) $request->getParsedBody();

        try {
            $this->persistence->updateItem($id, $name, !empty($data['is_active']));
            $_SESSION['success'] = 'Posten gespeichert.';
        } catch (ModelNotFoundException) {
            $_SESSION['error'] = 'Der Posten wurde nicht gefunden.';
        } catch (\Exception $e) {
            if (DuplicateKeyError::matches($e)) {
                $_SESSION['error'] = 'Ein anderer Posten mit diesem Namen existiert bereits.';
            } else {
                $this->logger->error('Updating a grant item failed.', [
                    'event' => 'grant_item.update.failed',
                    'grant_item_id' => $id,
                    'exception' => $e,
                ]);
                $_SESSION['error'] = 'Der Posten konnte nicht gespeichert werden.';
            }
        }

        return $this->back($response);
    }

    /** @param array<string, string> $args */
    public function move(Request $request, Response $response, array $args): Response
    {
        $data = (array) $request->getParsedBody();
        $direction = InputValidator::asString($data['direction'] ?? null);
        if (!in_array($direction, ['up', 'down'], true)) {
            $_SESSION['error'] = 'Ungültige Richtung.';

            return $this->back($response);
        }

        try {
            $this->persistence->moveItem((int) $args['id'], $direction);
        } catch (ModelNotFoundException) {
            $_SESSION['error'] = 'Der Posten wurde nicht gefunden.';
        }

        return $this->back($response);
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];

        try {
            $this->persistence->deleteItem($id);
            $_SESSION['success'] = 'Posten gelöscht.';
        } catch (GrantItemInUseException $e) {
            $_SESSION['error'] = $e->getMessage();
        } catch (ModelNotFoundException) {
            $_SESSION['error'] = 'Der Posten wurde nicht gefunden. Möglicherweise wurde er bereits gelöscht.';
        } catch (\Exception $e) {
            $this->logger->error('Deleting a grant item failed.', [
                'event' => 'grant_item.delete.failed',
                'grant_item_id' => $id,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Der Posten konnte nicht gelöscht werden.';
        }

        return $this->back($response);
    }

    /** @param array<string, string> $args */
    public function assignGroupItem(Request $request, Response $response, array $args): Response
    {
        $data = (array) $request->getParsedBody();
        $raw = InputValidator::asString($data['grant_item_id'] ?? null);
        $itemId = $raw === '' ? null : (int) $raw;

        try {
            $this->persistence->assignGroupItem((int) $args['id'], $itemId);
            $_SESSION['success'] = 'Zuordnung gespeichert.';
        } catch (GrantItemAssignmentException $e) {
            $_SESSION['error'] = $e->getMessage();
        } catch (ModelNotFoundException) {
            $_SESSION['error'] = 'Gruppe oder Posten wurde nicht gefunden.';
        }

        return $this->back($response);
    }

    /** Pflichtfeld und Länge; die Spalte grant_items.name fasst NAME_MAX Zeichen. */
    private function nameError(string $name): ?string
    {
        if ($name === '') {
            return 'Name ist ein Pflichtfeld.';
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            return 'Der Name ist zu lang (höchstens ' . self::NAME_MAX . ' Zeichen).';
        }

        return null;
    }

    private function name(Request $request): string
    {
        $data = (array) $request->getParsedBody();

        return trim(InputValidator::asString($data['name'] ?? null));
    }

    private function back(Response $response): Response
    {
        return $response->withHeader('Location', self::REDIRECT)->withStatus(302);
    }
}
