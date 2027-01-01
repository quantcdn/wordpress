<?php

declare(strict_types=1);

namespace Quant\Sync;

use Quant\Core\Settings;
use RuntimeException;

/**
 * Fetches pages from the local web server the way the Quant edge will see them.
 *
 * The request goes to the configured Webserver URL (default: the site URL)
 * with the configured Host header, carries the internal token so WordPress
 * can recognise it, and does not follow redirects so that redirects can be
 * recorded as such.
 */
class InternalFetcher
{
    public const TOKEN_HEADER = 'Quant-Token';
    public const TOKEN_OPTION = 'quant_internal_token';

    public function __construct(
        private readonly Settings $settings
    ) {
    }

    /**
     * Fetch a path (or absolute URL) from the local server.
     *
     * @throws RuntimeException when the HTTP request itself fails, or the page redirects to itself
     */
    public function fetch(string $pathOrUrl, int $timeout = 60): FetchResult
    {
        return $this->requestPage($pathOrUrl, $this->requestArgs($timeout));
    }

    private function redirectsToItself(string $pathOrUrl, FetchResult $result): bool
    {
        $location = (string) $result->redirectLocation;

        return $result->isRedirect()
            && Paths::isLocal($location)
            && Paths::normalise($location) === Paths::normalise($pathOrUrl);
    }

    /**
     * Ask for a file the way an anonymous visitor does: no internal token, no
     * referer, no cookies. Only the first byte is requested.
     *
     * @throws RuntimeException when the HTTP request itself fails
     */
    public function fetchAsVisitor(string $path, int $timeout = 30): FetchResult
    {
        $args = $this->requestArgs($timeout);
        unset($args['headers'][self::TOKEN_HEADER], $args['headers']['Referer']);
        $args['cookies'] = [];
        $args['headers']['Accept'] = '*/*';
        $args['headers']['Range'] = 'bytes=0-0';
        $args['limit_response_size'] = 1024;

        return $this->requestPage($path, $args);
    }

    /**
     * A redirect to the same address in another form (HTTPS, the trailing
     * slash) is followed once. It is not a redirect for Quant, which stores one
     * form, and a redirected file is not a file that visitors cannot open.
     *
     * @param array<string, mixed> $args
     *
     * @throws RuntimeException when the address redirects to itself again
     */
    private function requestPage(string $pathOrUrl, array $args): FetchResult
    {
        $result = $this->request($pathOrUrl, $args);

        if ($this->redirectsToItself($pathOrUrl, $result)) {
            $result = $this->request((string) $result->redirectLocation, $args);
        }

        if ($this->redirectsToItself($pathOrUrl, $result)) {
            throw new RuntimeException(esc_html("The web server redirects {$pathOrUrl} to itself ({$result->redirectLocation}). Check the HTTPS and host name redirects of the site."));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $args
     */
    private function request(string $pathOrUrl, array $args): FetchResult
    {
        $publicUrl = $this->toAbsoluteUrl($pathOrUrl);
        $url = $this->toInternalUrl($publicUrl);

        // Visitors use HTTPS but this request does not: say so, as a proxy does. Otherwise a site that
        // forces HTTPS answers with a redirect in place of the page.
        if ($this->isHttps($publicUrl) && !$this->isHttps($url)) {
            $args['headers'] += ['X-Forwarded-Proto' => 'https'];
        }

        $response = wp_remote_get($url, $args);

        if (is_wp_error($response)) {
            throw new RuntimeException(esc_html("Unable to connect to local webserver at {$url}: " . $response->get_error_message()));
        }

        $location = wp_remote_retrieve_header($response, 'location');
        $contentType = wp_remote_retrieve_header($response, 'content-type');

        return new FetchResult(
            status: (int) wp_remote_retrieve_response_code($response),
            body: (string) wp_remote_retrieve_body($response),
            contentType: is_string($contentType) ? $contentType : '',
            redirectLocation: is_string($location) && $location !== '' ? $location : null,
            requestedUrl: $url,
        );
    }

    /**
     * The URL the request is sent to, after the Webserver URL override.
     */
    public function toInternalUrl(string $absoluteUrl): string
    {
        $config = $this->settings->getStaticConfig();
        $webserverUrl = rtrim((string) $config['webserver_url'], '/');

        $parsed = wp_parse_url($absoluteUrl);
        $path = $parsed['path'] ?? '/';
        $query = isset($parsed['query']) ? '?' . $parsed['query'] : '';

        $url = $webserverUrl !== '' ? $webserverUrl . $path . $query : $absoluteUrl;

        /** This filter is documented in v2.0.0; it adjusts the URL used for internal rendering. */
        return (string) apply_filters('quant_internal_fetch_url', $url, $absoluteUrl);
    }

    /**
     * The Host header value sent with internal requests, or '' for none.
     */
    public function hostHeader(): string
    {
        $config = $this->settings->getStaticConfig();
        $host = trim((string) $config['webserver_host']);

        if ($host !== '') {
            return $host;
        }

        // When a Webserver URL is set but no Host header, WordPress still
        // needs the public host to build correct absolute URLs.
        if (trim((string) $config['webserver_url']) !== '') {
            $home = wp_parse_url(home_url());
            $host = $home['host'] ?? '';
            if (isset($home['port'])) {
                $host .= ':' . $home['port'];
            }
        }

        return $host;
    }

    public function internalToken(): string
    {
        $token = get_option(self::TOKEN_OPTION);

        return is_string($token) ? $token : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function requestArgs(int $timeout): array
    {
        $credentials = $this->settings->getCredentials();

        $headers = [
            self::TOKEN_HEADER => $this->internalToken(),
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'User-Agent' => 'QuantCDN-WordPress/' . (defined('QUANT_VERSION') ? QUANT_VERSION : '2.0.0'),
        ];

        $host = $this->hostHeader();
        if ($host !== '') {
            $headers['Host'] = $host;
        }

        $args = [
            'timeout' => $timeout,
            'redirection' => 0,
            'sslverify' => !$credentials['disable_tls_verify'],
            'headers' => $headers,
            // Pass basic auth through when the admin request carried it.
            'cookies' => [],
        ];

        // Pass basic auth through when the admin request carried it (sites behind a password).
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Credentials are forwarded verbatim; sanitising would change them.
        $user = isset($_SERVER['PHP_AUTH_USER']) ? (string) wp_unslash($_SERVER['PHP_AUTH_USER']) : '';
        if ($user !== '') {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- As above.
            $password = isset($_SERVER['PHP_AUTH_PW']) ? (string) wp_unslash($_SERVER['PHP_AUTH_PW']) : '';
            $args['headers']['Authorization'] = 'Basic ' . base64_encode($user . ':' . $password);
        }

        /** This filter is documented in v2.0.0; it adjusts the request args used for internal rendering. */
        return (array) apply_filters('quant_internal_fetch_args', $args);
    }

    private function isHttps(string $url): bool
    {
        return stripos($url, 'https://') === 0;
    }

    private function toAbsoluteUrl(string $pathOrUrl): string
    {
        if (preg_match('#^https?://#i', $pathOrUrl) === 1) {
            return $pathOrUrl;
        }

        return home_url('/' . ltrim($pathOrUrl, '/'));
    }
}
