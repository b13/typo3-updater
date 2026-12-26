<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Analysis;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Composer\Composer;
use Composer\Package\AliasPackage;
use Composer\Package\BasePackage;
use Composer\Package\Link;
use Composer\Package\Package;
use Composer\Package\PackageInterface;
use Composer\Package\Version\VersionParser;
use Composer\Repository\CompositeRepository;
use Composer\Repository\PlatformRepository;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;

/**
 * Compares the requirements of a TYPO3 target version with the installed packages
 * and works out what has to change to install it in one "composer update".
 *
 * Checked against the target core packages: their typo3/cms-* versions, their direct
 * dependencies (e.g. psr/log, typo3/cms-composer-installers) and the platform (PHP).
 * Conflicts deeper in the dependency tree are left to the solver.
 */
final class UpgradeAnalyzer
{
    private const STABLE_ONLY = [
        'stable' => BasePackage::STABILITY_STABLE,
    ];

    private const PRE_RELEASE_STABILITIES = [
        'stable' => BasePackage::STABILITY_STABLE,
        'RC' => BasePackage::STABILITY_RC,
        'beta' => BasePackage::STABILITY_BETA,
        'alpha' => BasePackage::STABILITY_ALPHA,
    ];

    private readonly VersionParser $versionParser;
    private readonly CompositeRepository $remoteRepositories;
    private readonly PlatformRepository $platformRepository;

    /** @var array<string, PackageInterface> Installed packages by name */
    private array $installed = [];

    /** @var array<string, PackageInterface> Target releases of the installed core packages */
    private array $targetCore = [];

    /** @var array<string, string> Installed core packages without a target release => the target core package replacing them */
    private array $mergedCore = [];

    /** @var array<string, list<Link>> Requirements of the target core packages on other packages */
    private array $coreRequirements = [];

    /** @var array<string, PackageInterface> Lowest release each upgraded package moves to */
    private array $upgradeMinimums = [];

    private string $targetLabel = '';

    public function __construct(private readonly Composer $composer)
    {
        $this->versionParser = new VersionParser();
        $this->remoteRepositories = new CompositeRepository($composer->getRepositoryManager()->getRepositories());
        $platformOverrides = $composer->getConfig()->get('platform');
        $this->platformRepository = new PlatformRepository([], is_array($platformOverrides) ? $platformOverrides : []);
    }

    /**
     * @param array<string, mixed> $rootData The root composer.json as written on disk
     * @throws \RuntimeException if the project or the target cannot be analysed at all
     */
    public function analyze(array $rootData, string $targetConstraint): UpgradePlan
    {
        $this->installed = [];
        foreach ($this->composer->getRepositoryManager()->getLocalRepository()->getCanonicalPackages() as $package) {
            $this->installed[$package->getName()] = $package;
        }
        if (!isset($this->installed['typo3/cms-core'])) {
            throw new \RuntimeException('typo3/cms-core is not installed. Run "composer install" first.');
        }

        $blockers = $this->resolveTargetCore($targetConstraint);
        $platformProblems = $this->findPlatformProblems($rootData);

        $rootConstraints = $this->rootConstraints($rootData);
        $coreChanges = [];
        foreach ($rootConstraints as $section => $constraints) {
            foreach ($constraints as $name => $constraint) {
                if (isset($this->targetCore[$name]) && $constraint !== $targetConstraint) {
                    $coreChanges[$section][$name] = [$constraint, $targetConstraint];
                }
            }
        }

        // An upgrade can rule out packages that work with the target core themselves, e.g. an extension
        // pinning an old version of the upgraded one. Repeat until no new package is affected.
        $upgrades = [];
        $this->upgradeMinimums = [];
        $handled = [];
        do {
            $foundNew = false;
            foreach ($this->findConflicts($rootConstraints) as $name => $reasons) {
                $package = $this->installed[$name];
                // Local packages are edited instead of replaced, see below
                if (isset($handled[$name]) || $package->getDistType() === 'path') {
                    continue;
                }
                $handled[$name] = true;
                $foundNew = true;
                $upgrade = $this->findUpgrade($package, $reasons, $rootConstraints);
                if ($upgrade instanceof PackageUpgrade) {
                    $upgrades[$name] = $upgrade;
                    $this->upgradeMinimums[$name] = $upgrade->lowestCompatible;
                } else {
                    $blockers[] = $this->createBlocker($package, $reasons, $rootConstraints);
                }
            }
        } while ($foundNew);

        // Local packages are edited instead of replaced, also where they only require an upgraded package
        $localChanges = [];
        foreach ($this->installed as $package) {
            if ($package->getDistType() !== 'path') {
                continue;
            }
            [$change, $unsolvable] = $this->planLocalPackageChange($package, $upgrades, $targetConstraint);
            if ($change instanceof LocalPackageChange) {
                $localChanges[] = $change;
            }
            if ($unsolvable !== []) {
                $blockers[] = new Blocker(
                    $package->getName(),
                    $package->getPrettyVersion(),
                    $unsolvable,
                    'Change these requirements in ' . $package->getDistUrl() . '/composer.json by hand.',
                    false,
                    [],
                );
            }
        }

        $mergedCorePackages = [];
        foreach ($this->mergedCore as $name => $replacerName) {
            if ($this->isRootRequired($name, $rootConstraints)) {
                $mergedCorePackages[$name] = $replacerName;
            }
        }

        return new UpgradePlan(
            $this->targetCore['typo3/cms-core']->getPrettyVersion(),
            $coreChanges,
            $mergedCorePackages,
            array_values($upgrades),
            $localChanges,
            $blockers,
            $platformProblems,
            $this->packagesToUpdate([...array_keys($upgrades), ...array_keys($mergedCorePackages)]),
        );
    }

