<?php

namespace Exceedone\Exment\Services\Login\Saml;

use Exceedone\Exment\Services\Login\CustomLoginUserBase;
use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Enums\SsoLoginErrorType;
use Exceedone\Exment\Exceptions\SsoLoginErrorException;

/**
 * SamlUser.
 * For OAuth
 * When get user info from provider, set this model.
 */
class SamlUser extends CustomLoginUserBase
{
    // @phpstan-ignore-next-line
    public static function with($provider_name, $samlUser, $isTest = false)
    {
        $user = new SamlUser();
        $user->id = $samlUser->getUserId();
        $user->provider_name = $provider_name;
        $user->login_type = LoginType::SAML;
        $user->login_setting = LoginSetting::getSamlSetting($provider_name, !$isTest);

        static::setMappingValue($user, $samlUser);

        // find key name for search value
        $user->mapping_user_column = $user->login_setting->getOption('mapping_user_column') ?? 'email';
        $user->login_id = array_get($user->mapping_values, $user->mapping_user_column);

        // As the OAuth login: when the user is found by the e-mail address and the
        // assertion says the address is not confirmed, the login is refused.
        if ($user->mapping_user_column == 'email' && static::isEmailUnverified($samlUser)) {
            throw new SsoLoginErrorException(SsoLoginErrorType::PROVIDER_ERROR, exmtrans('login.sso_email_unverified'));
        }

        return $user;
    }

    /**
     * Whether the assertion says the e-mail address is not confirmed. The attribute is
     * "email_verified" or "verified_email", also as the last part of a URI-style name
     * (e.g. "http://example.com/claims/email_verified").
     *
     * @param mixed $samlUser
     */
    protected static function isEmailUnverified($samlUser): bool
    {
        $attributes = is_object($samlUser) && method_exists($samlUser, 'getAttributes') ? (array)$samlUser->getAttributes() : [];
        $values = [];
        foreach ($attributes as $name => $value) {
            $parts = preg_split('/[\/:#]/', (string)$name) ?: [(string)$name];
            $short = strtolower((string)end($parts));
            if (in_array($short, ['email_verified', 'verified_email'], true) && !array_key_exists($short, $values)) {
                $values[$short] = $value;
            }
        }
        return static::saysEmailUnverified($values);
    }

    /**
     * Mapping saml user value
     *
     * @param $samlUser
     * @param $mappingKey
     * @param $replaceMaps
     * @return array|mixed|string|string[]|null
     */
    // @phpstan-ignore-next-line
    protected static function getMappingItemValue($samlUser, $mappingKey, $replaceMaps)
    {
        // get attributes
        $samlAttibutes = $samlUser->getAttributes();

        $hasValue = false;
        foreach ($replaceMaps as $replaceKey => $replaceValue) {
            if (!array_has($samlAttibutes, $replaceKey)) {
                // @phpstan-ignore-next-line
                $mappingKey = str_replace($replaceValue, null, $mappingKey);
                continue;
            }

            $value = array_get($samlAttibutes, $replaceKey);
            if (is_array($value) && count($value) > 0) {
                $value = $value[0];
            }

            $mappingKey = str_replace($replaceValue, $value, $mappingKey);

            $hasValue = true;
        }

        // if not match all key, return null
        if (!$hasValue) {
            return null;
        }

        return $mappingKey;
    }
}
