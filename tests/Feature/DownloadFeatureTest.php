<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\DownloadController;
use App\Util\DownloadFileName;
use PHPUnit\Framework\TestCase;

class DownloadFeatureTest extends TestCase
{
    public function testDownloadStructureExists(): void
    {
        // Ausliefern kann nur noch AttachmentController. Bleiben diese Methoden
        // stehen, gibt es wieder zwei Wege an dieselbe Datei - mit zwei
        // Rechteprüfungen, die auseinanderlaufen können.
        $this->assertFalse(method_exists(DownloadController::class, 'downloadAttachment'));
        $this->assertFalse(method_exists(DownloadController::class, 'streamAttachment'));

        $routesContent = file_get_contents(dirname(__DIR__) . '/../src/Routes.php');
        $this->assertIsString($routesContent);
        $this->assertStringContainsString("'/downloads'", $routesContent);
        $this->assertStringNotContainsString('/downloads/attachments/', $routesContent);

        $this->assertTrue(file_exists(dirname(__DIR__) . '/../templates/songs/downloads.twig'));
    }

    public function testNormalizeFileNameStripsUnsafeCharacters(): void
    {
        $name = DownloadFileName::sanitize(" bad\n\r\"\\/name.mp3 ");
        $this->assertSame('bad_____name.mp3', $name);

        $fallback = DownloadFileName::sanitize("\n\r\"\\/");
        $this->assertSame('_____', $fallback);
    }
}
