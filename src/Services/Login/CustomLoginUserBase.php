<?php

namespace Exceedone\Exment\Services\Login;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Enums\SystemTableName;

/**
 * Custom Login User.
 * For OAuth, Saml, Plugin login.
 * When get user info from provider, set this model.
 *
 * @method static function getMappingItemValue($samlUser, $mappingKey, $replaceMaps)
 */
abstract class CustomLoginUserBase
{
    // @phpstan-ignore-next-line
    public $id;
    // @phpstan-ignore-next-line
    public $login_setting;
    // @phpstan-ignore-next-line
    public $login_id;
    // @phpstan-ignore-next-line
    public $mapping_user_column;

    // @phpstan-ignore-next-line
    public $provider_name;
    // public $email;
    // public $user_code;
    // public $user_name;
    // @phpstan-ignore-next-line
    public $login_type;

    /**
     * mapping error.
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    public $mapping_errors = [];

    /**
     * mapped value.
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    public $mapping_values = [];


    // @phpstan-ignore-next-line
    public function user_code()
    {
        return array_get($this->mapping_values, 'user_code');
    }

    // @phpstan-ignore-next-line
    public function user_name()
    {
        return array_get($this->mapping_values, 'user_name');
    }

    // @phpstan-ignore-next-line
    public function email()
    {
        return array_get($this->mapping_values, 'email');
    }

    // @phpstan-ignore-next-line
    public function domain()
    {
        if (is_nullorempty($email = $this->email())) {
            return null;
        }
        // @phpstan-ignore-next-line
        if (count($emails = explode("@", $email)) == 0) {
            return null;
        }

        return $emails[1];
    }

    /**
     * Whether the values from the provider say the e-mail address is not confirmed
     * ("email_verified" as in OpenID Connect, or "verified_email" as Google writes it).
     * Only an explicit "no" counts: a provider that does not tell is taken as before.
     * Used by the OAuth and the SAML login when the user is found by the e-mail address.
     *
     * @param array<mixed> $values
     */
    protected static function saysEmailUnverified(array $values): bool
    {
        foreach (['email_verified', 'verified_email'] as $key) {
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $value = $values[$key];
            if (is_array($value)) {
                $value = count($value) > 0 ? reset($value) : null;
            }
            if ($value === false || $value === 0 || (is_string($value) && in_array(strtolower(trim($value)), ['false', '0'], true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mapping Exment and provider user value
     *
     * @return void
     */
    // @phpstan-ignore-next-line
    protected static function setMappingValue(CustomLoginUserBase $user, $providerUser)
    {
        $user_custom_columns = static::getUserColumns();

        // set values
        foreach ($user_custom_columns as $user_custom_column) {
            $key = $user_custom_column->column_name;

            $mappingKeys = $user->login_setting->getOption("mapping_column_$key");

            $mappingValue = null;
            foreach (stringToArray($mappingKeys) as $mappingKey) {
                // if has ${XXXXX}format, replace get items
                $replaceMaps = [];
                preg_match_all('/\${(?<key>.+?)}/', $mappingKey, $output_array);
                if (count(array_get($output_array, 'key')) > 0) {
                    foreach (array_get($output_array, 'key') as $regexIndex => $regexKey) {
                        $replaceMaps[$regexKey] = $output_array[0][$regexIndex];
                    }
                } else {
                    $replaceMaps[$mappingKey] = $mappingKey;
                }

                $mappingValue = static::getMappingItemValue($providerUser, $mappingKey, $replaceMaps);
                if (!is_nullorempty($mappingValue)) {
                    break;
                }
            }

            // if cannot mapping, append error
            if (is_nullorempty($mappingValue) && $user_custom_column->required) {
                $user->mapping_errors[$key] = exmtrans('login.message.not_match_mapping', [
                    'key' => $key,
                    'mappingKey' => $mappingKeys,
                ]);
            } else {
                $user->mapping_values[$key] = $mappingValue;
            }
        }
    }
    // @phpstan-ignore-next-line
    protected static function getUserColumns()
    {
        return CustomTable::getEloquent(SystemTableName::USER)->custom_columns_cache;
    }
}
