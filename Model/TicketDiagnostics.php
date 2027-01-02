<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

final class TicketDiagnostics
{
    private const REQUIRED = ['php', 'mode', 'scope', 'modules'];
    private const ENUMS = [
        'mode' => ['default', 'developer', 'production'],
        'scope' => ['default', 'websites', 'stores'],
        'edition' => ['Community', 'Enterprise', 'B2B'],
        'cron' => ['recent', 'overdue', 'unknown'],
    ];
    private const PATTERNS = [
        'php' => '/^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$/D',
        'page' => '/^[A-Za-z0-9_]{1,120}$/D',
        'locale' => '/^[a-z]{2,3}_[A-Z]{2}$/D',
        'currency' => '/^[A-Z]{3}$/D',
        'theme' => '~^[A-Za-z0-9][A-Za-z0-9_.-]*/[A-Za-z0-9][A-Za-z0-9_.-]*$~D',
    ];
    private const MAPS = [
        'caches' => [
            ['config', 'layout', 'block_html', 'full_page', 'translate'],
            ['enabled', 'disabled', 'invalidated'],
        ],
        'indexes' => [
            ['catalog_category_product', 'catalog_product_category', 'catalog_product_price', 'catalogsearch_fulltext'],
            ['valid', 'invalid', 'working', 'suspended'],
        ],
    ];

    public static function object(#[\SensitiveParameter] mixed $diagnostics): ?\stdClass
    {
        if (!is_array($diagnostics) || array_diff(self::REQUIRED, array_keys($diagnostics)) !== []) {
            return null;
        }
        $data = [];
        foreach ($diagnostics as $field => $value) {
            if (isset(self::PATTERNS[$field])) {
                if (!is_string($value) || ($field === 'theme' && strlen($value) > 140)
                    || preg_match(self::PATTERNS[$field], $value) !== 1
                ) {
                    return null;
                }
            } elseif (isset(self::ENUMS[$field])) {
                if (!in_array($value, self::ENUMS[$field], true)) {
                    return null;
                }
            } elseif ($field === 'modules' || $field === 'settings' || isset(self::MAPS[$field])) {
                if (!self::validMap($field, $value)) {
                    return null;
                }
                $value = (object)$value;
            } else {
                return null;
            }
            $data[$field] = $value;
        }

        return (object)$data;
    }

    private static function validMap(string $field, #[\SensitiveParameter] mixed $map): bool
    {
        if (!is_array($map) || $map === [] || count($map) > 128) {
            return false;
        }
        if ($field === 'settings') {
            foreach ($map as $alias => $value) {
                if (!is_string($alias) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $alias) || !is_bool($value)) {
                    return false;
                }
            }
            return count($map) <= 32;
        }
        if ($field === 'modules') {
            foreach ($map as $module => $release) {
                if (!is_string($module) || preg_match('/^KramKit_[A-Za-z0-9]{1,132}$/D', $module) !== 1
                    || ($release !== null && (!is_string($release) || strlen($release) > 40
                        || preg_match('/^v?[0-9]{1,9}(?:\.[0-9]{1,9}){2,3}(?:[-+][a-zA-Z0-9][a-zA-Z0-9.+-]*)?$/D', $release) !== 1))
                ) {
                    return false;
                }
            }
            return true;
        }

        [$keys, $values] = self::MAPS[$field];
        foreach ($map as $key => $value) {
            if (!in_array($key, $keys, true) || !in_array($value, $values, true)) {
                return false;
            }
        }
        return true;
    }
}
