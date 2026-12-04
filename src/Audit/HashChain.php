<?php

namespace GDI\ApiLogger\Audit;

use Carbon\Carbon;

/**
 * Tamper-evident audit trail for the database driver (config apilogger.audit.enabled).
 *
 * Every entry stores:
 *   request_hash   SHA-256 of the request body exactly as received (before masking and truncation)
 *   response_hash  SHA-256 of the response body exactly as sent
 *   previous_hash  the entry_hash of the entry saved just before it
 *   entry_hash     SHA-256 over the entry's identifying fields, its stored payload and response, and previous_hash
 *
 * Editing a stored field or body changes its entry_hash; deleting or inserting a row breaks the previous_hash
 * link; deleting the newest rows is caught by comparing with the chain head kept in api_logger_chain.
 * apilogger:verify recomputes all of it. The raw-body hashes let an exchange member prove which message
 * was received even though only a masked copy is stored.
 */
class HashChain
{
    /** Row fields covered by entry_hash, in this order. */
    public const FIELDS = [
        'log_id', 'direction', 'method', 'url', 'status_code', 'correlation_id', 'message_id',
        'client', 'service', 'user_id', 'logged_at', 'request_hash', 'response_hash',
    ];

    public static function enabled(): bool
    {
        return (bool) config('apilogger.audit.enabled', false);
    }

    public static function body(?string $body): ?string
    {
        return ($body === null || $body === '') ? null : hash('sha256', $body);
    }

    /**
     * entry_hash for a row. $row: field => value (stored values); $payload / $response: stored bodies.
     */
    public static function entryHash(array $row, ?string $payload, ?string $response, ?string $previousHash): string
    {
        $data = [];
        foreach (self::FIELDS as $field) {
            $data[$field] = self::normalise($field, $row[$field] ?? null);
        }
        $data['payload']       = self::body($payload);
        $data['response']      = self::body($response);
        $data['previous_hash'] = $previousHash;

        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** The same value whether it comes from the array being saved or back from the database. */
    protected static function normalise(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($field === 'logged_at') {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        }

        return (string) $value; // databases may return numbers as strings
    }
}
