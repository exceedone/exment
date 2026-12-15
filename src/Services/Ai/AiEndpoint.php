<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Services\ConfigDefaults;

/**
 * The guard of the address of an AI service set by an administrator (the base URL of
 * OpenAI-compatible, of Gemini): the key and the data are sent there, so it must not reach what
 * the server itself can reach and nobody else should (ISS03119).
 *
 * - http or https only; no user, no query, no fragment
 * - never: the metadata of the clouds and link-local addresses (169.254.0.0/16, fe80::/10,
 *   fd00:ec2::254, metadata.google.internal...), 0.0.0.0/8, multicast
 * - an IPv4 address written inside an IPv6 one (::ffff:a.b.c.d, 64:ff9b::a.b.c.d) is checked as
 *   that IPv4 address
 * - http only to localhost and the private ranges (a local LLM, as Ollama); https elsewhere. A
 *   server shared by many sites (a SaaS) refuses the private ranges altogether
 *   (EXMENT_AI_ALLOW_PRIVATE_BASE_URL=false): its own network is not for its tenants
 * - the host resolved and its addresses checked when the address is saved AND before each call
 *   (an address that changes after the check, DNS rebinding: the call is pinned to the addresses
 *   checked, AiHttpProvider), and no redirect is followed
 *
 * The addresses of the services themselves (api.openai.com, generativelanguage.googleapis.com,
 * with https) are not resolved: they are known.
 */
class AiEndpoint
{
    /** The reasons an address is refused. */
    public const INVALID = 'invalid';
    public const BLOCKED = 'blocked';
    public const HTTPS_REQUIRED = 'https_required';
    public const UNRESOLVED = 'unresolved';
    /** A private address on a server that does not allow them (config exment.ai_agent.allow_private_base_url: a SaaS). */
    public const PRIVATE_BLOCKED = 'private_blocked';
    /** 0.0.0.0 or [::]: "any address" (to listen on), never the address of a destination. */
    public const UNSPECIFIED = 'unspecified';

    /** The unspecified addresses (refused as UNSPECIFIED, apart from the other blocked ranges for the words of the screen). */
    public const UNSPECIFIED_RANGES = ['0.0.0.0/8', '::/128'];

    /** The names of the metadata services of the clouds. */
    public const BLOCKED_HOSTS = [
        'metadata.google.internal', 'metadata.goog', 'metadata', 'instance-data', 'instance-data.ec2.internal',
        'metadata.azure.com', 'metadata.oraclecloud.com',
    ];

    /** Never reached (the metadata of the clouds, link-local, this host, multicast). */
    public const BLOCKED_RANGES = [
        '0.0.0.0/8', '169.254.0.0/16', '100.100.100.200/32', '168.63.129.16/32', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', 'fe80::/10', 'fd00:ec2::254/128', 'ff00::/8',
    ];

    /** Reached with http too (a local LLM): localhost and the private ranges. */
    public const PRIVATE_RANGES = [
        '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10',
        '::1/128', 'fc00::/7',
    ];

    /** The addresses of the services (https): not resolved. */
    public const KNOWN_HOSTS = ['api.anthropic.com', 'api.openai.com', 'generativelanguage.googleapis.com'];

    /**
     * For the tests: the addresses of a host (null: the DNS).
     *
     * @var (\Closure(string): array<int, string>)|null
     */
    public static ?\Closure $resolver = null;

    /**
     * Why an address may not be used (null: it may).
     */
    public static function refusal(string $url): ?string
    {
        return static::inspect($url)['reason'];
    }

