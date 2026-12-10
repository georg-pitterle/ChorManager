<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Setting;
use App\Util\NotificationType;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Unit\Bootstrap;

/**
 * Ein Einstellungs-Key wird an seinem Modell benannt, nicht an der Aufrufstelle
 * ausgeschrieben.
 *
 * Bis zur Nacharbeit zu Lauf 100 standen die Keys beider Tabellen nur als Prosa
 * im Klassenkommentar: `Setting` nannte seine drei Finanz-Keys so, `AppSetting`
 * seine vierzehn, und adressiert wurden sie als Zeichenketten in einundzwanzig
 * Dateien. Einer hatte eine Konstante, aber im Dienst
 * (`FinanceJournalService::CLOSED_UNTIL_KEY`) statt an der Tabelle.
 *
 * Warum das mehr als Ordnung ist: Weder `AppSetting::putText()` noch
 * `AppSetting::text()` kann einen unbekannten Key von einem leeren
 * unterscheiden. Ein Vertipper auf der Schreibseite legt also still eine zweite
 * Zeile an, und die Leseseite nimmt weiter ihren Ersatzwert - die Einstellung
 * sieht gespeichert aus und wirkt nicht. Genau diese Verwechslung von leer und
 * fehlend hat schon einmal die beiden Erinnerungen lautlos stillgelegt (siehe
 * `AppSetting::text()`).
 *
 * Geprüft wird über den Quelltext, weil genau die Schreibweise gemeint ist -
 * eine Reflexion sieht eine Zeichenkette im Methodenrumpf nicht.
 *
 * Die Vorlagen bleiben außen vor: Sie lesen die Twig-Global `app_settings` als
 * Zuordnung (`app_settings.app_name`), und Twig kommt an eine PHP-Konstante
 * nicht heran. Ebenfalls außen vor bleiben die Namen der Formularfelder in
 * `AppSettingController` (`$data['app_name']`) und die Schlüssel des von
 * `MailBranding::resolve()` gelieferten Arrays: Beide schreiben sich gleich,
 * sind aber kein Zugriff auf die Tabelle, sondern der Vertrag mit dem Formular
 * bzw. mit der Vorlage.
 */
final class SettingKeysAreNamedFeatureTest extends TestCase
{
    /**
     * Die Schreibweisen, mit denen eine Stelle wirklich auf einen Key zugreift.
     * Alles andere, was sich gleich schreibt, ist kein Zugriff.
     *
     * @var list<string>
     */
    private const KEY_ACCESS_PATTERNS = [
        "/AppSetting::(text|putText)\(\s*'/",
        "/AppSetting::(query\(\)->)?find\(\s*'/",
        "/Setting::(query\(\)->)?find\(\s*'/",
        "/->text\(\s*'(app_|log_|session_valid|mailqueue_|registration_reminder|name_display|primary_)/",
        "/'setting_key'\s*=>\s*'/",
        "/where\(\s*'setting_key'\s*,\s*'/",
        "/whereIn\(\s*'setting_key'\s*,\s*\[\s*'/",
    ];

