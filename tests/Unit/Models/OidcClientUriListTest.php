<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\OidcClient;
use PHPUnit\Framework\TestCase;

/**
 * Die Rücksprungadressen eines Clients kommen als Liste echter Zeichenketten
 * zurück - oder gar nicht.
 *
 * Verglichen wird die Rücksprungadresse immer vollständig und genau
 * (`OidcClientService`); die Liste ist damit eine Erlaubnisliste, und was darin
 * steht, entscheidet, wohin ein frisch ausgestellter Code gehen darf. Ein
 * Eintrag, der keine Zeichenkette ist, hat darin nichts zu suchen: Vorher
 * machte `array_map('strval', ...)` aus einem verschachtelten Eintrag die
 * Zeichenkette "Array" - samt PHP-Warnung aus der Modellschicht - und schrieb
 * damit einen Wert in die Erlaubnisliste, den niemand eingetragen hat.
 *
 * Geschrieben wird die Spalte nur über `encodeUriList()`, der Fall entsteht
 * also nicht aus der Anwendung heraus, sondern aus einer von Hand geänderten
 * Zeile. Gerade dann soll die Antwort die Liste verkleinern und nicht einen
 * erfundenen Eintrag hinzufügen.
 */
final class OidcClientUriListTest extends TestCase
{
    public function testEineListeAusZeichenkettenBleibtWieSieIst(): void
    {
        $client = new OidcClient();
        $client->redirect_uris = OidcClient::encodeUriList([
            'https://wolke.example.test/apps/oidc/back',
            'https://wolke.example.test/zweiter/weg',
        ]);

        self::assertSame(
            [
                'https://wolke.example.test/apps/oidc/back',
                'https://wolke.example.test/zweiter/weg',
            ],
            $client->redirectUris()
        );
    }

    public function testTrennzeichenBleibenUnmaskiert(): void
    {
        self::assertSame(
            '["https:\/\/a.example.test"]',
            json_encode(['https://a.example.test']),
            'Vorbedingung: json_encode maskiert den Trenner ohne Flag.'
        );
        self::assertSame(
            '["https://a.example.test"]',
            OidcClient::encodeUriList(['https://a.example.test'])
        );
    }

    public function testEinEintragOhneZeichenketteWirdNichtZuArray(): void
    {
        $client = new OidcClient();
        $client->redirect_uris = '["https://gut.example.test",["https://verschachtelt.example.test"],null,{"a":"b"}]';

        self::assertSame(['https://gut.example.test'], $client->redirectUris());
    }

    public function testEinLeererOderUnbrauchbarerWertErgibtEineLeereListe(): void
    {
        $client = new OidcClient();

        $client->redirect_uris = null;
        self::assertSame([], $client->redirectUris());

        $client->redirect_uris = '';
        self::assertSame([], $client->redirectUris());

        $client->redirect_uris = 'kein json';
        self::assertSame([], $client->redirectUris());

        // Gültiges JSON, aber keine Liste: eine einzelne Zeichenkette ist keine
        // Erlaubnisliste und wird auch nicht zu einer.
        $client->redirect_uris = '"https://einzeln.example.test"';
        self::assertSame([], $client->redirectUris());
    }

    public function testAbmeldeadressenNutzenDieselbeRegel(): void
    {
        $client = new OidcClient();
        $client->post_logout_redirect_uris = '["https://gut.example.test",["tief"]]';

        self::assertSame(['https://gut.example.test'], $client->postLogoutRedirectUris());
    }
}
