<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Analysis;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Composer\Package\PackageInterface;

/**
 * An installed package that has to move to a newer release for the target TYPO3 version.
 */
final class PackageUpgrade
{
    /**
     * @param list<string> $reasons Why the installed version does not work with the target
     * @param list<string> $rootSections The composer.json sections requiring it ("require", "require-dev")
     */
    public function __construct(
        public readonly string $name,
        public readonly string $installedVersion,
        public readonly array $reasons,
        public readonly PackageInterface $lowestCompatible,
        public readonly PackageInterface $newestCompatible,
        public readonly bool $isStable,
        public readonly array $rootSections,
    ) {}

    /**
     * The constraint used to resolve the update: any compatible release, the solver picks the newest that fits.
     */
    public function resolveConstraint(): string
    {
        return '>=' . $this->lowestCompatible->getPrettyVersion();
    }
}
