<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Analysis;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

/**
 * Constraint changes in the composer.json of a package from a path repository, e.g. a site package.
 */
final class LocalPackageChange
{
    /**
     * @param array<string, string> $constraints Package name => constraint to resolve with
     * @param list<string> $bumpAfterUpdate Packages whose constraint is set to the installed version after the update
     */
    public function __construct(
        public readonly string $name,
        public readonly string $composerFile,
        public readonly array $constraints,
        public readonly array $bumpAfterUpdate,
    ) {}
}
