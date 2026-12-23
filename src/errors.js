/**
 * Domain exception hierarchy. Mirrors the PHP Assistant\Exception classes.
 * Domain exceptions become MCP tool results with isError: true; transport
 * exceptions carry HTTP status + JSON-RPC code.
 */

export class AssistantError extends Error {
  constructor(message) {
    super(message);
    this.name = 'AssistantError';
  }
}

export class ConfigError extends AssistantError {
  constructor(message) { super(message); this.name = 'ConfigError'; }
}

export class HttpException extends AssistantError {
  constructor(status, message) {
    super(message);
    this.status = status;
    this.name = 'HttpException';
  }
}

export class AuthenticationException extends AssistantError {
  constructor(message) { super(message); this.name = 'AuthenticationException'; }
}

export class AuthorizationException extends AssistantError {
  constructor(message) { super(message); this.name = 'AuthorizationException'; }
}

export class SecurityException extends AssistantError {
  constructor(message) { super(message); this.name = 'SecurityException'; }
}

export class PathException extends AssistantError {
  constructor(message) { super(message); this.name = 'PathException'; }
}

export class NotFoundException extends AssistantError {
  constructor(message) { super(message); this.name = 'NotFoundException'; }
}

export class ConflictException extends AssistantError {
  constructor(message) { super(message); this.name = 'ConflictException'; }
}

export class LimitException extends AssistantError {
  constructor(message) { super(message); this.name = 'LimitException'; }
}

export class ValidationException extends AssistantError {
  constructor(message) { super(message); this.name = 'ValidationException'; }
}

export class ToolException extends AssistantError {
  constructor(message) { super(message); this.name = 'ToolException'; }
}

export class ToolNotFoundException extends AssistantError {
  constructor(message) { super(message); this.name = 'ToolNotFoundException'; }
}

export class RateLimitException extends AssistantError {
  constructor(message, retryAfter) {
    super(message);
    this.retryAfter = retryAfter;
    this.name = 'RateLimitException';
  }
}

export class DatabaseException extends AssistantError {
  constructor(message) { super(message); this.name = 'DatabaseException'; }
}

export function isDomainError(err) {
  return err instanceof AssistantError;
}
