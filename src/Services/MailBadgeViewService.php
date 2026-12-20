<?php

declare(strict_types=1);

namespace App\Services;

use Psr\Log\LoggerInterface;

/**
 * Supplies the topbar mail badge to the view layer.
 *
 * Resolved on access instead of when Twig is constructed: global middleware can
 * build Twig before the route-level AuthMiddleware restored a remember-me login,
 * and a value computed that early describes an anonymous request - the badge then
 * disappeared for the rest of that request.
 */
class MailBadgeViewService
{
    /** @var array{unseen_count: int|null, external_webmail_url: string|null}|null */
    private ?array $resolved = null;

    private ?int $resolvedForUserId = null;

    private readonly UserMailAccountProvider $accounts;

    /**
     * Die Postfach-Zeile kommt vom gemeinsamen Anbieter, nicht aus einer eigenen
     * Abfrage. Hier stand `UserMailAccount::where(...)->first()`, und dieselbe
     * Zeile holte sich die MailBadgeRefreshMiddleware kurz davor schon einmal -
     * zwei identische Abfragen je angemeldetem Seitenaufruf (Review-Lauf 110).
     *
     * Der eigene Merker darunter bleibt: Er hält das fertige Ergebnis fest,
     * damit wiederholter Zugriff aus dem Template auch dann nichts mehr kostet,
     * wenn die Abfrage gescheitert ist und die Glocke leer bleibt.
     *
     * Ohne Argument - in den Tests, die diesen Dienst selbst bauen - liest diese
     * Instanz für sich allein; richtig ist das Ergebnis in beiden Fällen, geteilt
     * wird es nur aus dem Container. Verdrahtet wird der Anbieter dort von Hand
     * und nicht per Autowiring: Die Reflexion überspringt einen Parameter mit
     * Ersatzwert, und dann läse dieser Dienst wieder für sich - also genau die
     * zweite Abfrage, die hier wegfällt. MailAccountProviderFeatureTest wacht
     * am gebauten Container darüber.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        ?UserMailAccountProvider $accounts = null
    ) {
        $this->accounts = $accounts ?? new UserMailAccountProvider();
    }

    /**
     * Badge state of the currently authenticated user.
     *
     * Memoized per user id so repeated template access costs one query, while a
     * login that arrives later in the same request still gets its own lookup.
     *
     * @return array{unseen_count: int|null, external_webmail_url: string|null}
     */
    public function forCurrentUser(): array
    {
        $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

        if ($this->resolved !== null && $this->resolvedForUserId === $userId) {
            return $this->resolved;
        }

        $badge = ['unseen_count' => null, 'external_webmail_url' => null];

        if ($userId !== null) {
            try {
                $account = $this->accounts->forCurrentUser();
                if ($account !== null && $account->imap_enabled && $account->mail_badge_enabled) {
                    $badge['unseen_count'] = (int) $account->mail_last_unseen_count;
                    $badge['external_webmail_url'] = $account->external_webmail_url ?: null;
                }
            } catch (\Throwable $exception) {
                // A mail-subsystem or schema problem must degrade the badge only,
                // never break rendering of every authenticated page.
                $this->logger->error('Mail badge view lookup failed.', [
                    'event' => 'mail_badge.view.failed',
                    'exception' => $exception,
                ]);
            }
        }

        $this->resolved = $badge;
        $this->resolvedForUserId = $userId;

        return $badge;
    }
}
