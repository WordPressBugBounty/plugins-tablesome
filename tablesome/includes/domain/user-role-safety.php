<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

/** Role policy for dynamic workflow values and the default fallback. */
final class User_Role_Safety
{
    public const DEFAULT_ROLE = 'subscriber';

    private const SUBSCRIBER_CAPABILITIES = array('read', 'level_0');

    /** @param array<string, bool> $capabilities */
    public static function allows_mapped_role(string $role, array $capabilities): bool
    {
        if ($role !== self::DEFAULT_ROLE) {
            return false;
        }

        foreach ($capabilities as $capability => $granted) {
            if ($granted && !in_array($capability, self::SUBSCRIBER_CAPABILITIES, true)) {
                return false;
            }
        }

        return true;
    }
}
