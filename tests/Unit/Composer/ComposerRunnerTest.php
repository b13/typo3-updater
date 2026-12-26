<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Tests\Unit\Composer;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use B13\Typo3Updater\Composer\ComposerRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

final class ComposerRunnerTest extends TestCase
{
    #[Test]
    public function installCommandRunsGivenComposerBinaryWithCurrentPhp(): void
    {
        $runner = new ComposerRunner(new ArrayInput([]), new BufferedOutput(), '/usr/local/bin/composer');

        self::assertSame([PHP_BINARY, '/usr/local/bin/composer', 'install', '--no-ansi'], $runner->buildInstallCommand());
    }

    #[Test]
    public function installCommandFailsWithoutComposerBinary(): void
    {
        $runner = new ComposerRunner(new ArrayInput([]), new BufferedOutput(), '');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('COMPOSER_BINARY');
        $runner->buildInstallCommand();
    }

    #[Test]
    public function installCommandPassesDecoration(): void
    {
        $runner = new ComposerRunner(new ArrayInput([]), new BufferedOutput(decorated: true), 'composer');

        self::assertContains('--ansi', $runner->buildInstallCommand());
    }

    #[Test]
    public function installCommandPassesNonInteractiveMode(): void
    {
        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $runner = new ComposerRunner($input, new BufferedOutput(), 'composer');

        self::assertContains('--no-interaction', $runner->buildInstallCommand());
    }

    public static function verbosityDataProvider(): \Generator
    {
        yield 'quiet' => [OutputInterface::VERBOSITY_QUIET, '--quiet'];
        yield 'verbose' => [OutputInterface::VERBOSITY_VERBOSE, '-v'];
        yield 'very verbose' => [OutputInterface::VERBOSITY_VERY_VERBOSE, '-vv'];
        yield 'debug' => [OutputInterface::VERBOSITY_DEBUG, '-vvv'];
    }

    #[Test]
    #[DataProvider('verbosityDataProvider')]
    public function installCommandPassesVerbosity(int $verbosity, string $expectedFlag): void
    {
        $runner = new ComposerRunner(new ArrayInput([]), new BufferedOutput($verbosity), 'composer');

        self::assertSame($expectedFlag, $runner->buildInstallCommand()[4]);
    }
}
