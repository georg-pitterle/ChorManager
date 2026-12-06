<?php

declare(strict_types=1);

namespace App\Util;

use Psr\Http\Message\ResponseInterface as Response;

/**
 * Darf diese Antwort aufbewahrt werden?
 *
 * Die Frage stellen zwei Stellen, und bei beiden hängt derselbe CSRF-Token
 * daran: Die CsrfMiddleware nennt ihn der Seite im Antwortkopf, der
 * HtmlFormCsrfInjectorMiddleware schreibt ihn in jedes Formular im Rumpf. Darf
 * die Antwort aufbewahrt werden, darf keiner der beiden hinein.
 *
 * Zwei Wege führen von einer aufbewahrten Antwort zurück:
 *
 * - Ein gemeinsamer Zwischenspeicher - Reverse Proxy, CDN - darf eine
 *   `public`-Antwort samt Kopfzeilen aufbewahren und dem nächsten Abruf
 *   ausliefern. Dann kennt eine fremde Person den Token einer anderen Sitzung,
 *   und genau damit lässt sich die Fälschungs-Sperre aushebeln, gegen die er
 *   schützt. Das deckte die Prüfung in der CsrfMiddleware schon seit Lauf 61.
 * - Der Zwischenspeicher des aufrufenden Browsers behält eine
 *   `private`-Antwort mit Dauer genauso samt Kopfzeilen, nur auf dessen Platte.
 *   Zwei Routen weisen sich so aus: die Hilfe-Bilder
 *   (`private, max-age=86400`) und das Logo (`private, max-age=300`). Weil
 *   alles andere `no-store` trägt, lag der Token damit als einziges überhaupt
 *   auf der Platte - und public/js/csrf-token-sync.js übernimmt ihn aus
 *   **jeder** fetch-Antwort in Seite und Formulare. Holte künftig ein fetch
 *   eine dieser Routen und der Browser lieferte sie aus seinem
 *   Zwischenspeicher, überschriebe die Seite ihren gültigen Token mit dem
 *   alten, und der nächste POST endete in "Ungültiger CSRF-Token". Heute holt
 *   kein fetch eine solche Route; die Prüfung nimmt der nächsten Änderung die
 *   Falle weg (Lauf 68).
 *
 * Verloren geht nichts: Was eine Dauer nennt, ist heute ein Bild - kein
 * Formular, das seinen Token nachziehen müsste. Alles andere behält ihn, und
 * das ist der Regelfall: Ohne eigene Angabe setzt die SecurityHeadersMiddleware
 * `no-store`, und die hängt außerhalb der beiden Aufrufer - dort steht dann noch
 * gar kein `Cache-Control`.
 *
 * Steht hier und nicht in der Middleware, weil die zweite Stelle sie bis
 * Review-Lauf 96 nicht hatte: Der Einschub in den Rumpf ist der gefährlichere
 * der beiden Wege - ein aufbewahrtes Formular trägt den Token auch ohne
 * mitlaufendes Skript - und war als einziger ungeprüft.
 */
final class ResponseStorage
{
    public static function mayBeStored(Response $response): bool
    {
        $cacheControl = strtolower($response->getHeaderLine('Cache-Control'));

        if ($cacheControl === '' || str_contains($cacheControl, 'no-store')) {
            return false;
        }

        if (str_contains($cacheControl, 'public')) {
            return true;
        }

        // Eine Dauer von 0 ist keine Aufbewahrung.
        return (bool) preg_match('/\b(?:s-maxage|max-age)\s*=\s*[1-9]\d*/', $cacheControl);
    }
}
