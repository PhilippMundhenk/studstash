<?php

declare(strict_types=1);

namespace Studstash;

/** HTTP over the curl extension: single pages and parallel file downloads, http and https only. */
class HttpClient
{
    public function __construct(
        private readonly int $timeout = 30,
        private readonly int $retries = 2,
        private readonly int $parallel = 4,
        private readonly string $userAgent = 'Studstash (+' . Config::PROJECT_URL . ')',
        private readonly int $delayMs = 0,
        /** the longest a whole request may take, in seconds; 0: ten times the timeout (#118) */
        private readonly int $maxSeconds = 0,
    ) {
    }

    /** @var array<string, float> host => time of the last page request (microtime) */
    private array $last = [];

    /** @return array{status: int, body: string, error: string} status 0 when no response came */
    public function get(string $url): array
    {
        $result = ['status' => 0, 'body' => '', 'error' => 'not tried'];
        for ($try = 0; $try <= $this->retries; $try++) {
            $this->throttle($url);
            $ch = $this->handle($url);
            $body = curl_exec($ch);
            $result = [
                'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                'body' => is_string($body) ? $body : '',
                'error' => curl_error($ch),
            ];
            curl_close($ch);
            if ($result['status'] !== 0 && $result['status'] < 500) {
                break;
            }
        }
        return $result;
    }

    /**
     * One page, asked for once, with the wait a 429 or 503 answer asks for (Retry-After in seconds,
     * or as a date; 0 when not given), for sites that rate-limit (cobi.com, #207). Never retried here:
     * the caller backs off.
     *
     * @return array{status: int, body: string, error: string, retry_after: int}
     */
    public function getOnce(string $url, ?int $now = null): array
    {
        $retry = '';
        $this->throttle($url);
        $ch = $this->handle($url);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$retry): int {
            if (stripos($line, 'retry-after:') === 0) {
                $retry = trim(substr($line, 12));
            }
            return strlen($line);
        });
        $body = curl_exec($ch);
        $result = [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body' => is_string($body) ? $body : '',
            'error' => curl_error($ch),
            'retry_after' => self::retryAfter($retry, $now ?? time()),
        ];
        curl_close($ch);
        return $result;
    }

    /** Seconds to wait from a Retry-After value (seconds or an HTTP date); 0 when empty or past. */
    public static function retryAfter(string $value, int $now): int
    {
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $time = $value === '' ? false : strtotime($value);
        return $time === false ? 0 : max(0, $time - $now);
    }

    /**
     * The first bytes of a URL (a range request; a server that ignores it sends everything and the
     * answer is cut), to check that a file is what it claims to be without downloading it.
     *
     * @return array{status: int, body: string, error: string}
     */
    public function peek(string $url, int $bytes = 1024): array
    {
        $this->throttle($url);
        $ch = $this->handle($url);
        curl_setopt($ch, CURLOPT_RANGE, '0-' . ($bytes - 1));
        $body = curl_exec($ch);
        $result = [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body' => is_string($body) ? substr($body, 0, $bytes) : '',
            'error' => curl_error($ch),
        ];
        curl_close($ch);
        return $result;
    }

    /**
     * A HEAD request; header names are lower case.
     *
     * @return array{status: int, headers: array<string, string>, error: string} status 0 when no response came
     */
    public function head(string $url): array
    {
        $headers = [];
        $ch = $this->handle($url);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$headers): int {
            $pair = explode(':', $line, 2);
            if (count($pair) === 2) {
                $headers[strtolower(trim($pair[0]))] = trim($pair[1]);
            }
            return strlen($line);
        });
        curl_exec($ch);
        $result = ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => $headers, 'error' => curl_error($ch)];
        curl_close($ch);
        return $result;
    }

    /**
     * Downloads every URL to its file, $parallel at a time. A file appears only when complete.
     *
     * @param array<string, string> $targets URL => file
     * @param int $pauseMs one file at a time with this pause before each, for sites that ask for it
     * @param ?\Closure(int, int): void $progress called after every batch with the files done and the files asked for (#57)
     * @return array<string, ?string> URL => null on success, else the error
     */
    public function downloadAll(array $targets, int $pauseMs = 0, ?\Closure $progress = null): array
    {
        $results = [];
        $pending = $targets;
        for ($try = 0; $try <= $this->retries && $pending !== []; $try++) {
            foreach (array_chunk($pending, $pauseMs > 0 ? 1 : $this->parallel, true) as $chunk) {
                if ($pauseMs > 0) {
                    usleep($pauseMs * 1000);
                }
                $results = array_merge($results, $this->batch($chunk));
                if ($progress !== null) {
                    $progress(count(array_filter($results, fn (?string $error): bool => $error === null)), count($targets));
                }
            }
            $pending = array_filter($targets, fn (string $url): bool => $results[$url] !== null, ARRAY_FILTER_USE_KEY);
        }
        return $results;
    }

    /** @param array<string, string> $chunk @return array<string, ?string> */
    private function batch(array $chunk): array
    {
        $multi = curl_multi_init();
        $jobs = [];
        foreach ($chunk as $url => $file) {
            $part = $file . '.part';
            $fh = @fopen($part, 'wb');
            if ($fh === false) {
                $jobs[$url] = [null, null, $part, $file];
                continue;
            }
            $ch = $this->handle($url);
            curl_setopt($ch, CURLOPT_FILE, $fh);
            curl_multi_add_handle($multi, $ch);
            $jobs[$url] = [$ch, $fh, $part, $file];
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0 && $status === CURLM_OK);
        $results = [];
        foreach ($jobs as $url => [$ch, $fh, $part, $file]) {
            if ($ch === null) {
                $results[$url] = "cannot write $part";
                continue;
            }
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
            fclose($fh);
            if ($code === 200 && $error === '' && @rename($part, $file)) {
                $results[$url] = null;
            } else {
                @unlink($part);
                $results[$url] = $error !== '' ? $error : "HTTP $code";
            }
        }
        curl_multi_close($multi);
        return $results;
    }

    /** Waits until $delayMs have passed since the last page request to the same host. */
    private function throttle(string $url): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $wait = ($this->last[$host] ?? 0.0) + $this->delayMs / 1000 - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1e6));
        }
        $this->last[$host] = microtime(true);
    }

    /** @return \CurlHandle */
    private function handle(string $url)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT => $this->maxSeconds > 0 ? $this->maxSeconds : $this->timeout * 10,
            CURLOPT_USERAGENT => $this->userAgent,
        ]);
        return $ch;
    }
}
