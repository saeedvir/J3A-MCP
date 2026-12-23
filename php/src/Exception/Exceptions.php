<?php

declare(strict_types=1);

namespace Assistant\Exception;

use RuntimeException;

class AssistantException extends RuntimeException
{
}

class ConfigException extends AssistantException
{
}

class SecurityException extends AssistantException
{
}

class AuthenticationException extends SecurityException
{
}

class AuthorizationException extends SecurityException
{
}

class PathException extends SecurityException
{
}

class ValidationException extends AssistantException
{
}

class ToolException extends AssistantException
{
}

class ToolNotFoundException extends AssistantException
{
}

class NotFoundException extends AssistantException
{
}

class ConflictException extends AssistantException
{
}

class UnsupportedOperationException extends AssistantException
{
}

class RateLimitException extends SecurityException
{
    public function __construct(string $message, public readonly int $retryAfter = 60)
    {
        parent::__construct($message);
    }
}

class DatabaseException extends AssistantException
{
}

class ConfirmationException extends ToolException
{
}

class HttpException extends AssistantException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $headers = [],
        public readonly ?int $jsonRpcCode = null,
    ) {
        parent::__construct($message);
    }
}
