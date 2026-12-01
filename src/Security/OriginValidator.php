<?php

declare(strict_types=1);

namespace Atannex\Terminal\Security;

use Illuminate\Http\Request;

/**
 * Requests that change something must come from a page of this app (or an
 * origin allowed in config). Browsers send Origin with every such request;
 * one without Origin or Referer is not from a page, and is left to CSRF.
 */
class OriginValidator
{
    /** @param list<string> $allowed */
    public function __construct(
        private readonly array $allowed,
        private readonly ?string $appUrl,
    ) {}

    public function valid(Request $request): bool
    {
        $origin = $request->headers->get('Origin') ?: $this->originOf((string) $request->headers->get('Referer'));

        if ($origin === null || $origin === '' || $origin === 'null') {
            return $origin !== 'null';
        }

        $origin = strtolower(rtrim($origin, '/'));

        return in_array($origin, $this->origins($request), true);
    }

    /** @return list<string> */
    private function origins(Request $request): array
    {
        $origins = [strtolower($request->getSchemeAndHttpHost())];

        if ($this->appUrl && ($app = $this->originOf($this->appUrl))) {
            $origins[] = $app;
        }

        foreach ($this->allowed as $origin) {
            $origins[] = strtolower(rtrim(trim($origin), '/'));
        }

        return $origins;
    }

    private function originOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return strtolower($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
    }
}
