<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

class UpdateAssessment
{
    private const PLAN_FIELDS = [
        'changes', 'risks', 'dependencies', 'database', 'configuration', 'maintenance', 'checks', 'rollback',
    ];

    public function validate(mixed $rows, array $modules): ?array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 128) {
            return null;
        }

        $assessments = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Protocol::module($row['module'] ?? null)
                || !Protocol::package($row['package'] ?? null) || !str_starts_with($row['package'], 'kramkit/')
                || !Protocol::text($row['installed'] ?? null, 64) || !Protocol::text($row['target'] ?? null, 64)
                || !in_array($row['status'] ?? null, ['compatible', 'configuration_required', 'incompatible', 'unverified'], true)
                || !$this->lines($row['reasons'] ?? null) || !is_array($row['plan'] ?? null)
                || ($modules[$row['module']] ?? null) !== $row['installed']
                || !version_compare($row['target'], $row['installed'], '>') || isset($assessments[$row['module']])
            ) {
                return null;
            }

            $plan = [];
            foreach (self::PLAN_FIELDS as $field) {
                if (($row['plan'][$field] ?? null) !== '' && !Protocol::text($row['plan'][$field] ?? null, 8192)) {
                    return null;
                }
                $plan[$field] = $row['plan'][$field];
            }
            if (!$this->lines($row['plan']['commands'] ?? null)) {
                return null;
            }
            $plan['commands'] = $row['plan']['commands'];

            $assessments[$row['module']] = [
                'module' => $row['module'],
                'package' => $row['package'],
                'installed' => $row['installed'],
                'target' => $row['target'],
                'status' => $row['status'],
                'reasons' => $row['reasons'],
                'plan' => $plan,
            ];
        }

        ksort($assessments, SORT_STRING);
        return array_values($assessments);
    }

    private function lines(mixed $items): bool
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 64) {
            return false;
        }
        foreach ($items as $item) {
            if (!Protocol::text($item, 8192)) {
                return false;
            }
        }
        return true;
    }
}
