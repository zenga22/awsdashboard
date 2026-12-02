<?php

namespace AwsDashboard\Services;

use Aws\Ec2\Ec2Client;
use Aws\S3\S3Client;

/**
 * Builds AWS SDK clients for a profile/region pair.
 *
 * Clients are cached per request, so services can ask for the same
 * client repeatedly without re-resolving credentials each time.
 *
 * Credentials and config come from the shared AWS files. The SDK honours
 * the AWS_SHARED_CREDENTIALS_FILE and AWS_CONFIG_FILE environment variables,
 * which public/index.php points at /var/www/.aws.
 */
class AwsClientFactory
{
    /** @var array<string, object> */
    private array $clients = [];

    /**
     * @param array $baseConfig Extra SDK options merged into every client
     *                          (e.g. ['http' => ['timeout' => 10]]).
     */
    public function __construct(private array $baseConfig = [])
    {
    }

    public function ec2(string $profile, string $region): Ec2Client
    {
        return $this->clients["ec2|{$profile}|{$region}"]
            ??= new Ec2Client($this->config($profile, $region));
    }

    public function s3(string $profile, string $region): S3Client
    {
        return $this->clients["s3|{$profile}|{$region}"]
            ??= new S3Client($this->config($profile, $region));
    }

    private function config(string $profile, string $region): array
    {
        return [
            'version' => 'latest',
            'region'  => $region,
            'profile' => $profile,
        ] + $this->baseConfig;
    }
}
