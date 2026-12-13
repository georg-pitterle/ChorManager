<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\MailQueueProcessingMiddleware;
use App\Services\Mailer;
use App\Util\AfterResponse;
use Closure;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use RuntimeException;

/**
 * Der Versanddienst wird erst innerhalb der abgesicherten Arbeit aufgelöst.
 *
 * MailQueueProcessingMiddleware hängt global und bekam `MailDeliveryService`
 * fertig übergeben. Dessen Bau zieht `Mailer` mit, und der baut im Konstruktor
 * einen PHPMailer samt `setFrom()` - bei eingeschaltetem Ausnahmemodus. Eine
 * unbrauchbare `SMTP_FROM_EMAIL` warf damit beim Bau der Middleware, also noch
 * vor jedem Controller: nicht nur der Mailversand lag flach, sondern jede
 * einzelne Seite endete mit 500.
 *
 * Die drei anderen nebenbei erledigten Arbeiten - Mail-Badge,
 * Anmelde-Erinnerung, Benachrichtigungs-Erinnerung - lösen ihren Dienst genau
 * deshalb über eine Fabrik auf. Diese Middleware war die letzte, die es nicht
 * tat. Ein Fehlschlag im Mail-Teilsystem darf den Mailversand kosten, nie die
 * ganze Anwendung.
 */
final class MailQueueProcessingMiddlewareLazyFeatureTest extends TestCase
{
    private function containerBuilder(): ContainerBuilder
    {
        $containerBuilder = new ContainerBuilder();

        $settings = require dirname(__DIR__, 2) . '/src/Settings.php';
        $settings($containerBuilder);

        $dependencies = require dirname(__DIR__, 2) . '/src/Dependencies.php';
        $dependencies($containerBuilder);

        return $containerBuilder;
    }

    public function testMiddlewareResolvesFromContainer(): void
    {
        $middleware = $this->containerBuilder()->build()->get(MailQueueProcessingMiddleware::class);

        $this->assertInstanceOf(MailQueueProcessingMiddleware::class, $middleware);
    }

    public function testResolvingTheMiddlewareDoesNotBuildTheMailer(): void
    {
        $containerBuilder = $this->containerBuilder();
        $containerBuilder->addDefinitions([
            Mailer::class => static function (): Mailer {
                throw new RuntimeException('Der Mailer darf beim Bau der Middleware nicht entstehen.');
            },
        ]);

        $middleware = $containerBuilder->build()->get(MailQueueProcessingMiddleware::class);

        $this->assertInstanceOf(MailQueueProcessingMiddleware::class, $middleware);
    }

    public function testDeliveryServiceIsInjectedAsFactory(): void
    {
        $constructor = (new ReflectionClass(MailQueueProcessingMiddleware::class))->getConstructor();
        $this->assertNotNull($constructor);

        $firstParameter = $constructor->getParameters()[0] ?? null;
        $this->assertNotNull($firstParameter);

        $type = $firstParameter->getType();
        $this->assertNotNull($type);
        $this->assertSame(Closure::class, (string) $type);
    }

    public function testFactoryIsNotInvokedWhileConstructingTheMiddleware(): void
    {
        $middleware = new MailQueueProcessingMiddleware(
            static function (): never {
                throw new RuntimeException('Versanddienst zu früh aufgelöst.');
            },
            new NullLogger(),
            new AfterResponse(static function (): void {
            }, false)
        );

        $this->assertInstanceOf(MailQueueProcessingMiddleware::class, $middleware);
    }
}
