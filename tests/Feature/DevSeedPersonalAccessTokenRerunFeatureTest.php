<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CalendarSubscriptionToken;
use App\Models\User;
use App\Models\WebdavAccessToken;
use App\Services\CalendarSubscriptionService;
use App\Services\DevSeedService;
use App\Services\WebdavAccessService;
use App\Util\PasswordHasher;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Unit\Bootstrap;

/**
 * `dev_seed.php --mode=append` läuft auf einem schon befüllten Bestand.
 *
 * Kalender-Abo und Noten-Ordner legten dort jedes Mal eine weitere Zeile für
 * dieselbe Person an. Das fiel nicht auf, solange `user_id` nur einen gewöhnlichen
 * Index trug - der Bestand wuchs still, und mit ihm galten mehrere Token
 * nebeneinander, obwohl die ganze Mechanik auf "je Person genau eine Zeile" beruht
 * (`PersonalAccessTokenService`). Seit 20261231040000 ist der Index eindeutig, und
 * der zweite Lauf brach ab - samt dem ganzen Seed, weil er in einer Transaktion
 * steckt. Dieselbe Lage wie beim OIDC-Client (DevSeedOidcRerunFeatureTest).
 *
 * Der Seed geht deshalb über `rotateTokenForUser()` der beiden Dienste statt über
 * ein eigenes `create()`: Dort steht das Erneuern, und es ersetzt die vorhandene
 * Zeile, statt eine zweite daneben zu legen.
 */
final class DevSeedPersonalAccessTokenRerunFeatureTest extends TestCase
{
    private User $first;
    private User $second;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->first = $this->makeUser();
        $this->second = $this->makeUser();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testASecondRunKeepsOneCalendarSubscriptionPerUser(): void
    {
        $seed = $this->seedService();

        $this->invoke($seed, 'seedCalendarSubscriptionTokens');
        $this->invoke($seed, 'seedCalendarSubscriptionTokens');

        foreach ([$this->first, $this->second] as $user) {
            self::assertSame(
                1,
                CalendarSubscriptionToken::query()->where('user_id', $user->id)->count(),
                'Je Person darf genau ein Kalender-Abo stehen, auch nach dem zweiten Lauf.'
            );
        }
    }

    public function testASecondRunKeepsOneWebdavTokenPerUser(): void
    {
        $seed = $this->seedService();

        $this->invoke($seed, 'seedWebdavAccessTokens');
        $this->invoke($seed, 'seedWebdavAccessTokens');

        foreach ([$this->first, $this->second] as $user) {
            self::assertSame(
                1,
                WebdavAccessToken::query()->where('user_id', $user->id)->count(),
                'Je Person darf genau ein Noten-Ordner-Token stehen, auch nach dem zweiten Lauf.'
            );
        }
    }

    /**
     * Der Bericht nennt die Adresse bzw. das Zugangswort des zweiten Laufs, nicht
     * das des ersten. Ohne das stünde im Bericht ein Wert, der nach dem Erneuern
     * nichts mehr öffnet - und genau dieser Wert ist der einzige Zweck der Zeile:
     * Nur mit ihm lässt sich der Zugang im Dev ausprobieren.
     */
    public function testTheReportNamesTheTokenThatActuallyWorks(): void
    {
        $seed = $this->seedService();

        $this->invoke($seed, 'seedCalendarSubscriptionTokens');
        $this->invoke($seed, 'seedWebdavAccessTokens');
        $this->invoke($seed, 'seedCalendarSubscriptionTokens');
        $this->invoke($seed, 'seedWebdavAccessTokens');

        $report = $this->report($seed);

        $calendarToken = (string) preg_replace(
            '#^/events/export/(.*)\.ics$#',
            '$1',
            (string) $report['calendar_subscription']['url']
        );

        self::assertNotNull(
            CalendarSubscriptionToken::query()
                ->where('token_hash', CalendarSubscriptionService::hashToken($calendarToken))
                ->first(),
            'Die Abo-Adresse im Bericht gehört zu keiner Zeile mehr.'
        );

        self::assertNotNull(
            WebdavAccessToken::query()
                ->where('token_hash', WebdavAccessService::hashToken((string) $report['webdav']['token']))
                ->first(),
            'Das Zugangswort im Bericht gehört zu keiner Zeile mehr.'
        );
    }

    private function makeUser(): User
    {
        return User::create([
            'first_name' => 'Wieder',
            'last_name' => 'Holung',
            // naming:ascii - E-Mail-Adressen bleiben ASCII.
            'email' => 'seed.token.' . bin2hex(random_bytes(5)) . '@example.test',
            'password' => PasswordHasher::hash('Correct-Horse-8'),
            'is_active' => 1,
        ]);
    }

    private function seedService(): DevSeedService
    {
        $seed = (new ReflectionClass(DevSeedService::class))->newInstanceWithoutConstructor();
        $property = new \ReflectionProperty(DevSeedService::class, 'report');
        $property->setValue($seed, [
            'warnings' => [],
            'calendar_subscription' => [],
            'webdav' => [],
            'counts' => [
                'calendar_subscription_tokens' => 0,
                'webdav_access_tokens' => 0,
            ],
        ]);

        return $seed;
    }

    private function invoke(DevSeedService $seed, string $method): void
    {
        (new \ReflectionMethod(DevSeedService::class, $method))
            ->invoke($seed, [$this->first, $this->second]);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(DevSeedService $seed): array
    {
        return (new \ReflectionProperty(DevSeedService::class, 'report'))->getValue($seed);
    }
}
