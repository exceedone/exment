<?php

namespace Exceedone\Exment\Services\Login\Saml;

use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Error;

/**
 * SAML login and logout on onelogin/php-saml (ISS00170), in place of aacotroneo/laravel-saml2
 * (stopped since 2019). Exment used only its wrapper of \OneLogin\Saml2\Auth; this is that wrapper,
 * with the same methods and the same calls to onelogin.
 *
 * A site needs `onelogin/php-saml` 4.6 or later (robrichards/xmlseclibs 4). The calls work with
 * onelogin/php-saml 3 too, for a site that has not updated its composer.json yet.
 */
class SamlAuth
{
    /** Where the session of the response is kept in the request (see keepSession). */
    public const REQUEST_KEY = 'exment_saml_session';

    public function __construct(protected Auth $auth)
    {
    }

    /** The package to install for SAML (composer require ...). */
    public const PACKAGE = 'onelogin/php-saml:^4.6';

    /**
     * laravel/socialite installed with it: onelogin/php-saml 4.6 uses robrichards/xmlseclibs 4,
     * which takes phpseclib/phpseclib 3 only, while laravel/socialite 5.30.1 and later take
     * phpseclib 4 only. Without it, "composer require" stops on a site that has phpseclib 4
     * (a site made with socialite 5.33). 5.30.0 is in the constraint of Exment (^5.20) and works
     * with Laravel 12 and PHP 8.2.
     */
    public const SOCIALITE = 'laravel/socialite:5.30.0';

    /** @var bool|null for tests: whether the library is taken as installed */
    public static $availableForTest = null;

    /**
     * Whether the library is installed.
     */
    public static function available(): bool
    {
        return static::$availableForTest ?? class_exists(Auth::class);
    }

