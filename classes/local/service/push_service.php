<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_vimipad\local\service;

use mod_vimipad\local\clock;

/**
 * Optional real-time push via a Mercure hub.
 *
 * The plugin never bundles a push server. When an administrator points
 * `pushendpoint` at a running Mercure hub and sets the shared `pushjwtkey`, the
 * server publishes a lightweight "new revision" event to a per-workspace topic
 * after each committed operation, and clients subscribe with a scoped subscriber
 * token to be woken for an immediate poll. Publishing is best-effort with tight
 * timeouts: if the hub is slow or down, the edit still succeeds and polling
 * remains the transport. Mercure is a self-contained daemon (Caddy-based), so no
 * dependency on the site's web server (nginx/apache) is introduced.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class push_service {
    /** @var int Publisher/subscriber token lifetime in seconds. */
    private const TOKEN_TTL = 3600;

    /** @var int How long the token is good with which Moodle announces a change, in seconds. */
    private const PUBLISH_TTL = 300;

    /**
     * Whether push is enabled and sufficiently configured to be usable.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        return ((int) get_config('mod_vimipad', 'pushenabled') === 1)
            && self::is_safe_endpoint((string) get_config('mod_vimipad', 'pushendpoint'))
            && self::is_safe_publish_url(self::publish_url())
            && (string) get_config('mod_vimipad', 'pushjwtkey') !== '';
    }

    /**
     * Whether browsers may be sent to an address with their token.
     *
     * Without encryption the token could be read on the way. If Moodle itself runs under
     * a name that means "this computer", so may the hub, to try things out. On any other
     * site such a name would send people to a computer of their own.
     *
     * @param string $url The address.
     * @return bool
     */
    public static function is_safe_endpoint(string $url): bool {
        global $CFG;

        [$scheme, $host] = self::address($url);
        return $scheme === 'https'
            || ($scheme === 'http' && self::is_loopback($host) && self::is_loopback(self::address($CFG->wwwroot)[1]));
    }

    /**
     * Whether Moodle may announce changes at an address, with a token that allows that.
     *
     * This has to be encrypted as well, unless the hub runs on the server of Moodle, or
     * the administrator has decided that the network in between can be trusted.
     *
     * @param string $url The address.
     * @return bool
     */
    public static function is_safe_publish_url(string $url): bool {
        [$scheme, $host] = self::address($url);
        return $scheme === 'https'
            || ($scheme === 'http' && (self::is_loopback($host) || get_config('mod_vimipad', 'pushpublishinsecure')));
    }

    /**
     * Take an address apart.
     *
     * A name or password in front of the host is refused, and so is everything that
     * browsers read differently from us. Either could hide where the address leads.
     *
     * @param string $url The address.
     * @return string[] Scheme and host, both empty if the address is no good.
     */
    private static function address(string $url): array {
        $parts = preg_match('/[\s\\\\\x00-\x1f\x7f]/', $url) ? false : parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || str_contains($url, '@')) {
            return ['', ''];
        }
        return [strtolower($parts['scheme']), strtolower(trim($parts['host'], '[]'))];
    }

    /**
     * Whether a host is the computer that asks.
     *
     * @param string $host The name or number.
     * @return bool
     */
    private static function is_loopback(string $host): bool {
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    /**
     * Where Moodle announces changes.
     *
     * @return string The address. Without one of its own it is that for browsers.
     */
    private static function publish_url(): string {
        return (string) get_config('mod_vimipad', 'pushpublishurl') ?: (string) get_config('mod_vimipad', 'pushendpoint');
    }

    /**
     * The Mercure topic for a workspace.
     *
     * It names the site, because several of them can share a hub and count their maps alike.
     *
     * @param int $workspaceid The workspace id.
     * @return string
     */
    public static function topic(int $workspaceid): string {
        return 'vimipad/' . substr(hash('sha256', get_site_identifier()), 0, 16) . '/workspace/' . $workspaceid;
    }

    /**
     * A short-lived subscriber token scoped to a single workspace topic, for the
     * client's EventSource authorization. Empty string when push is off.
     *
     * @param int $workspaceid The workspace id.
     * @return string
     */
    public static function subscriber_token(int $workspaceid): string {
        if (!self::is_enabled()) {
            return '';
        }
        return self::encode_jwt(
            ['mercure' => ['subscribe' => [self::topic($workspaceid)]]],
            (string) get_config('mod_vimipad', 'pushjwtkey')
        );
    }

    /**
     * Build the HTTP request (url, headers, body) that publishes a new-revision
     * event for a workspace. Separated from the transport for testability.
     *
     * The update is private: the hub hands a public one to every subscriber,
     * whatever its token names, and would so tell strangers when a map changes.
     * The token publishes to this one topic, and the update says no more than
     * that there is a new revision.
     *
     * Moodle's curl does not look at certificates unless told to, and follows a hub that
     * points elsewhere, with the token. Neither is wanted here.
     *
     * @param int $workspaceid The workspace id.
     * @param int $revision The new current revision.
     * @return array{url: string, headers: string[], body: string, options: int[]}
     */
    public static function publish_request(int $workspaceid, int $revision): array {
        $token = self::encode_jwt(
            ['mercure' => ['publish' => [self::topic($workspaceid)]], 'exp' => clock::now() + self::PUBLISH_TTL],
            (string) get_config('mod_vimipad', 'pushjwtkey')
        );
        // Moodle 4.5 sets arg_separator.output to "&amp;", which is right for links only:
        // the hub would read the fields "amp;private" and "amp;data" and take the update for public.
        $body = http_build_query([
            'topic' => self::topic($workspaceid),
            'private' => 'on',
            'data' => json_encode(['revision' => $revision]),
        ], '', '&');
        return [
            'url' => self::publish_url(),
            'headers' => ['Authorization: Bearer ' . $token],
            'body' => $body,
            'options' => [
                'CURLOPT_CONNECTTIMEOUT' => 1,
                'CURLOPT_TIMEOUT' => 2,
                'CURLOPT_SSL_VERIFYPEER' => 1,
                'CURLOPT_FOLLOWLOCATION' => 0,
            ],
        ];
    }

    /**
     * Publish a new-revision event for a workspace. Best-effort: never throws,
     * short timeouts, silent on failure (polling is the fallback).
     *
     * @param int $workspaceid The workspace id.
     * @param int $revision The new current revision, which must be committed.
     * @return bool Whether the hub took it. False as well if there is no hub.
     */
    public static function publish(int $workspaceid, int $revision): bool {
        if (!self::is_enabled()) {
            return false;
        }
        try {
            $req = self::publish_request($workspaceid, $revision);
            $curl = new \curl();
            $curl->setHeader($req['headers']);
            $curl->post($req['url'], $req['body'], $req['options']);
            $status = (int) ($curl->get_info()['http_code'] ?? 0);
            if (!$curl->get_errno() && $status >= 200 && $status < 300) {
                return true;
            }
            debugging('vimipad push publish failed: ' . ($curl->error ?: 'HTTP ' . $status), DEBUG_DEVELOPER);
        } catch (\Throwable $e) {
            // Never let a push failure affect the edit.
            debugging('vimipad push publish exception: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        return false;
    }

    /**
     * Encode a compact HS256 JWT with the given claims (plus iat/exp).
     *
     * @param array $claims The claim set (merged with iat/exp).
     * @param string $key The shared HMAC secret.
     * @return string The signed token, or '' if no key.
     */
    public static function encode_jwt(array $claims, string $key): string {
        if ($key === '') {
            return '';
        }
        $now = clock::now();
        $claims += ['iat' => $now, 'exp' => $now + self::TOKEN_TTL];
        $header = ['typ' => 'JWT', 'alg' => 'HS256'];
        $segments = [
            self::base64url((string) json_encode($header)),
            self::base64url((string) json_encode($claims)),
        ];
        $signing = implode('.', $segments);
        $signature = hash_hmac('sha256', $signing, $key, true);
        $segments[] = self::base64url($signature);
        return implode('.', $segments);
    }

    /**
     * URL-safe base64 without padding.
     *
     * @param string $data Raw bytes.
     * @return string
     */
    private static function base64url(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
