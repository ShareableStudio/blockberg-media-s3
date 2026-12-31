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

use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\Core\Result;
use AsyncAws\S3\Result\GetObjectOutput;
use AsyncAws\S3\S3Client;
use AsyncAws\S3\ValueObject\AwsObject;
use Blockberg\Media\Exception\StorageException;

/**
 * The calls to one bucket. Keys are given and returned without the prefix.
 *
 * @internal
 */
final class Bucket
{
    /** How many copies are sent before waiting for their answers. */
    private const AT_ONCE = 25;

    /** Tells our own object from one another request wrote. */
    private const MARK = 'blockberg-write';

    /** The most a service deletes in one call. */
    private const DELETE_AT_ONCE = 1000;

    public function __construct(
        private readonly S3Client $client,
        private readonly string $name,
        private readonly string $prefix = '',
    ) {
    }

    public function find(string $key): ?StoredObject
    {
        return $this->lookUp($key, null)[0];
    }

    /**
     * Asks both at once: what has this key, and is there anything below this prefix.
     *
     * @return array{?StoredObject, bool}
     */
    public function lookUp(string $key, ?string $below): array
    {
        $head = $this->client->headObject($this->place($key));
        $list = $below === null ? null : $this->client->listObjectsV2($this->listing($below) + ['MaxKeys' => 1]);

        try {
            $object = $this->call(static fn (): StoredObject => new StoredObject(
                $key,
                // Never 0 instead: the file would look empty.
                $head->getContentLength() ?? throw new StorageException('The bucket did not say how large an object is.'),
                (int) $head->getLastModified()?->getTimestamp(),
                (string) $head->getEtag(),
            ), [404]);
        } catch (StorageException $error) {
            $list?->cancel();

            throw $error;
        }
        $exists = $list !== null && $this->call(static function () use ($list): bool {
            foreach ($list->getContents(true) as $found) {
                return true;
            }

            return false;
        });

        return [$object, $exists];
    }

    /**
     * What is directly below the prefix.
     *
     * @return array{list<StoredObject>, list<string>} objects, and the prefixes one level deeper
     */
    public function level(string $below): array
    {
        return $this->call(function () use ($below): array {
            $objects = $prefixes = [];
            $result = $this->client->listObjectsV2($this->listing($below) + ['Delimiter' => '/']);
            $isEncoded = $result->getEncodingType() === 'url';
            foreach ($result as $found) {
                if ($found instanceof AwsObject) {
                    $objects[] = $this->object($found, $isEncoded);
                } else {
                    $prefixes[] = $this->key((string) $found->getPrefix(), $isEncoded);
                }
            }

            return [$objects, $prefixes];
        });
    }

    /**
     * Everything below the prefix, at any depth.
     *
     * @return list<string>
     */
    public function keys(string $below): array
    {
        return $this->call(function () use ($below): array {
            $keys = [];
            $result = $this->client->listObjectsV2($this->listing($below));
            $isEncoded = $result->getEncodingType() === 'url';
            foreach ($result->getContents() as $found) {
                $keys[] = $this->object($found, $isEncoded)->key;
            }

            return $keys;
        });
    }

    /** Null when it does not exist. */
    public function content(string $key): ?string
    {
        return $this->call(fn (): string => $this->client->getObject($this->place($key))->getBody()->getContentAsString(), [404]);
    }

    /**
     * @param array<string, string> $keys
     *
     * @return array<string, string> under the same names; without the ones that don't exist
     */
    public function contents(array $keys): array
    {
        $contents = [];
        foreach (array_chunk($keys, self::AT_ONCE, true) as $some) {
            $contents += $this->all(
                array_map(fn (string $key): GetObjectOutput => $this->client->getObject($this->place($key)), $some),
                static fn (GetObjectOutput $result): string => $result->getBody()->getContentAsString(),
                [404],
            );
        }

        return array_filter($contents, static fn (?string $content): bool => $content !== null);
    }

    /**
     * A part of an object, only as long as it is still the same one.
     *
     * @param int $length at least 1
     */
    public function part(string $key, int $from, int $length, string $etag): string
    {
        return $this->call(fn (): string => $this->client->getObject($this->place($key) + [
            'Range' => sprintf('bytes=%d-%d', $from, $from + $length - 1),
            'IfMatch' => $etag,
        ])->getBody()->getContentAsString());
    }

    /**
     * @param string|resource $content a resource is sent from its start
     */
    public function put(string $key, $content, string $mime): void
    {
        $this->call(fn (): bool => $this->client->putObject($this->place($key) + ['Body' => $content, 'ContentType' => $mime])->resolve());
    }

    /**
     * Writes the object only when there is none with this key, in one step.
     *
     * @param string|resource $content a resource is sent from its start
     */
    public function create(string $key, $content, string $mime): bool
    {
        $mark = bin2hex(random_bytes(8));
        $input = ['Body' => $content, 'ContentType' => $mime, 'IfNoneMatch' => '*', 'Metadata' => [self::MARK => $mark]];
        // 412: it exists. 409: somebody writes it right now.
        $isWritten = $this->call(fn (): bool => $this->client->putObject($this->place($key) + $input)->resolve(), [409, 412]);

        // The client repeats a request whose answer got lost. The first one may have written it: then it is ours.
        return $isWritten === true
            || $this->call(fn (): bool => ($this->client->headObject($this->place($key))->getMetadata()[self::MARK] ?? '') === $mark, [404]) === true;
    }

