<?php

namespace DreamFactory\Core\Database\Components;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\System\Components\OutboundHostAllowlist;
use DreamFactory\Core\Utility\OutboundAddress;

/**
 * Reads the content of an http or https URL given as the value of a binary field.
 *
 * Binary fields take base64-encoded content, or a URL whose content is stored. Settings (df.db_binary_url):
 * - fetch (DF_DB_BINARY_URL_FETCH, default true): set to false to take base64-encoded content only.
 * - max_size (DF_DB_BINARY_URL_MAX_SIZE, default 16 MB): the largest content read, in bytes.
 * - timeout (DF_DB_BINARY_URL_TIMEOUT, default 30): seconds allowed for each request.
 *
 * The host of the URL must resolve to public addresses only, or be listed in DF_OUTBOUND_ALLOWED_HOSTS (config
 * key df.outbound_allowed_hosts), the list of internal destinations used for all remote URLs. Each request
 * connects to the addresses that were checked for its host. Redirects are followed up to MAX_REDIRECTS times,
 * and each new location is checked the same way.
 */
class BinaryUrlReader
{
    const MAX_REDIRECTS = 5;
    const DEFAULT_MAX_SIZE = 16777216;
    const DEFAULT_TIMEOUT = 30;

    /** @var bool */
    protected $enabled;
    /** @var int */
    protected $maxSize;
    /** @var int */
    protected $timeout;

    public function __construct(array $settings = [])
    {
        $this->enabled = static::isOn($settings['fetch'] ?? null);
        $this->maxSize = static::positiveInt($settings['max_size'] ?? null, static::DEFAULT_MAX_SIZE);
        $this->timeout = static::positiveInt($settings['timeout'] ?? null, static::DEFAULT_TIMEOUT);
    }

    public static function fromConfig(): static
    {
        return new static((array)config('df.db_binary_url', []));
    }

    /**
     * True when a binary field value is given as a URL rather than as base64-encoded content.
     */
    public static function isUrl($value): bool
    {
        return is_string($value) && (false !== filter_var($value, FILTER_VALIDATE_URL));
    }

    /**
     * True for an IP address in a globally routable range (RFC 6890). IPv4 multicast is not included. IPv6
     * addresses must be global unicast (2000::/3, other than the documentation range 3fff::/20), or carry a
     * public IPv4 address under the NAT64 well-known prefix 64:ff9b::/96.
     */
    public static function isPublicAddress(string $address): bool
    {
        if (false === filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }
        $packed = inet_pton($address);
        if (static::inRange($packed, '64:ff9b::/96')) {
            return static::isPublicAddress(inet_ntop(substr($packed, 12)));
        }
        if ((16 === strlen($packed)) && !static::inRange($packed, '2000::/3')) {
            return false;
        }

        return !static::inRange($packed, '224.0.0.0/4') && !static::inRange($packed, '3fff::/20');
    }

    /**
     * Returns the content at $url for the binary field $field.
     *
     * @throws BadRequestException
     */
    public function read(string $field, string $url): string
    {
        if (!$this->enabled) {
            throw new BadRequestException(
                "Field '$field' takes base64-encoded content. Reading binary field content from a URL is turned " .
                'off on this instance (DF_DB_BINARY_URL_FETCH).'
            );
        }

        for ($redirects = 0; ; $redirects++) {
            [$target, $host, $port, $addresses] = $this->check($field, $url);
            [$status, $body, $location] = $this->request($field, $target, $host, $port, $addresses);
            if ((200 <= $status) && (300 > $status)) {
                return $body;
            }
            if ((300 <= $status) && (400 > $status) && !empty($location)) {
                if ($redirects >= static::MAX_REDIRECTS) {
                    throw new BadRequestException(
                        "The URL for field '$field' redirects more than " . static::MAX_REDIRECTS . ' times.'
                    );
                }
                $url = $location;
                continue;
            }

            throw new BadRequestException("The URL for field '$field' returned HTTP status $status.");
        }
    }

    /**
     * Checks that $url may be read.
     *
     * @return array The URL to request, rebuilt from its parsed parts, its host and port, and the addresses to
     *               connect to.
     * @throws BadRequestException
     */
    protected function check(string $field, string $url): array
    {
        $parts = static::isUrl($url) ? parse_url($url) : false;
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw new BadRequestException("Field '$field' takes base64-encoded content or an http or https URL.");
        }

