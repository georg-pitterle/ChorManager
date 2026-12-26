<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\OidcAccessToken;
use App\Models\OidcAuthCode;
use App\Models\User;
use App\Services\Oidc\AccessTokenService;
use App\Services\Oidc\AuthorizationCodeService;
use App\Services\Oidc\OidcClientService;
use App\Util\PasswordHasher;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Ein Zugriffstoken öffnet genau die Anmeldung, für die es ausgestellt wurde, und keine
 * erfundene Zeichenkette öffnet irgendeine.
 *
 * Mit einem festen Wert statt des Hashes galt jedes beliebige Token, und die ganze Suite
 * blieb grün: Sie löste immer nur das eine, eben ausgestellte Token wieder auf.
 */
final class OidcAccessTokenServiceFeatureTest extends TestCase
{
    private const REDIRECT_URI = 'https://cloud.example.org/apps/user_oidc/code';

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    private function user(): User
    {
        return User::create([
            'email' => 'token-' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'first_name' => 'Toni',
            'last_name' => 'Token',
            'is_active' => 1,
        ]);
    }

    private function tokenFor(User $user): string
    {
        $client = (new OidcClientService())->createClient('Nextcloud', [self::REDIRECT_URI])['client'];
        $code = (new AuthorizationCodeService())
            ->issue($client, (int) $user->id, self::REDIRECT_URI, 'openid', null, 'egal');

        return (new AccessTokenService())->issueForCode(
            OidcAuthCode::where('code_hash', AuthorizationCodeService::hashCode($code))->firstOrFail()
        );
    }

    public function testEachTokenOpensOnlyItsOwnLogin(): void
    {
        $first = $this->user();
        $second = $this->user();
        $firstToken = $this->tokenFor($first);
        $secondToken = $this->tokenFor($second);
        $service = new AccessTokenService();

        $this->assertSame((int) $first->id, (int) $service->resolve($firstToken)?->user_id);
        $this->assertSame((int) $second->id, (int) $service->resolve($secondToken)?->user_id);
    }

    public function testAnInventedTokenOpensNothing(): void
    {
        $this->tokenFor($this->user());

        $this->assertNull((new AccessTokenService())->resolve(bin2hex(random_bytes(32))));
    }

    public function testTheTokenIsNotStoredInClearText(): void
    {
        $user = $this->user();
        $token = $this->tokenFor($user);

        $stored = OidcAccessToken::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(hash('sha256', $token), $stored->token_hash);
    }

    public function testAnExpiredTokenOpensNothing(): void
    {
        $user = $this->user();
        $token = $this->tokenFor($user);
        OidcAccessToken::where('user_id', $user->id)->update(['expires_at' => date('Y-m-d H:i:s', time() - 60)]);

        $this->assertNull((new AccessTokenService())->resolve($token));
    }

    /** Einen Tag nach dem Ablauf verschwinden Code und Token, frisch abgelaufene bleiben. */
    public function testOnlyLongExpiredGrantsAreCleared(): void
    {
        $old = $this->user();
        $recent = $this->user();
        foreach ([[$old, 90000], [$recent, 3600]] as [$user, $age]) {
            $this->tokenFor($user);
            $expired = ['expires_at' => date('Y-m-d H:i:s', time() - $age)];
            OidcAccessToken::where('user_id', $user->id)->update($expired);
            OidcAuthCode::where('user_id', $user->id)->update($expired);
        }

        (new AuthorizationCodeService())->clearExpired();

        $this->assertSame(0, OidcAccessToken::where('user_id', $old->id)->count());
        $this->assertSame(0, OidcAuthCode::where('user_id', $old->id)->count());
        $this->assertSame(1, OidcAccessToken::where('user_id', $recent->id)->count());
        $this->assertSame(1, OidcAuthCode::where('user_id', $recent->id)->count());
    }
}
