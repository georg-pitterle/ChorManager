<?php

declare(strict_types=1);

namespace App\Util;

use App\Models\User;

/**
 * Formt die Besetzung eines Projekts für die Besetzungsansicht der Auswertungen:
 * nach Stimmgruppe und Teilstimme gegliedert, in der üblichen SATB-Reihenfolge.
 *
 * Die Gliederung stand bis zur Antwort auf Lauf 116 in
 * ProjectQuery::getProjectMembersGroupedByVoice(), also mitten in der
 * Abfrageschicht: Sammelschlüssel, Auflösung der Teilstimme über das Pivot und
 * zwei Sortierungen, die mit dem Laden nichts zu tun haben. Für genau diese Rolle
 * gibt es im Projekt schon ein Muster - RehearsalFileGroups::build() gliedert die
 * Dateien eines Lieds, VoiceGroupListRows baut die Zeilen einer Stimmgruppenliste
 * -, und daneben lädt die Abfrage jeweils nur. ProjectQuery war mit 455 Zeilen
 * zugleich mehr als doppelt so lang wie jede andere Abfrageklasse.
 *
 * Jedes Mitglied erscheint genau einmal: unter seiner ersten Stimmgruppe.
 *
 * Archivierte Mitglieder stehen mit in der Besetzung, gekennzeichnet über
 * `is_active` je Zeile. Sie herauszufiltern hieß, dass die Mitgliederpflege des
 * Projekts jemanden zeigte, den die Besetzung derselben Zuordnung verschwieg -
 * zwei Seiten, zwei Antworten auf dieselbe Frage.
 */
final class ProjectCastingGroups
{
    /**
     * Sammelschlüssel der Gruppierung für Mitglieder ohne Stimmgruppe bzw. ohne
     * Teilstimme. Der führende Unterstrich hält sie von echten Stimmgruppennamen
     * getrennt; die deutschen Überschriften dazu setzt das Template, der Schlüssel
     * selbst ist ein Bezeichner und bleibt englisch.
     */
    public const NO_VOICE_GROUP_KEY = '_no_voice_group';
    public const NO_SUB_VOICE_KEY = '_no_sub_voice';

    /**
     * @param iterable<User> $members Mitglieder mit `voiceGroups` (samt Pivot
     *                                  `sub_voice_id`) und `subVoices`
     * @return array<string, array<string, list<array<string, mixed>>>>
     */
    public static function build(iterable $members): array
    {
        $grouped = [];

        foreach ($members as $user) {
            // Die erste Stimmgruppe entscheidet über die Einordnung; ohne Stimmgruppe
            // bzw. ohne Teilstimme greifen die Sammelschlüssel von oben.
            $vgName = self::NO_VOICE_GROUP_KEY;
            $svName = self::NO_SUB_VOICE_KEY;

            // Die Relation sortiert nach voice_groups.id, "erste" ist damit eindeutig.
            $voiceGroup = $user->voiceGroups->first();
            if ($voiceGroup) {
                $vgName = $voiceGroup->name;
                // sub_voice_id steht in der Pivot-Tabelle user_voice_groups
                $subVoiceId = $voiceGroup->pivot->sub_voice_id;
                if ($subVoiceId) {
                    $subVoice = $user->subVoices->firstWhere('id', $subVoiceId);
                    if ($subVoice) {
                        $svName = $subVoice->name;
                    }
                }
            }

            if (!isset($grouped[$vgName])) {
                $grouped[$vgName] = [];
            }
            if (!isset($grouped[$vgName][$svName])) {
                $grouped[$vgName][$svName] = [];
            }
            // Die Vorlage liest ein flaches Array, kein Modell - deshalb wird hier nur
            // übernommen, was die Besetzungsansicht tatsächlich anzeigt.
            $grouped[$vgName][$svName][] = [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'voice_group_name' => $vgName !== self::NO_VOICE_GROUP_KEY ? $vgName : null,
                'sub_voice_name' => $svName !== self::NO_SUB_VOICE_KEY ? $svName : null,
                // Die Vorlage kennzeichnet archivierte Mitglieder damit.
                'is_active' => (bool) $user->is_active,
            ];
        }

        // Stimmgruppen in die übliche SATB-Reihenfolge, "ohne Stimmgruppe" zuletzt
        $grouped = VoiceGroupOrder::sortNameKeyedMap($grouped, [self::NO_VOICE_GROUP_KEY]);

        // Teilstimmen in derselben Reihenfolge wie überall sonst, der Sammelschlüssel
        // zuletzt. Vorher sortierte ksort() nach Bytefolge: Großbuchstaben vor
        // Kleinbuchstaben, Umlaute hinter dem Z - anders als jede Auflistung, die aus
        // der Datenbank kommt.
        return SubVoiceOrder::sortNestedSubVoiceLevel($grouped, [self::NO_SUB_VOICE_KEY]);
    }
}
