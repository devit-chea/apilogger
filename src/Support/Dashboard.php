<?php

namespace GDI\ApiLogger\Support;

use Illuminate\Contracts\View\View;

/**
 * Picks the dashboard's look: the self-contained pages (default), or pages inside the host's
 * Laravel Backpack admin panel when `apilogger.ui` is "backpack" and Backpack is installed.
 */
class Dashboard
{
    public static function usesBackpack(): bool
    {
        return config('apilogger.ui', 'standalone') === 'backpack'
            && function_exists('backpack_view');
    }

    /**
     * Render a dashboard page: "index" → apilogger::index, or apilogger::backpack.index in Backpack mode.
     */
    public static function view(string $name, array $data = []): View
    {
        if (static::usesBackpack()) {
            return view('apilogger::backpack.' . $name, $data);
        }

        return view('apilogger::' . $name, $data);
    }

    /**
     * Breadcrumbs for a Backpack page: Admin › API logs › ...$trail (label => url, last one false).
     */
    public static function breadcrumbs(array $trail = []): array
    {
        $crumbs = [trans('backpack::crud.admin') => backpack_url('dashboard')];
        $crumbs['API logs'] = $trail === [] ? false : route('apilogger.index');

        return $crumbs + $trail;
    }

    /** Bootstrap 5 badge class for an HTTP method. */
    public static function methodBadge(?string $method): string
    {
        return 'badge text-bg-' . match (strtoupper((string) $method)) {
            'GET'    => 'success',
            'POST'   => 'primary',
            'PUT', 'PATCH' => 'warning',
            'DELETE' => 'danger',
            default  => 'secondary',
        };
    }

    /** Bootstrap 5 badge class for an HTTP status code. */
    public static function statusBadge($code): string
    {
        $code = (int) $code;

        return 'badge text-bg-' . match (true) {
            $code <= 0  => 'secondary',
            $code < 300 => 'success',
            $code < 400 => 'info',
            $code < 500 => 'warning',
            default     => 'danger',
        };
    }

    /** Bootstrap 5 text colour for a duration in milliseconds. */
    public static function durationClass($ms): string
    {
        if ($ms === null || $ms === '') {
            return 'text-secondary';
        }

        return match (true) {
            $ms < 200  => 'text-success',
            $ms < 1000 => 'text-warning',
            default    => 'text-danger',
        };
    }

    /** Pretty-print a JSON string; anything else is returned unchanged. */
    public static function prettyJson(?string $body): ?string
    {
        if ($body === null || $body === '') {
            return null;
        }

        $decoded = json_decode($body, true);

        return $decoded !== null
            ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $body;
    }
}
