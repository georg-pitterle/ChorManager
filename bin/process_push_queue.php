<?php

declare(strict_types=1);

use App\Commands\ProcessPushQueueCommand;
use App\Util\CliBootstrap;
use Illuminate\Database\Capsule\Manager as Capsule;
use Symfony\Component\Console\Application;

// Wie bin/process_mail_queue.php: gemeinsames CLI-Bootstrap für Zeitzone und .env.
require __DIR__ . '/bootstrap_cli.php';

$container = CliBootstrap::container();
$container->get(Capsule::class);

$application = new Application('ChorManager Push Queue');
$application->addCommand($container->get(ProcessPushQueueCommand::class));
$application->setDefaultCommand('push:process-queue', true);

$application->run();
