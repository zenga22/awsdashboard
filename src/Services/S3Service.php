<?php

namespace AwsDashboard\Services;

use AwsDashboard\Exception\AwsException;

class S3Service
{
    use CallsAws;

    /** Region used for account-level S3 calls (ListBuckets, bucket region lookup). */
    private const GLOBAL_REGION = 'us-east-1';

    public function __construct(private AwsClientFactory $clients)
    {
    }

    /**
     * List S3 buckets, optionally only those in one region.
     *
     * @throws AwsException
     */
    public function getBuckets(string $profile, ?string $regionFilter = null): array
    {
        $client = $this->clients->s3($profile, self::GLOBAL_REGION);
        $result = $this->call('s3', 'ListBuckets', fn() => $client->listBuckets());

        $buckets = [];
        foreach ($result['Buckets'] ?? [] as $bucket) {
            $name = $bucket['Name'];

            // ListBuckets may report BucketRegion; if not, look it up per bucket.
            $bucketRegion = $bucket['BucketRegion'] ?? null;
            if ($bucketRegion === null) {
                try {
                    $bucketRegion = $this->getBucketRegion($profile, $name);
                } catch (AwsException $e) {
                    // Credential/network problems affect every bucket: report them.
                    if ($e->isCredentialError() || $e->isConnectionError()) {
                        throw $e;
                    }
                    // Bucket deleted since it was listed: leave it out.
                    if ($e->isNotFound()) {
                        continue;
                    }
                    // Anything else: still list the bucket rather than fail the page.
                    $bucketRegion = 'unknown';
                }
            }

            if ($regionFilter !== null && $bucketRegion !== $regionFilter) {
                continue;
            }

            $buckets[] = [
                'Name'         => $name,
                'CreationDate' => self::formatDate($bucket['CreationDate'] ?? null),
                'Region'       => $bucketRegion,
            ];
        }

        usort($buckets, fn($a, $b) => strcasecmp($a['Name'], $b['Name']));
        return $buckets;
    }

    /**
     * Determine a bucket's region.
     *
     * Uses the SDK's determineBucketRegion(), which sends an unsigned HeadBucket
     * and reads the region S3 reports (x-amz-bucket-region header, or the error
     * body). Unlike GetBucketLocation, this works no matter which region the
     * client is configured for, so buckets in us-east-2 etc. resolve correctly.
     *
     * @throws AwsException
     * @throws \InvalidArgumentException
     */
    public function getBucketRegion(string $profile, string $bucketName): string
    {
        $this->assertBucketName($bucketName);
        $client = $this->clients->s3($profile, self::GLOBAL_REGION);

        $region = $this->call('s3', 'HeadBucket', fn() => $client->determineBucketRegion($bucketName));

        if (!is_string($region) || $region === '') {
            // S3 only omits the region when the bucket does not exist.
            throw new AwsException('s3', 'HeadBucket', 'NoSuchBucket', "Could not determine the region of bucket '{$bucketName}'.");
        }

        return $region;
    }

    /**
     * Region to use for a bucket's object operations.
     *
     * This is independent of the profile's configured regions, since a bucket
     * can live in any region. A well-formed region from the link (the bucket
     * list already knows each bucket's region) is used as-is; otherwise the
     * bucket's region is looked up.
     *
     * @throws AwsException
     * @throws \InvalidArgumentException
     */
    public function resolveBucketRegion(string $profile, string $bucket, ?string $regionHint): string
    {
        if ($regionHint !== null && preg_match('/^[a-z]{2,4}(-[a-z]+)+-\d{1,2}$/', $regionHint)) {
            return $regionHint;
        }
        return $this->getBucketRegion($profile, $bucket);
    }

    /**
     * List one page of a bucket "folder" (objects and sub-prefixes).
     *
     * @throws AwsException
     * @throws \InvalidArgumentException
     */
    public function listObjects(
        string $profile,
        string $region,
        string $bucket,
        string $prefix = '',
        ?string $continuationToken = null
    ): array {
        $this->assertBucketName($bucket);
        $client = $this->clients->s3($profile, $region);

        $params = [
            'Bucket'    => $bucket,
            'Delimiter' => '/',
            'MaxKeys'   => 1000,
        ];
        if ($prefix !== '') {
            $params['Prefix'] = $prefix;
        }
        if ($continuationToken !== null && $continuationToken !== '') {
            $params['ContinuationToken'] = $continuationToken;
        }

        $result = $this->call('s3', 'ListObjectsV2', fn() => $client->listObjectsV2($params));

        $objects = [];
        $totalSize = 0;
        foreach ($result['Contents'] ?? [] as $obj) {
            $key = $obj['Key'];
            if ($key === $prefix) {
                continue; // the folder marker object itself
            }
            $size = (int) ($obj['Size'] ?? 0);
            $totalSize += $size;
            $objects[] = [
                'Key'          => $key,
                'DisplayName'  => basename($key),
                'LastModified' => self::formatDate($obj['LastModified'] ?? null),
                'Size'         => $size,
                'StorageClass' => $obj['StorageClass'] ?? 'STANDARD',
                'ETag'         => $obj['ETag'] ?? '',
            ];
        }

        $prefixes = array_map(fn($cp) => $cp['Prefix'], $result['CommonPrefixes'] ?? []);
        sort($prefixes);

        return [
            'objects'     => $objects,
            'prefixes'    => $prefixes,
            'nextToken'   => ($result['IsTruncated'] ?? false) ? ($result['NextContinuationToken'] ?? null) : null,
            'totalSize'   => $totalSize,
            'objectCount' => count($objects),
        ];
    }

