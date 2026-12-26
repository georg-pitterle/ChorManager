<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Mitgliederliste nach der Kritik vom Oktober 2026 (24/40).
 *
 * Die Befunde, die diese Tests festhalten: Das Archiv sah aus wie die aktive
 * Liste; für eine Aktion standen drei Wörter ("Deaktivieren", "archivieren",
 * "archivieren (deaktivieren)"); vor dem ersten Mitglied standen ein zweiter
 * Titel, ein ausgegrauter roter Knopf und doppelte Trefferzahlen; der Knopf für
 * die Einladung sendete sofort und stand direkt neben "Abbrechen".
 */
final class UserListLayoutFeatureTest extends TestCase
{
    private function template(string $path): string
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/templates/' . $path);
        $this->assertIsString($source);

        return $source;
    }

    public function testOneVerbForArchiving(): void
    {
        foreach (['users/manage.twig', 'partials/user_edit_form.twig'] as $path) {
            $twig = $this->template($path);

            $this->assertStringNotContainsString('Deaktivieren', $twig, $path);
            $this->assertStringNotContainsString('deaktivieren', $twig, $path);
        }
    }

    public function testTheEditDialogRendersCurrentAndPastProjectsApart(): void
    {
        $current = new \App\Models\Project(['name' => 'Laufendes Projekt', 'end_date' => '2099-06-30']);
        $current->id = 1;
        $open = new \App\Models\Project(['name' => 'Projekt ohne Ende']);
        $open->id = 2;
        $past = new \App\Models\Project(['name' => 'Altes Projekt', 'end_date' => '2020-06-30']);
        $past->id = 3;

        $user = new \App\Models\User(['first_name' => 'Ada', 'last_name' => 'Alt', 'email' => 'ada@example.test']);
        $user->id = 7;
        $user->project_ids = [3];
        $user->voice_group_ids = [];
        $user->voice_group_pivots = [];

        $twig = \Slim\Views\Twig::create(dirname(__DIR__, 2) . '/templates');
        $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
            'person_name',
            static fn (mixed $person): string => (new \App\Services\NameFormatterService())->formatPerson($person)
        ));
        $html = $twig->fetch('partials/user_edit_form.twig', [
            'user' => $user,
            'roles' => [],
            'voice_groups' => [],
            'sub_voices' => [],
            'projects' => new \Illuminate\Database\Eloquent\Collection([$current, $open, $past]),
            'can_edit_profile' => true,
            'can_edit_email' => true,
            'can_invite' => false,
            // Die Projekt-Kästchen hängen an genau der Antwort, die update() vor dem
            // Schreiben einholt (UserEditPolicy::canEditProjects()). Vorher las die
            // Vorlage `can_manage_project_members or can_edit_users` selbst.
            'can_edit_projects' => true,
            'edit_state' => [],
        ]);

        $details = $this->between($html, '<details class="past-projects', '</details>');
        $this->assertStringContainsString('Frühere Projekte (1)', $details);
        $this->assertStringContainsString('Altes Projekt', $details);
        $this->assertStringNotContainsString('Laufendes Projekt', $details);
        $this->assertStringNotContainsString('Projekt ohne Ende', $details);
        // Die frühere Teilnahme bleibt angekreuzt und wird mitgeschickt.
        $this->assertMatchesRegularExpression('/value="3"\s+id="proj_7_3"\s+checked/', $details);
        $this->assertSame(3, substr_count($html, 'name="projects[]"'));
    }

    public function testVoiceGroupsAreOneFlatListWithTheSystemTerm(): void
    {
        foreach (['users/manage.twig', 'partials/user_edit_form.twig'] as $path) {
            $twig = $this->template($path);

            $this->assertStringNotContainsString('Stimmengruppen', $twig, $path);
            $this->assertStringContainsString('Stimmgruppen', $twig, $path);
            // Kein Kasten im Dialog (One-Frame-Rule) und kein fetter Gruppenname.
            $this->assertStringNotContainsString('mb-2 p-2 border rounded bg-light', $twig, $path);
            $this->assertStringContainsString('class="voice-group-choice"', $twig, $path);
        }
    }

    public function testThePageLinksItsHelpTopicInBothViews(): void
    {
        $header = $this->between(
            $this->template('users/manage.twig'),
            '{% block page_header %}',
            '{% endblock page_header %}'
        );
        $actions = substr($header, (int) strpos($header, 'page-actions'));

        // Vor der Weiche Archiv/aktiv, damit der Link in beiden Ansichten steht.
        $this->assertLessThan(
            (int) strpos($actions, '{% if show_archived %}'),
            (int) strpos($actions, 'href="/help/members"')
        );
    }

    public function testFurtherRolesSitBehindADisclosureInBothDialogs(): void
    {
        foreach (['users/manage.twig', 'partials/user_edit_form.twig'] as $path) {
            $twig = $this->template($path);

            // Die Grundrolle steht offen; alles, was Rechte dazugibt, ist einen
            // bewussten Klick entfernt.
            $this->assertMatchesRegularExpression(
                '/<details class="further-roles"\{% if _further_open %\} open\{% endif %\}>\s*<summary>Weitere Rollen<\/summary>/',
                $twig,
                $path
            );
            $this->assertStringContainsString('Weitere Rollen geben zusätzliche Rechte in der App.', $twig, $path);
        }
    }

    public function testTheProjectFilterFindsMembersOutsideEveryRunningProject(): void
    {
        $twig = $this->template('users/manage.twig');

        // Wer in keinem laufenden Projekt ist, ist Kandidat fürs Archiv. Die Zeile
        // trägt dafür eine eigene Marke; die Auswahl gibt es nur, wenn auch die
        // Spalte "Laufendes Projekt" steht.
        $this->assertStringContainsString(
            '{% set project_filter_ids = project_filter_ids ~ (_current_projects is empty ? "none_running|" : "") %}',
            $twig
        );
        $this->assertLessThan(
            (int) strpos($twig, '{% set project_filter_ids = project_filter_ids ~ (_current_projects'),
            (int) strpos($twig, '{% set _current_projects = user.projects|filter(')
        );
        $this->assertStringContainsString('data-project-none-filter="{{ show_projects ? "1" : "0" }}"', $twig);
    }

    public function testGroupedViewOpensItsGroupsAndUsesATwoSidedSwitch(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/js/table-plugins/users-group-plugin.js');

        // Gemerkt werden die zugeklappten Gruppen; alles andere steht offen.
        // Vorher war alles zu, und die Liste schien nach dem Umschalten weg.
        $this->assertStringContainsString('var isVgOpen = !closedBlockIds.has(vgCollapseId);', $js);
        $this->assertStringContainsString("var LS_CLOSED_KEY = 'chorte.users.manage.accordionClosed';", $js);
        // Zwei Seiten statt eines Knopfs, der den jeweils anderen Zustand nannte.
        $this->assertStringContainsString("makeSide('Liste', false)", $js);
        $this->assertStringContainsString("makeSide('Nach Stimme', true)", $js);
        $this->assertStringNotContainsString("'Listenansicht'", $js);
    }

    public function testBulkButtonsAreLockedWhenTheyWouldAffectNobody(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/js/users.js');

        // Drei ausgewählt, alle drei nutzen die App: "Einladung senden" täte nichts.
        $this->assertStringContainsString('button.disabled = !texts || texts.archivable === 0;', $js);
        $this->assertStringContainsString('inviteButton.disabled = !texts || texts.invitable === 0;', $js);
    }

    public function testDialogCloseButtonsSpeakGerman(): void
    {
        foreach (['users/manage.twig', 'partials/user_edit_form.twig'] as $path) {
            $this->assertStringNotContainsString('aria-label="Close"', $this->template($path), $path);
        }
    }

    private function between(string $haystack, string $start, string $end): string
    {
        $from = strpos($haystack, $start);
        $this->assertNotFalse($from, 'Anfang nicht gefunden: ' . $start);
        $to = strpos($haystack, $end, $from + strlen($start));
        $this->assertNotFalse($to, 'Ende nicht gefunden: ' . $end);

        return substr($haystack, $from, $to - $from);
    }
}