        $host = static::normalizeHost($parts['host']);
        $port = (int)($parts['port'] ?? (('https' === $scheme) ? 443 : 80));
        $addresses = $this->resolve($host);
        if (empty($addresses) && $this->isListedName($host)) {
            throw new BadRequestException("The host of the URL for field '$field' could not be resolved.");
        }
        foreach ($addresses as $address) {
            if (!static::isPublicAddress($address) && !$this->isListed($host, $address)) {
                $addresses = [];
                break;
            }
        }
        if (empty($addresses)) {
            throw new BadRequestException(
                "The URL for field '$field' must be on a public host. Hosts on private networks can be listed " .
                'in DF_OUTBOUND_ALLOWED_HOSTS.'
            );
        }

        $urlHost = (false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) ? "[$host]" : $host;
        $userInfo = '';
        if (isset($parts['user'])) {
            $userInfo = $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@';
        }
        $target = $scheme . '://' . $userInfo . $urlHost . (isset($parts['port']) ? ':' . $port : '') .
            ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return [$target, $urlHost, $port, $addresses];
    }

    /**
     * True when $host, or the address $address it resolves to, is listed in DF_OUTBOUND_ALLOWED_HOSTS.
     */
    protected function isListed(string $host, string $address): bool
    {
        return class_exists(OutboundAddress::class) && OutboundAddress::isListed($host, $address);
    }

    /**
     * True when the host name $host is listed in DF_OUTBOUND_ALLOWED_HOSTS.
     */
    protected function isListedName(string $host): bool
    {
        return class_exists(OutboundHostAllowlist::class) &&
            OutboundHostAllowlist::fromConfig()->allowsHostname($host);
    }

    /**
     * @return string[] The IPv4 addresses of $host or, when it has none, its IPv6 addresses.
     */
    protected function resolve(string $host): array
    {
        if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $addresses = @gethostbynamel($host) ?: [];
        if (empty($addresses)) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                if (!empty($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique(array_map([static::class, 'normalizeHost'], $addresses)));
    }

    /**
     * Requests $url once, connecting only to $addresses, and reads at most max_size bytes.
     *
     * @return array The HTTP status, the content and the redirect location, if any.
     * @throws BadRequestException
     */
    protected function request(string $field, string $url, string $host, int $port, array $addresses): array
    {
        $body = '';
        $tooLarge = false;
        $maxSize = $this->maxSize;
        $options = [
            CURLOPT_URL            => $url,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_USERAGENT      => 'DreamFactory',
            CURLOPT_ENCODING       => '',
            CURLOPT_WRITEFUNCTION  => static function ($handle, $data) use (&$body, &$tooLarge, $maxSize) {
                if ((strlen($body) + strlen($data)) > $maxSize) {
                    $tooLarge = true;

                    return 0;
                }
                $body .= $data;

                return strlen($data);
            },
        ];
        if (false === filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            $pinned = array_map(static fn ($a) => str_contains($a, ':') ? "[$a]" : $a, $addresses);
            $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . implode(',', $pinned)];
        }

        $handle = curl_init();
        curl_setopt_array($handle, $options);
        $done = curl_exec($handle);
        if ($tooLarge) {
            throw new BadRequestException(
                "The content at the URL for field '$field' is larger than {$this->maxSize} bytes " .
                '(DF_DB_BINARY_URL_MAX_SIZE).'
            );
        }
        if (false === $done) {
            throw new BadRequestException("The URL for field '$field' could not be read: " . curl_error($handle));
        }

        return [
            (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            $body,
            curl_getinfo($handle, CURLINFO_REDIRECT_URL) ?: null,
        ];
    }

    /**
     * Lowercase host name or IP address without brackets or a trailing dot; IPv6 addresses in compressed form.
     */
    protected static function normalizeHost(string $host): string
    {
        $host = strtolower(rtrim(trim(trim($host), '[]'), '.'));
        if (false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $host = inet_ntop(inet_pton($host));
        }

        return $host;
    }

    /**
     * True when the packed address $packed is inside $cidr (same address family only).
     */
    protected static function inRange(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $network = inet_pton($network);
        if (strlen($network) !== strlen($packed)) {
            return false;
        }
        $bytes = intdiv((int)$bits, 8);
        $mask = (0xFF << (8 - ((int)$bits % 8))) & 0xFF;

        return (substr($packed, 0, $bytes) === substr($network, 0, $bytes)) &&
            ((0 === $mask) || ((ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask)));
    }

    protected static function isOn($value): bool
    {
        if (is_null($value) || ('' === $value)) {
            return true;
        }

        return (bool)filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    protected static function positiveInt($value, int $default): int
    {
        return (is_numeric($value) && (0 < (int)$value)) ? (int)$value : $default;
    }
}
