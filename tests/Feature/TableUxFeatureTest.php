<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

class TableUxFeatureTest extends TestCase
{
    public function testSearchKeepsRawInputAndDoesNotWriteBackWhileTyping(): void
    {
        $engineContent = file_get_contents(dirname(__DIR__) . '/../public/js/table-engine.js');

        $this->assertIsString($engineContent);
        // Die Eingabe wird nicht beim Tippen normalisiert (verschluckte Leerzeichen) ...
        $this->assertStringNotContainsString('state.searchQuery = normalizeText(searchInput.value)', $engineContent);
        $this->assertStringContainsString('state.searchQuery = searchInput.value;', $engineContent);
        // ... und wird nur dann ins Feld zurückgeschrieben, wenn es vom Zustand abweicht.
        $this->assertStringContainsString('if (searchInput.value !== state.searchQuery)', $engineContent);
    }

    public function testEngineShowsNoResultsRowAndNeverBuildsHtmlFromHeaderText(): void
    {
        $engineContent = file_get_contents(dirname(__DIR__) . '/../public/js/table-engine.js');

        $this->assertIsString($engineContent);
        $this->assertStringContainsString('Keine Treffer für', $engineContent);
        $this->assertStringContainsString('Filter zurücksetzen', $engineContent);
        // Sortierbezeichnungen stammen aus dem Tabellenkopf und gehen nie als HTML ins Panel.
        $this->assertStringNotContainsString("getSortLabel(sortSpec.key) + '</span>'", $engineContent);
    }

    public function testUsersManagePluginHasNoOwnResetButton(): void
    {
        $pluginContent = file_get_contents(
            dirname(__DIR__) . '/../public/js/table-plugins/users-manage-plugin.js'
        );

        $this->assertIsString($pluginContent);
        $this->assertStringNotContainsString('createResetControl', $pluginContent);
        $this->assertStringNotContainsString('Reset', $pluginContent);
    }

    public function testAllTableEngineContainersDeclareDefaultPageSize100(): void
    {
        $templates = [
            'templates/users/manage.twig',
            'templates/finances/index.twig',
            'templates/evaluations/index.twig',
            'templates/events/index.twig',
            // songs/downloads.twig nicht: Die Seite hat keine Tabelle mehr, sondern je Lied
            // eine Dateiliste (siehe DownloadsPageLayoutFeatureTest). Ebenso
            // sponsoring/dashboard.twig: kurze Arbeitslisten statt Tabellen.
            'templates/projects/index.twig',
            'templates/projects/members.twig',
            'templates/projects/tasks.twig',
            'templates/sponsoring/sponsors/index.twig',
        ];

        foreach ($templates as $template) {
            $content = file_get_contents(dirname(__DIR__) . '/../' . $template);
            $this->assertIsString($content, $template);
            $this->assertStringContainsString('data-default-page-size="100"', $content, $template);
            $this->assertStringContainsString('data-page-size-options="25,50,100,200"', $content, $template);
        }
    }

    public function testAllTableEngineContainersIncludeViewToggle(): void
    {
        $templates = [
            'templates/users/manage.twig',
            'templates/finances/index.twig',
            'templates/evaluations/index.twig',
            'templates/events/index.twig',
            'templates/projects/index.twig',
            'templates/projects/members.twig',
            'templates/projects/tasks.twig',
            'templates/sponsoring/sponsors/index.twig',
        ];

        foreach ($templates as $template) {
            $content = file_get_contents(dirname(__DIR__) . '/../' . $template);
            $this->assertIsString($content, $template);
            // View-toggle is now integrated in toolbar, NOT a separate include
            $this->assertStringNotContainsString('table_view_toggle.twig', $content, "Template $template should not include view-toggle separately anymore");
        }
    }

    public function testAllTableEngineContainersHaveDefaultSortKey(): void
    {
        $templates = [
            'templates/users/manage.twig',
            'templates/finances/index.twig',
            'templates/evaluations/index.twig',
            'templates/events/index.twig',
            'templates/projects/index.twig',
            'templates/projects/members.twig',
            'templates/projects/tasks.twig',
            'templates/sponsoring/sponsors/index.twig',
        ];

        foreach ($templates as $template) {
            $content = file_get_contents(dirname(__DIR__) . '/../' . $template);
            $this->assertIsString($content, $template);
            $this->assertStringContainsString('data-default-sort-key=', $content, "Table engine in $template must declare a data-default-sort-key attribute");
        }
    }

    public function testTableEngineSupportsPerColumnInitialSortDirection(): void
    {
        $engineContent = file_get_contents(dirname(__DIR__) . '/../public/js/table-engine.js');

        $this->assertIsString($engineContent);
        $this->assertStringContainsString(
            'const initialSortDir = normalizeSortDir(header.dataset.sortInitialDir);',
            $engineContent
        );
        $this->assertStringContainsString('nextSortColumns.push({ key: key, dir: initialSortDir });', $engineContent);
        $this->assertStringContainsString('setSortColumns([{ key: key, dir: initialSortDir }]);', $engineContent);
    }
}