    /**
     * @return list<Blocker> Core packages without a release for the target, e.g. merged system extensions
     */
    private function resolveTargetCore(string $targetConstraint): array
    {
        $this->targetCore = [];
        $this->mergedCore = [];
        $this->coreRequirements = [];
        $constraint = $this->versionParser->parseConstraints($targetConstraint);

        $core = $this->findNewest('typo3/cms-core', $constraint);
        if (!$core instanceof PackageInterface) {
            throw new \RuntimeException('No release of typo3/cms-core matches ' . $targetConstraint . '.');
        }
        $this->targetCore['typo3/cms-core'] = $core;
        $this->targetLabel = 'TYPO3 ' . ltrim($core->getPrettyVersion(), 'v');

        $missing = [];
        foreach ($this->installed as $name => $package) {
            if ($package->getType() !== 'typo3-cms-framework' || $name === 'typo3/cms-core') {
                continue;
            }
            $release = $this->findNewest($name, $constraint);
            if ($release instanceof PackageInterface) {
                $this->targetCore[$name] = $release;
            } else {
                $missing[$name] = $package;
            }
        }

        // A system extension merged into another one is replaced by it, otherwise it is gone
        $blockers = [];
        foreach ($missing as $name => $package) {
            foreach ($this->targetCore as $replacerName => $release) {
                if (isset($release->getReplaces()[$name])) {
                    $this->mergedCore[$name] = $replacerName;
                    continue 2;
                }
            }
            $blockers[] = new Blocker(
                $name,
                $package->getPrettyVersion(),
                [],
                sprintf(
                    'The system extension %s has no release for %s, and no other system extension replaces it. See the TYPO3 changelog for what became of it.',
                    $name,
                    $this->targetLabel
                ),
                $this->isRootRequired($name),
                $this->requiredBy($name),
            );
        }

        foreach ($this->targetCore as $release) {
            foreach ($release->getRequires() as $link) {
                if (!$this->isCorePackage($link->getTarget())) {
                    $this->coreRequirements[$link->getTarget()][] = $link;
                }
            }
        }

        return $blockers;
    }

