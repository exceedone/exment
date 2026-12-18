<?php
/**
 * OAuth 2.0 Password grant.
 *
 * @author      Alex Bilbie <hello@alexbilbie.com>
 * @copyright   Copyright (c) Alex Bilbie
 * @license     http://mit-license.org/
 *
 * @link        https://github.com/thephpleague/oauth2-server
 */

namespace Exceedone\Exment\Auth;

use League\OAuth2\Server\Grant\PasswordGrant as PasswordGrantBase;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestEvent;
use Psr\Http\Message\ServerRequestInterface;
use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Exceptions\SsoLoginErrorException;
use RuntimeException;

/**
 * Password grant class.
 */
class PasswordGrant extends PasswordGrantBase
{
    /**
     * @param ServerRequestInterface $request
     * @param ClientEntityInterface  $client
     *
     * @throws OAuthServerException
     *
     * @return UserEntityInterface
     */
    protected function validateUser(ServerRequestInterface $request, ClientEntityInterface $client): UserEntityInterface
    {
        // The token is a login: the wrong passwords are limited as on the login
        // page (exment.throttle, max_attempts, decay_minutes), for the user name
        // and the address that try.
        $throttle = boolval(config('exment.throttle', true));
        $key = 'oauth-password|' . mb_strtolower(trim((string)$this->getRequestParameter('username', $request))) . '|' . \Exceedone\Exment\Services\IpAddress::limiterKey(request()->ip());
        $limiter = app(\Illuminate\Cache\RateLimiter::class);
        $maxAttempts = \Exceedone\Exment\Services\Login\LoginThrottle::maxAttempts();
        if ($throttle && $limiter->tooManyAttempts($key, $maxAttempts)) {
            throw new OAuthServerException(exmtrans('login.throttle', ceil($limiter->availableIn($key) / 60)), 6, 'too_many_attempts', 429);
        }

        try {
            $user = $this->validateUserOnce($request, $client);
        } catch (OAuthServerException $ex) {
            if ($throttle && $ex->getErrorType() == 'invalid_grant') {
                \Exceedone\Exment\Services\Login\LoginThrottle::hit($limiter, $key, $maxAttempts, \Exceedone\Exment\Services\Login\LoginThrottle::decayMinutes() * 60);
            }
            throw $ex;
        }
        if ($throttle) {
            $limiter->clear($key);
        }

        // A user who signs in with a second factor (a guest whose rules ask for it, or
        // anybody when the site uses it) gets no token from the password alone.
        if (static::requires2factor($user)) {
            throw static::twoFactorRequired();
        }
        return $user;
    }

    /**
     * Whether the second factor is asked of the user of the token (Auth2factorService::requiredFor,
     * with the settings as they are now).
     */
    protected static function requires2factor(UserEntityInterface $user): bool
    {
        $login = \Exceedone\Exment\Model\LoginUser::find($user->getIdentifier());
        return \Exceedone\Exment\Services\Auth2factor\Auth2factorService::requiredFor(
            $login,
            \Exceedone\Exment\Services\Auth2factor\Auth2factorSettings::current()
        );
    }

    /**
     * The password grant is not used for a user who signs in with a second factor.
     *
     * @return OAuthServerException
     */
    protected static function twoFactorRequired(): OAuthServerException
    {
        return new OAuthServerException(
            'Two-factor sign-in is required for this user, so the password grant is not available. Use another way to get a token.',
            10,
            'invalid_grant',
            400
        );
    }

    /**
     * @param ServerRequestInterface $request
     * @param ClientEntityInterface  $client
     *
     * @throws OAuthServerException
     *
     * @return UserEntityInterface
     */
    protected function validateUserOnce(ServerRequestInterface $request, ClientEntityInterface $client): UserEntityInterface
    {
        $login_type = $this->getRequestParameter('login_type', $request);
        if (is_null($login_type)) {
            try {
                return parent::validateUser($request, $client);
            } catch (OAuthServerException $ex) {
                // league/oauth2-server 9 answers wrong credentials with 400; keep v7's 401
                throw $ex->getCode() === 6 ? static::invalidCredentials() : $ex;
            }
        }

        $username = $this->getRequestParameter('username', $request);
        if (is_null($username)) {
            throw OAuthServerException::invalidRequest('username');
        }

        $password = $this->getRequestParameter('password', $request);
        if (is_null($password)) {
            throw OAuthServerException::invalidRequest('password');
        }

        $provider_name = $this->getRequestParameter('provider_name', $request);
        if (is_null($provider_name)) {
            throw OAuthServerException::invalidRequest('provider_name');
        }

        if (!in_array($login_type, [LoginType::LDAP])) {
            throw new OAuthServerException("login_type {$login_type} is not supported", 3, 'invalid_request', 400);
        }

        $login_setting = null;
        if ($login_type == LoginType::LDAP) {
            $login_setting = LoginSetting::getLdapSetting($provider_name);
            if (!isset($login_setting)) {
                throw new OAuthServerException("provider {$provider_name} is not found", 3, 'invalid_request', 400);
            }
        }

        try {
            $user = $this->getUserEntityByUserCredentials(
                $username,
                $password,
                $login_type,
                $login_setting,
                $this->getIdentifier(),
                $client
            );
            if ($user instanceof UserEntityInterface === false) {
                $this->getEmitter()->emit(new RequestEvent(RequestEvent::USER_AUTHENTICATION_FAILED, $request));

                throw static::invalidCredentials();
            }

            return $user;
        } catch (SsoLoginErrorException $ex) {
            throw new OAuthServerException($ex->getSsoErrorMessage(), 3, 'invalid_request', 400);
        }
    }

    /**
     * Wrong user credentials. league/oauth2-server 9 made this a 400; Exment v7 (league 8)
     * answered 401 and API clients may rely on it, so Exment keeps 401.
     *
     * @return OAuthServerException
     */
    protected static function invalidCredentials(): OAuthServerException
    {
        return new OAuthServerException('The user credentials were incorrect.', 6, 'invalid_grant', 401);
    }


    /**
     * {@inheritdoc}
     */
    // @phpstan-ignore-next-line
    public function getUserEntityByUserCredentials($username, #[\SensitiveParameter] $password, $login_type, $login_setting, $grantType, ClientEntityInterface $clientEntity)
    {
        $provider = config('auth.guards.api.provider');

        if (is_null($model = config('auth.providers.'.$provider.'.model'))) {
            throw new RuntimeException('Unable to determine authentication model from configuration.');
        }

        $credentials = [
            'login_setting' => $login_setting,
            'login_type' => $login_type,
            'provider_name' => $login_setting->provider_name,
            'islogin_from_provider' => true,
        ];

        if (method_exists($model, 'findForPassport')) {
            // @phpstan-ignore-next-line
            $user = (new $model())->findForPassport($username, $credentials);
        } else {
            // @phpstan-ignore-next-line
            $user = (new $model())->where('email', $username)->first();
        }

        if (! $user) {
            return;
        } elseif (method_exists($user, 'validateForPassportPasswordGrant')) {
            // @phpstan-ignore-next-line
            if (! $user->validateForPassportPasswordGrant($password, $credentials)) {
                return;
            }
        }
        // elseif (! $this->hasher->check($password, $user->getAuthPassword())) {
        //     return;
        // }

        return new \Laravel\Passport\Bridge\User($user->getAuthIdentifier());
    }
}
