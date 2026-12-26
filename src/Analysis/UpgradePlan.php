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
 * What it takes to move a project to a TYPO3 version, as found by UpgradeAnalyzer.
 */
final class UpgradePlan
{
    /**
     * @param array<string, array<string, array{string, string}>> $coreChanges Section => package => [current, new constraint]
     * @param array<string, string> $mergedCorePackages System extensions to remove from composer.json => the one replacing them
     * @param list<PackageUpgrade> $upgrades
     * @param list<LocalPackageChange> $localChanges
     * @param list<Blocker> $blockers
     * @param list<string> $platformProblems
     * @param list<string> $packagesToUpdate Allow-list for "composer update", without removals
     */
    public function __construct(
        public readonly string $targetVersion,
        public readonly array $coreChanges,
        public readonly array $mergedCorePackages,
        public readonly array $upgrades,
        public readonly array $localChanges,
        public readonly array $blockers,
        public readonly array $platformProblems,
        public readonly array $packagesToUpdate,
    ) {}

    /**
     * Human-readable name of the target, e.g. "TYPO3 14.3.0".
     */
    public function targetLabel(): string
    {
        return 'TYPO3 ' . ltrim($this->targetVersion, 'v');
    }

    public function hasChanges(): bool
    {
        return $this->coreChanges !== [] || $this->mergedCorePackages !== [] || $this->upgrades !== [] || $this->localChanges !== [];
    }
}
