<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Command;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use B13\Typo3Updater\Analysis\Blocker;
use B13\Typo3Updater\Analysis\UpgradeAnalyzer;
use B13\Typo3Updater\Analysis\UpgradePlan;
use B13\Typo3Updater\Composer\ComposerJsonEditor;
use B13\Typo3Updater\Composer\ComposerRunner;
use B13\Typo3Updater\Composer\ManualCommands;
use Composer\Command\BaseCommand;
use Composer\Factory;
use Composer\Json\JsonFile;
use Composer\Package\Version\VersionParser;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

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
Updates all TYPO3 core package constraints in the root composer.json to the given
target version, together with every installed package that does not work with it.

Before changing anything, it checks the requirements of the target version against
the installed packages and the platform, and explains what stands in the way.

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
        $targetConstraint = (string)$input->getArgument('version');

        $composerFile = Factory::getComposerFile();
        $jsonFile = new JsonFile($composerFile);
        if (!$jsonFile->exists()) {
            $io->error('Could not find composer.json at ' . $composerFile);
            return Command::FAILURE;
        }
        $rootData = $jsonFile->read();
        if (!is_array($rootData)) {
            $io->error($composerFile . ' does not contain a JSON object.');
            return Command::FAILURE;
        }

        $composer = $this->requireComposer(true, true);
        try {
            $plan = (new UpgradeAnalyzer($composer))->analyze($rootData, $targetConstraint);
        } catch (\RuntimeException $exception) {
            $io->error($exception->getMessage());
            return Command::FAILURE;
        }

        if ($plan->platformProblems !== []) {
            $this->showPlatformProblems($io, $plan, $rootData);
            return Command::FAILURE;
        }

        if (!$plan->hasChanges() && $plan->blockers === []) {
            $io->success('The project already uses ' . $targetConstraint . ' and every package supports ' . $plan->targetLabel() . '.');
            return Command::SUCCESS;
        }

        $this->showPlan($io, $plan);

        $removals = [];
        if ($plan->blockers !== []) {
            $this->showBlockers($io, $plan);
            if ($isDryRun) {
                $io->note('Dry-run mode: no changes were made.');
                return Command::FAILURE;
            }
            $removals = $this->askForRemovals($io, $plan->blockers);
            if ($removals === null) {
                return Command::FAILURE;
            }
        }

        $packagesToUpdate = array_values(array_unique([...$plan->packagesToUpdate, ...$removals]));
        $removals = [...array_keys($plan->mergedCorePackages), ...$removals];
        $this->showManualCommands($io, $plan, $removals, $packagesToUpdate);

        if ($isDryRun) {
            $io->note('Dry-run mode: no changes were made.');
            return Command::SUCCESS;
        }

        $io->writeln('This will write composer.json and run: <info>composer update ' . implode(' ', $packagesToUpdate) . ' -W --no-autoloader --no-scripts</info>');
        $io->writeln('followed by: <info>composer update --lock</info>');
        $io->writeln('');
        if (!$io->askQuestion(new ConfirmationQuestion('Apply these changes and run composer update? [Y/n] ', true))) {
            return Command::SUCCESS;
        }

        $editor = new ComposerJsonEditor((bool)$composer->getConfig()->get('sort-packages'));
        $this->writeResolveConstraints($editor, $composerFile, $plan, $removals);

        $io->section('Running composer update...');
        $composerRunner = new ComposerRunner($input, $output);
        if ($composerRunner->update($packagesToUpdate, true)) {
            $editor->restore();
            $this->showUpdateFailure($io, $plan);
            return Command::FAILURE;
        }

        $this->writeInstalledVersions($editor, $composerFile, $plan);

        // Packages are updated and composer.json matches them, so nothing is reverted from here on
        $io->section('Running composer update --lock...');
        try {
            $completed = $composerRunner->runInNewProcess(['update', '--lock']) === 0;
        } catch (\RuntimeException $exception) {
            $io->error($exception->getMessage());
            $completed = false;
        }
        if (!$completed) {
            $io->error('The packages have been updated, but "composer update --lock" did not complete. Fix the reported problem and run "composer update --lock" to complete the update.');
            return Command::FAILURE;
        }

        $io->success('Updated to ' . $plan->targetLabel() . '.');
        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $rootData
     */
    private function showPlatformProblems(SymfonyStyle $io, UpgradePlan $plan, array $rootData): void
    {
        $io->error($plan->targetLabel() . ' cannot be installed on this platform. Nothing was changed.');
        $io->listing($plan->platformProblems);
        $advice = 'Upgrade PHP (and the PHP extensions listed above) on every system that runs this project first.';
        if (isset($rootData['config']['platform'])) {
            $advice .= ' Then raise config.platform in composer.json to match.';
        }
        $io->writeln($advice);
        $io->writeln('');
    }

    private function showPlan(SymfonyStyle $io, UpgradePlan $plan): void
    {
        $rows = [];
        foreach ($plan->coreChanges as $changes) {
            foreach ($changes as $name => [$current, $new]) {
                $rows[] = [$name, $current, $new];
            }
        }
        if ($rows !== []) {
            $io->section('TYPO3 core packages');
            $io->table(['Package', 'Current constraint', 'New constraint'], $rows);
        }

        if ($plan->mergedCorePackages !== []) {
            $rows = [];
            foreach ($plan->mergedCorePackages as $name => $replacerName) {
                $rows[] = [$name, 'merged into ' . $replacerName, 'removed from composer.json'];
            }
            $io->section('System extensions merged into others');
            $io->table(['Package', 'In ' . $plan->targetLabel(), 'Change'], $rows);
        }

        if ($plan->upgrades !== []) {
            $rows = [];
            foreach ($plan->upgrades as $upgrade) {
                $rows[] = [
                    $upgrade->name,
                    $upgrade->installedVersion,
                    OutputFormatter::escape(implode("\n", $upgrade->reasons)),
                    $upgrade->newestCompatible->getPrettyVersion() . ($upgrade->isStable ? '' : ' <fg=yellow>(pre-release)</>'),
                ];
            }
            $io->section('Packages to upgrade');
            $io->table(['Package', 'Installed version', 'Does not work with ' . $plan->targetLabel() . ', because it', 'Newest compatible version'], $rows);
            $io->writeln('Each package gets the newest version that fits all others. Afterwards, its constraint is set to the installed version.');
        }

        if ($plan->localChanges !== []) {
            $rows = [];
            foreach ($plan->localChanges as $change) {
                foreach ($change->constraints as $name => $constraint) {
                    $rows[] = [$change->name, $change->composerFile, $name, $constraint];
                }
            }
            $io->section('Local packages');
            $io->table(['Package', 'File', 'Requirement', 'New constraint'], $rows);
        }
    }

    private function showBlockers(SymfonyStyle $io, UpgradePlan $plan): void
    {
        $io->section('Packages blocking the upgrade');
        foreach ($plan->blockers as $blocker) {
            $io->writeln('<options=bold>' . $blocker->name . ' ' . $blocker->installedVersion . '</>');
            foreach ($blocker->reasons as $reason) {
                $io->writeln('  - ' . OutputFormatter::escape($reason));
            }
            foreach ($blocker->requiredBy as $requiredBy) {
                $io->writeln('  - is required by ' . OutputFormatter::escape($requiredBy));
            }
            $io->writeln('  ' . OutputFormatter::escape($blocker->summary));
            $io->writeln('');
        }

        $io->error('The upgrade to ' . $plan->targetLabel() . ' cannot be done in one run.');
        $io->writeln('What you can do about a package listed above:');
        $io->listing([
            'Look for a newer release, a development branch, a fork or a replacement that supports ' . $plan->targetLabel() . ' (Packagist, extensions.typo3.org, the repository of the package).',
            'Ask its maintainer for a compatible release, or contribute one.',
            'Remove it and everything that uses it from your project. This command can remove it from composer.json for you when it is asked to.',
            'For a requirement in your own composer.json: raise the constraint, if a compatible version exists.',
        ]);
    }

    /**
     * @param list<Blocker> $blockers
     * @return list<string>|null Packages to remove, or null to stop
     */
    private function askForRemovals(SymfonyStyle $io, array $blockers): ?array
    {
        $names = [];
        foreach ($blockers as $blocker) {
            if (!$blocker->isRemovable()) {
                $io->writeln($blocker->name . ' cannot be removed from composer.json, solve the problem above first.');
                return null;
            }
            $names[] = $blocker->name;
        }

        $question = new ConfirmationQuestion('Remove ' . implode(', ', $names) . ' from composer.json and continue? [y/N] ', false);
        if (!$io->askQuestion($question)) {
            $io->writeln('Nothing was changed.');
            return null;
        }

        return $names;
    }

    /**
     * @param list<string> $removals
     * @param list<string> $packagesToUpdate
     */
    private function showManualCommands(SymfonyStyle $io, UpgradePlan $plan, array $removals, array $packagesToUpdate): void
    {
        $require = [];
        $requireDev = [];
        foreach ($plan->coreChanges as $section => $changes) {
            foreach ($changes as $name => [, $new]) {
                if ($section === 'require-dev') {
                    $requireDev[$name] = $new;
                } else {
                    $require[$name] = $new;
                }
            }
        }
        $bump = [];
        foreach ($plan->upgrades as $upgrade) {
            foreach ($upgrade->rootSections as $section) {
                if ($section === 'require-dev') {
                    $requireDev[$upgrade->name] = $upgrade->resolveConstraint();
                } else {
                    $require[$upgrade->name] = $upgrade->resolveConstraint();
                }
                $bump[] = $upgrade->name;
            }
        }

        $io->writeln('');
        $io->writeln('To make the same changes by hand:');
        foreach ($plan->localChanges as $change) {
            $io->writeln('  ' . OutputFormatter::escape(ManualCommands::forLocalPackage($change->composerFile, $change->constraints)));
        }
        foreach (ManualCommands::forUpdate($require, $requireDev, $removals, $packagesToUpdate) as $command) {
            $io->writeln('  <info>' . OutputFormatter::escape($command) . '</info>');
        }
        if ($bump !== []) {
            $bump = array_values(array_unique($bump));
            $io->writeln('  Then set the constraints of ' . implode(', ', $bump) . ' to the installed versions (Composer 2.4+: <info>composer bump ' . implode(' ', $bump) . '</info>).');
        }
        $io->writeln('');
    }

    /**
     * Write the constraints "composer update" resolves with.
     *
     * @param list<string> $removals
     */
    private function writeResolveConstraints(ComposerJsonEditor $editor, string $composerFile, UpgradePlan $plan, array $removals): void
    {
        foreach ($plan->coreChanges as $section => $changes) {
            foreach ($changes as $name => [, $new]) {
                $editor->setConstraint($composerFile, $section, $name, $new);
            }
        }
        foreach ($plan->upgrades as $upgrade) {
            foreach ($upgrade->rootSections as $section) {
                $editor->setConstraint($composerFile, $section, $upgrade->name, $upgrade->resolveConstraint());
            }
        }
        foreach ($plan->localChanges as $change) {
            foreach ($change->constraints as $name => $constraint) {
                $editor->setConstraint($change->composerFile, 'require', $name, $constraint);
            }
        }
        foreach ($removals as $name) {
            $editor->remove($composerFile, $name);
        }
    }

    /**
     * Replace the ">=" constraints by the versions the update installed: "^1.2.3", or exact for pre-releases.
     */
    private function writeInstalledVersions(ComposerJsonEditor $editor, string $composerFile, UpgradePlan $plan): void
    {
        $lockData = (new JsonFile(Factory::getLockFile($composerFile)))->read();
        $versions = [];
        foreach (['packages', 'packages-dev'] as $section) {
            $packages = is_array($lockData) && is_array($lockData[$section] ?? null) ? $lockData[$section] : [];
            foreach ($packages as $package) {
                $versions[(string)$package['name']] = (string)$package['version'];
            }
        }

        $constraintFor = static function (string $name) use ($versions): ?string {
            if (!isset($versions[$name])) {
                return null;
            }
            $version = ltrim($versions[$name], 'v');
            return VersionParser::parseStability($version) === 'stable' ? '^' . $version : $version;
        };

        foreach ($plan->upgrades as $upgrade) {
            $constraint = $constraintFor($upgrade->name);
            if ($constraint === null) {
                continue;
            }
            foreach ($upgrade->rootSections as $section) {
                $editor->setConstraint($composerFile, $section, $upgrade->name, $constraint);
            }
        }
        foreach ($plan->localChanges as $change) {
            foreach ($change->bumpAfterUpdate as $name) {
                $constraint = $constraintFor($name);
                if ($constraint !== null) {
                    $editor->setConstraint($change->composerFile, 'require', $name, $constraint);
                }
            }
        }
    }

    private function showUpdateFailure(SymfonyStyle $io, UpgradePlan $plan): void
    {
        $io->error('Composer could not find package versions that work together with ' . $plan->targetLabel() . '. All composer.json changes have been reverted.');
        $io->writeln('The problems Composer reported above name the packages involved. Typical causes:');
        $io->listing([
            'A package supports ' . $plan->targetLabel() . ', but requires a version of another package that does not.',
            'A requirement in your composer.json limits a library that ' . $plan->targetLabel() . ' needs in a newer version.',
        ]);
        $io->writeln('To see which installed packages hold back the upgrade, run: <info>composer why-not typo3/cms-core ' . ltrim($plan->targetVersion, 'v') . '</info>');
    }
}
