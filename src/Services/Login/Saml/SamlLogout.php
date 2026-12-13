<?php

namespace Exceedone\Exment\Services\Login\Saml;

use Exceedone\Exment\Model\LoginSetting;
use Illuminate\Http\Request;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Constants;
use OneLogin\Saml2\Utils;

/**
 * The SAML single logout messages the IdP sends to this site (admin/saml/logout): the
 * LogoutResponse that answers the LogoutRequest of this site, or the LogoutRequest of a logout
 * started at the IdP. They come with the HTTP-Redirect binding (GET) or the HTTP-POST binding.
 *
 * onelogin/php-saml processes them (Auth::processSLO), but reads only $_GET and checks only the
 * signature of the query string (HTTP-Redirect). So for the HTTP-POST binding:
 * - the fields of the body are handed to it in place of $_GET (it decodes a message that is
 *   deflated or not), and it checks the issuer, the destination, the status, InResponseTo;
 * - the signature inside the XML, which it does not look at, is checked here before.
 */
class SamlLogout
{
    public const TYPE_RESPONSE = 'response';
    public const TYPE_REQUEST = 'request';

    /** Where the LogoutRequest this site sent is remembered, by its ID. */
    public const CACHE_KEY = 'exment_saml_logout_request_';

    /** How long the answer of the IdP is waited for. */
    public const REQUEST_MINUTES = 60;

    /**
     * Remember the LogoutRequest this site sent to the IdP of a login setting: its answer names
     * this ID (InResponseTo). Kept apart from the session, which the logout has ended and whose
     * cookie the browser does not send with a POST from the IdP.
     */
    public static function sent(?string $requestId, string $provider_name): void
    {
        if (is_string($requestId) && $requestId !== '') {
            \Cache::put(static::cacheKey($requestId), $provider_name, now()->addMinutes(static::REQUEST_MINUTES));
        }
    }

    protected static function cacheKey(string $requestId): string
    {
        return static::CACHE_KEY . sha1($requestId);
    }

    /**
     * Process the logout message of this request.
     *
     * @param callable|null $resolver gives the \OneLogin\Saml2\Auth of a login setting (its
     *     provider name), or null; by default the one of the active SAML login setting
     * @return array{type: string|null, valid: bool, reason: string|null, redirect: string|null}
     *     type: null when the request has no message. valid: the message was validated. reason:
     *     why not. redirect: where the LogoutResponse of this site goes (for a LogoutRequest).
     */
    public static function receive(Request $request, ?callable $resolver = null): array
    {
        $message = static::read($request);
        if ($message === null) {
            return ['type' => null, 'valid' => true, 'reason' => null, 'redirect' => null];
        }
        $invalid = fn (string $reason) => ['type' => $message['type'], 'valid' => false, 'reason' => $reason, 'redirect' => null];
        if (isset($message['error'])) {
            return $invalid($message['error']);
        }

        $requestId = null;
        if ($message['type'] === static::TYPE_RESPONSE) {
            // the answer to a LogoutRequest of this site, once
            $requestId = $message['inResponseTo'];
            $provider_name = $requestId !== '' ? \Cache::pull(static::cacheKey($requestId)) : null;
            if (!is_string($provider_name) || $provider_name === '') {
                return $invalid('The LogoutResponse does not answer a LogoutRequest of this site (or it was received already).');
            }
        } else {
            // started at the IdP: the login setting of the issuer
            $provider_name = static::providerOfIssuer($message['issuer']);
            if (!isset($provider_name)) {
                return $invalid('No active SAML login setting has the issuer of the LogoutRequest.');
            }
        }

        try {
            $auth = isset($resolver) ? $resolver($provider_name) : static::authOf($provider_name);
        } catch (\Throwable $ex) {
            return $invalid('The SAML login setting could not be read: ' . $ex->getMessage());
        }
        if (!$auth instanceof Auth) {
            return $invalid('The SAML login setting of the message is not active.');
        }

        return static::process($auth, $message, $requestId);
    }

    /**
     * The logout message of the request, not validated yet. Null when it has none.
     *
     * @return array{type: string, post: bool, parameters: array<string, string>, document: \DOMDocument|null, issuer: string, inResponseTo: string, error: string|null}|null
     */
    public static function read(Request $request): ?array
    {
        $post = $request->isMethod('POST');
        // HTTP-POST: the fields of the body. HTTP-Redirect: the query string.
        $fields = $post ? $request->request->all() : $request->query->all();
        $parameters = [];
        foreach (($post ? ['SAMLResponse', 'SAMLRequest', 'RelayState'] : ['SAMLResponse', 'SAMLRequest', 'RelayState', 'SigAlg', 'Signature']) as $key) {
            if (isset($fields[$key]) && is_string($fields[$key]) && $fields[$key] !== '') {
                $parameters[$key] = $fields[$key];
            }
        }
        if (isset($parameters['SAMLResponse'])) {
            $type = static::TYPE_RESPONSE;
            $encoded = $parameters['SAMLResponse'];
            unset($parameters['SAMLRequest']);
        } elseif (isset($parameters['SAMLRequest'])) {
            $type = static::TYPE_REQUEST;
            $encoded = $parameters['SAMLRequest'];
        } else {
            return null;
        }

        $message = ['type' => $type, 'post' => $post, 'parameters' => $parameters, 'document' => null, 'issuer' => '', 'inResponseTo' => '', 'error' => null];
        $element = $type === static::TYPE_RESPONSE ? 'LogoutResponse' : 'LogoutRequest';
        try {
            // as onelogin reads it: base64, then deflated (HTTP-Redirect) or not (HTTP-POST)
            $decoded = base64_decode($encoded);
            $inflated = @gzinflate($decoded);
            $document = Utils::loadXML(new \DOMDocument(), $inflated != false ? $inflated : $decoded);
            $root = $document instanceof \DOMDocument ? $document->documentElement : null;
            if (!isset($root) || $root->namespaceURI !== Constants::NS_SAMLP || $root->localName !== $element) {
                $message['error'] = "The message is not a SAML $element.";
                return $message;
            }
            $message['document'] = $document;
            $message['inResponseTo'] = $root->getAttribute('InResponseTo');
            $issuer = Utils::query($document, "/samlp:$element/saml:Issuer")->item(0);
            $message['issuer'] = $issuer instanceof \DOMElement ? trim($issuer->textContent) : '';
        } catch (\Throwable $ex) {
            $message['error'] = "The SAML $element could not be read: " . $ex->getMessage();
        }
        return $message;
    }

