<?php

namespace Albert\App\Core\Http;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * A redirect. The Kernel pipeline is typed to Albert\App\Core\Http\Response, so use
 * this rather than Symfony's RedirectResponse.
 *
 * Only redirect to user-supplied URLs through safePath()/back(): they reject
 * absolute and protocol-relative URLs, so ?next=//evil.example can't turn the
 * app into an open redirector.
 */
class RedirectResponse extends Response
{
    public function __construct(string $url, int $status = self::HTTP_FOUND, array $headers = [])
    {
        if ($url === '' || preg_match('/[\r\n\0]/', $url)) {
            throw new InvalidArgumentException('Invalid redirect URL.');
        }
        if ($status < 300 || $status > 399) {
            throw new InvalidArgumentException("Status {$status} is not a redirect.");
        }

        parent::__construct('', $status, ['Location' => $url, 'Cache-Control' => 'no-store'] + $headers);
    }

    public static function to(string $url, int $status = self::HTTP_FOUND): self
    {
        return new self($url, $status);
    }

    /** "See Other": the usual answer to a form POST. */
    public static function seeOther(string $url): self
    {
        return new self($url, self::HTTP_SEE_OTHER);
    }

    /**
     * Back to the page the request came from (Referer), if it's on this host;
     * otherwise $fallback.
     */
    public static function back(SymfonyRequest $request, string $fallback = '/'): self
    {
        $referer = (string) $request->headers->get('Referer', '');
        $parts = parse_url($referer);
        $sameHost = is_array($parts)
            && isset($parts['host'])
            && strcasecmp($parts['host'], $request->getHost()) === 0
            && ($parts['scheme'] ?? '') === $request->getScheme()
            && (int) ($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80)) === $request->getPort();

        $target = $sameHost ? ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '') : null;

        return new self(self::safePath($target, $fallback), self::HTTP_SEE_OTHER);
    }

    /**
     * $path if it's a local absolute path ("/tasks?page=2"), else $fallback.
     * Rejects "//host", "/\host" (browsers treat both as another origin), schemes and control chars.
     */
    public static function safePath(?string $path, string $fallback = '/'): string
    {
        if (
            $path === null
            || $path === ''
            || $path[0] !== '/'
            || (isset($path[1]) && ($path[1] === '/' || $path[1] === '\\'))
            || preg_match('/[\x00-\x1f\x7f\\\\]/', $path)
        ) {
            return $fallback;
        }

        return $path;
    }
}
