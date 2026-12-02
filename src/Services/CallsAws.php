<?php

namespace AwsDashboard\Services;

use Aws\Exception\AwsException as SdkException;
use Aws\Exception\CredentialsException;
use AwsDashboard\Exception\AwsException;

/**
 * Shared error handling for services that call the AWS SDK.
 */
trait CallsAws
{
    /**
     * Run an SDK operation and convert any SDK failure into the dashboard's
     * AwsException, so callers only have to handle one exception type.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws AwsException
     */
    protected function call(string $service, string $operationName, callable $operation): mixed
    {
        try {
            return $operation();
        } catch (SdkException $e) {
            throw AwsException::fromSdkException($service, $operationName, $e);
        } catch (CredentialsException $e) {
            throw new AwsException(
                $service,
                $operationName,
                'CredentialsException',
                $e->getMessage(),
                $e->getMessage(),
                $e
            );
        }
    }

    /**
     * SDK timestamps are DateTimeResult objects; templates expect strings.
     */
    protected static function formatDate(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        return $value === null ? '' : (string) $value;
    }
}
