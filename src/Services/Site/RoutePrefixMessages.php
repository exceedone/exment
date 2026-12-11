<?php

namespace Exceedone\Exment\Services\Site;

/**
 * The words of the prefixes of the three layers (ISS03105): their labels, the keys of .env
 * and the messages of the errors of RoutePrefixes::validate(), for the setup page, the
 * dashboard and the tests.
 */
class RoutePrefixMessages
{
    /** The key of .env of each layer. */
    public const ENV_KEYS = [
        RoutePrefixes::PUBLIC => 'EXMENT_PUBLIC_ROUTE_PREFIX',
        RoutePrefixes::APP => 'ADMIN_ROUTE_PREFIX',
        RoutePrefixes::MANAGE => 'EXMENT_MANAGE_ROUTE_PREFIX',
        RoutePrefixes::API => 'EXMENT_API_ROUTE_PREFIX',
    ];

    public static function label(string $layer): string
    {
        return strval(exmtrans('install.route_prefix.label.' . $layer));
    }

    /**
     * The message of an error of validate() (RoutePrefixes::ERROR_*).
     */
    public static function message(string $layer, string $error): string
    {
        return strval(exmtrans('install.route_prefix.error.' . $error, [
            'label' => static::label($layer),
            'key' => static::ENV_KEYS[$layer] ?? $layer,
        ]));
    }

    /**
     * The errors of the typed prefixes as the fields of the setup page want them: the key of
     * .env => the message.
     *
     * @param array<string, string|null> $prefixes as RoutePrefixes::validate()
     * @return array<string, string>
     */
    public static function errorsForFields(array $prefixes): array
    {
        $messages = [];
        foreach (RoutePrefixes::validate($prefixes) as $layer => $error) {
            $messages[static::ENV_KEYS[$layer] ?? $layer] = static::message($layer, $error);
        }
        return $messages;
    }
}
