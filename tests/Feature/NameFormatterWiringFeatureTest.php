<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\NameFormatterService;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;

final class NameFormatterWiringFeatureTest extends TestCase
{
    public function testPersonNameFilterRendersConfiguredOrder(): void
    {
        $formatter = new NameFormatterService(NameFormatterService::FORMAT_LAST_FIRST);
        $twig = new Environment(new ArrayLoader(['t' => '{{ person|person_name }}']));
        $twig->addFilter(new TwigFilter(
            'person_name',
            static fn (mixed $person): string => $formatter->formatPerson($person)
        ));

        $rendered = $twig->render('t', [
            'person' => ['first_name' => 'Anna', 'last_name' => 'Müller'],
        ]);

        $this->assertSame('Müller, Anna', $rendered);
    }
}
