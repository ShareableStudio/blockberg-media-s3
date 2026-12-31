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

use Blockberg\Media\Exception\ConflictException;
use Blockberg\Media\Exception\InvalidPathException;
use Blockberg\Media\Exception\NotFoundException;
use Blockberg\Media\Exception\StorageException;
use Blockberg\Media\Security\FileType;
use Blockberg\Media\Storage\Storage;
use Blockberg\Media\Storage\StoragePath;
use Blockberg\Media\Storage\StoredItem;

/**
 * Files in a bucket.
 *
 * A bucket has no folders, only keys such as `images/cat.jpg`. A folder is there when something is below it, or when
 * it has an empty object with a slash at the end, `images/`. The consoles of the services do the same.
 *
 * A folder can't be moved in one step: its objects are copied, then the old ones deleted. When a copy fails, the
 * copies are removed and the folder stays where it was. When only the deleting fails, both are there: nothing is lost.
 *
 * @internal
 */
final class S3Storage implements Storage
{
    private const FOLDER_MIME = 'application/x-directory';

    /** @var array<string, string>|null by extension */
    private ?array $mimes = null;

    public function __construct(
        private readonly Bucket $bucket,
    ) {
    }

    public function list(StoragePath $folder): array
    {
        $below = $this->below($folder);
        [$objects, $prefixes] = $this->bucket->level($below);
        if (!$folder->isRoot() && ($objects === [] && $prefixes === [] || $this->bucket->find($folder->value) !== null)) {
            throw new NotFoundException('The folder does not exist.');
        }

        $items = [];
        foreach ($prefixes as $prefix) {
            $path = $this->path(substr($prefix, 0, -1));
            if ($path !== null) {
                $items[$path->value] = new StoredItem($path, true, 0, 0);
            }
        }
        // After the folders: a file with the name of a folder hides it, as it does in info().
        foreach ($objects as $object) {
            $path = $this->path($object->key);
            if ($path !== null) {
                $items[$path->value] = $this->file($path, $object);
            }
        }

        return array_values($items);
    }

    public function info(StoragePath $path): ?StoredItem
    {
        if ($path->isRoot()) {
            return new StoredItem($path, true, 0, 0);
        }

        [$object, $isFolder] = $this->bucket->lookUp($path->value, $this->below($path));

        return match (true) {
            $object !== null => $this->file($path, $object),
            $isFolder => new StoredItem($path, true, 0, 0),
            default => null,
        };
    }

    public function isTaken(StoragePath $path): bool
    {
        return $this->info($path) !== null;
    }

    public function read(StoragePath $file)
    {
        $object = $file->isRoot() ? null : $this->bucket->find($file->value);
        if ($object === null) {
            throw new NotFoundException('The file does not exist.');
        }

        return ObjectStream::open($this->bucket, $object);
    }

    public function write(StoragePath $file, $content, bool $replace = false): void
    {
        $this->needFolderFor($file);
        $there = $this->info($file);
        if ($there !== null && ($there->isFolder || !$replace)) {
            throw $this->taken();
        }

        $body = $this->fromItsStart($content);
        if ($replace) {
            $this->bucket->put($file->value, $body, $this->mime($file->value));
        } elseif (!$this->bucket->create($file->value, $body, $this->mime($file->value))) {
            throw $this->taken();
        }
    }

    public function move(StoragePath $from, StoragePath $to): void
    {
        $this->refuseRoot($from);
        $source = $this->info($from) ?? throw new NotFoundException('The file or folder does not exist.');
        if ($source->isFolder && $to->isWithin($from) && !$to->equals($from)) {
            throw new InvalidPathException('A folder can\'t be moved into itself.');
        }
        $this->needFolderFor($to);
        if ($to->equals($from)) {
            return;
        }

        $keys = $source->isFolder ? $this->keysBelow($from, $to) : [$from->value => $to->value];
        $this->bucket->check(array_values($keys));
        // The folder it was in stays, also when this was the last thing in it.
        $this->keepFolder($from->parent());
        $this->copyTo($to, $source->isFolder, $keys);
        $this->bucket->delete(array_map('strval', array_keys($keys)));
    }

    public function copy(StoragePath $from, StoragePath $to): void
    {
        $this->refuseRoot($from);
        $source = $this->info($from) ?? throw new NotFoundException('The file or folder does not exist.');
        if ($source->isFolder && $to->isWithin($from)) {
            throw new InvalidPathException('A folder can\'t be copied into itself.');
        }
        $this->needFolderFor($to);

        $keys = [$from->value => $to->value];
        if ($source->isFolder) {
            // Only what the library shows.
            $keys = array_filter(
                $this->keysBelow($from, $to),
                fn (string|int $key): bool => $this->path(rtrim((string) $key, '/')) !== null,
                ARRAY_FILTER_USE_KEY,
            );
        }
        $this->copyTo($to, $source->isFolder, $keys);
    }