    /**
     * The address checked: why it may not be used (null: it may), its host, its port and the
     * addresses checked (empty: a known host, or an address given as an IP).
     *
     * @return array{reason: string|null, host: string, port: int, ips: array<int, string>, internal: bool}
     */
    public static function inspect(string $url): array
    {
        $result = ['reason' => static::INVALID, 'host' => '', 'port' => 0, 'ips' => [], 'internal' => false];
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return $result;
        }
        $scheme = strtolower(strval($parts['scheme'] ?? ''));
        $host = strtolower(trim(strval($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return $result;
        }
        $host = rtrim($host, '.');
        $result['host'] = $host;
        $result['port'] = intval($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($scheme === 'https' && in_array($host, static::KNOWN_HOSTS, true)) {
            $result['reason'] = null;
            return $result;
        }
        if (in_array($host, static::BLOCKED_HOSTS, true)) {
            $result['reason'] = static::BLOCKED;
            return $result;
        }
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips = $literal ? [$host] : static::resolve($host);
        if (count($ips) === 0) {
            $result['reason'] = static::UNRESOLVED;
            return $result;
        }
        $private = true;
        foreach ($ips as $ip) {
            $ip = static::unmapped($ip);
            if (static::inRanges($ip, static::UNSPECIFIED_RANGES)) {
                $result['reason'] = static::UNSPECIFIED;
                return $result;
            }
            if (static::inRanges($ip, static::BLOCKED_RANGES)) {
                $result['reason'] = static::BLOCKED;
                return $result;
            }
            $private = $private && static::inRanges($ip, static::PRIVATE_RANGES);
        }
        // any private address (with a public one too) on a server that does not allow them
        $anyPrivate = false;
        foreach ($ips as $ip) {
            $anyPrivate = $anyPrivate || static::inRanges(static::unmapped($ip), static::PRIVATE_RANGES);
        }
        if ($anyPrivate && !static::privateAllowed()) {
            $result['reason'] = static::PRIVATE_BLOCKED;
            return $result;
        }
        if ($scheme === 'http' && !$private) {
            $result['reason'] = static::HTTPS_REQUIRED;
            return $result;
        }
        $result['reason'] = null;
        $result['internal'] = $private;
        $result['ips'] = $literal ? [] : array_values(array_unique($ips));
        return $result;
    }

    /**
     * Whether a base URL may be localhost or a private address (config
     * exment.ai_agent.allow_private_base_url, EXMENT_AI_ALLOW_PRIVATE_BASE_URL).
     *
     * A config that does not have the key (null: a config cache made before the key existed) is not
     * read as "allowed" on its own: the value of the config file of the package is taken, which reads
     * the environment (true when nothing is set: a local LLM). A value that is set allows only when it
     * says so (true, 1, "true", "on", "yes"); anything else refuses (false, 0, "false", "off", "no", '').
     */
    public static function privateAllowed(): bool
    {
        $value = ConfigDefaults::value('exment.ai_agent.allow_private_base_url');
        if (is_null($value)) {
            return true;
        }
        return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN) === true;
    }

    /**
     * The address checked as curl takes it to call it (CURLOPT_RESOLVE: host:port:address; an
     * IPv4 address first, as a server without IPv6 reaches it).
     *
     * @param array{reason: string|null, host: string, port: int, ips: array<int, string>, internal: bool} $endpoint
     */
    public static function resolveEntry(array $endpoint): string
    {
        $v4 = array_values(array_filter($endpoint['ips'], fn ($ip) => !str_contains($ip, ':')));
        $ip = $v4[0] ?? ($endpoint['ips'][0] ?? '');
        return $endpoint['host'] . ':' . $endpoint['port'] . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);
    }

    /**
     * Whether an address is inside (localhost, the private ranges): the data does not leave.
     */
    public static function internal(string $url): bool
    {
        $endpoint = static::inspect($url);
        return is_null($endpoint['reason']) && $endpoint['internal'];
    }

    /**
     * Whether an address is the Azure OpenAI of Microsoft.
     */
    public static function azure(string $url): bool
    {
        $host = strtolower(strval(parse_url($url, PHP_URL_HOST)));
        return str_ends_with($host, '.openai.azure.com') || str_ends_with($host, '.services.ai.azure.com') || str_ends_with($host, '.cognitiveservices.azure.com');
    }

    /**
     * The addresses of a host (IPv4 and IPv6).
     *
     * @return array<int, string>
     */
    public static function resolve(string $host): array
    {
        if (isset(static::$resolver)) {
            return array_values(array_filter((static::$resolver)($host), fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false));
        }
        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = $v4;
        }
        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ipv6'])) {
                    $ips[] = strval($record['ipv6']);
                }
            }
        }
        return array_values(array_unique(array_filter($ips, fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false)));
    }

    /**
     * An IPv4 address written inside an IPv6 one as IPv4: mapped (::ffff:a.b.c.d), or translated
     * (NAT64, the well-known prefix 64:ff9b::/96 of RFC 6052: on a network with NAT64 the call
     * reaches that IPv4 address). The ranges are checked on the address reached.
     */
    protected static function unmapped(string $ip): string
    {
        $packed = @inet_pton($ip);
        $prefixes = [str_repeat("\0", 10) . "\xff\xff", "\x00\x64\xff\x9b" . str_repeat("\0", 8)];
        if (is_string($packed) && strlen($packed) === 16 && in_array(substr($packed, 0, 12), $prefixes, true)) {
            $v4 = inet_ntop(substr($packed, 12));
            return is_string($v4) ? $v4 : $ip;
        }
        return $ip;
    }

    /**
     * Whether an address is in one of the ranges (CIDR).
     *
     * @param array<int, string> $ranges
     */
    public static function inRanges(string $ip, array $ranges): bool
    {
        $packed = @inet_pton($ip);
        if (!is_string($packed)) {
            return false;
        }
        foreach ($ranges as $range) {
            [$network, $bits] = explode('/', $range);
            $net = @inet_pton($network);
            if (!is_string($net) || strlen($net) !== strlen($packed)) {
                continue;
            }
            $bits = intval($bits);
            $bytes = intdiv($bits, 8);
            if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xff << (8 - $rest)) & 0xff;
            if ((ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }
}
