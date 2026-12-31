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

use Blockberg\Media\Exception\StorageException;

/**
 * Reads an object as a PHP stream, piece by piece: the size of a picture needs its first bytes only, and a large film
 * never has to fit into the memory.
 *
 * @internal
 */
final class ObjectStream
{
    private const PROTOCOL = 'blockberg-media-s3';

    /** Enough for the header of a picture. */
    private const FIRST_BYTES = 262144;
    private const NEXT_BYTES = 4194304;

    /** @var resource|null set by PHP */
    public $context;

    private Bucket $bucket;
    private StoredObject $object;
    private int $position = 0;
    private string $piece = '';
    private int $pieceStart = 0;

    /**
     * @return resource
     */
    public static function open(Bucket $bucket, StoredObject $object)
    {
        if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        $context = stream_context_create([self::PROTOCOL => ['bucket' => $bucket, 'object' => $object]]);
        $stream = @fopen(self::PROTOCOL . '://object', 'rb', false, $context);
        if ($stream === false) {
            throw new StorageException('The object could not be opened.');
        }

        return $stream;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        // Without these somebody opened the address by himself: there is nothing to read then.
        $given = $this->context === null ? [] : stream_context_get_options($this->context)[self::PROTOCOL] ?? [];
        if (!($given['bucket'] ?? null) instanceof Bucket || !($given['object'] ?? null) instanceof StoredObject) {
            return false;
        }

        $this->bucket = $given['bucket'];
        $this->object = $given['object'];

        return true;
    }

    public function stream_read(int $count): string
    {
        if ($this->stream_eof()) {
            return '';
        }

        $offset = $this->position - $this->pieceStart;
        if ($offset < 0 || $offset >= strlen($this->piece)) {
            $wanted = $this->position === 0 ? self::FIRST_BYTES : self::NEXT_BYTES;
            $length = min($wanted, $this->object->size - $this->position);
            $this->piece = $this->bucket->part($this->object->key, $this->position, $length, $this->object->etag);
            $this->pieceStart = $this->position;
            $offset = 0;
            if ($this->piece === '') {
                throw new StorageException('The object ended too early.');
            }
        }

        $read = substr($this->piece, $offset, $count);
        $this->position += strlen($read);

        return $read;
    }

    public function stream_eof(): bool
    {
        return $this->position >= $this->object->size;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        $position = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $this->object->size + $offset,
            default => -1,
        };
        if ($position < 0 || $position > $this->object->size) {
            return false;
        }
        $this->position = $position;

        return true;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['mode' => 0o100444, 'size' => $this->object->size, 'mtime' => $this->object->modified];
    }

    public function stream_set_option(int $option, int $first, ?int $second): bool
    {
        return false;
    }
}
