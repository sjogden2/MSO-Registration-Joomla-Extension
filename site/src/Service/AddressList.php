<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * A typed list of email addresses (an email template's fixed addresses, the tournament BCC): separated by commas,
 * semicolons, spaces or line breaks. Joomla-free; the editor and the sender read lists through it.
 */
final class AddressList
{
    /** @return string[] the entries as typed, without separators */
    public static function split(?string $list): array
    {
        return array_values(array_filter(preg_split('/[\s,;]+/', (string) $list) ?: [], fn ($a) => $a !== ''));
    }

    /** @return string[] the valid addresses, an address that repeats in another case once (the first kept) */
    public static function valid(?string $list): array
    {
        $out = [];
        foreach (self::split($list) as $address) {
            if (self::isAddress($address)) {
                $out[strtolower($address)] ??= $address;
            }
        }

        return array_values($out);
    }

    /** @return string[] the entries that are not addresses */
    public static function invalid(?string $list): array
    {
        return array_values(array_filter(self::split($list), fn ($a) => !self::isAddress($a)));
    }

    /** The list to store: the valid addresses, comma-separated; null when there are none */
    public static function normalise(?string $list): ?string
    {
        $valid = self::valid($list);

        return $valid ? implode(', ', $valid) : null;
    }

    public static function isAddress(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n]/', $value);
    }
}
