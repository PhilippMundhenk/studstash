<?php

declare(strict_types=1);

namespace Studstash;

/**
 * The settings page's changes (#90, public/settings-api.php): one key of config.json at a time, and
 * the admin PIN. Advanced mode only, POST with the X-Studstash header from the same origin; keys the
 * environment sets and the keys of the container setup are read only.
 */
final class SettingsApi
{
    /** Keys that belong to the container setup, not to the page. */
    public const LOCKED = ['log.file', 'web.public_prefix', 'admin.pin'];

    public function __construct(private readonly Config $config, private readonly Mode $mode, private readonly Log $log)
    {
    }

    /** @param array<string, mixed> $post @param array<string, mixed> $server @param array<string, mixed> $cookie */
    public function handle(string $method, string $action, array $post, array $server, array $cookie): Response
    {
        if ($action !== 'set' && $action !== 'pin') {
            return Response::json(404, ['ok' => false, 'error' => 'Unknown action']);
        }
        if ($method !== 'POST') {
            return Response::json(405, ['ok' => false, 'error' => 'POST required']);
        }
        if (!Api::sameOrigin($server)) {
            return Response::json(403, ['ok' => false, 'error' => 'Cross-site request refused']);
        }
        if (!$this->mode->advanced($cookie)) {
            return Response::json(403, ['ok' => false, 'error' => 'Not allowed in simple mode. Switch to advanced mode in the menu.', 'kind' => 'simple_mode']);
        }
        $p = static fn (string $key): string => trim((string) ($post[$key] ?? ''));
        return $action === 'set' ? $this->set($p('section'), $p('key'), $p('value')) : $this->pin($p('current'), $p('new'));
    }

    /**
     * The value of a key from its text form.
     *
     * @return array{0: bool, 1: mixed} [true, value] or [false, the reason it is refused]
     */
    public static function parse(string $section, string $key, string $value): array
    {
        $default = Config::DEFAULTS[$section][$key] ?? null;
        return match (true) {
            $default === null || in_array("$section.$key", self::LOCKED, true) => [false, "No setting $section.$key"],
            is_bool($default) => in_array($value, ['0', '1'], true) ? [true, $value === '1'] : [false, 'Must be on or off'],
            is_int($default) => preg_match('/^[0-9]{1,7}$/', $value) ? [true, (int) $value] : [false, 'Must be a whole number'],
            str_ends_with($key, 'base_url') => preg_match('#^https?://[^\s/]+(/\S*)?$#', $value) ? [true, rtrim($value, '/')] : [false, 'Must be a web address (http:// or https://)'],
            "$section.$key" === 'integrations.studbench_url' => self::address($value),
            is_array($default) => self::origins($value),
            "$section.$key" === 'integrations.studbench_token' => preg_match('/^[A-Za-z0-9._~-]{0,128}$/', $value) ? [true, $value] : [false, 'A token has letters, digits and . _ ~ - only'],
            "$section.$key" === 'rebrickable.api_key' => preg_match('/^[A-Za-z0-9]{0,64}$/', $value) ? [true, $value] : [false, 'An API key has letters and digits only'],
            $key === 'locale' => preg_match('/^[a-z]{2}-[a-z]{2}$/', strtolower($value)) ? [true, strtolower($value)] : [false, 'Must look like de-de or en-us'],
            default => [true, mb_substr($value, 0, 300)],
        };
    }

    /**
     * The address Studbench links open (#219): empty, or http(s) with host and optional port, no path.
     *
     * @return array{0: bool, 1: mixed}
     */
    private static function address(string $value): array
    {
        $normal = $value === '' ? '' : Integration::normalize($value);
        return $normal === null ? [false, 'Must be a web address like http://192.168.1.20:8080 (http:// or https://, no path)'] : [true, $normal];
    }

    /**
     * Addresses like http://192.168.1.20:8080, separated by commas or spaces.
     *
     * @return array{0: bool, 1: mixed}
     */
    private static function origins(string $value): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', $value) ?: [] as $one) {
            if ($one === '') {
                continue;
            }
            $normal = Integration::normalize($one);
            if ($normal === null) {
                return [false, 'Each address looks like http://192.168.1.20:8080 (no path)'];
            }
            $out[] = $normal;
        }
        return [true, array_values(array_unique($out))];
    }

    private function set(string $section, string $key, string $value): Response
    {
        [$ok, $parsed] = self::parse($section, $key, $value);
        if (!$ok) {
            return Response::json(400, ['ok' => false, 'error' => $parsed]);
        }
        if ($this->config->overridden($section, $key)) {
            return Response::json(409, ['ok' => false, 'error' => 'Set by the environment of the container', 'kind' => 'environment']);
        }
        if (!$this->config->set($section, $key, $parsed)) {
            return Response::json(500, ['ok' => false, 'error' => 'Could not write config.json']);
        }
        // a secret's value is never logged or sent back, only its last four characters (#144)
        $this->log->line('settings', "$section.$key changed");
        if (Secrets::isSecret($section, $key)) {
            return Response::json(200, ['ok' => true, 'value' => '', 'tail' => SettingsPage::tail((string) $parsed)]);
        }
        return Response::json(200, ['ok' => true, 'value' => is_array($parsed) ? implode(', ', $parsed) : $parsed]);
    }

    private function pin(string $current, string $new): Response
    {
        if ($this->config->overridden('admin', 'pin')) {
            return Response::json(409, ['ok' => false, 'error' => 'Set by the environment of the container', 'kind' => 'environment']);
        }
        if (!$this->mode->pinMatches($current)) {
            $this->log->line('settings', 'wrong admin PIN when changing it');
            usleep(500000);
            return Response::json(403, ['ok' => false, 'error' => 'Wrong PIN', 'kind' => 'wrong_pin']);
        }
        if ($new !== '' && !preg_match('/^[0-9]{4,12}$/', $new)) {
            return Response::json(400, ['ok' => false, 'error' => 'A PIN has 4 to 12 digits', 'kind' => 'pin_format']);
        }
        if (!$this->config->set('admin', 'pin', $new)) {
            return Response::json(500, ['ok' => false, 'error' => 'Could not write config.json']);
        }
        $this->log->line('settings', $new === '' ? 'admin PIN removed' : 'admin PIN changed');
        // this browser stays in advanced mode with the new PIN; every other one goes back to simple
        return Response::json(200, ['ok' => true, 'pin' => $new !== ''], ['Set-Cookie: ' . (new Mode($new))->setCookie(true)]);
    }
}
