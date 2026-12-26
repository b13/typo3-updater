<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Tests\Unit\Composer;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use B13\Typo3Updater\Composer\ManualCommands;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ManualCommandsTest extends TestCase
{
    #[Test]
    public function writesConstraintsBeforeUpdatingWithAllDependencies(): void
    {
        $commands = ManualCommands::forUpdate(
            ['typo3/cms-core' => '^14.3', 'vendor/ext' => '^3.0.1'],
            [],
            [],
            ['typo3/cms-core', 'vendor/ext'],
        );

        self::assertSame([
            "composer require --no-update 'typo3/cms-core:^14.3' 'vendor/ext:^3.0.1'",
            'composer update typo3/cms-core vendor/ext -W',
        ], $commands);
    }

    #[Test]
    public function writesDevConstraintsAndRemovalsSeparately(): void
    {
        $commands = ManualCommands::forUpdate(
            ['typo3/cms-core' => '^14.3'],
            ['vendor/dev-ext' => '2.0.0-beta1'],
            ['vendor/abandoned'],
            ['typo3/cms-core', 'vendor/dev-ext', 'vendor/abandoned'],
        );

        self::assertSame([
            "composer require --no-update 'typo3/cms-core:^14.3'",
            "composer require --dev --no-update 'vendor/dev-ext:2.0.0-beta1'",
            'composer remove --no-update vendor/abandoned',
            'composer update typo3/cms-core vendor/dev-ext vendor/abandoned -W',
        ], $commands);
    }

    #[Test]
    public function describesTheChangeOfALocalPackage(): void
    {
        self::assertSame(
            'In packages/site/composer.json, set typo3/cms-core to "^14.3", acme/news to ">=3.0.0"',
            ManualCommands::forLocalPackage('packages/site/composer.json', ['typo3/cms-core' => '^14.3', 'acme/news' => '>=3.0.0'])
        );
    }
}
