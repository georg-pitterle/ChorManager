<?php

declare(strict_types=1);

use App\Commands\MoveAttachmentsToDiskCommand;
use App\Util\RootPrivilegeDrop;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as Capsule;
use Symfony\Component\Console\Application;

// Lädt den Autoloader und setzt die App-Zeitzone; ohne das liefe das Skript in UTC.
require __DIR__ . '/bootstrap_cli.php';

// Die abgelegten Dateien müssen der Web-App gehören. Als root (docker exec ohne
// -u) gestartet, wechselt der Befehl deshalb vor allem anderen auf den
// Benutzer von PHP-FPM - wie bin/create_backup.php.
RootPrivilegeDrop::enforceForCli();

$containerBuilder = new ContainerBuilder();
$settings = require __DIR__ . '/../src/Settings.php';
$settings($containerBuilder);

$dependencies = require __DIR__ . '/../src/Dependencies.php';
$dependencies($containerBuilder);

$container = $containerBuilder->build();
$container->get(Capsule::class);

$application = new Application('ChorManager Anhänge');
$application->addCommand($container->get(MoveAttachmentsToDiskCommand::class));
$application->setDefaultCommand('attachments:move-to-disk', true);

$application->run();
