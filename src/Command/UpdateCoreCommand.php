<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Command;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Composer\Command\BaseCommand;
use Composer\Console\Application;
use Composer\Console\Input\InputArgument;
use Composer\Factory;
use Composer\Json\JsonFile;
use Composer\Package\BasePackage;
use Composer\Package\Link;
use Composer\Package\PackageInterface;
use Composer\Package\Version\VersionParser;
use Composer\Repository\CompositeRepository;
use Composer\Util\Platform;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

final class UpdateCoreCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->setName('typo3:core:update')
            ->setDescription('Update TYPO3 core and incompatible extensions in composer.json')
            ->addArgument('version', InputArgument::REQUIRED, 'TYPO3 target version constraint, e.g. ^13.4')
            ->addOption('--dry-run', null, InputOption::VALUE_NONE, 'Only show what would be changed, do not modify anything')
            ->setHelp(
                <<<EOT
Updates all typo3/cms-* package constraints in the root composer.json to the given
target version. Also detects installed extensions that are incompatible with the
target version and includes their updates.

Example:
  composer typo3:core:update ^13.4
  composer typo3:core:update ^13.4 --dry-run

EOT
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $isDryRun = (bool)$input->getOption('dry-run');
        $targetVersion = $input->getArgument('version');

        $composerFile = Factory::getComposerFile();
        $jsonFile = new JsonFile($composerFile);

        if (!$jsonFile->exists()) {
            $io->error('Could not find composer.json at ' . $composerFile);
            return Command::FAILURE;
        }

        $originalData = $jsonFile->read();
        $require = $originalData['require'] ?? [];
        $requireDev = $originalData['require-dev'] ?? [];

        // 1. Collect typo3/cms-* constraint changes
        $coreChanges = [];
        $packagesToUpdate = [];

        foreach ($require as $packageName => $constraint) {
            if ($this->isTypo3Package($packageName)) {
                if ($constraint !== $targetVersion) {
                    $coreChanges[] = [$packageName, $constraint, $targetVersion];
                    $packagesToUpdate[] = $packageName;
                }
            }
        }

        if (empty($coreChanges)) {
            $io->success('All typo3/cms-* packages already use constraint ' . $targetVersion);
            return Command::SUCCESS;
        }

        $io->section('TYPO3 core packages');
        $io->table(['Package', 'Current constraint', 'New constraint'], $coreChanges);

        // 2. Find extensions that need updating for the target version
        $extensionUpgrades = $this->findExtensionUpgrades($targetVersion);

        $updatedData = $originalData;
        foreach ($packagesToUpdate as $packageName) {
            $updatedData['require'][$packageName] = $targetVersion;
        }

        if (!empty($extensionUpgrades)) {
            $extensionRows = [];
            $unresolvedRows = [];
            $unresolvedNames = [];

            foreach ($extensionUpgrades as $upgrade) {
                if ($upgrade['newConstraint']) {
                    $stabilityNote = $upgrade['stable'] ? '' : ' <fg=yellow>(pre-release)</>';
                    $extensionRows[] = [
                        $upgrade['name'],
                        $upgrade['currentVersion'],
                        $upgrade['coreConstraint'],
                        $upgrade['newDisplayVersion'] . $stabilityNote,
                        $upgrade['newConstraint'],
                    ];
                    $packagesToUpdate[] = $upgrade['name'];

                    // Update constraint in the correct section
                    if (isset($requireDev[$upgrade['name']])) {
                        $updatedData['require-dev'][$upgrade['name']] = $upgrade['newConstraint'];
                    } elseif (isset($require[$upgrade['name']])) {
                        $updatedData['require'][$upgrade['name']] = $upgrade['newConstraint'];
                    }
                } else {
                    $unresolvedRows[] = [
                        $upgrade['name'],
                        $upgrade['currentVersion'],
                        $upgrade['coreConstraint'],
                    ];
                    $unresolvedNames[] = $upgrade['name'];
                }
            }

            if (!empty($extensionRows)) {
                $io->section('Packages to upgrade');
                $io->table(['Package', 'Installed version', 'TYPO3 constraint', 'New version', 'New constraint'], $extensionRows);
            }

            if (!empty($unresolvedRows)) {
                $io->section('Packages without a compatible version');
                $io->table(['Package', 'Installed version', 'TYPO3 constraint'], $unresolvedRows);
                $io->warning('The packages above have no published version compatible with ' . $targetVersion . '.');
            }
        }

        if ($isDryRun) {
            $io->note('Dry-run mode: no changes were made.');
            return Command::SUCCESS;
        }

        // Offer to remove unresolvable packages before proceeding
        if (!empty($unresolvedNames)) {
            $removeQuestion = new ConfirmationQuestion(
                'Remove unresolvable packages (' . implode(', ', $unresolvedNames) . ') from composer.json before updating? [Y/n] ',
                true
            );
            if ($io->askQuestion($removeQuestion)) {
                foreach ($unresolvedNames as $name) {
                    unset($updatedData['require'][$name], $updatedData['require-dev'][$name]);
                    $packagesToUpdate[] = $name;
                }
            }
        }

        $io->writeln('');
        $io->writeln('This will run: <info>composer update ' . implode(' ', $packagesToUpdate) . ' -W --no-autoloader --no-scripts</info>');
        $io->writeln('followed by: <info>composer install</info>');
        $io->writeln('');

        $question = new ConfirmationQuestion('Apply these changes and run composer update? [Y/n] ', true);
        if (!$io->askQuestion($question)) {
            return Command::SUCCESS;
        }

        $jsonFile->write($updatedData);

        $io->section('Running composer update...');

        // Composer plugins may be replaced during the update while classes of their old version
        // are still loaded (e.g. typo3/class-alias-loader 1.x -> 2.x with TYPO3 14.3), which can
        // crash the autoload dump. It is therefore left to a fresh process, as are the scripts,
        // since they may depend on the autoloader.
        $application = new Application();
        $application->setAutoExit(false);

        $arrayInput = new ArrayInput([
            'command' => 'update',
            'packages' => $packagesToUpdate,
            '-W' => true,
            '--no-autoloader' => true,
            '--no-scripts' => true,
        ]);
        $exitCode = $application->run($arrayInput, $output);

        if ($exitCode) {
            $jsonFile->write($originalData);
            $io->error('Failed to update TYPO3 packages. composer.json has been reverted.');
            return Command::FAILURE;
        }

        $io->section('Running composer install...');

        if ($this->runComposerInstall($input, $output) !== 0) {
            // Packages and composer.lock are already updated, so composer.json must not be reverted
            $io->error('The packages have been updated, but "composer install" failed. Fix the reported problem and run "composer install" again to complete the update.');
            return Command::FAILURE;
        }

        $io->success('TYPO3 core and extensions updated successfully.');
        return Command::SUCCESS;
    }

    /**
     * Run "composer install" in a new PHP process, so that only the updated plugin classes are loaded.
     */
    private function runComposerInstall(InputInterface $input, OutputInterface $output): int
    {
        $command = [PHP_BINARY, (string)Platform::getEnv('COMPOSER_BINARY'), 'install'];
        $command[] = $output->isDecorated() ? '--ansi' : '--no-ansi';
        if (!$input->isInteractive()) {
            $command[] = '--no-interaction';
        }
        if ($output->isQuiet()) {
            $command[] = '--quiet';
        } elseif ($output->isDebug()) {
            $command[] = '-vvv';
        } elseif ($output->isVeryVerbose()) {
            $command[] = '-vv';
        } elseif ($output->isVerbose()) {
            $command[] = '-v';
        }

        $process = new Process($command);
        $process->setTimeout(null);
        // Attach the terminal so that plugins and scripts can still ask questions
        if ($input->isInteractive() && stream_isatty(STDIN) && stream_isatty(STDOUT) && Process::isTtySupported()) {
            $process->setTty(true);
        }

        return $process->run(static function (string $type, string $buffer) use ($output): void {
            $output->write($buffer, false, OutputInterface::OUTPUT_RAW);
        });
    }

    private function isTypo3Package(string $name): bool
    {
        return str_starts_with($name, 'typo3/cms-');
    }

    private const STABLE_ONLY = [
        'stable' => BasePackage::STABILITY_STABLE,
    ];

    private const PRE_RELEASE_STABILITIES = [
        'stable' => BasePackage::STABILITY_STABLE,
        'RC' => BasePackage::STABILITY_RC,
        'beta' => BasePackage::STABILITY_BETA,
        'alpha' => BasePackage::STABILITY_ALPHA,
    ];

    /**
     * Find installed packages incompatible with the target TYPO3 version
     * and look up their latest compatible version from remote repositories.
     *
     * Checks all packages that require any typo3/cms-* package (excluding
     * the typo3/cms-* packages themselves, which are handled by the core update).
     *
     * @return array<int, array{name: string, currentVersion: string, coreConstraint: string, newConstraint: ?string, newDisplayVersion: ?string, stable: bool}>
     */
    private function findExtensionUpgrades(string $targetVersion): array
    {
        $composer = $this->requireComposer(true, true);
        $installedRepository = $composer->getRepositoryManager()->getLocalRepository();
        $remoteRepositories = new CompositeRepository($composer->getRepositoryManager()->getRepositories());
        $versionParser = new VersionParser();
        $targetConstraint = $versionParser->parseConstraints($targetVersion);
        $upgrades = [];

        foreach ($installedRepository->getPackages() as $package) {
            // Skip typo3/cms-* packages — they are handled by the core update
            if ($this->isTypo3Package($package->getName())) {
                continue;
            }

            // Check all typo3/cms-* requirements of this package
            $incompatibleLinks = [];
            /** @var Link $link */
            foreach ($package->getRequires() as $link) {
                if ($this->isTypo3Package($link->getTarget()) && !$targetConstraint->matches($link->getConstraint())) {
                    $incompatibleLinks[] = $link;
                }
            }

            if (empty($incompatibleLinks)) {
                continue;
            }

            // Build a human-readable summary of the incompatible constraints
            $constraintParts = [];
            foreach ($incompatibleLinks as $link) {
                $constraintParts[] = $link->getTarget() . ': ' . $link->getPrettyConstraint();
            }
            $coreConstraint = implode(', ', $constraintParts);

            // Try stable first, fall back to pre-release versions
            $compatibleVersion = $this->findLatestCompatibleVersion($package, $remoteRepositories, $targetVersion, self::STABLE_ONLY);
            $stable = true;

            if (!$compatibleVersion) {
                $compatibleVersion = $this->findLatestCompatibleVersion($package, $remoteRepositories, $targetVersion, self::PRE_RELEASE_STABILITIES);
                $stable = false;
            }

            [$newConstraint, $newDisplayVersion] = $this->buildVersionStrings($compatibleVersion, $stable);

            $upgrades[] = [
                'name' => $package->getName(),
                'currentVersion' => $package->getPrettyVersion(),
                'coreConstraint' => $coreConstraint,
                'newConstraint' => $newConstraint,
                'newDisplayVersion' => $newDisplayVersion,
                'stable' => $stable,
            ];
        }

        return $upgrades;
    }

    /**
     * Build a composer constraint and a human-readable display string for a package version.
     *
     * @return array{?string, ?string} [constraint, displayVersion]
     */
    private function buildVersionStrings(?PackageInterface $package, bool $stable): array
    {
        if (!$package) {
            return [null, null];
        }

        $prettyVersion = $package->getPrettyVersion();

        if ($stable) {
            return ['^' . $prettyVersion, $prettyVersion];
        }

        // Pre-release (RC, beta, alpha): use exact version
        return [$prettyVersion, $prettyVersion];
    }

    /**
     * Find the latest version of a package that is compatible with the given TYPO3 core version.
     *
     * @param array<string, int> $acceptableStabilities
     */
    private function findLatestCompatibleVersion(PackageInterface $package, CompositeRepository $remoteRepositories, string $targetVersion, array $acceptableStabilities): ?PackageInterface
    {
        $versionParser = new VersionParser();
        $targetConstraint = $versionParser->parseConstraints($targetVersion);
        $searchConstraint = $versionParser->parseConstraints('>=' . $package->getVersion());

        $results = $remoteRepositories->loadPackages(
            [$package->getName() => $searchConstraint],
            $acceptableStabilities,
            []
        );

        foreach ($results['packages'] as $candidate) {
            $compatible = true;
            $hasTypo3Requirement = false;
            /** @var Link $link */
            foreach ($candidate->getRequires() as $link) {
                if ($this->isTypo3Package($link->getTarget())) {
                    $hasTypo3Requirement = true;
                    if (!$targetConstraint->matches($link->getConstraint())) {
                        $compatible = false;
                        break;
                    }
                }
            }
            if ($hasTypo3Requirement && $compatible) {
                return $candidate;
            }
        }

        return null;
    }
}