    /**
     * Replaces what is at the new keys.
     *
     * @param array<string, string>        $keys to by from
     * @param callable(string): string|null $mime of the new key; null keeps the one it has
     */
    public function copy(array $keys, ?callable $mime = null): void
    {
        $this->check(array_values($keys));
        foreach (array_chunk($keys, self::AT_ONCE, true) as $some) {
            $this->all(array_map(function (string|int $from, string $to) use ($mime) {
                $source = $this->name . '/' . $this->prefix . $from;

                return $this->client->copyObject($this->place($to) + [
                    'CopySource' => implode('/', array_map('rawurlencode', explode('/', $source))),
                ] + ($mime === null ? [] : ['MetadataDirective' => 'REPLACE', 'ContentType' => $mime($to)]));
            }, array_keys($some), $some), static function (Result $copy): void {
                // A copy that fails late is answered with 200 and the error in the body.
                if ((string) $copy->getCopyObjectResult()?->getETag() === '') {
                    throw new StorageException('The bucket could not copy an object.');
                }
            });
        }
    }

    /**
     * @param list<string> $keys
     */
    public function delete(array $keys): void
    {
        // Many go into XML, where the client drops `&` without a word, which names another object, and where some
        // characters can't be. In an address they can, but there `..` would lead to another object.
        $alone = array_values(array_filter($keys, fn (string $key): bool => !$this->isSafeInXml($this->prefix . $key)));
        $this->check($alone);
        $together = array_values(array_diff($keys, $alone));
        if (count($together) === 1 && !self::leavesItsFolder($together[0])) {
            [$alone, $together] = [$keys, []];
        }

        foreach (array_chunk($alone, self::AT_ONCE) as $some) {
            $this->all(
                array_map(fn (string $key): Result => $this->client->deleteObject($this->place($key)), $some),
                static function (Result $deleted): void {
                    $deleted->resolve();
                },
            );
        }
        foreach (array_chunk($together, self::DELETE_AT_ONCE) as $some) {
            $errors = $this->call(fn (): array => $this->client->deleteObjects([
                'Bucket' => $this->name,
                'Delete' => [
                    'Objects' => array_map(fn (string $key): array => ['Key' => $this->prefix . $key], $some),
                    'Quiet' => true,
                ],
            ])->getErrors());
            if ($errors !== []) {
                throw new StorageException(sprintf('The bucket could not delete %d objects: %s.', count($errors), $errors[0]->getCode()));
            }
        }
    }

    /**
     * @return array{Bucket: string, Key: string}
     */
    private function place(string $key): array
    {
        $this->check([$key]);

        return ['Bucket' => $this->name, 'Key' => $this->prefix . $key];
    }

    /**
     * To be called before the first change, when a change has several steps.
     *
     * @param list<string> $keys that will be part of an address
     */
    public function check(array $keys): void
    {
        foreach ($keys as $key) {
            if (self::leavesItsFolder($key)) {
                throw new StorageException('The bucket has a key with "." or ".." as a name. The library can\'t work with it.');
            }
        }
    }

    private function isSafeInXml(string $key): bool
    {
        return preg_match('/^[\x{20}-\x{25}\x{27}-\x{7E}\x{A0}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*\z/u', $key) === 1;
    }

    /** The library never makes such a key, another program may. In an address it would mean another object. */
    private static function leavesItsFolder(string $key): bool
    {
        return array_intersect(['.', '..'], explode('/', $key)) !== [];
    }

    /**
     * Encoded, because a key may have characters that XML can't.
     *
     * @return array{Bucket: string, Prefix: string, EncodingType: 'url'}
     */
    private function listing(string $below): array
    {
        return ['Bucket' => $this->name, 'Prefix' => $this->prefix . $below, 'EncodingType' => 'url'];
    }

    private function key(string $found, bool $isEncoded): string
    {
        return substr($isEncoded ? urldecode($found) : $found, strlen($this->prefix));
    }

    private function object(AwsObject $found, bool $isEncoded): StoredObject
    {
        return new StoredObject(
            $this->key((string) $found->getKey(), $isEncoded),
            (int) $found->getSize(),
            (int) $found->getLastModified()?->getTimestamp(),
            (string) $found->getEtag(),
        );
    }

    /**
     * Waits for all of them, also when one fails, so nothing is still running when the error is dealt with.
     *
     * @template T
     *
     * @param array<array-key, Result> $results
     * @param callable(Result): T      $read
     * @param list<int>                $expected answers that mean null
     *
     * @return array<array-key, T|null> under the same names
     */
    private function all(array $results, callable $read, array $expected = []): array
    {
        $values = [];
        $failed = null;
        foreach ($results as $name => $result) {
            try {
                $values[$name] = $this->call(static fn () => $read($result), $expected);
            } catch (StorageException $error) {
                $failed ??= $error;
            }
        }

        if ($failed !== null) {
            throw $failed;
        }

        return $values;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     * @param list<int>     $expected answers that mean null
     *
     * @return T|null
     */
    private function call(callable $work, array $expected = []): mixed
    {
        try {
            return $work();
        } catch (StorageException $error) {
            throw $error;
        } catch (HttpException $error) {
            $status = $error->getResponse()->getStatusCode();
            if (in_array($status, $expected, true) && $error->getAwsCode() !== 'NoSuchBucket') {
                return null;
            }

            throw new StorageException(sprintf('The bucket "%s" answered %d %s.', $this->name, $status, $error->getAwsCode()), 0, $error);
        } catch (\Exception $error) {
            // Not only the exceptions of the client: a connection lost in the middle of an answer comes from below it.
            throw new StorageException(sprintf('The bucket "%s" can\'t be reached.', $this->name), 0, $error);
        }
    }
}
