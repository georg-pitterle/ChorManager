<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

/**
 * Die Protokollzeile einer Abweisung, `authz.denied`, ohne Antwort dazu. Für
 * Controller, die keine Seite ausliefern (AudiencePreviewController antwortet
 * mit JSON); alle anderen bekommen sie über AccessDenial.
 *
 * Erwartet von der benutzenden Klasse: `$this->logger`
 * (Psr\Log\LoggerInterface).
 */
trait AccessDenialLog
{
    /**
     * Nur die Protokollzeile, ohne eine Antwort zu bauen.
     *
     * Für die Abweisungen, die etwas anderes zurückgeben als die 403-Seite:
     * eine Flash-Meldung mit Rückleitung auf die Liste, eine JSON-Antwort, ein
     * Formular-Fragment. Welche Antwort die richtige ist, entscheidet der Weg;
     * dass die Abweisung im Protokoll steht, gilt für jeden
     * (AuthorizationFeedbackFeatureTest). Ohne diese Methode hing der
     * Ereignisname `authz.denied` an denyAccess(), und wer die Seite nicht
     * wollte, schrieb die Zeile selbst - oder gar nicht, wie zuvor der ganze
     * UserController.
     *
     * @param array<string, mixed> $context
     */
    private function logAccessDenied(array $context): void
    {
        $this->logger->info('Access denied.', ['event' => 'authz.denied'] + $context);
    }
}
