<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\WebdavAccessToken;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Der Zugang zum schreibgeschützten Noten-Ordner.
 *
 * Das Token ist das Passwort, das in einer Noten-App auf einem Tablet stehen
 * bleibt - nicht das Kontopasswort. Genau darin liegt der Sinn: Es lässt sich
 * einzeln erneuern, ohne die Anmeldung anzutasten, und es taugt zu nichts
 * anderem als zum Lesen der eigenen Noten.
 *
 * Bauart, Hashen und Erneuern stehen in PersonalAccessTokenService - dieselbe
 * Regel trug das Kalender-Abo bis Review-Lauf 120 ein zweites Mal. Hier steht
 * nur, was diesen Zugang ausmacht: die Prüfung des Basic-Auth-Kopfes und die
 * Spur, ob noch ein Gerät daran hängt.
 *
 * @extends PersonalAccessTokenService<WebdavAccessToken>
 */
class WebdavAccessService extends PersonalAccessTokenService
{
    /**
     * Ein eingehängter Ordner fragt für eine einzige Ansicht ein Dutzend Mal an.
     * Würde jeder Zugriff `last_used_at` schreiben, wäre der lesende Ordner die
     * schreibfreudigste Stelle der Anwendung. Die Spalte beantwortet nur die
     * Frage "hängt hier noch ein Gerät dran" - eine Stunde Auflösung genügt.
     */
    private const LAST_USED_REFRESH_SECONDS = 3600;

    private LoggerInterface $logger;

    /**
     * @param (callable(): string)|null $tokenFactory
     */
    public function __construct(LoggerInterface $logger = new NullLogger(), ?callable $tokenFactory = null)
    {
        parent::__construct($tokenFactory);
        $this->logger = $logger;
    }

    /**
     * Prüft die Zugangsdaten eines Basic-Auth-Kopfes.
     *
     * Die E-Mail wird mitgeprüft, obwohl das Token allein schon eindeutig ist:
     * Ein Klient, in dem versehentlich das Token einer anderen Person steht,
     * soll scheitern und nicht stillschweigend deren Noten laden.
     *
     * Archivierte Mitglieder kommen nicht durch - dieselbe Grenze wie beim
     * Kalender-Feed (EventController::exportCalendar). Sonst wäre der
     * Noten-Ordner der einzige Zugang, der ein Ausscheiden überdauert.
     */
    public function authenticate(string $email, string $token): ?User
    {
        $row = $this->rowForToken($token);
        if (!$row instanceof WebdavAccessToken) {
            $this->logger->info('WebDAV-Zugriff mit unbekanntem Token abgewiesen', [
                'event' => 'webdav.auth_failed',
                'reason' => 'unknown_token',
            ]);

            return null;
        }

        $user = User::find((int) $row->user_id);
        if (!$user instanceof User || !(bool) $user->is_active) {
            $this->logger->info('WebDAV-Zugriff eines gesperrten Zugangs abgewiesen', [
                'event' => 'webdav.auth_failed',
                'reason' => 'inactive_user',
                'user_id' => (int) $row->user_id,
            ]);

            return null;
        }

        if (strcasecmp(trim($email), trim((string) $user->email)) !== 0) {
            $this->logger->info('WebDAV-Zugriff mit nicht passender Kennung abgewiesen', [
                'event' => 'webdav.auth_failed',
                'reason' => 'email_mismatch',
                'user_id' => (int) $user->id,
            ]);

            return null;
        }

        $this->touch($row);

        return $user;
    }

    /** @return Builder<WebdavAccessToken> */
    protected function query(): Builder
    {
        return WebdavAccessToken::query();
    }

    /**
     * Eine frische Zeile trägt zusätzlich die noch leere Spur der Nutzung.
     *
     * @return array<string, mixed>
     */
    protected function newRowAttributes(int $userId, string $tokenHash): array
    {
        return parent::newRowAttributes($userId, $tokenHash) + ['last_used_at' => null];
    }

    private function touch(WebdavAccessToken $row): void
    {
        $lastUsed = $row->last_used_at;
        $now = time();

        if ($lastUsed !== null && ($now - $lastUsed->getTimestamp()) < self::LAST_USED_REFRESH_SECONDS) {
            return;
        }

        $row->last_used_at = Carbon::createFromTimestamp($now, date_default_timezone_get());
        $row->save();
    }
}
