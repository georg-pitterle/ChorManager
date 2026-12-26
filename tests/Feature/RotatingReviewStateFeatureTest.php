<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Der Zählerstand des rotierenden Code-Reviews.
 *
 * Der Abschnitt hängt an der Lauf-Nummer, nicht am Datum: Ein ausgefallener Tag
 * oder ein zusätzlicher Handlauf darf die Reihenfolge nicht verschieben. Und der
 * Zähler muss sich fortschreiben lassen, ohne dass jemand danebensitzt - genau
 * deshalb liegt das Fortschreiben in einem Skript und nicht im Datei-Werkzeug
 * des Agenten, das dabei wiederholt an einer Rückfrage hängen blieb.
 */
final class RotatingReviewStateFeatureTest extends TestCase
{
    private string $statePath;
    private string $repositoryPath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->statePath = sys_get_temp_dir() . '/rotating-review-state-'
            . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->statePath)) {
            unlink($this->statePath);
        }
        if ($this->repositoryPath !== '') {
            exec('rm -rf ' . escapeshellarg($this->repositoryPath));
        }

        parent::tearDown();
    }

    /**
     * Ohne Datei beginnt die Reihe bei Lauf 0 und damit beim ersten Abschnitt.
     */
    public function testAMissingStateFileStartsAtTheFirstSection(): void
    {
        $this->assertSame('src/Controllers', trim($this->invoke('section')));
    }

    public function testAdvanceBooksTheCompletedRunAndRaisesTheCounter(): void
    {
        $this->writeState(8, ['src/Controllers', 'src/Services', 'src/Models']);

        $this->invoke('advance');
        $state = $this->readState();

        $this->assertSame(9, $state['runNumber']);
        $this->assertSame(8, $state['lastRun']['runNumber']);
        $this->assertSame(2, $state['lastRun']['sectionIndex']);
        $this->assertSame('src/Models', $state['lastRun']['section']);
    }

    /**
     * Drei Abschnitte, drei Läufe - danach beginnt die Reihe von vorn, ohne
     * dass irgendwo ein Sonderfall stünde.
     *
     * Bewusst eine kurze Liste: Jeder Aufruf startet einen PHP-Prozess, und der
     * Umbruch hängt nicht an der Länge der Liste.
     */
    public function testTheRotationWrapsAroundWithoutSkippingASection(): void
    {
        $sections = ['src/Controllers', 'src/Services', 'src/Models'];
        $this->writeState(0, $sections);

        $seen = [];
        for ($run = 0; $run < 5; $run++) {
            $seen[] = trim($this->invoke('section'));
            $this->invoke('advance');
        }

        $this->assertSame($sections, array_slice($seen, 0, 3));
        $this->assertSame(['src/Controllers', 'src/Services'], array_slice($seen, 3));
    }

    /**
     * Die Abschnittsliste steht in der Datei. Wird sie dort geändert, richtet
     * sich die Reihe danach - die Vorgabe im Skript ist nur der Anfangsbestand.
     */
    public function testAShortenedSectionListIsHonoured(): void
    {
        $this->writeState(3, ['src/Services', 'db/migrations']);

        // 3 mod 2 = 1 - bei zwei Abschnitten wechselt die Reihe jeden Lauf.
        $this->assertSame('db/migrations', trim($this->invoke('section')));

        $this->writeState(4, ['src/Services', 'db/migrations']);
        $this->assertSame('src/Services', trim($this->invoke('section')));
    }

    /**
     * Die Datei bleibt maschinenlesbar und trägt LF - sie liegt im Repository.
     */
    public function testTheWrittenFileStaysValidJsonWithUnixLineEndings(): void
    {
        $this->writeState(1, ['src/Controllers', 'src/Services']);
        $this->invoke('advance');

        $raw = (string) file_get_contents($this->statePath);

        $this->assertStringNotContainsString("\r", $raw);
        $this->assertStringEndsWith("\n", $raw);
        $this->assertIsArray(json_decode($raw, true));
    }

    public function testAnUnknownCommandFailsLoudly(): void
    {
        $exitCode = 0;
        $this->invoke('kaputt', $exitCode);

        $this->assertSame(1, $exitCode);
    }

    /**
     * Der Lauf prüft zuerst, was seit dem letzten Mal dazukam. Sein eigener Commit
     * trägt die Zustandsdatei und darf nicht darunter sein.
     */
    public function testCommitsListsOnlyForeignCommitsSinceTheLastRun(): void
    {
        $this->createRepository();
        $base = $this->commit('alt.txt', 'Alter Stand');
        $this->commit('.claude/rotating-review-state.json', 'Code-Review');
        $first = $this->commit('a.txt', 'Erstes Feature');
        $second = $this->commit('b.txt', 'Zweites Feature');
        $this->writeState(5, ['src/Models'], $base);

        $this->assertSame(
            $first . " Erstes Feature\n" . $second . ' Zweites Feature',
            $this->invoke('commits')
        );
    }

    /**
     * Der Bezugspunkt fehlt in Dateien von früher, oder ein Commit ist nach einem
     * Umschreiben der Historie weg. Dann zählt der letzte Lauf-Commit.
     */
    public function testCommitsFallsBackToTheLastCommitOfTheStateFile(): void
    {
        $this->createRepository();
        $this->commit('alt.txt', 'Alter Stand');
        $this->commit('.claude/rotating-review-state.json', 'Code-Review');
        $new = $this->commit('a.txt', 'Neues Feature');

        foreach ([null, str_repeat('0', 40)] as $recorded) {
            $this->writeState(5, ['src/Models'], $recorded);
            $this->assertSame($new . ' Neues Feature', $this->invoke('commits'));
        }
    }

    /**
     * Ein Klon mit --depth 1 kennt die neuen Commits nicht. Eine leere Liste hieße
     * dort "nichts Neues" - genau so liefen die Läufe monatelang daran vorbei.
     */
    public function testCommitsRefusesAShallowClone(): void
    {
        $this->createRepository();
        $this->commit('.claude/rotating-review-state.json', 'Code-Review');
        $this->commit('a.txt', 'Neues Feature');
        $shallow = $this->repositoryPath . '/shallow';
        $this->git('clone -q --depth 1 ' . escapeshellarg('file://' . $this->repositoryPath) . ' ' . escapeshellarg($shallow));
        $this->writeState(5, ['src/Models']);

        $exitCode = 0;
        $this->invoke('commits', $exitCode, $shallow);

        $this->assertSame(1, $exitCode);
    }

    /**
     * Verbucht wird der veröffentlichte Stand, nicht der eigene Arbeitscommit:
     * Der wird vor dem Push zusammengefasst und ist danach unauffindbar.
     */
    public function testAdvanceRecordsThePublishedCommit(): void
    {
        $this->createRepository();
        $published = $this->commit('a.txt', 'Neues Feature');
        $this->git('update-ref refs/remotes/origin/main ' . $published);
        $this->commit('b.txt', 'Zwischenstand des Laufs');
        $this->writeState(5, ['src/Models']);

        $this->invoke('advance');

        $this->assertSame($published, $this->readState()['lastRun']['commit']);
    }

    private function createRepository(): void
    {
        $this->repositoryPath = sys_get_temp_dir() . '/rotating-review-repository-' . bin2hex(random_bytes(6));
        mkdir($this->repositoryPath . '/.claude', 0755, true);
        $this->git('init -q');
    }

    private function commit(string $file, string $subject): string
    {
        file_put_contents($this->repositoryPath . '/' . $file, $subject . bin2hex(random_bytes(4)));
        $this->git('add ' . escapeshellarg($file));
        $this->git('-c user.name=Test -c user.email=test@example.org -c commit.gpgsign=false commit -q -m '
            . escapeshellarg($subject));

        return $this->git('rev-parse HEAD');
    }

    private function git(string $arguments): string
    {
        $output = [];
        $status = 1;
        exec('git -C ' . escapeshellarg($this->repositoryPath) . ' ' . $arguments . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));

        return implode("\n", $output);
    }

    /**
     * @param list<string> $sections
     */
    private function writeState(int $runNumber, array $sections, ?string $commit = null): void
    {
        file_put_contents($this->statePath, (string) json_encode([
            'runNumber' => $runNumber,
            'lastRun' => ['commit' => $commit],
            'sections' => $sections,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function readState(): array
    {
        $decoded = json_decode((string) file_get_contents($this->statePath), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function invoke(string $command, ?int &$exitCode = null, ?string $repositoryPath = null): string
    {
        $script = dirname(__DIR__, 2) . '/bin/rotating_review_state.php';
        $invocation = sprintf(
            'ROTATING_REVIEW_STATE_PATH=%s ROTATING_REVIEW_REPOSITORY_PATH=%s %s %s %s 2>/dev/null',
            escapeshellarg($this->statePath),
            escapeshellarg($repositoryPath ?? $this->repositoryPath),
            escapeshellarg(PHP_BINARY),
            escapeshellarg($script),
            escapeshellarg($command)
        );

        $output = [];
        $status = 0;
        exec($invocation, $output, $status);
        $exitCode = $status;

        return implode("\n", $output);
    }
}
