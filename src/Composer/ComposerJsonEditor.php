<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Composer;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Composer\Json\JsonFile;
use Composer\Json\JsonManipulator;

/**
 * Changes requirements in composer.json files, keeping their formatting like "composer require" does,
 * and restores the original files on request.
 */
final class ComposerJsonEditor
{
    /** @var array<string, string> File => original contents */
    private array $originals = [];

    public function __construct(private readonly bool $sortPackages = false) {}

    public function setConstraint(string $file, string $section, string $packageName, string $constraint): void
    {
        $this->edit(
            $file,
            fn(JsonManipulator $manipulator): bool => $manipulator->addLink($section, $packageName, $constraint, $this->sortPackages),
            static function (array &$data) use ($section, $packageName, $constraint): void {
                $data[$section][$packageName] = $constraint;
            }
        );
    }

    public function remove(string $file, string $packageName): void
    {
        foreach (['require', 'require-dev'] as $section) {
            $data = (new JsonFile($file))->read();
            if (!is_array($data) || !isset($data[$section][$packageName])) {
                continue;
            }
            $this->edit(
                $file,
                static fn(JsonManipulator $manipulator): bool => $manipulator->removeSubNode($section, $packageName),
                static function (array &$data) use ($section, $packageName): void {
                    unset($data[$section][$packageName]);
                }
            );
        }
    }

    /**
     * Write back the original contents of every changed file.
     */
    public function restore(): void
    {
        foreach ($this->originals as $file => $contents) {
            file_put_contents($file, $contents);
        }
        $this->originals = [];
    }

    /**
     * @param callable(JsonManipulator): bool $manipulate
     * @param callable(array<string, mixed>&): void $fallback Changes the decoded data where the manipulator cannot
     */
    private function edit(string $file, callable $manipulate, callable $fallback): void
    {
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new \RuntimeException('Cannot read ' . $file);
        }
        $this->originals[$file] ??= $contents;

        $manipulator = new JsonManipulator($contents);
        if ($manipulate($manipulator)) {
            file_put_contents($file, $manipulator->getContents());
            return;
        }

        $jsonFile = new JsonFile($file);
        $data = $jsonFile->read();
        if (!is_array($data)) {
            throw new \RuntimeException('Cannot change ' . $file . ': it does not contain a JSON object.');
        }
        $fallback($data);
        $jsonFile->write($data);
    }
}
