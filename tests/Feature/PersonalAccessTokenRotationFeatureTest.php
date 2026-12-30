<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CalendarSubscriptionToken;
use App\Models\User;
use App\Models\WebdavAccessToken;
use App\Services\CalendarSubscriptionService;
use App\Services\PersonalAccessTokenService;
use App\Services\WebdavAccessService;
use App\Util\PasswordHasher;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Unit\Bootstrap;

/**
 * Ein Erneuern, das scheitert, kostet niemanden sein vorhandenes Token.
 *
 * `rotateTokenForUser()` löschte erst und legte dann an. Scheiterte das Anlegen,
 * stand die Person ohne Token da: Das Tablet am Noten-Ordner und das Kalender-Abo
 * im Telefon hörten auf zu gehen, und zwar still - beides fragt ohne Anmeldung ab
 * und meldet nur 401 bzw. 404. Wiederherstellen ließ sich das nur durch ein neues
 * Token, das von Hand verteilt werden muss (Review-Lauf 120, Antwort 3a).
 *
 * Beide Wege gehen denselben Schritt, deshalb prüft der Test beide.
 */
final class PersonalAccessTokenRotationFeatureTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->user = User::create([
            'email' => 'token-' . bin2hex(random_bytes(6)) . '@example.test', // naming:ascii - E-Mail bleibt ASCII.
            'password' => PasswordHasher::hash('irrelevant'),
            'first_name' => 'Tilda',
            'last_name' => 'Tokenträgerin',
            'is_active' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Je Dienst: wie er heißt, sein Modell, und wie er mit fester Token-Quelle gebaut wird.
     *
     * @return array<string, array{0: callable(callable(): string): PersonalAccessTokenService, 1: class-string<CalendarSubscriptionToken|WebdavAccessToken>}>
     */
    public static function serviceProvider(): array
    {
        return [
            'Kalender-Abo' => [
                static fn (callable $tokens): PersonalAccessTokenService
                    => new CalendarSubscriptionService($tokens),
                CalendarSubscriptionToken::class,
            ],
            'Noten-Ordner' => [
                static fn (callable $tokens): PersonalAccessTokenService
                    => new WebdavAccessService(new NullLogger(), $tokens),
                WebdavAccessToken::class,
            ],
        ];
    }

    /**
     * @param callable(callable(): string): PersonalAccessTokenService $build
     * @param class-string<CalendarSubscriptionToken|WebdavAccessToken> $model
     */
    #[DataProvider('serviceProvider')]
    public function testRenewingReplacesTheOnlyTokenOfThatUser(
        callable $build,
        string $model
    ): void {
        $service = $build(static fn (): string => bin2hex(random_bytes(32)));

        $first = $service->rotateTokenForUser((int) $this->user->id);
        $second = $service->rotateTokenForUser((int) $this->user->id);

        $this->assertNotSame($first, $second, 'Das Erneuern muss einen neuen Wert liefern.');
        $this->assertSame(
            [PersonalAccessTokenService::hashToken($second)],
            $model::query()->where('user_id', $this->user->id)->pluck('token_hash')->all(),
            'Nach dem Erneuern steht genau eine Zeile da, und zwar mit dem neuen Hash.'
        );
    }

    /**
     * Scheitert das Anlegen, muss das Löschen mit zurückgenommen werden.
     *
     * Der Fehlschlag ist echt und nicht gestellt: `token_hash` trägt einen
     * eindeutigen Index, und die Token-Quelle liefert hier einen Wert, der schon
     * einer anderen Person gehört.
     *
     * @param callable(callable(): string): PersonalAccessTokenService $build
     * @param class-string<CalendarSubscriptionToken|WebdavAccessToken> $model
     */
    #[DataProvider('serviceProvider')]
    public function testAFailedRenewalLeavesTheExistingTokenInPlace(
        callable $build,
        string $model
    ): void {
        $existing = $build(static fn (): string => bin2hex(random_bytes(32)))
            ->rotateTokenForUser((int) $this->user->id);
        $existingHash = PersonalAccessTokenService::hashToken($existing);

        $taken = bin2hex(random_bytes(32));
        $stranger = User::create([
            'email' => 'fremd-' . bin2hex(random_bytes(6)) . '@example.test', // naming:ascii - E-Mail bleibt ASCII.
            'password' => PasswordHasher::hash('irrelevant'),
            'first_name' => 'Fremde',
            'last_name' => 'Person',
            'is_active' => 1,
        ]);
        $build(static fn (): string => $taken)->rotateTokenForUser((int) $stranger->id);

        try {
            $build(static fn (): string => $taken)->rotateTokenForUser((int) $this->user->id);
            $this->fail('Ein Token, das schon vergeben ist, darf nicht noch einmal angelegt werden.');
        } catch (QueryException) {
            // Erwartet: Der eindeutige Index weist das Anlegen ab.
        }

        $this->assertSame(
            [$existingHash],
            $model::query()->where('user_id', $this->user->id)->pluck('token_hash')->all(),
            'Das vorhandene Token muss den gescheiterten Versuch überleben.'
        );
    }
}
