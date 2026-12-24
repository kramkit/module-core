<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

use Magento\Framework\App\ResourceConnection;

class StateStore
{
    private const TABLE = 'kramkit_core_state';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function read(string $key): ?string
    {
        $connection = $this->resource->getConnection();
        $query = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['value'])
            ->where('state_key = ?', $key);
        $value = $connection->fetchOne($query);

        return is_string($value) ? $value : null;
    }

    public function write(string $key, string $value): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            ['state_key' => $key, 'value' => $value],
            ['value']
        );
    }

    public function delete(string $key): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['state_key = ?' => $key]
        );
    }
}
