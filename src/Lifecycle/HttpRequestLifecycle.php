<?php

namespace Perfbase\CakePHP\Lifecycle;

use Perfbase\CakePHP\Support\FilterMatcher;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use Perfbase\CakePHP\Support\SpanNaming;
use Perfbase\SDK\Utils\EnvironmentUtils;
use Perfbase\SDK\Utils\UrlSanitizer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class HttpRequestLifecycle extends AbstractCakeProfiler
{
    private ServerRequestInterface $request;
    private ?int $responseStatusCode = null;

    public function __construct(ServerRequestInterface $request)
    {
        $this->request = $request;

        parent::__construct(SpanNaming::forHttp($request));
    }

    protected function shouldProfile(): bool
    {
        if (empty($this->config['enabled']) || !$this->perfbase) {
            return false;
        }

        return FilterMatcher::passesConfigFilters($this->buildFilterComponents(), 'http');
    }

    protected function setDefaultAttributes(): void
    {
        parent::setDefaultAttributes();

        $this->setAttributes([
            'source' => 'http',
            'action' => SpanNaming::httpAction($this->request),
            'environment' => $this->getEnvironment(),
            'app_version' => $this->getAppVersion(),
            'http_method' => $this->request->getMethod(),
            'http_url' => $this->resolveHttpUrl(),
            'user_ip' => EnvironmentUtils::getUserIp(),
            'user_agent' => EnvironmentUtils::getUserUserAgent(),
            'user_id' => $this->resolveUserId(),
        ]);
    }

    public function setResponse(ResponseInterface $response): void
    {
        $this->responseStatusCode = $response->getStatusCode();
        $this->setAttribute('http_status_code', (string)$this->responseStatusCode);
    }

    protected function shouldSubmitTrace(): bool
    {
        if ($this->responseStatusCode === null) {
            return true;
        }

        return in_array($this->responseStatusCode, PerfbaseConfig::profileHttpStatusCodes(), true);
    }

    /**
     * @return array<string>
     */
    private function buildFilterComponents(): array
    {
        $components = [
            SpanNaming::httpAction($this->request),
            SpanNaming::httpIdentifier($this->request),
            (string)$this->request->getUri()->getPath(),
        ];

        $controllerIdentifier = SpanNaming::controllerIdentifier($this->request);
        if ($controllerIdentifier !== null) {
            $components[] = $controllerIdentifier;
        }

        return array_values(array_unique(array_filter($components, static function ($value): bool {
            return $value !== '';
        })));
    }

    /**
     * Full request URL. The query string is kept because it often identifies
     * the operation (`?method=example`); credential-looking parameter values
     * are redacted, and user info and the fragment are dropped, by the SDK.
     */
    private function resolveHttpUrl(): string
    {
        $uri = $this->request->getUri();
        $url = '';

        if ($uri->getScheme() !== '') {
            $url .= $uri->getScheme() . '://';
        }

        if ($uri->getAuthority() !== '') {
            $url .= $uri->getAuthority();
        }

        $path = $uri->getPath();
        $url .= $path !== '' ? $path : '/';

        $query = $uri->getQuery();
        if ($query !== '') {
            $url .= '?' . $query;
        }

        return UrlSanitizer::sanitize($url);
    }

    private function resolveUserId(): ?string
    {
        $identity = $this->request->getAttribute('identity');

        if (is_scalar($identity)) {
            return (string)$identity;
        }

        if (is_object($identity) && method_exists($identity, 'getIdentifier')) {
            $identifier = $identity->getIdentifier();
            if (is_scalar($identifier)) {
                return (string)$identifier;
            }
        }

        return null;
    }
}
