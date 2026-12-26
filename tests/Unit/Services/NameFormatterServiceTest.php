<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\User;
use App\Services\NameFormatterService;
use PHPUnit\Framework\TestCase;

final class NameFormatterServiceTest extends TestCase
{
    public function testFormatsFirstNameFirstByDefault(): void
    {
        $service = new NameFormatterService();

        $this->assertSame('first_last', $service->getFormat());
        $this->assertSame('Anna Müller', $service->format('Anna', 'Müller'));
    }

    public function testFormatsLastNameFirstWhenConfigured(): void
    {
        $service = new NameFormatterService('last_first');

        $this->assertSame('Müller, Anna', $service->format('Anna', 'Müller'));
    }

    public function testFallsBackToDefaultForUnknownOrEmptyFormat(): void
    {
        $this->assertSame('first_last', NameFormatterService::normalizeFormat(null));
        $this->assertSame('first_last', NameFormatterService::normalizeFormat(''));
        $this->assertSame('first_last', NameFormatterService::normalizeFormat('kraut'));
        $this->assertSame('last_first', NameFormatterService::normalizeFormat(' LAST_FIRST '));
    }

    public function testHandlesMissingNameParts(): void
    {
        $service = new NameFormatterService('last_first');

        $this->assertSame('', $service->format(null, null));
        $this->assertSame('Anna', $service->format('Anna', ''));
        $this->assertSame('Müller', $service->format(null, 'Müller'));
    }

    public function testFormatsArraysAndObjects(): void
    {
        $service = new NameFormatterService('last_first');

        $this->assertSame(
            'Müller, Anna',
            $service->formatPerson(['first_name' => 'Anna', 'last_name' => 'Müller'])
        );
        $this->assertSame(
            'Müller, Anna',
            $service->formatPerson((object) ['first_name' => 'Anna', 'last_name' => 'Müller'])
        );
        $this->assertSame('', $service->formatPerson(null));
        $this->assertSame('', $service->formatPerson('Anna Müller'));
    }

    /**
     * Die Kennung steht als letzter Schlüssel dabei und bricht damit den
     * Gleichstand zweier Namensvettern; welche Reihenfolge davor steht, entscheidet
     * das eingestellte Format. Was daran hängt, hält
     * NameOrderTiebreakerFeatureTest fest.
     */
    public function testOrderColumnsFollowFormatAndEndWithTheIdTiebreaker(): void
    {
        $this->assertSame(
            ['first_name', 'last_name', 'id'],
            (new NameFormatterService('first_last'))->orderColumns()
        );
        $this->assertSame(
            ['last_name', 'first_name', 'id'],
            (new NameFormatterService('last_first'))->orderColumns()
        );
    }

    /**
     * applyNameOrder() hängt die Spalten in der eingestellten Reihenfolge an und
     * gibt dieselbe Abfrage zurück, damit sich der Aufruf verketten lässt.
     * Die Abfrage wird nur gebaut, nicht ausgeführt.
     */
    public function testApplyNameOrderAddsColumnsInConfiguredOrder(): void
    {
        $query = User::query();

        $returned = (new NameFormatterService('last_first'))->applyNameOrder($query);

        $this->assertSame(['last_name', 'first_name', 'id'], array_column($query->getQuery()->orders, 'column'));
        $this->assertSame($query, $returned);
    }

    public function testApplyNameOrderFollowsTheFirstLastFormat(): void
    {
        $query = User::query();

        (new NameFormatterService('first_last'))->applyNameOrder($query);

        $this->assertSame(['first_name', 'last_name', 'id'], array_column($query->getQuery()->orders, 'column'));
    }
}
