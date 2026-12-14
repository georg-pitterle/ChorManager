<?php

declare(strict_types=1);

use Minishlink\WebPush\VAPID;

/*
 * Erzeugt ein VAPID-Schlüsselpaar für Push-Benachrichtigungen.
 *
 * Die beiden Zeilen gehören in die Umgebung der Installation (.env bzw. die
 * Stack-Variablen in Portainer), dazu VAPID_SUBJECT mit einer mailto:-Adresse.
 *
 * Nur einmal je Installation erzeugen: Jedes angemeldete Gerät ist an den
 * öffentlichen Schlüssel gebunden. Ein neues Paar macht alle Abos ungültig,
 * und alle Mitglieder müssen Push neu einschalten.
 */
require __DIR__ . '/../vendor/autoload.php';

$keys = VAPID::createVapidKeys();

echo 'VAPID_PUBLIC_KEY=' . $keys['publicKey'] . PHP_EOL;
echo 'VAPID_PRIVATE_KEY=' . $keys['privateKey'] . PHP_EOL;
