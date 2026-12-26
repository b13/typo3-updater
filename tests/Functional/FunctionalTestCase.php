<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Tests\Functional;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use B13\Typo3Updater\Tests\Functional\Fixtures\PackageCatalogue;
use Composer\Composer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Runs the plugin commands with the real Composer binary against throw-away projects.
 *
 * All packages come from a local artifact repository built from PackageCatalogue,
 * Packagist is disabled, so the tests run offline and resolve the same way every time.
 */
abstract class FunctionalTestCase extends TestCase
{
    private const PLUGIN_VERSION = '1.0.0';

    private static ?string $workspace = null;

    protected string $projectDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_VERSION_ID < 80200) {
            self::markTestSkipped('The fixtures need PHP 8.2, like TYPO3 13 and typo3/class-alias-loader 2.');
        }
        $this->projectDir = self::workspace() . '/projects/' . bin2hex(random_bytes(6));
        mkdir($this->projectDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (!$this->status()->isFailure() && !$this->status()->isError() || getenv('TYPO3_UPDATER_KEEP_PROJECTS') === false) {
            (new Filesystem())->remove($this->projectDir);
        }
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$workspace !== null && getenv('TYPO3_UPDATER_KEEP_PROJECTS') === false) {
            (new Filesystem())->remove(self::$workspace);
            self::$workspace = null;
        }
        parent::tearDownAfterClass();
    }

    /**
     * Create a project on the given core major and install it.
     *
     * @param array<string, string> $require Additional requirements besides the core packages
     * @param array<string, mixed> $composerJson Merged into the generated composer.json
     */
    protected function createProject(int $major, array $require = [], array $composerJson = []): void
    {
        $coreConstraint = '^' . implode('.', array_slice(explode('.', PackageCatalogue::CORE[$major]['version']), 0, 2));
        $coreRequire = ['typo3/cms-core' => $coreConstraint];
        foreach (PackageCatalogue::SYSTEM_EXTENSIONS as $systemExtension) {
            $coreRequire[$systemExtension] = $coreConstraint;
        }

        $data = array_replace_recursive([
            'name' => 'acme/project',
            'version' => '1.0.0',
            'require' => ['b13/typo3-updater' => self::PLUGIN_VERSION] + $coreRequire + $require,
            'repositories' => [
                ['type' => 'artifact', 'url' => self::workspace() . '/artifacts'],
                [
                    'type' => 'path',
                    'url' => dirname(__DIR__, 2),
                    'options' => ['symlink' => true, 'versions' => ['b13/typo3-updater' => self::PLUGIN_VERSION]],
                ],
                ['packagist.org' => false],
            ],
            // Listed one by one, Composer 2.3.0 fails on "allow-plugins": true
            'config' => ['allow-plugins' => [
                'b13/typo3-updater' => true,
                'typo3/class-alias-loader' => true,
                'typo3/cms-composer-installers' => true,
            ]],
        ], $composerJson);

        if (is_dir($this->projectDir . '/packages')) {
            array_unshift($data['repositories'], ['type' => 'path', 'url' => 'packages/*', 'options' => ['symlink' => true]]);
        }

        $this->writeJson($this->projectDir . '/composer.json', $data);
        $this->assertComposerSucceeds('install');
    }

    /**
     * Add a local package (e.g. a site package) below packages/, installed from a path repository.
     * Call it before createProject().
     *
     * @param array<string, string> $require
     */
    protected function addLocalPackage(string $name, array $require): void
    {
        $this->writeJson($this->projectDir . '/packages/' . basename($name) . '/composer.json', [
            'name' => $name,
            'version' => '1.0.0',
            'type' => 'typo3-cms-extension',
            'require' => $require,
            'extra' => ['typo3/cms' => ['extension-key' => str_replace('-', '_', basename($name))]],
        ]);
    }

    /**
     * Pretend the project was installed a while ago: lock the installed versions,
     * then widen the constraints in composer.json without updating.
     *
     * @param array<string, string> $require
     */
    protected function widenConstraints(array $require): void
    {
        $data = $this->readJson($this->projectDir . '/composer.json');
        $data['require'] = array_replace($data['require'], $require);
        $this->writeJson($this->projectDir . '/composer.json', $data);
        $this->assertComposerSucceeds('update --lock');
    }

    /**
     * @return array<string, string>
     */
    protected function rootRequire(string $section = 'require'): array
    {
        return $this->readJson($this->projectDir . '/composer.json')[$section] ?? [];
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function writeJson(string $file, array $data): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * @return array<string, mixed>
     */
    protected function readJson(string $file): array
    {
        $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    /**
     * Run Composer in the project, non-interactive unless answers are given.
     *
     * @param list<string> $answers Answers to the questions, in order
     * @return array{int, string} Exit code and combined output
     */
    protected function runComposer(string $arguments, array $answers = []): array
    {
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/vendor/bin/composer', ...explode(' ', $arguments), '--no-ansi'];
        if ($answers === []) {
            $command[] = '--no-interaction';
        }

        $process = new Process($command, $this->projectDir, [
            'COMPOSER_HOME' => self::workspace() . '/composer-home',
            'COMPOSER_CACHE_DIR' => self::workspace() . '/composer-cache',
            'COMPOSER_NO_AUDIT' => '1',
            'COMPOSER_ALLOW_SUPERUSER' => '1',
            // Wide enough that messages are not wrapped
            'COLUMNS' => '300',
            // Composer reads answers from a pipe only in this mode, it also turns off GitHub Actions annotations
            'COMPOSER_TESTS_ARE_RUNNING' => $answers === [] ? false : '1',
        ]);
        $process->setTimeout(300);
        if ($answers !== []) {
            if (version_compare(Composer::getVersion(), '2.6.0', '<')) {
                self::markTestSkipped('Composer reads answers from a pipe from version 2.6 on.');
            }
            $process->setInput(implode("\n", $answers) . "\n");
        }
        $process->run();

        return [(int)$process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    protected function assertComposerSucceeds(string $arguments): string
    {
        [$exitCode, $output] = $this->runComposer($arguments);
        self::assertSame(0, $exitCode, 'composer ' . $arguments . " failed:\n" . $output);
        return $output;
    }

    /**
     * Installed version of a package, as Composer recorded it, or null if not installed.
     */
    protected function installedVersion(string $packageName): ?string
    {
        $installed = $this->readJson($this->projectDir . '/vendor/composer/installed.json');
        foreach ($installed['packages'] ?? [] as $package) {
            if (($package['name'] ?? '') === $packageName) {
                return $package['version'];
            }
        }
        return null;
    }

    protected static function workspace(): string
    {
        if (self::$workspace !== null) {
            return self::$workspace;
        }
        $workspace = sys_get_temp_dir() . '/typo3-updater-functional-' . getmypid();
        (new Filesystem())->remove($workspace);
        mkdir($workspace . '/artifacts', 0777, true);
        self::buildArtifacts($workspace . '/artifacts');
        return self::$workspace = $workspace;
    }

    private static function buildArtifacts(string $directory): void
    {
        foreach (PackageCatalogue::CORE as $major => $core) {
            // Like the real core, it ships a class alias map, which makes class-alias-loader write its include file
            self::writeArtifact($directory, [
                'name' => 'typo3/cms-core',
                'version' => $core['version'],
                'type' => 'typo3-cms-framework',
                'require' => $core['require'],
                'extra' => [
                    'typo3/cms' => ['extension-key' => 'core'],
                    'typo3/class-alias-loader' => ['class-alias-maps' => ['Migrations/Code/ClassAliasMap.php']],
                ],
            ], null, [
                'Migrations/Code/ClassAliasMap.php' => "<?php\nreturn ['TYPO3\\\\CMS\\\\Core\\\\OldName' => 'TYPO3\\\\CMS\\\\Core\\\\NewName'];\n",
            ]);
            foreach (PackageCatalogue::SYSTEM_EXTENSIONS as $name) {
                $replace = [];
                foreach (PackageCatalogue::MERGED_SYSTEM_EXTENSIONS as $mergedName => $mergedInto) {
                    if ($mergedInto === $name && $major > PackageCatalogue::REMOVED_SYSTEM_EXTENSIONS[$mergedName]) {
                        $replace[$mergedName] = 'self.version';
                    }
                }
                self::writeArtifact($directory, [
                    'name' => $name,
                    'version' => $core['version'],
                    'type' => 'typo3-cms-framework',
                    'require' => ['typo3/cms-core' => $core['version']],
                    'replace' => $replace,
                    'extra' => ['typo3/cms' => ['extension-key' => substr($name, strlen('typo3/cms-'))]],
                ]);
            }
        }

        foreach (PackageCatalogue::REMOVED_SYSTEM_EXTENSIONS as $name => $lastMajor) {
            foreach (PackageCatalogue::CORE as $major => $core) {
                if ($major <= $lastMajor) {
                    self::writeArtifact($directory, [
                        'name' => $name,
                        'version' => $core['version'],
                        'type' => 'typo3-cms-framework',
                        'require' => ['typo3/cms-core' => $core['version']],
                        'extra' => ['typo3/cms' => ['extension-key' => substr($name, strlen('typo3/cms-'))]],
                    ]);
                }
            }
        }

        foreach (PackageCatalogue::LIBRARIES as $name => $versions) {
            foreach ($versions as $version => $require) {
                self::writeArtifact($directory, ['name' => $name, 'version' => $version, 'require' => $require]);
            }
        }

        foreach (PackageCatalogue::EXTENSIONS as $name => $versions) {
            foreach ($versions as $version => $require) {
                self::writeArtifact($directory, [
                    'name' => $name,
                    'version' => $version,
                    'type' => 'typo3-cms-extension',
                    'require' => $require,
                    'extra' => ['typo3/cms' => ['extension-key' => str_replace(['acme/', '-'], ['', '_'], $name)]],
                ]);
            }
        }

        foreach (PackageCatalogue::PLUGINS as $versions) {
            foreach ($versions as $version => $sourceDirectory) {
                $source = __DIR__ . '/Fixtures/Plugins/' . $sourceDirectory;
                $composerJson = json_decode((string)file_get_contents($source . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
                self::writeArtifact($directory, ['version' => $version] + $composerJson, $source);
            }
        }
    }

    /**
     * @param array<string, mixed> $composerJson
     * @param array<string, string> $files Additional files: path => contents
     */
    private static function writeArtifact(string $directory, array $composerJson, ?string $sourceDirectory = null, array $files = []): void
    {
        $zip = new \ZipArchive();
        $file = $directory . '/' . str_replace('/', '--', $composerJson['name']) . '-' . $composerJson['version'] . '.zip';
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create ' . $file);
        }
        $zip->addFromString('composer.json', (string)json_encode($composerJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        if ($sourceDirectory !== null) {
            $sourceFiles = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sourceDirectory, \FilesystemIterator::SKIP_DOTS));
            foreach ($sourceFiles as $sourceFile) {
                $relativePath = substr($sourceFile->getPathname(), strlen($sourceDirectory) + 1);
                if ($relativePath !== 'composer.json') {
                    $zip->addFile($sourceFile->getPathname(), $relativePath);
                }
            }
        }
        foreach ($files as $path => $contents) {
            $zip->addFromString($path, $contents);
        }
        $zip->close();
    }
}
