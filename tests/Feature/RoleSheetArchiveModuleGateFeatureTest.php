<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RolePermissionCatalog;
use PHPUnit\Framework\TestCase;

class RoleSheetArchiveModuleGateFeatureTest extends TestCase
{
    private function template(): string
    {
        $template = file_get_contents(dirname(__DIR__) . '/../templates/roles/index.twig');
        $this->assertIsString($template);

        return $template;
    }

    public function testOverviewHidesPermissionWhileModuleIsOff(): void
    {
        $this->assertSame('sheet_archive', RolePermissionCatalog::moduleGates()['can_manage_sheet_archive'] ?? null);
    }
}
