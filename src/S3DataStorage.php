<?php

/**
 * This file is part of Blockberg Media.
 *
 * @copyright 2026 Shareable.Studio
 * @author    Yang <yang@shareable.studio>
 * @link      https://blockberg.dev
 * @license   MIT (see LICENSE)
 */

declare(strict_types=1);

namespace Blockberg\Media\S3;

use Blockberg\Media\Storage\DataStorage;
use Blockberg\Media\Storage\StoragePath;

/**
 * The library's own data in a bucket nobody else can read. The keys are the paths PrivateFiles uses.
 *
 * @internal
 */
final class S3DataStorage implements DataStorage
{
    public function __construct(
        private readonly Bucket $bucket,
    ) {
    }

    public function read(string $area, StoragePath $path, string $name): ?string
    {
        return $this->bucket->content($this->below($area, $path) . '.' . $name);
    }

    public function readMany(string $area, array $paths, string $name): array
    {
        $folders = $keys = [];
        foreach ($paths as $path) {
            $folders[$path->parent()->value][] = $path;
        }
        foreach ($folders as $files) {
            // Most files have none. One look at the folder tells which ones do.
            $there = count($files) > 2 ? array_flip($this->bucket->level($this->below($area, $files[0]->parent()))[1]) : null;
            foreach ($files as $file) {
                if ($there === null || $file->isRoot() || isset($there[$this->below($area, $file)])) {
                    $keys[$file->value] = $this->below($area, $file) . '.' . $name;
                }
            }
        }

        return $this->bucket->contents($keys);
    }

    public function write(string $area, StoragePath $path, string $name, string $content): void
    {
        $this->bucket->put($this->below($area, $path) . '.' . $name, $content, 'application/octet-stream');
    }

    public function delete(string $area, StoragePath $path): void
    {
        $this->bucket->delete($this->bucket->keys($this->below($area, $path)));
    }

    public function move(string $area, StoragePath $from, StoragePath $to): void
    {
        if ($from->equals($to)) {
            return;
        }

        $keys = $this->newKeys($area, $from, $to);
        if ($keys !== []) {
            $this->bucket->check(array_values($keys));
            $this->delete($area, $to);
            $this->bucket->copy($keys);
            $this->bucket->delete(array_map('strval', array_keys($keys)));
        }
    }

    public function copy(string $area, StoragePath $from, StoragePath $to): void
    {
        $this->bucket->copy($this->newKeys($area, $from, $to));
    }

    /**
     * @return array<string, string> to by from
     */
    private function newKeys(string $area, StoragePath $from, StoragePath $to): array
    {
        $keys = [];
        foreach ($this->bucket->keys($this->below($area, $from)) as $key) {
            $keys[$key] = $this->below($area, $to) . substr($key, strlen($this->below($area, $from)));
        }

        return $keys;
    }

    private function below(string $area, StoragePath $path): string
    {
        return $area . '/' . ($path->isRoot() ? '' : $path->value . '/');
    }
}