    /**
     * @param array<string, mixed> $rootData
     * @return list<string>
     */
    private function findPlatformProblems(array $rootData): array
    {
        $problems = [];
        foreach ($this->coreRequirements as $name => $links) {
            if (!PlatformRepository::isPlatformPackage($name)) {
                continue;
            }
            foreach ($links as $link) {
                $problem = $this->platformProblem($link, $rootData);
                if ($problem !== null) {
                    $problems[] = $this->targetLabel . ' ' . $problem;
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * @param array<string, mixed> $rootData
     */
    private function platformProblem(Link $link, array $rootData = []): ?string
    {
        $name = $link->getTarget();
        $platformPackage = $this->platformRepository->findPackage($name, '*');
        if (!$platformPackage instanceof PackageInterface) {
            return sprintf('requires %s %s, which is not available on this system.', $name, $link->getPrettyConstraint());
        }
        if ($link->getConstraint()->matches(new Constraint('==', $platformPackage->getVersion()))) {
            return null;
        }

        $overrides = $rootData['config']['platform'] ?? [];
        $source = is_array($overrides) && isset($overrides[$name])
            ? ' (set in config.platform.' . $name . ' of composer.json)'
            : '';

        return sprintf(
            'requires %s %s, but this project uses %s %s%s.',
            $name,
            $link->getPrettyConstraint(),
            $name,
            $platformPackage->getPrettyVersion(),
            $source
        );
    }

    /**
     * Installed packages that do not work with the target core as installed, with the reasons.
     *
     * @param array<string, array<string, string>> $rootConstraints
     * @return array<string, list<string>>
     */
    private function findConflicts(array $rootConstraints): array
    {
        $conflicts = [];
        foreach ($this->installed as $name => $package) {
            if ($this->isCorePackage($name) || $this->isLeftBehind($name, $rootConstraints)) {
                continue;
            }
            $reasons = $this->conflictsWithTarget($package);

            // A root constraint that excludes every version the target core allows, e.g. composer-installers ^3
            foreach ($rootConstraints as $constraints) {
                if (!isset($constraints[$name])) {
                    continue;
                }
                $rootConstraint = $this->versionParser->parseConstraints($constraints[$name]);
                foreach ($this->coreRequirements[$name] ?? [] as $required) {
                    if (!$rootConstraint->matches($required->getConstraint())) {
                        $reasons[] = sprintf(
                            'composer.json requires %s %s, but %s requires %s %s',
                            $name,
                            $constraints[$name],
                            $this->targetLabel,
                            $name,
                            $required->getPrettyConstraint()
                        );
                    }
                }
            }

            if ($reasons !== []) {
                $conflicts[$name] = array_values(array_unique($reasons));
            }
        }

        return $conflicts;
    }

    /**
     * Why a release of a package does not work with the target core, empty if it does.
     *
     * @return list<string>
     */
    private function conflictsWithTarget(PackageInterface $package, bool $checkPlatform = false): array
    {
        $reasons = [];
        foreach ($package->getRequires() as $link) {
            $name = $link->getTarget();
            $targetRelease = $this->targetCore[$name] ?? $this->targetCore[$this->mergedCore[$name] ?? ''] ?? null;
            if ($targetRelease instanceof PackageInterface) {
                if (!$link->getConstraint()->matches(new Constraint('==', $targetRelease->getVersion()))) {
                    $reasons[] = sprintf('requires %s %s', $name, $link->getPrettyConstraint());
                }
                continue;
            }
            if ($this->isCorePackage($name)) {
                $reasons[] = sprintf('requires %s %s, which has no release for %s', $name, $link->getPrettyConstraint(), $this->targetLabel);
                continue;
            }
            foreach ($this->coreRequirements[$name] ?? [] as $required) {
                if (!$link->getConstraint()->matches($required->getConstraint())) {
                    $reasons[] = sprintf(
                        'requires %s %s, but %s requires %s %s',
                        $name,
                        $link->getPrettyConstraint(),
                        $this->targetLabel,
                        $name,
                        $required->getPrettyConstraint()
                    );
                }
            }
            if (isset($this->upgradeMinimums[$name])
                && !$link->getConstraint()->matches(new Constraint('>=', $this->upgradeMinimums[$name]->getVersion()))
            ) {
                $reasons[] = sprintf(
                    'requires %s %s, but %s has to be upgraded to %s or newer for %s',
                    $name,
                    $link->getPrettyConstraint(),
                    $name,
                    $this->upgradeMinimums[$name]->getPrettyVersion(),
                    $this->targetLabel
                );
            }
            if ($checkPlatform && PlatformRepository::isPlatformPackage($name)) {
                $problem = $this->platformProblem($link);
                if ($problem !== null) {
                    $reasons[] = $problem;
                }
            }
        }

        return $reasons;
    }

    /**
     * @param list<string> $reasons
     * @param array<string, array<string, string>> $rootConstraints
     */
    private function findUpgrade(PackageInterface $package, array $reasons, array $rootConstraints): ?PackageUpgrade
    {
        $name = $package->getName();
        $requiredByCore = $this->coreRequirements[$name] ?? [];
        $requiresTypo3 = $this->requiresTypo3($package);

        foreach ([self::STABLE_ONLY, self::PRE_RELEASE_STABILITIES] as $stabilities) {
            $compatible = [];
            foreach ($this->loadReleases($name, '>=' . $package->getVersion(), $stabilities) as $release) {
                if ($requiresTypo3 && !$this->requiresTypo3($release)) {
                    continue;
                }
                if ($this->conflictsWithTarget($release, true) !== []) {
                    continue;
                }
                foreach ($requiredByCore as $required) {
                    if (!$required->getConstraint()->matches(new Constraint('==', $release->getVersion()))) {
                        continue 2;
                    }
                }
                $compatible[] = $release;
            }
            if ($compatible !== []) {
                $rootSections = [];
                foreach ($rootConstraints as $section => $constraints) {
                    if (isset($constraints[$name])) {
                        $rootSections[] = $section;
                    }
                }
                return new PackageUpgrade(
                    $name,
                    $package->getPrettyVersion(),
                    $reasons,
                    $compatible[array_key_last($compatible)],
                    $compatible[0],
                    $stabilities === self::STABLE_ONLY,
                    $rootSections,
                );
            }
        }

        return null;
    }

    /**
     * @param array<string, PackageUpgrade> $upgrades
     * @return array{?LocalPackageChange, list<string>} The change, and requirements that cannot be changed automatically
     */
    private function planLocalPackageChange(PackageInterface $package, array $upgrades, string $targetConstraint): array
    {
        $constraints = [];
        $bump = [];
        $unsolvable = [];
        foreach ($package->getRequires() as $link) {
            $name = $link->getTarget();
            if (isset($this->targetCore[$name])) {
                if (!$link->getConstraint()->matches(new Constraint('==', $this->targetCore[$name]->getVersion()))) {
                    $constraints[$name] = $targetConstraint;
                }
            } elseif (isset($upgrades[$name])) {
                if (!$link->getConstraint()->matches(new Constraint('==', $upgrades[$name]->lowestCompatible->getVersion()))) {
                    $constraints[$name] = $upgrades[$name]->resolveConstraint();
                    $bump[] = $name;
                }
            } else {
                foreach ($this->conflictsWithTarget($this->packageWithRequires($package, [$link])) as $reason) {
                    $unsolvable[] = $reason;
                }
            }
        }

        $change = $constraints === []
            ? null
            : new LocalPackageChange($package->getName(), $package->getDistUrl() . '/composer.json', $constraints, $bump);

        return [$change, $unsolvable];
    }

    /**
     * @param list<string> $reasons
     * @param array<string, array<string, string>> $rootConstraints
     */
    private function createBlocker(PackageInterface $package, array $reasons, array $rootConstraints): Blocker
    {
        return new Blocker(
            $package->getName(),
            $package->getPrettyVersion(),
            $reasons,
            sprintf('No release of %s supports %s.', $package->getName(), $this->targetLabel),
            $this->isRootRequired($package->getName(), $rootConstraints),
            $this->requiredBy($package->getName()),
        );
    }

    /**
     * Core packages, every package depending on TYPO3, and the upgrades. With -W, their dependencies move as well.
     *
     * @param list<string> $upgradeNames
     * @return list<string>
     */
    private function packagesToUpdate(array $upgradeNames): array
    {
        $names = array_keys($this->targetCore);
        foreach ($this->installed as $name => $package) {
            if ($package->getType() === 'typo3-cms-extension' || $this->requiresTypo3($package)) {
                $names[] = $name;
            }
        }

        return array_values(array_unique([...$names, ...$upgradeNames]));
    }

    /**
     * @param array<string, mixed> $rootData
     * @return array<string, array<string, string>> Section => package => constraint
     */
    private function rootConstraints(array $rootData): array
    {
        $constraints = [];
        foreach (['require', 'require-dev'] as $section) {
            if (is_array($rootData[$section] ?? null)) {
                foreach ($rootData[$section] as $name => $constraint) {
                    $constraints[$section][(string)$name] = (string)$constraint;
                }
            }
        }

        return $constraints;
    }

    /**
     * @param array<string, array<string, string>>|null $rootConstraints
     */
    private function isRootRequired(string $name, ?array $rootConstraints = null): bool
    {
        $root = $this->composer->getPackage();
        if ($rootConstraints === null) {
            return isset($root->getRequires()[$name]) || isset($root->getDevRequires()[$name]);
        }
        foreach ($rootConstraints as $constraints) {
            if (isset($constraints[$name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether nothing requires the package after the upgrade, e.g. a library only the old core required.
     * Composer removes it, so it does not have to work with the target.
     *
     * @param array<string, array<string, string>> $rootConstraints
     * @param array<string, true> $visited
     */
    private function isLeftBehind(string $name, array $rootConstraints, array $visited = []): bool
    {
        if ($this->isRootRequired($name, $rootConstraints) || isset($this->coreRequirements[$name])) {
            return false;
        }
        $visited[$name] = true;
        foreach ($this->installed as $requirerName => $requirer) {
            if (!isset($requirer->getRequires()[$name])) {
                continue;
            }
            $after = $this->targetCore[$requirerName]
                ?? $this->upgradeMinimums[$requirerName]
                ?? ($this->isCorePackage($requirerName) || isset($this->mergedCore[$requirerName]) ? null : $requirer);
            if ($after instanceof PackageInterface && isset($after->getRequires()[$name])) {
                // Still required, unless the requiring package goes itself
                if (isset($visited[$requirerName]) || !$this->isLeftBehind($requirerName, $rootConstraints, $visited)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return list<string> Installed packages requiring the given one, e.g. "acme/site (^1.0)"
     */
    private function requiredBy(string $name): array
    {
        $requiredBy = [];
        foreach ($this->installed as $package) {
            $link = $package->getRequires()[$name] ?? null;
            if ($link instanceof Link) {
                $requiredBy[] = $package->getName() . ' (' . $link->getPrettyConstraint() . ')';
            }
        }

        return $requiredBy;
    }

    private function isCorePackage(string $name): bool
    {
        return isset($this->targetCore[$name])
            || (isset($this->installed[$name]) && $this->installed[$name]->getType() === 'typo3-cms-framework');
    }

    private function requiresTypo3(PackageInterface $package): bool
    {
        foreach ($package->getRequires() as $link) {
            if ($this->isCorePackage($link->getTarget())) {
                return true;
            }
        }

        return false;
    }

    /**
     * A copy of the package that only has the given requirements, to check them on their own.
     *
     * @param list<Link> $links
     */
    private function packageWithRequires(PackageInterface $package, array $links): PackageInterface
    {
        $copy = new Package($package->getName(), $package->getVersion(), $package->getPrettyVersion());
        $requires = [];
        foreach ($links as $link) {
            $requires[$link->getTarget()] = $link;
        }
        $copy->setRequires($requires);

        return $copy;
    }

    private function findNewest(string $name, ConstraintInterface $constraint): ?PackageInterface
    {
        foreach ([self::STABLE_ONLY, self::PRE_RELEASE_STABILITIES] as $stabilities) {
            $releases = $this->loadReleases($name, $constraint, $stabilities);
            if ($releases !== []) {
                return $releases[0];
            }
        }

        return null;
    }

    /**
     * Releases matching the constraint, newest first. Repositories return them in no particular order.
     *
     * @param array<'stable'|'RC'|'beta'|'alpha'|'dev', BasePackage::STABILITY_*> $stabilities
     * @return list<PackageInterface>
     */
    private function loadReleases(string $name, string|ConstraintInterface $constraint, array $stabilities): array
    {
        if (is_string($constraint)) {
            $constraint = $this->versionParser->parseConstraints($constraint);
        }
        $result = $this->remoteRepositories->loadPackages([$name => $constraint], $stabilities, []);

        $releases = [];
        foreach ($result['packages'] as $release) {
            if (!$release instanceof AliasPackage && $release->getName() === $name) {
                $releases[$release->getVersion()] = $release;
            }
        }
        uksort($releases, static fn(string $a, string $b): int => version_compare($b, $a));

        return array_values($releases);
    }
}
