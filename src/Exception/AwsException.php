<?php

namespace AwsDashboard\Exception;

use Aws\Exception\AwsException as SdkException;

/**
 * Represents a failed AWS SDK call with structured error details.
 */
class AwsException extends \RuntimeException
{
    private string $awsService;
    private string $awsCommand;
    private string $errorCode;
    private string $rawOutput;

    public function __construct(
        string $awsService,
        string $awsCommand,
        string $errorCode,
        string $message,
        string $rawOutput = '',
        ?\Throwable $previous = null
    ) {
        $this->awsService = $awsService;
        $this->awsCommand = $awsCommand;
        $this->errorCode  = $errorCode;
        $this->rawOutput  = $rawOutput;

        $fullMessage = sprintf('[%s] %s %s: %s', $errorCode, $awsService, $awsCommand, $message);
        parent::__construct($fullMessage, 0, $previous);
    }

    /**
     * Create from an AWS SDK exception with full context.
     */
    public static function fromSdkException(
        string $service,
        string $command,
        SdkException $e
    ): self {
        $errorCode = $e->getAwsErrorCode();
        if (!$errorCode) {
            // No error code in the body: a network failure, or a bodiless
            // response such as HeadObject's 404/403. Fall back to what we know.
            if ($e->isConnectionError()) {
                $errorCode = 'NetworkingException';
            } elseif ($e->getStatusCode()) {
                $errorCode = (string) $e->getStatusCode();
            } else {
                $errorCode = 'UnknownError';
            }
        }

        $message = $e->getAwsErrorMessage() ?: $e->getMessage();

        $details = $e->getMessage();
        if ($e->getAwsRequestId()) {
            $details .= "\nRequest ID: " . $e->getAwsRequestId();
        }

        return new self($service, $command, $errorCode, $message, $details, $e);
    }

    public function getAwsService(): string
    {
        return $this->awsService;
    }

    public function getAwsCommand(): string
    {
        return $this->awsCommand;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getRawOutput(): string
    {
        return $this->rawOutput;
    }

    public function isAccessDenied(): bool
    {
        return in_array($this->errorCode, ['AccessDenied', 'AccessDeniedException', 'UnauthorizedAccess', 'UnauthorizedOperation', 'Forbidden', '403'], true);
    }

    public function isNotFound(): bool
    {
        return in_array($this->errorCode, ['404', 'NoSuchBucket', 'NoSuchKey', 'NotFound', 'InvalidInstanceID.NotFound', 'InvalidInstanceID.Malformed'], true);
    }

    public function isCredentialError(): bool
    {
        return in_array($this->errorCode, ['CredentialsException', 'ExpiredToken', 'ExpiredTokenException', 'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'AuthFailure', 'InvalidClientTokenId'], true);
    }

    public function isConnectionError(): bool
    {
        return $this->errorCode === 'NetworkingException';
    }

    /**
     * Return a user-friendly summary suitable for flash messages.
     */
    public function getUserMessage(): string
    {
        if ($this->isCredentialError()) {
            return 'AWS credentials are missing or expired. Check your profile configuration.';
        }
        if ($this->isAccessDenied()) {
            return 'Access denied. Your AWS credentials lack permission for this action.';
        }
        if ($this->isConnectionError()) {
            return 'Could not connect to AWS. Check your network and region settings.';
        }
        if ($this->isNotFound()) {
            return 'The requested AWS resource was not found.';
        }

        return 'AWS error: ' . $this->errorCode;
    }
}
