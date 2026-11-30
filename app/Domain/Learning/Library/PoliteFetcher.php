<?php

namespace App\Domain\Learning\Library;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * HTTP GET for the past-paper indexer: generic user agent, robots.txt honoured, a pause between live requests and a
 * disk cache (outside git, under storage/) so a re-run does not hit the publisher again.
 */
class PoliteFetcher
{
    /** @var array<string, list<string>> Disallow prefixes per host, for the generic user agent. */
    private array $robots = [];

    private ?float $lastRequestAt = null;

    /** @var Closure(float): void */
    private Closure $sleeper;

    public int $liveRequests = 0;

    public function __construct(?Closure $sleeper = null)
    {
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    public function get(string $url, bool $useCache = true): string
    {
        $cacheFile = $this->cachePath($url);
        $maxAge = (int) config('learning.past_papers.cache_hours') * 3600;
        if ($useCache && is_file($cacheFile) && time() - (int) filemtime($cacheFile) < $maxAge) {
            return (string) file_get_contents($cacheFile);
        }

        if (! $this->allowedByRobots($url)) {
            throw new RuntimeException("robots.txt disallows {$url}");
        }

        $body = $this->live($url);
        File::ensureDirectoryExists(dirname($cacheFile));
        file_put_contents($cacheFile, $body);

        return $body;
    }

    public function allowedByRobots(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! isset($this->robots[$host])) {
            $this->robots[$host] = [];
            try {
                $response = $this->request("https://{$host}/robots.txt");
                if ($response->successful() && ! str_contains(strtolower(substr($response->body(), 0, 200)), '<html')) {
                    $this->robots[$host] = $this->parseRobots($response->body());
                }
            } catch (Throwable) {
                // No reachable robots.txt: nothing is disallowed.
            }
        }

        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        foreach ($this->robots[$host] as $prefix) {
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> Disallow prefixes that apply to "*". */
    public function parseRobots(string $body): array
    {
        $disallow = [];
        $applies = false;
        $inAgentBlock = false;
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line) ?? '');
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'user-agent') {
                $applies = $inAgentBlock ? ($applies || $value === '*') : $value === '*';
                $inAgentBlock = true;

                continue;
            }
            $inAgentBlock = false;
            if ($applies && $field === 'disallow' && $value !== '') {
                $disallow[] = $value;
            }
        }

        return $disallow;
    }

    private function live(string $url): string
    {
        $delay = (float) config('learning.past_papers.delay_seconds');
        if ($this->lastRequestAt !== null) {
            $wait = $delay - (microtime(true) - $this->lastRequestAt);
            if ($wait > 0) {
                ($this->sleeper)($wait);
            }
        }

        $response = $this->request($url);
        if (! $response->successful()) {
            throw new RuntimeException("HTTP {$response->status()} for {$url}");
        }

        return $response->body();
    }

    private function request(string $url): Response
    {
        $this->lastRequestAt = microtime(true);
        $this->liveRequests++;

        return Http::withUserAgent((string) config('learning.past_papers.user_agent'))
            ->timeout((int) config('learning.past_papers.timeout_seconds'))
            ->retry(2, 5000, fn (Throwable $e) => $e instanceof ConnectionException, throw: false)
            ->get($url);
    }

    private function cachePath(string $url): string
    {
        return rtrim((string) config('learning.past_papers.cache_dir'), '/').'/'.hash('sha256', $url).'.html';
    }
}