    /** @var list<string> */
    private const OWNING_MODELS = ['src/Models/AppSetting.php', 'src/Models/Setting.php'];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public function testKeineStelleSchreibtEinenKeyAlsZeichenkette(): void
    {
        $offenders = [];

        foreach (self::phpFiles() as $relative => $file) {
            if (in_array($relative, self::OWNING_MODELS, true)) {
                continue;
            }

            foreach (file($file) ?: [] as $number => $line) {
                foreach (self::KEY_ACCESS_PATTERNS as $pattern) {
                    if (preg_match($pattern, $line) === 1) {
                        $offenders[] = sprintf('%s:%d %s', $relative, $number + 1, trim($line));
                        break;
                    }
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Ein Einstellungs-Key gehört als Konstante an sein Modell '
                . "(AppSetting::KEY_* bzw. Setting::KEY_*). Ausgeschrieben gefunden in:\n"
                . implode("\n", $offenders)
        );
    }

    /**
     * Jeder benannte Key wird auch benutzt. Eine Konstante, die nirgends mehr
     * vorkommt, nennt eine Einstellung, die es nicht mehr gibt - und eine
     * solche Liste führt den nächsten Leser in die Irre.
     */
    public function testJederBenannteKeyWirdAuchBenutzt(): void
    {
        $sources = '';
        foreach (self::phpFiles() as $relative => $file) {
            if (in_array($relative, self::OWNING_MODELS, true)) {
                continue;
            }

            $sources .= (string) file_get_contents($file);
        }

        $unused = [];

        foreach ([AppSetting::class, Setting::class] as $model) {
            $short = (new ReflectionClass($model))->getShortName();

            foreach ((new ReflectionClass($model))->getConstants() as $name => $value) {
                if (!str_starts_with($name, 'KEY_')) {
                    continue;
                }

                $qualified = $short . '::' . $name;

                if (!str_contains($sources, $qualified) && !str_contains($sources, 'self::' . $name)) {
                    $unused[] = $qualified . " ('" . $value . "')";
                }
            }
        }

        self::assertSame([], $unused, 'Benannt, aber nirgends benutzt: ' . implode(', ', $unused));
    }

    /**
     * Die Liste und die Einzelkonstanten dürfen nicht auseinanderlaufen: `KEYS`
     * ist der Maßstab, an dem die beiden Prüfungen darunter messen.
     */
    public function testDieListeNenntGenauDieBenanntenKeys(): void
    {
        foreach ([AppSetting::class, Setting::class] as $model) {
            $named = [];

            foreach ((new ReflectionClass($model))->getConstants() as $name => $value) {
                if (str_starts_with($name, 'KEY_')) {
                    $named[] = (string) $value;
                }
            }

            sort($named);
            $listed = $model::KEYS;
            sort($listed);

            self::assertSame($listed, $named, $model . '::KEYS weicht von den KEY_*-Konstanten ab.');
        }
    }

    /**
     * Was in der Datenbank steht, muss benannt sein. Eine Zeile, die kein Key
     * der Liste ist, kommt entweder aus einer Einstellung, die jemand vergessen
     * hat zu benennen, oder aus einem Vertipper - und beides sieht man nur hier.
     *
     * Die Schalter je Benachrichtigungs-Anlass kommen über denselben Erzeuger
     * dazu, aus dem die Anwendung sie bildet
     * (`NotificationType::settingKey()`). Sie einzeln aufzuzählen wäre die
     * Doppelung, die `AppSetting::KEYS` gerade abschafft.
     *
     * Geprüft wird nur `app_settings`, nicht `settings`: In einer gewachsenen
     * Installation kann dort eine Altzeile liegen - der Dev-Seed schrieb bis
     * zur Nacharbeit zu Lauf 100 ein `app_name` hinein, das nie gelesen wurde.
     * Ein Wächter darüber würde eine harmlose Altlast zu einem roten Testlauf
     * machen; die Schreibseite ist mit `Setting::KEY_*` abgedeckt.
     */
    public function testJedeGespeicherteZeileHatEinenBenanntenKey(): void
    {
        $allowed = AppSetting::KEYS;
        foreach (NotificationType::all() as $type) {
            $allowed[] = NotificationType::settingKey($type);
        }

        $stored = AppSetting::query()
            ->pluck('setting_key')
            ->map(static fn ($key): string => (string) $key)
            ->all();

        $unknown = array_values(array_diff($stored, $allowed));

        self::assertSame([], $unknown, sprintf(
            'app_settings führt Keys, die weder AppSetting::KEYS noch NotificationType::settingKey() nennt: %s',
            implode(', ', $unknown)
        ));
    }

    /**
     * @return array<string, string> relativer Pfad => absoluter Pfad
     */
    private static function phpFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::root() . '/src')
        );

        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if (is_file($path) && str_ends_with($path, '.php')) {
                $files[substr($path, strlen(self::root()) + 1)] = $path;
            }
        }

        self::assertGreaterThan(200, count($files), 'Es wurden kaum Quelldateien gefunden.');
        ksort($files);

        return $files;
    }
}
