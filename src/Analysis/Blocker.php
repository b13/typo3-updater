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
 * An installed package that prevents the upgrade, with no release that would solve it.
 */
final class Blocker
{
    /**
     * @param list<string> $reasons Why the installed version does not work with the target
     * @param list<string> $requiredBy Installed packages requiring it, e.g. "acme/site (^1.0)"
     */
    public function __construct(
        public readonly string $name,
        public readonly string $installedVersion,
        public readonly array $reasons,
        public readonly string $summary,
        public readonly bool $isRootRequirement,
        public readonly array $requiredBy,
    ) {}

    /**
     * Whether removing it from the root composer.json is enough to get rid of it.
     */
    public function isRemovable(): bool
    {
        return $this->isRootRequirement && $this->requiredBy === [];
    }
}
