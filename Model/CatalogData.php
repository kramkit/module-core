<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

class CatalogData
{
    private const SECTIONS = [
        'products', 'documents', 'services', 'providers', 'routing', 'instructions', 'recommendations', 'messages',
    ];

    public function snapshot(mixed $sections): ?array
    {
        if (!is_array($sections) || count($sections) !== count(self::SECTIONS)) {
            return null;
        }
        $data = [];
        foreach (self::SECTIONS as $section) {
            $data[$section] = $this->records($section, $sections[$section] ?? null);
            if ($data[$section] === null) {
                return null;
            }
        }
        return $data;
    }

    public function delta(array $existing, mixed $upserts, mixed $removals): ?array
    {
        if (!is_array($upserts) || array_diff(array_keys($upserts), self::SECTIONS) !== []
            || !is_array($removals) || array_diff(array_keys($removals), self::SECTIONS) !== []
        ) {
            return null;
        }
        $data = [];
        foreach (self::SECTIONS as $section) {
            $add = $this->records($section, $upserts[$section] ?? []);
            $remove = $removals[$section] ?? [];
            if ($add === null || !$this->strings($remove, 1000, 128)
                || count(array_unique($remove)) !== count($remove)
            ) {
                return null;
            }
            $records = array_column($existing[$section], null, 'id');
            $add = array_column($add, null, 'id');
            foreach ($remove as $id) {
                if (!Protocol::id($id) || !isset($records[$id]) || isset($add[$id])) {
                    return null;
                }
                unset($records[$id]);
            }
            $records = array_replace($records, $add);
            if (count($records) > 1000) {
                return null;
            }
            ksort($records, SORT_STRING);
            $data[$section] = array_values($records);
        }
        return $data;
    }

    private function records(string $section, mixed $records): ?array
    {
        if (!is_array($records) || !array_is_list($records) || count($records) > 1000) {
            return null;
        }
        $normalized = [];
        foreach ($records as $record) {
            if (!is_array($record) || !Protocol::id($record['id'] ?? null) || isset($normalized[$record['id']])) {
                return null;
            }

            $fields = match ($section) {
                'products' => $this->product($record),
                'documents' => $this->document($record),
                'services' => $this->service($record),
                default => $this->entry($record),
            };
            if ($fields === null) {
                return null;
            }
            $normalized[$record['id']] = ['id' => $record['id']] + $fields;
        }
        ksort($normalized, SORT_STRING);
        return array_values($normalized);
    }

    private function product(array $record): ?array
    {
        $base = $this->service($record);
        if ($base === null || !Protocol::module($record['module'] ?? null)
            || (isset($record['latest_version']) && !Protocol::text($record['latest_version'], 64))
            || (isset($record['features']) && !$this->strings($record['features'], 64, 512))
            || (isset($record['versions']) && !$this->strings($record['versions'], 128, 64))
            || (isset($record['compatibility']) && !$this->strings($record['compatibility'], 64, 512))
            || (isset($record['price']) && !$this->price($record['price']))
            || (isset($record['category']) && !Protocol::text($record['category'], 80))
            || (isset($record['image']) && !$this->image($record['image']))
            || (isset($record['package']) && (!is_string($record['package'])
                || preg_match('~^kramkit/module-[a-z0-9-]{1,100}$~D', $record['package']) !== 1))
        ) {
            return null;
        }
        $fields = array_intersect_key($record, array_flip([
            'module', 'latest_version', 'features', 'versions', 'compatibility', 'package', 'category', 'image',
        ]));
        $fields = array_filter($fields, static fn (mixed $value): bool => $value !== null);
        if (isset($record['price'])) {
            $fields['price'] = array_intersect_key($record['price'], array_flip(['currency', 'amount_minor']));
        }
        return $base + $fields;
    }

    private function image(mixed $value): bool
    {
        return Protocol::url($value) && preg_match('~^https://kramkit\.com/assets/media/[a-zA-Z0-9_/-]+\.webp$~D', $value) === 1;
    }

    private function document(array $record): ?array
    {
        if (!Protocol::module($record['module'] ?? null)
            || !$this->strings($record['versions'] ?? null, 128, 64) || $record['versions'] === []
            || !is_string($record['language'] ?? null) || preg_match('/^[a-z]{2,3}([_-][A-Z]{2})?$/D', $record['language']) !== 1
            || !Protocol::text($record['title'] ?? null, 256) || !Protocol::text($record['body'] ?? null, 24576)
            || !Protocol::url($record['url'] ?? null)
        ) {
            return null;
        }
        return array_intersect_key($record, array_flip(['module', 'versions', 'language', 'title', 'body', 'url']));
    }

    private function service(array $record): ?array
    {
        if (!Protocol::text($record['name'] ?? null, 256)
            || !Protocol::text($record['summary'] ?? null, 4096)
            || !Protocol::url($record['url'] ?? null)
        ) {
            return null;
        }
        return array_intersect_key($record, array_flip(['name', 'summary', 'url']));
    }

    private function entry(array $record): ?array
    {
        if (!Protocol::text($record['title'] ?? null, 256)
            || !Protocol::text($record['text'] ?? null, 4096)
            || (isset($record['url']) && !Protocol::url($record['url']))
        ) {
            return null;
        }
        return array_intersect_key($record, array_flip(['title', 'text', 'url']));
    }

    private function strings(mixed $values, int $limit, int $maxLength): bool
    {
        if (!is_array($values) || !array_is_list($values) || count($values) > $limit) {
            return false;
        }
        foreach ($values as $value) {
            if (!Protocol::text($value, $maxLength)) {
                return false;
            }
        }
        return true;
    }

    private function price(mixed $price): bool
    {
        return is_array($price)
            && is_string($price['currency'] ?? null)
            && preg_match('/^[A-Z]{3}$/D', $price['currency']) === 1
            && is_int($price['amount_minor'] ?? null)
            && $price['amount_minor'] >= 0;
    }
}
