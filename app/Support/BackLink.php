<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * X7 T9c: the one rule of every "back" button. It returns to the page of this site the person actually came from (a list with its
 * filters, the task board...), and to the page's logical parent when there is none (direct link, new tab, other site, the page itself).
 *
 * The page is rendered by a full GET, so its Referer is the page that linked to it. That Referer is accepted only when it is a
 * GET page of this app on this host (never an open redirect), and is kept in the session per page, so a reload, a language switch or a
 * form round trip (whose Referer is the page itself) still returns to the same list. Coming back from a child page that itself goes
 * back here keeps the stored place instead of making two pages return to each other.
 */
class BackLink
{
    private const SKIP = '#^/(login|logout|password|forgot|reset|livewire|up)(/|$)|/(print|export|download|word|file)(/|$)#';

    /** @return array{url: string, label: string} */
    public static function resolve(Request $request, string $fallbackUrl, string $fallbackLabel): array
    {
        $locale = app()->getLocale();
        $cur = self::strip($request->getPathInfo());
        $to = null;
        if ($request->isMethod('GET') && $request->hasSession()) {
            $store = (array) $request->session()->get('hc.back', []);
            $ref = self::referer($request);
            $from = $ref === null ? null : self::stepped($request, $cur, $ref);
            if ($from !== null) {
                // «التالي» inside a file opened from a list: back still goes where it went from the file before, never to that file.
                $to = $store[$ref['path']]['to'] ?? null;
                $page = '#^/(projects|applications)/'.$from[0].'(?=[/?]|$)#';
                if ($to !== null && preg_match($page, $to) === 1) {
                    $own = strtok($to, '?');
                    $to = preg_replace($page, '/$1/'.$from[1], $to);
                    $store[strtok($to, '?')] ??= $store[$own] ?? ['to' => null, 'goes' => null];
                }
            } elseif ($ref && $ref['path'] !== $cur && ($store[$ref['path']]['goes'] ?? null) !== $cur) {
                $to = $ref['rest'];
            } elseif ($ref) {
                $to = $store[$cur]['to'] ?? null; // the page itself or a child coming back: keep the earlier place
            }
            $url = $to !== null ? '/'.$locale.$to : $fallbackUrl;
            $store[$cur] = ['to' => $to, 'goes' => self::strip(parse_url($url, PHP_URL_PATH) ?: '/')];
            $request->session()->put('hc.back', array_slice($store, -40, null, true));
        } else {
            $url = $fallbackUrl;
        }

        $label = $fallbackLabel;
        if ($to !== null && self::strip(parse_url($fallbackUrl, PHP_URL_PATH) ?: '/') !== self::strip(parse_url($url, PHP_URL_PATH) ?: '/')) {
            $label = self::labelFor($url);
        }

        return ['url' => $url, 'label' => $label];
    }

    /** @return array{0: string, 1: string}|null the file left and the file opened, when this page was reached by a step (App\Support\FileOrder) from the same page of another file */
    private static function stepped(Request $request, string $cur, array $ref): ?array
    {
        $list = $request->query('list');
        parse_str((string) parse_url($ref['rest'], PHP_URL_QUERY), $query);
        $page = '#^(/(?:projects|applications)/)(\d+)(/[a-z-]+)?$#';
        if (! is_string($list) || $list === '' || ($query['list'] ?? null) !== $list || preg_match($page, $cur, $to) !== 1 || preg_match($page, $ref['path'], $was) !== 1) {
            return null;
        }

        return $to[2] !== $was[2] && $to[1] === $was[1] && ($to[3] ?? '') === ($was[3] ?? '') ? [$was[2], $to[2]] : null;
    }

    private static function strip(string $path): string
    {
        return '/'.trim((string) preg_replace('#^/(ar|en)(?=/|$)#', '', $path), '/');
    }

    /** @return array{path: string, rest: string}|null */
    private static function referer(Request $request): ?array
    {
        $raw = (string) $request->headers->get('referer', '');
        $p = $raw === '' ? false : parse_url($raw);
        if (! $p || ! isset($p['host']) || strcasecmp($p['host'], $request->getHost()) !== 0 || ! in_array($p['scheme'] ?? '', ['http', 'https'], true)) {
            return null;
        }
        $path = $p['path'] ?? '';
        if (! preg_match('#^/(ar|en)(/\S*)?$#', $path) || str_contains($path, '\\')) {
            return null;
        }
        $stripped = self::strip($path);
        if (preg_match(self::SKIP, $stripped)) {
            return null;
        }
        try {
            // The probe request carries this site's own host: with trusted hosts on (bootstrap/app.php), a bare path means host "localhost",
            // which is refused online, and every referer was then dropped (found online, 4 Dec 2026).
            $route = Route::getRoutes()->match(Request::create($request->getSchemeAndHttpHost().$path, 'GET'));
        } catch (\Throwable) {
            return null;
        }
        if ($route->getName() === null || str_starts_with($route->getName(), 'auth.')) {
            return null;
        }
        $query = isset($p['query']) && $p['query'] !== '' ? '?'.$p['query'] : '';

        return ['path' => $stripped, 'rest' => ($stripped === '/' ? '' : $stripped).$query];
    }

    private static function labelFor(string $url): string
    {
        try {
            $name = Route::getRoutes()->match(Request::create(request()->getSchemeAndHttpHost().(parse_url($url, PHP_URL_PATH) ?: '/'), 'GET'))->getName();
        } catch (\Throwable) {
            $name = null;
        }
        $key = 'hc.back_to.'.str_replace('.', '_', (string) $name);

        return $name && __($key) !== $key ? __($key) : __('hc.back_prev');
    }
}
