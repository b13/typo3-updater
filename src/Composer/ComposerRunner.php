<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Composer;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Composer\Console\Application;
use Composer\Util\Platform;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Runs Composer commands for the update commands.
 *
 * Composer plugins may be replaced during an update while classes of their old version
 * are still loaded (e.g. typo3/class-alias-loader 1.x -> 2.x with TYPO3 14), which can
 * crash the autoload dump. The update therefore runs without autoloader and scripts in
 * this process, and "composer install" completes it in a new process.
 */
final class ComposerRunner
{
    private readonly string $composerBinary;

    public function __construct(
        private readonly InputInterface $input,
        private readonly OutputInterface $output,
        ?string $composerBinary = null,
    ) {
        $this->composerBinary = $composerBinary ?? (string)Platform::getEnv('COMPOSER_BINARY');
    }

    /**
     * Run a Composer command in this process, e.g. ['command' => 'require', 'packages' => [...]].
     *
     * @param array<string, mixed> $arguments
     */
    public function run(array $arguments): int
    {
        $application = new Application();
        $application->setAutoExit(false);

        return $application->run(new ArrayInput($arguments), $this->output);
    }

    /**
     * Update the given packages without autoloader and scripts, see class comment.
     *
     * @param list<string> $packages
     */
    public function update(array $packages, bool $withAllDependencies): int
    {
        $arguments = [
            'command' => 'update',
            'packages' => $packages,
            '--no-autoloader' => true,
            '--no-scripts' => true,
        ];
        if ($withAllDependencies) {
            $arguments['--with-all-dependencies'] = true;
        }

        return $this->run($arguments);
    }

    /**
     * Run "composer install" in a new PHP process, so that only the updated plugin classes are loaded.
     *
     * @throws \RuntimeException if the Composer binary is unknown
     */
    public function installInNewProcess(): int
    {
        return $this->runInNewProcess(['install']);
    }

    /**
     * Run a Composer command in a new PHP process, so that only the updated plugin classes are loaded.
     *
     * @param list<string> $arguments e.g. ['update', '--lock']
     * @throws \RuntimeException if the Composer binary is unknown
     */
    public function runInNewProcess(array $arguments): int
    {
        $process = new Process($this->buildCommand($arguments));
        $process->setTimeout(null);
        // Attach the terminal so that plugins and scripts can still ask questions
        if ($this->input->isInteractive() && stream_isatty(STDIN) && stream_isatty(STDOUT) && Process::isTtySupported()) {
            $process->setTty(true);
        }

        return $process->run(function (string $type, string $buffer): void {
            $this->output->write($buffer, false, OutputInterface::OUTPUT_RAW);
        });
    }

    /**
     * @param list<string> $arguments
     * @return list<string>
     * @throws \RuntimeException if the Composer binary is unknown
     */
    public function buildCommand(array $arguments): array
    {
        if ($this->composerBinary === '') {
            throw new \RuntimeException('Cannot start "composer ' . implode(' ', $arguments) . '": the environment variable COMPOSER_BINARY is not set.');
        }

        $command = [PHP_BINARY, $this->composerBinary, ...$arguments];
        $command[] = $this->output->isDecorated() ? '--ansi' : '--no-ansi';
        if (!$this->input->isInteractive()) {
            $command[] = '--no-interaction';
        }
        if ($this->output->isQuiet()) {
            $command[] = '--quiet';
        } elseif ($this->output->isDebug()) {
            $command[] = '-vvv';
        } elseif ($this->output->isVeryVerbose()) {
            $command[] = '-vv';
        } elseif ($this->output->isVerbose()) {
            $command[] = '-v';
        }

        return $command;
    }
}
