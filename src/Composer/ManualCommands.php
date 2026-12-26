<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Composer;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Composer\Util\ProcessExecutor;

/**
 * Builds the Composer commands a user can run by hand to get the same result as an update command.
 */
final class ManualCommands
{
    /**
     * @param array<string, string> $require Package name => new constraint in "require"
     * @param array<string, string> $requireDev Package name => new constraint in "require-dev"
     * @param list<string> $remove Packages to remove from composer.json
     * @param list<string> $update Packages to update
     * @return list<string>
     */
    public static function forUpdate(array $require, array $requireDev, array $remove, array $update): array
    {
        $commands = [];
        if ($require !== []) {
            $commands[] = 'composer require --no-update ' . self::packageSpecs($require);
        }
        if ($requireDev !== []) {
            $commands[] = 'composer require --dev --no-update ' . self::packageSpecs($requireDev);
        }
        if ($remove !== []) {
            $commands[] = 'composer remove --no-update ' . implode(' ', $remove);
        }
        $commands[] = 'composer update ' . implode(' ', $update) . ' -W';

        return $commands;
    }

    /**
     * The change to make in the composer.json of a local (path repository) package.
     *
     * @param array<string, string> $constraints Package name => new constraint
     */
    public static function forLocalPackage(string $composerFile, array $constraints): string
    {
        $changes = [];
        foreach ($constraints as $name => $constraint) {
            $changes[] = $name . ' to "' . $constraint . '"';
        }

        return 'In ' . $composerFile . ', set ' . implode(', ', $changes);
    }

    /**
     * @param array<string, string> $constraints
     */
    private static function packageSpecs(array $constraints): string
    {
        $specs = [];
        foreach ($constraints as $name => $constraint) {
            // Constraints may contain characters a shell interprets, e.g. "^" in cmd.exe or "|"
            $specs[] = ProcessExecutor::escape($name . ':' . $constraint);
        }

        return implode(' ', $specs);
    }
}
