<?php

namespace GDI\ApiLogger\Support;

use Illuminate\Support\Str;

/**
 * Data-exchange metadata (X-Road / CamDX and similar platforms): which headers carry the consumer, the
 * service, the message id and the correlation id, and how X-Road identifiers are read.
 *
 * X-Road identifiers:
 *   client   INSTANCE/CLASS/MEMBER/SUBSYSTEM                  e.g. CAMBODIA/GOV/CAMDX-000007/MOI-BILLING
 *   service  INSTANCE/CLASS/MEMBER/SUBSYSTEM/SERVICE[/VERSION] e.g. CAMBODIA/GOV/CAMDX-000003/TRANSACTION-PORTAL/statistics
 * An X-Road REST call goes to the security server at /r1/{service id}/{resource path}.
 */
class Exchange
{
    /** Stored fields filled from request (or, for outbound calls, response) headers. */
    public const FIELDS = ['client', 'service', 'message_id', 'exchange_user', 'represented_party', 'xroad_request_hash'];

    public const DEFAULT_HEADERS = [
        'client'             => ['X-Road-Client'],
        'service'            => ['X-Road-Service'],
        'message_id'         => ['X-Road-Id'],
        'exchange_user'      => ['X-Road-UserId'],
        'represented_party'  => ['X-Road-Represented-Party'],
        'xroad_request_hash' => ['X-Road-Request-Hash'],
    ];

    public const DEFAULT_CORRELATION_HEADERS = ['X-Correlation-Id', 'X-Request-Id', 'X-Road-Id', 'traceparent'];

    /**
     * Exchange fields from a header bag. $headers: header name (any case) => string or list of strings.
     *
     * @return array<string, string|null>
     */
    public static function fromHeaders(array $headers): array
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $map     = (array) config('apilogger.exchange.headers', self::DEFAULT_HEADERS);

        $fields = [];
        foreach (self::FIELDS as $field) {
            $fields[$field] = null;
            foreach ((array) ($map[$field] ?? []) as $name) {
                $value = self::header($headers, $name);
                if ($value !== null) {
                    $fields[$field] = Str::limit($value, 255, '');
                    break;
                }
            }
        }

        return $fields;
    }

    /**
     * The correlation id carried by the headers, or null. A W3C traceparent gives its trace id.
     */
    public static function correlationFromHeaders(array $headers): ?string
    {
        $headers = array_change_key_case($headers, CASE_LOWER);

        foreach ((array) config('apilogger.exchange.correlation_headers', self::DEFAULT_CORRELATION_HEADERS) as $name) {
            $value = self::header($headers, $name);
            if ($value === null) {
                continue;
            }
            if (strtolower($name) === 'traceparent') {
                // version-traceid-parentid-flags: 00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01
                $parts = explode('-', $value);
                $value = (count($parts) >= 4 && strlen($parts[1]) === 32) ? $parts[1] : null;
                if ($value === null) {
                    continue;
                }
            }

            return Str::limit(preg_replace('/[^\w.:\/\-]/', '', $value), 100, '') ?: null;
        }

        return null;
    }

    public static function newCorrelationId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * The X-Road service id in an X-Road REST URL path ("/r1/INSTANCE/CLASS/MEMBER/SUBSYSTEM/SERVICE/..."),
     * or null when the path is not an X-Road REST call.
     */
    public static function serviceFromXRoadPath(string $path): ?string
    {
        $prefix = trim((string) config('apilogger.exchange.xroad_rest_prefix', 'r1'), '/');
        $parts  = array_values(array_filter(explode('/', trim($path, '/')), fn ($p) => $p !== ''));

        $at = array_search($prefix, $parts, true);
        if ($at === false || count($parts) < $at + 6) {
            return null;
        }

        return implode('/', array_map('rawurldecode', array_slice($parts, $at + 1, 5)));
    }

    /**
     * Split an X-Road identifier into named parts for display.
     *
     * @return array<string, string>
     */
    public static function parts(?string $id): array
    {
        if ($id === null || $id === '') {
            return [];
        }
        $names = ['instance', 'class', 'member', 'subsystem', 'service', 'version'];
        $parts = explode('/', $id);
        if (count($parts) < 3) {
            return [];
        }

        $result = [];
        foreach ($parts as $i => $part) {
            $result[$names[$i] ?? ('part' . $i)] = $part;
        }

        return $result;
    }

    protected static function header(array $lowerHeaders, string $name): ?string
    {
        $value = $lowerHeaders[strtolower($name)] ?? null;
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }
}
