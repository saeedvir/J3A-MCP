<?php

declare(strict_types=1);

namespace Assistant\Mcp;

/**
 * JSON-RPC 2.0 / MCP message helpers.
 */
final class JsonRpc
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;

    // MCP-reserved errors used by this server (2026-07-28 and earlier revisions).
    public const HEADER_MISMATCH = -32020;
    public const UNSUPPORTED_PROTOCOL_VERSION = -32022;

    // Application errors (outside the JSON-RPC reserved range, positive 1000-series).
    public const APP_UNAUTHORIZED = 1001;
    public const APP_FORBIDDEN = 1002;
    public const APP_RATE_LIMITED = 1003;
    public const APP_PAYLOAD_TOO_LARGE = 1004;
    public const APP_UNSUPPORTED_MEDIA_TYPE = 1005;
    public const APP_BAD_REQUEST = 1006;
    public const APP_NOT_FOUND = 1007;
    public const APP_METHOD_NOT_ALLOWED = 1008;
    public const APP_INTERNAL_ERROR = 1009;

    /**
     * @param mixed $result
     * @return array<string, mixed>
     */
    public static function success(int|string|null $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    public static function error(int|string|null $id, int $code, string $message, mixed $data = null): array
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        $response = ['jsonrpc' => '2.0'];
        // Only omit the id when it could not be determined at all.
        if ($id !== null) {
            $response['id'] = $id;
        }
        $response['error'] = $error;
        return $response;
    }

    public static function encode(array $payload): string
    {
        $json = json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        return $json === false ? '{"jsonrpc":"2.0","error":{"code":-32603,"message":"Internal error"}}' : $json;
    }

    public static function validId(mixed $id): bool
    {
        return is_int($id) || (is_string($id) && $id !== '' && strlen($id) <= 200);
    }
}
