<?php

/**
 * Shared CLI bootstrapper.
 *
 * Uses Composer's autoloader if `vendor/autoload.php` exists; otherwise registers
 * a zero-dependency PSR-4 autoloader so every CLI script runs out of the box.
 */

declare(strict_types=1);

$rootDir = dirname(__DIR__);
$composerAutoload = $rootDir . '/vendor/autoload.php';

if (is_file($composerAutoload)) {
    require_once $composerAutoload;
} else {
    spl_autoload_register(static function (string $class) use ($rootDir): void {
        $prefix = 'GalacticParcel\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $relativeClass = substr($class, strlen($prefix));
        $file = $rootDir . '/src/' . str_replace('\\', '/', $relativeClass) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

/**
 * Returns the default SQLite database path inside `var/`.
 */
function galacticParcelDbPath(): string
{
    $varDir = dirname(__DIR__) . '/var';
    if (!is_dir($varDir) && !mkdir($varDir, 0775, true) && !is_dir($varDir)) {
        throw new RuntimeException("Failed to create var directory at {$varDir}.");
    }

    return $varDir . '/galactic_parcel.sqlite';
}

/**
 * Formats integer cents into a clean USD currency string (e.g. 4999 -> "$49.99").
 */
function formatUsd(int $cents): string
{
    return '$' . number_format($cents / 100, 2);
}