    /**
     * Validate a message (of read) with onelogin, for the login setting of $auth.
     *
     * @param array{type: string, post: bool, parameters: array<string, string>, document: \DOMDocument|null, issuer: string, inResponseTo: string, error: string|null} $message
     * @param string|null $requestId the ID of the LogoutRequest a LogoutResponse has to answer
     * @return array{type: string|null, valid: bool, reason: string|null, redirect: string|null}
     */
    public static function process(Auth $auth, array $message, ?string $requestId = null): array
    {
        $reason = null;
        $redirect = null;
        try {
            if ($message['post']) {
                static::checkSignatureInside($auth, $message);
            }

            // onelogin reads $_GET. HTTP-Redirect: the signature is checked over the query
            // string as it was sent (the encoding of the IdP is kept).
            $get = $_GET;
            $_GET = $message['parameters'];
            // (with debug on, onelogin prints the error)
            ob_start();
            try {
                // the session of this site is ended by the caller; the redirect is returned
                $redirect = $auth->processSLO(true, $requestId, !$message['post'], null, true);
            } finally {
                ob_end_clean();
                $_GET = $get;
            }

            $errors = $auth->getErrors();
            if (!empty($errors)) {
                $reason = trim(implode(', ', $errors) . ': ' . $auth->getLastErrorReason(), ': ');
            } elseif ($message['type'] === static::TYPE_REQUEST && empty($redirect)) {
                $reason = 'The LogoutResponse for the IdP could not be made.';
            }
        } catch (\Throwable $ex) {
            $reason = $ex->getMessage();
        }

        $valid = !isset($reason);
        return [
            'type' => $message['type'],
            'valid' => $valid,
            'reason' => $reason,
            'redirect' => $valid && $message['type'] === static::TYPE_REQUEST && !empty($redirect) ? $redirect : null,
        ];
    }

    /**
     * HTTP-POST binding: the signature of the message is inside the XML. When there is one, it has
     * to be the signature of the message element, made with the certificate of the IdP.
     *
     * @param array{type: string, post: bool, parameters: array<string, string>, document: \DOMDocument|null, issuer: string, inResponseTo: string, error: string|null} $message
     * @throws \Exception when it is not
     */
    protected static function checkSignatureInside(Auth $auth, array $message): void
    {
        $document = $message['document'];
        if (!$document instanceof \DOMDocument) {
            throw new \Exception('The message could not be read.');
        }
        $all = Utils::query($document, '//ds:Signature');
        if ($all->length === 0) {
            // not signed: as a message of the HTTP-Redirect binding without a signature
            return;
        }

        $path = '/samlp:' . ($message['type'] === static::TYPE_RESPONSE ? 'LogoutResponse' : 'LogoutRequest') . '/ds:Signature';
        if ($all->length !== 1 || Utils::query($document, $path)->length !== 1) {
            throw new \Exception('The signature in the message is not the signature of the message.');
        }

        $idp = $auth->getSettings()->getIdPData();
        $cert = $idp['x509cert'] ?? null;
        $certs = $idp['x509certMulti']['signing'] ?? null;
        if (empty($cert) && empty($certs)) {
            throw new \Exception('The message is signed, and the login setting has no certificate of the IdP.');
        }
        // (it also checks that the signature covers the element it is in)
        if (!Utils::validateSign($document, $cert, null, 'sha1', $path, $certs)) {
            throw new \Exception('Signature validation failed. The message was rejected.');
        }
    }

    /**
     * The provider name of the active SAML login setting of an IdP (its entity ID).
     */
    protected static function providerOfIssuer(string $issuer): ?string
    {
        if ($issuer === '') {
            return null;
        }
        $setting = LoginSetting::getSamlSettings()->first(function ($setting) use ($issuer) {
            return $setting->getOption('saml_idp_entityid') === $issuer;
        });
        $provider_name = isset($setting) ? $setting->getOption('saml_name') : null;
        return is_string($provider_name) && $provider_name !== '' ? $provider_name : null;
    }

    /**
     * The onelogin Auth of an active SAML login setting.
     */
    protected static function authOf(string $provider_name): ?Auth
    {
        $saml2Auth = LoginSetting::getSamlAuth($provider_name);
        return isset($saml2Auth) ? $saml2Auth->oneLogin() : null;
    }
}
