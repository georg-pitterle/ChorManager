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
            $logger
        );
    }
}
