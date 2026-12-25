<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\JsonResponses;
use App\Models\AppSetting;
use App\Queries\RehearsalMaterialQuery;
use App\Services\AppSettingsProvider;
use App\Services\OfflineManifestBuilder;
use App\Services\OfflineShellAssets;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * "Offline üben": was das Gerät braucht, um Probenmaterial ohne Netz zu zeigen.
 */
class OfflineController
{
    use JsonResponses;

    public function __construct(
        private readonly RehearsalMaterialQuery $material,
        private readonly OfflineManifestBuilder $manifestBuilder,
        private readonly OfflineShellAssets $shell,
        private readonly AppSettingsProvider $appSettings,
        private readonly Twig $view
    ) {
    }

    public function page(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'offline.twig', [
            'styles' => $this->shell->styles(),
            'scripts' => $this->shell->scripts(),
        ]);
    }

    /**
     * Die Dateiliste der angemeldeten Person. Die Dateien selbst holt das Gerät über
     * /attachments/{id}, dort wird das Recht je Datei geprüft.
     */
    public function manifest(Request $request, Response $response): Response
    {
        $userId = (int) ($_SESSION['user_id'] ?? 0);

        $manifest = $this->manifestBuilder->build(
            $userId,
            $this->material->projectsForUser($userId),
            $this->material->voiceGroupNames()
        );
        $manifest['shell'] = [
            'version' => $this->shell->version(
                (string) $this->appSettings->text(AppSetting::KEY_APP_NAME, ''),
                (string) $this->appSettings->text(AppSetting::KEY_PRIMARY_COLOR, '')
            ),
            'urls' => $this->shell->urls(),
        ];

        return $this->jsonResponse($response, $manifest);
    }
}
