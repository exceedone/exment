<?php

namespace Exceedone\Exment\Services\Ai;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The HTTP client given to the package of Anthropic: a redirect is never followed, as with
 * OpenAI-compatible and Gemini (AiHttpProvider). The package follows a 3xx by itself, whatever the
 * client given says (allow_redirects), so a redirect could lead the request (the key, the data) to
 * another host than the one checked (AiEndpoint). A 3xx is answered as the same error as
 * AiHttpProvider; the package lets it through (it is no PSR-18 exception: no retry, no other model).
 */
class AiNoRedirectClient implements ClientInterface
{
    public function __construct(protected ClientInterface $client)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $response = $this->client->sendRequest($request);
        $status = $response->getStatusCode();
        if ($status < 300 || $status >= 400) {
            return $response;
        }
        $response->getBody()->close();
        // a redirect is never followed (it could lead to another host)
        throw (new AiProviderException(AiProviderException::REDIRECT, 'HTTP ' . $status . ': the service answered with a redirect, not followed.'))->asSent();
    }
}
