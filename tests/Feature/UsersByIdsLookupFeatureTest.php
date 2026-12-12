<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Queries\UserQuery;
use App\Services\NameFormatterService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * UserQuery::getUsersByIds() war die einzige Listenabfrage ohne Filter auf
 * `is_active`. Ihre beiden Aufrufstellen - die Empfängervorschau des Newsletters
 * und EventAudienceNotifier - lösen ihre Kennungen vorher selbst auf aktive
 * Mitglieder ein, am Verhalten ändert der Filter deshalb nichts. Eine dritte
 * Aufrufstelle könnte ihn aber vergessen, und dann stünde ein archiviertes
 * Mitglied in einem Mailversand. Dieselbe Grenze wie in findForSession() und
 * findForOidc(), die sie aus demselben Grund bekommen haben.
 *
 * Geprüft wird beides: dass ein archiviertes Mitglied auch dann draußen bleibt,
 * wenn seine Kennung ausdrücklich mitgegeben wird, und dass die aktiven neben
 * ihm vollständig und in der eingestellten Namensreihenfolge zurückkommen - ein
 * Filter, der zu viel wegnimmt, wäre die andere Hälfte des Fehlers.
 */
final class UsersByIdsLookupFeatureTest extends TestCase
{
    private UserQuery $query;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->query = new UserQuery(new NameFormatterService(NameFormatterService::FORMAT_LAST_FIRST));
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAnArchivedMemberStaysOutEvenWhenItsIdIsAskedFor(): void
    {
        $active = $this->makeUser('Aktiv', true);
        $archived = $this->makeUser('Archiviert', false);

        $found = $this->query->getUsersByIds([(int) $active->id, (int) $archived->id]);

        $this->assertSame(
            [(int) $active->id],
            $found->pluck('id')->map(static fn ($id): int => (int) $id)->all()
        );
    }

    public function testTheActiveMembersComeBackInTheConfiguredNameOrder(): void
    {
        $zweiter = $this->makeUser('Zweiter', true);
        $erster = $this->makeUser('Erster', true);

        $found = $this->query->getUsersByIds([(int) $zweiter->id, (int) $erster->id]);

        $this->assertSame(
            [(int) $erster->id, (int) $zweiter->id],
            $found->pluck('id')->map(static fn ($id): int => (int) $id)->all()
        );
    }

    private function makeUser(string $lastName, bool $active): User
    {
        return User::create([
            'first_name' => 'Listenperson',
            'last_name' => $lastName,
            'email' => 'users-by-ids-' . bin2hex(random_bytes(6)) . '@example.test',
            // Der Hash darf die Abfrageschicht nicht verlassen; dafür wacht
            // UserColumnExposureFeatureTest über die Spaltenauswahl.
            'password' => '$2y$12$shouldneverleavethequerylayer',
            'is_active' => $active ? 1 : 0,
        ]);
    }
}
