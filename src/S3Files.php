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

use AsyncAws\Core\HttpClient\AwsRetryStrategy;
use AsyncAws\S3\S3Client;
use Blockberg\Media\Exception\ConfigException;
use Blockberg\Media\Floe\StoresData;
use Blockberg\Media\Floe\StoresFiles;
use Blockberg\Media\Storage\DataStorage;
use Blockberg\Media\Storage\Storage;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;

/**
 * Keeps the files in a bucket of Amazon S3, Cloudflare R2, or another service that speaks the same language.
 *
 *     floes: [S3Files::r2(accountId: '…', bucket: 'media', key: '…', secret: '…', dataBucket: 'media-data')]
 *
 * People open the files at the public address of the bucket, the `url` of Config. The data bucket holds thumbnails,
 * alt texts and captions, and must not be public. Without one they stay in `dataFolder` on this server.
 */
final class S3Files implements StoresFiles, StoresData
{
    private const CONNECTIONS = 20;

    private readonly Bucket $files;
    private readonly ?Bucket $data;

    /**
     * For a client made by yourself; the named constructors are easier.
     */
    public function __construct(S3Client $client, string $bucket, ?string $dataBucket = null, string $prefix = '')
    {
        if ($bucket === '' || $dataBucket === '') {
            throw new ConfigException('The name of a bucket is empty.');
        }
        if ($dataBucket === $bucket) {
            throw new ConfigException('The data needs a bucket of its own: the one with the files is public.');
        }

        $prefix = trim($prefix, '/');
        if (array_intersect(['.', '..'], explode('/', $prefix)) !== []) {
            throw new ConfigException('The prefix can\'t have "." or ".." as a name.');
        }
        $this->files = new Bucket($client, $bucket, $prefix === '' ? '' : $prefix . '/');
        $this->data = $dataBucket === null ? null : new Bucket($client, $dataBucket, $prefix === '' ? '' : $prefix . '/');
    }

    /**
     * Amazon S3. Without a key, the ones of the server are used: environment, shared file, or the role of the machine.
     *
     * @param string $prefix a folder in the bucket, when it is not only for this library
     */
    public static function aws(
        string $region,
        string $bucket,
        #[\SensitiveParameter]
        ?string $key = null,
        #[\SensitiveParameter]
        ?string $secret = null,
        ?string $dataBucket = null,
        string $prefix = '',
    ): self {
        if ($region === '') {
            throw new ConfigException('Give the region of the bucket, such as "eu-central-1".');
        }

        return new self(self::client(['region' => $region], $key, $secret), $bucket, $dataBucket, $prefix);
    }

    /**
     * Cloudflare R2.
     *
     * @param string $jurisdiction `eu` or `fedramp` for a bucket made with one
     */
    public static function r2(
        string $accountId,
        string $bucket,
        #[\SensitiveParameter]
        string $key,
        #[\SensitiveParameter]
        string $secret,
        ?string $dataBucket = null,
        string $prefix = '',
        string $jurisdiction = '',
    ): self {
        if (preg_match('/^[0-9a-f]{32}\z/i', $accountId) !== 1 || preg_match('/^[a-z]*\z/', $jurisdiction) !== 1) {
            throw new ConfigException('The account ID of Cloudflare has 32 letters and digits. It is on the page of R2.');
        }

        $host = $accountId . ($jurisdiction === '' ? '' : '.' . $jurisdiction) . '.r2.cloudflarestorage.com';

        return self::compatible('https://' . $host, $bucket, $key, $secret, $dataBucket, $prefix, 'auto');
    }

    /** Another service with the same API. It has to support `If-None-Match` when writing. */
    public static function compatible(
        string $endpoint,
        string $bucket,
        #[\SensitiveParameter]
        string $key,
        #[\SensitiveParameter]
        string $secret,
        ?string $dataBucket = null,
        string $prefix = '',
        string $region = 'us-east-1',
    ): self {
        if (preg_match('#^https?://[^/]+#i', $endpoint) !== 1) {
            throw new ConfigException('The endpoint has to start with "https://" or "http://".');
        }

        $options = ['region' => $region, 'endpoint' => rtrim($endpoint, '/'), 'pathStyleEndpoint' => 'true'];

        return new self(self::client($options, $key, $secret), $bucket, $dataBucket, $prefix);
    }

    public function storage(): Storage
    {
        return new S3Storage($this->files);
    }

    public function dataStorage(): ?DataStorage
    {
        return $this->data === null ? null : new S3DataStorage($this->data);
    }

    /**
     * @param array<string, string> $options
     */
    private static function client(array $options, #[\SensitiveParameter] ?string $key, #[\SensitiveParameter] ?string $secret): S3Client
    {
        if ($key === '' || $secret === '' || ($key === null) !== ($secret === null)) {
            throw new ConfigException('The key and the secret of the bucket belong together: one of them is missing.');
        }

        $options += $key === null ? [] : ['accessKeyId' => $key, 'accessKeySecret' => $secret];
        // As the client makes it, but never packed: the length of a packed answer is not the length of the file.
        $http = HttpClient::create(['headers' => ['Accept-Encoding' => 'identity']], self::CONNECTIONS);

        return new S3Client($options, null, new RetryableHttpClient($http, new AwsRetryStrategy(), 3));
    }
}
