<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Services\AttachmentStore;
use App\Services\Grants\GrantAttachmentFiles;
use App\Services\Grants\Portal\GrantPortalPackageService;
use App\Services\Grants\Portal\PortalImageNormalizer;
use App\Services\Grants\Portal\PortalPackagePlanner;
use App\Services\Grants\Portal\PortalSummaryRenderer;
use App\Services\Pdf\TcLibPdfAssemblerFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** Der echte Paketdienst fürs Förderportal, für Tests, die Controller von Hand bauen. */
trait PortalPackageFixture
{
    private function portalPackageService(?LoggerInterface $logger = null): GrantPortalPackageService
    {
        $logger ??= new NullLogger();
        $images = new PortalImageNormalizer();

        return new GrantPortalPackageService(
            new PortalPackagePlanner($images),
            new PortalSummaryRenderer(),
            $images,
            new GrantAttachmentFiles(AttachmentStore::fromEnvironment(), $logger),
            new TcLibPdfAssemblerFactory(),
            $logger,
            tempDirectory: self::portalTempDirectory()
        );
    }

    /**
     * Ein Temp-Verzeichnis je Testprozess: Im parallelen Lauf teilen sich die Prozesse /tmp,
     * und die Prüfung auf liegengebliebene Arbeitsdateien sähe die der anderen.
     */
    private static function portalTempDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/portal-test-' . (getenv('TEST_TOKEN') ?: '0');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Temp-Verzeichnis für die Paket-Tests fehlt: ' . $directory);
        }

        return $directory;
    }

    /** @return list<string> */
    private static function portalWorkFiles(): array
    {
        return glob(self::portalTempDirectory() . '/grant-portal-*') ?: [];
    }
}