    /**
     * Whether the site has a SAML login setting while the library is not installed (the SAML
     * login cannot work then): told by exment:update and the security check.
     */
    public static function missingForSettings(): bool
    {
        if (static::available()) {
            return false;
        }
        try {
            if (!hasTable(\Exceedone\Exment\Enums\SystemTableName::LOGIN_SETTINGS)) {
                return false;
            }
            return \DB::table(\Exceedone\Exment\Enums\SystemTableName::LOGIN_SETTINGS)
                ->where('login_type', \Exceedone\Exment\Enums\LoginType::SAML)
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * What to do when the library is not installed.
     */
    public static function missingMessage(): string
    {
        return strval(exmtrans('login.message.saml_library_missing', ['command' => static::requireCommand()]));
    }

    /**
     * The composer command that installs the library, run in the folder of Exment.
     */
    public static function requireCommand(): string
    {
        return 'composer require -W ' . static::PACKAGE . ' ' . static::SOCIALITE;
    }

    /**
     * Whether a valid user was taken from the assertion of this request.
     */
    public function isAuthenticated(): bool
    {
        return $this->auth->isAuthenticated();
    }

    /**
     * The user of the assertion.
     */
    public function getSaml2User(): SamlAuthUser
    {
        return new SamlAuthUser($this->auth);
    }

    /**
     * Starts the login at the IdP (redirects, unless $stay).
     *
     * @param array<string, mixed> $parameters
     * @return string|null the URL when $stay
     */
    public function login(?string $returnTo = null, array $parameters = [], bool $forceAuthn = false, bool $isPassive = false, bool $stay = false, bool $setNameIdPolicy = true)
    {
        return $this->auth->login($returnTo, $parameters, $forceAuthn, $isPassive, $stay, $setNameIdPolicy);
    }

    /**
     * Starts the logout at the IdP (redirects, unless $stay).
     *
     * @return string|null the URL when $stay
     * @throws Error
     */
    public function logout(?string $returnTo = null, ?string $nameId = null, ?string $sessionIndex = null, ?string $nameIdFormat = null, bool $stay = false, ?string $nameIdNameQualifier = null)
    {
        return $this->auth->logout($returnTo, [], $nameId, $sessionIndex, $stay, $nameIdFormat, $nameIdNameQualifier);
    }

    /**
     * The session the processed response gave (after acs): what the IdP asks back at the logout.
     *
     * @return array{sessionIndex: string|null, nameId: string|null, nameIdFormat: string|null}
     */
    public function sessionOfResponse(): array
    {
        $text = fn ($value) => is_string($value) && $value !== '' ? $value : null;
        return [
            'sessionIndex' => $text($this->auth->getSessionIndex()),
            'nameId' => $text($this->auth->getNameId()),
            'nameIdFormat' => $text($this->auth->getNameIdFormat()),
        ];
    }

    /**
     * Keep the session of the processed response in the request. The response is processed where
     * the user is looked up (SamlService::loginCallback), by this object; the controller that
     * keeps it for the logout has another one, which has seen no response.
     */
    public function keepSession(\Illuminate\Http\Request $request): void
    {
        $request->attributes->set(static::REQUEST_KEY, $this->sessionOfResponse());
    }

    /**
     * The session kept in the request by keepSession, or null.
     *
     * @return array{sessionIndex: string|null, nameId: string|null, nameIdFormat: string|null}|null
     */
    public static function keptSession(\Illuminate\Http\Request $request): ?array
    {
        $kept = $request->attributes->get(static::REQUEST_KEY);
        return is_array($kept) ? ['sessionIndex' => $kept['sessionIndex'] ?? null, 'nameId' => $kept['nameId'] ?? null, 'nameIdFormat' => $kept['nameIdFormat'] ?? null] : null;
    }

    /**
     * Starts the logout at the IdP for the session kept at the login (redirects, unless $stay):
     * its NameID, in the format the IdP gave it in (or the one of the setting), and its
     * SessionIndex.
     *
     * @param array<string, mixed>|null $session what sessionOfResponse gave at the login
     * @return string|null the URL when $stay
     * @throws Error
     */
    public function logoutSession(?string $returnTo, ?array $session, ?string $nameIdFormat = null, bool $stay = false)
    {
        $text = fn ($value) => is_string($value) && $value !== '' ? $value : null;
        $nameId = $text($session['nameId'] ?? null);
        return $this->logout($returnTo, $nameId, $text($session['sessionIndex'] ?? null), isset($nameId) ? ($text($session['nameIdFormat'] ?? null) ?? $nameIdFormat) : $nameIdFormat, $stay);
    }

    /**
     * The response of the IdP (assertion consumer service). Null when the user is authenticated, or
     * the errors.
     *
     * @return array{error: mixed, last_error_reason: string|null}|null
     */
    public function acs(): ?array
    {
        // a short check of the response before onelogin processes it (SamlResponseCheck)
        $reason = SamlResponseCheck::check($_POST['SAMLResponse'] ?? request()->input('SAMLResponse'));
        if (!is_null($reason)) {
            \Log::warning('SAML: the response was refused before it was processed (' . $reason . ').');
            return ['error' => 'invalid_response', 'last_error_reason' => 'The SAML response was refused before it was processed (' . $reason . ').'];
        }

        $this->auth->processResponse();

        $errors = $this->auth->getErrors();
        if (!empty($errors)) {
            return ['error' => $errors, 'last_error_reason' => $this->auth->getLastErrorReason()];
        }
        if (!$this->auth->isAuthenticated()) {
            return ['error' => 'Could not authenticate', 'last_error_reason' => $this->auth->getLastErrorReason()];
        }
        // a response is accepted once
        if (!SamlResponseOnce::accept($this->auth)) {
            return ['error' => 'Could not authenticate', 'last_error_reason' => 'This SAML response was used already. Sign in again from the start.'];
        }
        return null;
    }

    /**
     * The metadata of this SP (to set up the IdP).
     *
     * @throws \InvalidArgumentException when it is not valid
     */
    public function getMetadata(): string
    {
        $settings = $this->auth->getSettings();
        $metadata = $settings->getSPMetadata();
        $errors = $settings->validateMetadata($metadata);
        if (!empty($errors)) {
            throw new \InvalidArgumentException('Invalid SP metadata: ' . implode(', ', $errors), Error::METADATA_SP_INVALID);
        }
        return $metadata;
    }

    /**
     * The onelogin object (the single logout reads its settings and its last request).
     */
    public function oneLogin(): Auth
    {
        return $this->auth;
    }

    public function getLastErrorReason(): ?string
    {
        return $this->auth->getLastErrorReason();
    }
}
