<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Gemeinsamer Unterbau der Dienste, die einem Mitglied ein dauerhaftes
 * Zugangstoken geben - das Kalender-Abo und der Noten-Ordner.
 *
 * Beide stellen dasselbe aus: einen 32-Byte-Zufallswert in Hex-Schreibweise, der
 * statt des Kontopassworts in einem Gerät stehen bleibt. Gespeichert wird nur sein
 * SHA-256-Hash, deterministisch und ohne Salt - die Anmeldung muss die Zeile über
 * einen Index finden, und ein Wert mit 256 Bit Entropie ist kein Passwort und
 * damit nicht durchprobierbar. Je Person gibt es genau eine Zeile; ein Erneuern
 * verwirft die alte und sperrt damit jedes Gerät aus, auf dem noch das alte Token
 * steht. Das ist der Weg, ein verlorenes Tablet loszuwerden.
 *
 * Bis Review-Lauf 120 stand das alles zweimal da, in CalendarSubscriptionService
 * und in WebdavAccessService, und die Kommentare verwiesen sogar aufeinander
 * ("wie beim Kalenderabo") - ohne dass eine Änderung an der einen Stelle die
 * andere erreicht hätte. Das ist der Zugangspfad ohne Anmeldung; eine vergessene
 * Abschrift fällt dort niemandem auf, weil jede Fassung für sich richtig aussieht.
 *
 * Was hier **nicht** steht: wer durchkommt. Ob das Mitglied noch aktiv ist, ob die
 * Kennung zum Token passt und was der Zugang dann sehen darf, entscheidet jeder
 * Dienst für sich - diese Klasse kennt nur das Token.
 *
 * Nicht gemeint sind die Token mit anderer Bauart: FileShareService (je Link),
 * OfficeTokenService (je Datei und Person, mit Ablauf) und der Validator von
 * RememberLoginService (Paar aus Auswahl und Nachweis, mit Ablauf).
 *
 * @template TToken of Model
 */
abstract class PersonalAccessTokenService
{
    /**
     * Ein Token ist ein 32-Byte-Zufallswert in Hex-Schreibweise.
     *
     * `\z` statt `$`: `$` lässt in PCRE einen abschließenden Zeilenumbruch
     * durchgehen, "<64 Hex-Zeichen>\n" wäre damit ein gültiger Token.
     */
    public const TOKEN_PATTERN = '/^[a-f0-9]{64}\z/';

    /** @var Closure(): string */
    private Closure $tokenFactory;

    /**
     * Die Token-Quelle kommt von außen, wie die Uhr bei RateLimiterService: Nur so
     * lässt sich prüfen, was bei einem bereits vergebenen Wert passiert - der
     * eindeutige Index auf `token_hash` schlägt dann zu, und das vorhandene Token
     * muss den Fehlschlag überleben. Im Betrieb bleibt es bei `random_bytes()`.
     *
     * @param (callable(): string)|null $tokenFactory
     */
    public function __construct(?callable $tokenFactory = null)
    {
        $this->tokenFactory = $tokenFactory === null
            ? static fn (): string => bin2hex(random_bytes(32))
            : Closure::fromCallable($tokenFactory);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Erzeugt ein neues Token und verwirft ein vorhandenes. Der zurückgegebene
     * Klartext ist die einzige Gelegenheit, ihn anzuzeigen; danach steht in der
     * Datenbank nur noch der Hash.
     *
     * Löschen und Anlegen stehen in einer Transaktion. Ohne sie kostete ein
     * gescheitertes Anlegen der Person ihr vorhandenes Token: Das Alte war weg,
     * ein Neues gab es nicht, und beide Zugänge antworten ohne Anmeldung nur mit
     * 401 bzw. 404 - niemand erführe, woran es liegt (Review-Lauf 120).
     */
    public function rotateTokenForUser(int $userId): string
    {
        $token = ($this->tokenFactory)();

        Capsule::connection()->transaction(function () use ($userId, $token): void {
            $this->query()->where('user_id', $userId)->delete();
            $this->query()->create($this->newRowAttributes($userId, self::hashToken($token)));
        });

        return $token;
    }

    public function hasTokenForUser(int $userId): bool
    {
        return $this->query()->where('user_id', $userId)->exists();
    }

    /**
     * Die Zeile zu einem Klartext-Token, oder null - auch wenn der Wert schon von
     * der Form her keiner sein kann. Die Abfrage bleibt dem Aufrufer erspart.
     *
     * @return TToken|null
     */
    protected function rowForToken(string $token): ?Model
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        return $this->query()->where('token_hash', self::hashToken($token))->first();
    }

    /**
     * Die Abfrage auf die Tabelle dieses Dienstes.
     *
     * @return Builder<TToken>
     */
    abstract protected function query(): Builder;

    /**
     * Die Spalten einer frischen Zeile. Wer mehr braucht, erweitert das hier.
     *
     * @return array<string, mixed>
     */
    protected function newRowAttributes(int $userId, string $tokenHash): array
    {
        return [
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'created_at' => date('Y-m-d H:i:s'),
        ];
    }
}
