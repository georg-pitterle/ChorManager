<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Einzige Quelle für die Status einer Sponsoring-Vereinbarung.
 *
 * Werte, Labels, Badge-Farben und die Auswertungsgruppen lagen vorher in fünf
 * Kopien nebeneinander (Controller, drei Templates, Tabellen-Plugin) und sind
 * dabei auseinandergelaufen. Wer einen Status ergänzt, ändert nur noch diese
 * Klasse und die Enum-Definition der Spalte `sponsorships.status`.
 */
final class SponsorshipStatus
{
    public const REQUESTED = 'requested';
    public const REMINDED  = 'reminded';
    public const ACCEPTED  = 'accepted';
    public const DECLINED  = 'declined';
    public const CLOSED    = 'closed';

    public const DEFAULT = self::REQUESTED;

    /**
     * Noch laufende Anfragen: sie bilden die Pipeline auf dem Dashboard.
     *
     * @var list<string>
     */
    public const OPEN = [self::REQUESTED, self::REMINDED];

    /**
     * Vorgänge, um die sich gerade jemand kümmern muss: laufende Anfragen und
     * Zusagen, deren Gegenleistungen noch ausstehen. Nur für sie ist eine
     * fehlende Zuständigkeit eine Lücke.
     *
     * @var list<string>
     */
    public const ONGOING = [self::REQUESTED, self::REMINDED, self::ACCEPTED];

    /**
     * Status, in denen ein Paket feststeht. Vorher ist offen, welches der
     * Sponsor wählt - ein Paket an einer offenen Anfrage las sich im ersten
     * Praxistest wie eine Zusage, deren Status niemand umgestellt hat.
     *
     * @var list<string>
     */
    public const WITH_PACKAGE = [self::ACCEPTED, self::CLOSED];

    /** @var array<string, string> */
    private const LABELS = [
        self::REQUESTED => 'Angefragt',
        self::REMINDED  => 'Nachgefragt',
        self::ACCEPTED  => 'Zusage',
        self::DECLINED  => 'Absage',
        self::CLOSED    => 'Abgeschlossen',
    ];

    /** @var array<string, string> */
    private const COLORS = [
        self::REQUESTED => 'secondary',
        self::REMINDED  => 'warning',
        self::ACCEPTED  => 'success',
        self::DECLINED  => 'danger',
        self::CLOSED    => 'dark',
    ];

    /**
     * Alle Status, in der Reihenfolge des Durchlaufs - und derselbe Satz, den
     * das ENUM der Spalte `sponsorships.status` zulässt.
     *
     * Als Konstante und nicht nur als `all()`: `Sponsorship::STATUSES` verweist
     * darauf, und ein Methodenaufruf ist in einem Konstanten-Initialisierer
     * nicht erlaubt. Ohne diesen Weg hätte das Modell die fünf Werte ein
     * zweites Mal aufzählen müssen, und genau das soll diese Klasse verhindern.
     *
     * @var list<string>
     */
    public const ALL = [
        self::REQUESTED,
        self::REMINDED,
        self::ACCEPTED,
        self::DECLINED,
        self::CLOSED,
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return self::ALL;
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return self::LABELS;
    }

    /**
     * @return array<string, string>
     */
    public static function colors(): array
    {
        return self::COLORS;
    }

    /**
     * Badge-Klassen je Status mit lesbarer Schrift - aus demselben Grund wie in
     * SponsorEngagementState::badgeClasses(): "Erinnert" stand mit `bg-warning`
     * weiß auf Gelb.
     *
     * @return array<string, string>
     */
    public static function badgeClasses(): array
    {
        $classes = [];
        foreach (self::COLORS as $status => $color) {
            $classes[$status] = 'text-bg-' . $color;
        }

        return $classes;
    }

    public static function isValid(string $status): bool
    {
        return isset(self::LABELS[$status]);
    }

    public static function allowsPackage(string $status): bool
    {
        return in_array($status, self::WITH_PACKAGE, true);
    }

    public static function label(?string $status): string
    {
        return self::LABELS[$status ?? ''] ?? 'Unbekannt';
    }

    public static function color(?string $status): string
    {
        return self::COLORS[$status ?? ''] ?? 'secondary';
    }

    /**
     * Auswahlliste für Formulare und Filter - Wert samt Beschriftung, damit
     * Templates und das Tabellen-Plugin dieselbe Reihenfolge zeigen.
     *
     * @return list<array{value: string, label: string, color: string}>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::LABELS as $value => $label) {
            $options[] = [
                'value' => $value,
                'label' => $label,
                'color' => self::COLORS[$value],
            ];
        }

        return $options;
    }
}
