<?php

declare(strict_types=1);

namespace Keboola\TableBackendUtils;

/**
 * Thrown when a Snowflake Iceberg table definition contains a column type that Iceberg cannot hold.
 */
class IcebergUnsupportedColumnTypeException extends QueryBuilderException
{
    public const STRING_CODE = 'icebergUnsupportedColumnType';

    public function __construct(
        private readonly string $columnName,
        private readonly string $columnType,
    ) {
        parent::__construct(
            sprintf(
                'Column "%s" has type "%s", which is not supported for Snowflake Iceberg tables.',
                $columnName,
                $columnType,
            ),
            self::STRING_CODE,
        );
    }

    public function getColumnName(): string
    {
        return $this->columnName;
    }

    public function getColumnType(): string
    {
        return $this->columnType;
    }
}
