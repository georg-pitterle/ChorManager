<?php

/**
 * Was Larastan aus dem Laravel-Framework braucht, das dieses Projekt nicht hat.
 *
 * Es fragt die Version ab und sucht Konfiguration, Migrationen, Vorlagen und
 * Übersetzungen in den Verzeichnissen einer Laravel-Anwendung. Keines davon gibt
 * es; die Helfer zeigen deshalb auf einen Pfad, der nicht existiert.
 *
 * Geladen wird die Datei nur von PHPStan (phpstan.neon), nie von der Anwendung.
 */

declare(strict_types=1);

define(
    'LARAVEL_VERSION',
    ltrim((string) Composer\InstalledVersions::getPrettyVersion('illuminate/database'), 'v')
);

function config_path(string $path = ''): string
{
    return __DIR__ . '/not-a-laravel-application/config/' . $path;
}

function database_path(string $path = ''): string
{
    return __DIR__ . '/not-a-laravel-application/database/' . $path;
}

function lang_path(string $path = ''): string
{
    return __DIR__ . '/not-a-laravel-application/lang/' . $path;
}