    public function delete(StoragePath $path): void
    {
        $this->refuseRoot($path);
        $item = $this->info($path) ?? throw new NotFoundException('The file or folder does not exist.');

        $keys = $item->isFolder ? $this->bucket->keys($this->below($path)) : [$path->value];
        $this->keepFolder($path->parent());
        $this->bucket->delete($keys);
    }

    public function createFolder(StoragePath $folder): void
    {
        $this->needFolderFor($folder);
        if ($this->isTaken($folder) || !$this->makeFolder($folder)) {
            throw $this->taken();
        }
    }

    /**
     * Takes the new name in one step first, so two requests can't both get it. Then copies.
     *
     * @param array<string, string> $keys to by from
     */
    private function copyTo(StoragePath $to, bool $isFolder, array $keys): void
    {
        $reserved = !$this->isTaken($to) && ($isFolder
            ? $this->makeFolder($to)
            : $this->bucket->create($to->value, '', $this->mime($to->value)));
        if (!$reserved) {
            throw $this->taken();
        }

        try {
            // The empty object of the new folder was just made.
            $this->bucket->copy(array_diff($keys, [$this->below($to)]), fn (string $key): string => $this->mime($key));
        } catch (\Throwable $error) {
            try {
                $this->bucket->delete(array_values(array_unique([$isFolder ? $this->below($to) : $to->value, ...array_values($keys)])));
            } catch (StorageException) {
                // The first error says what went wrong.
            }

            throw $error;
        }
    }

    /**
     * @return array<string, string> the new key of everything in the folder, by its key
     */
    private function keysBelow(StoragePath $from, StoragePath $to): array
    {
        $keys = [];
        foreach ($this->bucket->keys($this->below($from)) as $key) {
            $keys[$key] = $this->below($to) . substr($key, strlen($this->below($from)));
        }

        return $keys;
    }

    private function needFolderFor(StoragePath $path): void
    {
        $this->refuseRoot($path);
        if ($this->info($path->parent())?->isFolder !== true) {
            throw new NotFoundException('The folder does not exist.');
        }
    }

    private function keepFolder(StoragePath $folder): void
    {
        // Asked first: a service may refuse to write the same key many times in a row, as when many files are deleted.
        if (!$folder->isRoot() && $this->bucket->find($this->below($folder)) === null) {
            $this->makeFolder($folder);
        }
    }

    /** False when it has its empty object already. */
    private function makeFolder(StoragePath $folder): bool
    {
        return $this->bucket->create($this->below($folder), '', self::FOLDER_MIME);
    }

    private function below(StoragePath $folder): string
    {
        return $folder->isRoot() ? '' : $folder->value . '/';
    }

    /** Null for what the library can't have, such as a hidden file or the empty object of a folder. */
    private function path(string $key): ?StoragePath
    {
        $path = StoragePath::tryFrom($key);

        return $path === null || $path->isRoot() ? null : $path;
    }

    private function file(StoragePath $path, StoredObject $object): StoredItem
    {
        return new StoredItem($path, false, $object->size, $object->modified, $object->etag);
    }

    /** The browser gets the file from the bucket, with this type: never a type that runs, whatever the name says. */
    private function mime(string $key): string
    {
        if (str_ends_with($key, '/')) {
            return self::FOLDER_MIME;
        }
        if ($this->mimes === null) {
            $this->mimes = [];
            foreach (FileType::known() as $type) {
                $this->mimes += array_fill_keys($type->extensions, $type->mime);
            }
        }

        return $this->mimes[strtolower(pathinfo($key, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /**
     * The client sends a stream from its start and needs its length.
     *
     * @param resource $content
     *
     * @return resource
     */
    private function fromItsStart($content)
    {
        $about = stream_get_meta_data($content);
        // A stream of ours asks the bucket for more, which the client can't do while it is sending.
        if ($about['seekable'] && ftell($content) === 0 && !($about['wrapper_data'] ?? null) instanceof ObjectStream) {
            return $content;
        }

        $copy = tmpfile();
        if ($copy === false || stream_copy_to_stream($content, $copy) === false || !rewind($copy)) {
            throw new StorageException('Could not write a temporary file.');
        }

        return $copy;
    }

    private function refuseRoot(StoragePath $path): void
    {
        if ($path->isRoot()) {
            throw new InvalidPathException('This can\'t be done with the main folder.');
        }
    }

    private function taken(): ConflictException
    {
        return new ConflictException('Something with this name exists already.');
    }
}
