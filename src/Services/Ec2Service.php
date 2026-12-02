<?php

namespace AwsDashboard\Services;

use AwsDashboard\Exception\AwsException;

class Ec2Service
{
    use CallsAws;

    public function __construct(private AwsClientFactory $clients)
    {
    }

    /**
     * List all EC2 instances in a profile/region (all pages).
     *
     * @throws AwsException
     */
    public function getInstances(string $profile, string $region): array
    {
        $client = $this->clients->ec2($profile, $region);

        $instances = $this->call('ec2', 'DescribeInstances', function () use ($client) {
            $out = [];
            foreach ($client->getPaginator('DescribeInstances') as $page) {
                foreach ($page['Reservations'] ?? [] as $reservation) {
                    foreach ($reservation['Instances'] ?? [] as $instance) {
                        $out[] = $this->mapInstance($instance);
                    }
                }
            }
            return $out;
        });

        usort($instances, fn($a, $b) => strcasecmp($a['Name'], $b['Name']));
        return $instances;
    }

    /**
     * Get detail for a single EC2 instance, or null if it does not exist.
     *
     * @throws AwsException
     * @throws \InvalidArgumentException if the instance ID format is invalid
     */
    public function getInstance(string $profile, string $region, string $instanceId): ?array
    {
        $this->assertInstanceId($instanceId);
        $client = $this->clients->ec2($profile, $region);

        try {
            $result = $this->call('ec2', 'DescribeInstances', fn() => $client->describeInstances([
                'InstanceIds' => [$instanceId],
            ]));
        } catch (AwsException $e) {
            if ($e->isNotFound()) {
                return null;
            }
            throw $e;
        }

        $instance = $result['Reservations'][0]['Instances'][0] ?? null;
        return $instance ? $this->mapInstance($instance) : null;
    }

    /**
     * Reboot an EC2 instance.
     *
     * @return array{success: bool, message: string}
     */
    public function rebootInstance(string $profile, string $region, string $instanceId): array
    {
        if (!$this->isValidInstanceId($instanceId)) {
            return ['success' => false, 'message' => 'Invalid instance ID format.'];
        }

        $client = $this->clients->ec2($profile, $region);

        try {
            $this->call('ec2', 'RebootInstances', fn() => $client->rebootInstances([
                'InstanceIds' => [$instanceId],
            ]));
            return ['success' => true, 'message' => "Reboot initiated for {$instanceId}."];
        } catch (AwsException $e) {
            return ['success' => false, 'message' => $e->getUserMessage()];
        }
    }

    /**
     * Get reserved instances for a profile/region.
     *
     * @throws AwsException
     */
    public function getReservedInstances(string $profile, string $region): array
    {
        $client = $this->clients->ec2($profile, $region);
        $result = $this->call('ec2', 'DescribeReservedInstances', fn() => $client->describeReservedInstances());

        $reserved = [];
        foreach ($result['ReservedInstances'] ?? [] as $ri) {
            $reserved[] = [
                'ReservedInstancesId' => $ri['ReservedInstancesId'] ?? '',
                'InstanceType'        => $ri['InstanceType'] ?? '',
                'State'               => $ri['State'] ?? '',
                'InstanceCount'       => $ri['InstanceCount'] ?? 0,
                'OfferingType'        => $ri['OfferingType'] ?? '',
                'OfferingClass'       => $ri['OfferingClass'] ?? '',
                'ProductDescription'  => $ri['ProductDescription'] ?? '',
                'Start'               => self::formatDate($ri['Start'] ?? null),
                'End'                 => self::formatDate($ri['End'] ?? null),
                'Duration'            => $ri['Duration'] ?? 0,
                'FixedPrice'          => $ri['FixedPrice'] ?? 0,
                'UsagePrice'          => $ri['UsagePrice'] ?? 0,
                'CurrencyCode'        => $ri['CurrencyCode'] ?? 'USD',
                'Scope'               => $ri['Scope'] ?? '-',
                'AvailabilityZone'    => $ri['AvailabilityZone'] ?? '-',
            ];
        }

        usort($reserved, fn($a, $b) => strcmp($a['State'], $b['State']));
        return $reserved;
    }

    /**
     * Count instances by state (fetches the instance list).
     *
     * @throws AwsException
     */
    public function getInstanceSummary(string $profile, string $region): array
    {
        return $this->summarize($this->getInstances($profile, $region));
    }

    /**
     * Count an already-fetched instance list by state, without another API call.
     */
    public function summarize(array $instances): array
    {
        $summary = ['total' => 0, 'running' => 0, 'stopped' => 0, 'terminated' => 0, 'other' => 0];

        foreach ($instances as $inst) {
            $summary['total']++;
            $state = $inst['State'];
            if (in_array($state, ['running', 'stopped', 'terminated'], true)) {
                $summary[$state]++;
            } else {
                $summary['other']++;
            }
        }

        return $summary;
    }

    private function mapInstance(array $instance): array
    {
        $name = '';
        $tags = [];
        foreach ($instance['Tags'] ?? [] as $tag) {
            $tags[$tag['Key']] = $tag['Value'];
            if ($tag['Key'] === 'Name') {
                $name = $tag['Value'];
            }
        }

        $securityGroups = [];
        foreach ($instance['SecurityGroups'] ?? [] as $sg) {
            $securityGroups[] = $sg['GroupName'] . ' (' . $sg['GroupId'] . ')';
        }

        return [
            'InstanceId'       => $instance['InstanceId'] ?? '',
            'Name'             => $name,
            'InstanceType'     => $instance['InstanceType'] ?? '',
            'State'            => $instance['State']['Name'] ?? 'unknown',
            'PublicIpAddress'  => $instance['PublicIpAddress'] ?? '-',
            'PrivateIpAddress' => $instance['PrivateIpAddress'] ?? '-',
            'PublicDnsName'    => ($instance['PublicDnsName'] ?? '') ?: '-',
            'PrivateDnsName'   => ($instance['PrivateDnsName'] ?? '') ?: '-',
            'LaunchTime'       => self::formatDate($instance['LaunchTime'] ?? null),
            'Platform'         => $instance['Platform'] ?? 'linux',
            'VpcId'            => $instance['VpcId'] ?? '-',
            'SubnetId'         => $instance['SubnetId'] ?? '-',
            'KeyName'          => $instance['KeyName'] ?? '-',
            'AmiId'            => $instance['ImageId'] ?? '-',
            'Architecture'     => $instance['Architecture'] ?? '-',
            'Monitoring'       => $instance['Monitoring']['State'] ?? '-',
            'RootDeviceType'   => $instance['RootDeviceType'] ?? '-',
            'RootDeviceName'   => $instance['RootDeviceName'] ?? '-',
            'SecurityGroups'   => $securityGroups,
            'Tags'             => $tags,
            'EbsOptimized'     => ($instance['EbsOptimized'] ?? false) ? 'Yes' : 'No',
            'Hypervisor'       => $instance['Hypervisor'] ?? '-',
        ];
    }

    private function isValidInstanceId(string $instanceId): bool
    {
        return (bool) preg_match('/^i-[0-9a-f]+$/', $instanceId);
    }

    private function assertInstanceId(string $instanceId): void
    {
        if (!$this->isValidInstanceId($instanceId)) {
            throw new \InvalidArgumentException("Invalid instance ID format: {$instanceId}");
        }
    }
}
