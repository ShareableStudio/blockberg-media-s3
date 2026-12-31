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

/** @internal */
final class StoredObject
{
    public function __construct(
        public readonly string $key,
        public readonly int $size,
        public readonly int $modified,
        public readonly string $etag,
    ) {
    }
}