    /**
     * Get object metadata, or null if the object does not exist.
     *
     * @throws AwsException
     * @throws \InvalidArgumentException
     */
    public function getObjectDetails(string $profile, string $region, string $bucket, string $key): ?array
    {
        $this->assertBucketName($bucket);
        $client = $this->clients->s3($profile, $region);

        try {
            $result = $this->call('s3', 'HeadObject', fn() => $client->headObject([
                'Bucket' => $bucket,
                'Key'    => $key,
            ]));
        } catch (AwsException $e) {
            if ($e->isNotFound()) {
                return null;
            }
            throw $e;
        }

        $expires = $result['ExpiresString'] ?? self::formatDate($result['Expires'] ?? null);

        return [
            'ContentType'          => $result['ContentType'] ?? '-',
            'ContentLength'        => (int) ($result['ContentLength'] ?? 0),
            'LastModified'         => self::formatDate($result['LastModified'] ?? null) ?: '-',
            'ETag'                 => $result['ETag'] ?? '-',
            'StorageClass'         => $result['StorageClass'] ?? 'STANDARD',
            'ServerSideEncryption' => $result['ServerSideEncryption'] ?? '-',
            'VersionId'            => $result['VersionId'] ?? '-',
            'CacheControl'         => $result['CacheControl'] ?? '-',
            'ContentEncoding'      => $result['ContentEncoding'] ?? '-',
            'ContentLanguage'      => $result['ContentLanguage'] ?? '-',
            'Expires'              => $expires ?: '-',
            'Metadata'             => $result['Metadata'] ?? [],
        ];
    }

    /**
     * Generate a pre-signed download URL valid for one hour. The URL forces a
     * download (Content-Disposition: attachment) instead of opening inline.
     *
     * @throws AwsException
     * @throws \InvalidArgumentException
     */
    public function getDownloadUrl(string $profile, string $region, string $bucket, string $key): string
    {
        $this->assertBucketName($bucket);
        $client = $this->clients->s3($profile, $region);

        return $this->call('s3', 'PresignGetObject', function () use ($client, $bucket, $key) {
            $command = $client->getCommand('GetObject', [
                'Bucket' => $bucket,
                'Key'    => $key,
                'ResponseContentDisposition' => "attachment; filename*=UTF-8''" . rawurlencode(basename($key)),
            ]);
            return (string) $client->createPresignedRequest($command, '+1 hour')->getUri();
        });
    }

    /**
     * Delete an object.
     *
     * @return array{success: bool, message: string}
     */
    public function deleteObject(string $profile, string $region, string $bucket, string $key): array
    {
        if (!$this->isValidBucketName($bucket)) {
            return ['success' => false, 'message' => 'Invalid bucket name.'];
        }

        $client = $this->clients->s3($profile, $region);

        try {
            $result = $this->call('s3', 'DeleteObject', fn() => $client->deleteObject([
                'Bucket' => $bucket,
                'Key'    => $key,
            ]));
        } catch (AwsException $e) {
            return ['success' => false, 'message' => $e->getUserMessage()];
        }

        // On a versioned bucket, DeleteObject adds a delete marker; older
        // versions are kept and can still be restored.
        if ($result['DeleteMarker'] ?? false) {
            return [
                'success' => true,
                'message' => "Object '{$key}' deleted. The bucket is versioned, so previous versions are retained.",
            ];
        }

        return ['success' => true, 'message' => "Object '{$key}' deleted successfully."];
    }

    /**
     * Total size and object count for a whole bucket (walks every page).
     *
     * @throws AwsException
     * @throws \InvalidArgumentException
     */
    public function getBucketSizeSummary(string $profile, string $region, string $bucket): array
    {
        $this->assertBucketName($bucket);
        $client = $this->clients->s3($profile, $region);

        return $this->call('s3', 'ListObjectsV2', function () use ($client, $bucket) {
            $totalSize = 0;
            $objectCount = 0;
            foreach ($client->getPaginator('ListObjectsV2', ['Bucket' => $bucket]) as $page) {
                foreach ($page['Contents'] ?? [] as $obj) {
                    $totalSize += (int) ($obj['Size'] ?? 0);
                    $objectCount++;
                }
            }
            return ['totalSize' => $totalSize, 'objectCount' => $objectCount];
        });
    }

    /**
     * Format a byte size into human-readable form.
     */
    public static function formatSize(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $i = min((int) floor(log($bytes, 1024)), count($units) - 1);
        return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
    }

    private function isValidBucketName(string $name): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $name);
    }

    private function assertBucketName(string $name): void
    {
        if (!$this->isValidBucketName($name)) {
            throw new \InvalidArgumentException("Invalid bucket name: {$name}");
        }
    }
}
