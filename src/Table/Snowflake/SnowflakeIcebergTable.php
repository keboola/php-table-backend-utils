<?php

declare(strict_types=1);

namespace Keboola\TableBackendUtils\Table\Snowflake;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Keboola\Datatype\Definition\Snowflake;
use Keboola\TableBackendUtils\Column\ColumnCollection;
use Keboola\TableBackendUtils\Column\Snowflake\SnowflakeColumn;
use Keboola\TableBackendUtils\Escaping\Snowflake\SnowflakeQuote;
use Throwable;

/**
 * Shared rules for Snowflake-managed Iceberg tables created in Storage buckets (contract K3).
 */
final class SnowflakeIcebergTable
{
    /**
     * Snowflake types that represent a string. Iceberg has a single unbounded string type and
     * Snowflake accepts only VARCHAR(134217728) or an unlength VARCHAR/STRING in CREATE ICEBERG TABLE
     * (not the native default VARCHAR(16777216) or shorter typed lengths).
     *
     * https://docs.snowflake.com/en/user-guide/tables-iceberg-data-types
     */
    private const STRING_TYPES = [
        Snowflake::TYPE_VARCHAR,
        Snowflake::TYPE_CHAR,
        Snowflake::TYPE_CHARACTER,
        Snowflake::TYPE_CHAR_VARYING,
        Snowflake::TYPE_CHARACTER_VARYING,
        Snowflake::TYPE_NCHAR_VARYING,
        Snowflake::TYPE_NCHAR,
        Snowflake::TYPE_NVARCHAR,
        Snowflake::TYPE_NVARCHAR2,
        Snowflake::TYPE_STRING,
        Snowflake::TYPE_TEXT,
    ];

    /**
     * Reads whether a live table is a Snowflake-managed Iceberg table. SHOW TABLES is used instead of
     * INFORMATION_SCHEMA because its metadata is visible immediately after DDL/UNDROP in the same
     * session and across sessions, while INFORMATION_SCHEMA can briefly lag. A failed lookup reads as
     * a regular table so the caller's own statement reports the missing object or lack of privilege.
     */
    public static function isTableIceberg(
        Connection $connection,
        ?string $databaseName,
        string $schemaName,
        string $tableName,
    ): bool {
        $quotedSchema = $databaseName === null
            ? SnowflakeQuote::quoteSingleIdentifier($schemaName)
            : sprintf(
                '%s.%s',
                SnowflakeQuote::quoteSingleIdentifier($databaseName),
                SnowflakeQuote::quoteSingleIdentifier($schemaName),
            );

        try {
            $rows = $connection->fetchAllAssociative(sprintf(
                'SHOW TABLES LIKE %s IN SCHEMA %s',
                SnowflakeQuote::quote($tableName),
                $quotedSchema,
            ));
        } catch (Throwable) {
            return false;
        }

        // LIKE matches case-insensitively and treats '_' and '%' as wildcards, so the exact name is matched here
        foreach ($rows as $row) {
            if (($row['name'] ?? null) !== $tableName) {
                continue;
            }
            $flag = $row['is_iceberg'] ?? false;

            return $flag === true || (is_string($flag) && str_starts_with(strtoupper($flag), 'Y'));
        }

        return false;
    }

    /**
     * BASE_LOCATION for a bucket table: p<projectId>/<schema>/<table> (K3).
     */
    public static function baseLocation(string $projectId, string $schemaName, string $tableName): string
    {
        if ($projectId === '' || $schemaName === '' || $tableName === '') {
            throw new InvalidArgumentException(
                'Project id, schema name and table name are required for the Iceberg BASE_LOCATION.',
            );
        }

        return sprintf('p%s/%s/%s', $projectId, $schemaName, $tableName);
    }

    /**
     * The driver receives only project credentials and the project database name. Project databases
     * are named <prefix>_<projectId>, so the trailing numeric segment is the project id.
     */
    public static function projectIdFromDatabaseName(string $databaseName): string
    {
        if (preg_match('/(?:^|_)(\d+)$/', $databaseName, $matches) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Cannot determine the project id from Snowflake database name "%s" for the Iceberg BASE_LOCATION.',
                $databaseName,
            ));
        }

        return $matches[1];
    }

    /**
     * Normalizes Snowflake string lengths/types for Iceberg. Iceberg stores one unbounded string type,
     * so every string column is rendered as unlength VARCHAR (Snowflake maps it to VARCHAR(134217728)).
     * Non-string columns are kept unchanged, including unsupported types rejected by the query builder.
     */
    public static function normalizeDefinition(SnowflakeTableDefinition $definition): SnowflakeTableDefinition
    {
        return new SnowflakeTableDefinition(
            $definition->getSchemaName(),
            $definition->getTableName(),
            $definition->isTemporary(),
            self::normalizeColumns($definition->getColumnsDefinitions()),
            $definition->getPrimaryKeysNames(),
            $definition->getTableType(),
            $definition->getDescription(),
            $definition->areDescriptionsLoaded(),
        );
    }

    public static function normalizeColumns(ColumnCollection $columns): ColumnCollection
    {
        $normalized = [];
        /** @var SnowflakeColumn $column */
        foreach ($columns->getIterator() as $column) {
            $normalized[] = self::normalizeColumn($column);
        }

        return new ColumnCollection($normalized);
    }

    public static function normalizeColumn(SnowflakeColumn $column): SnowflakeColumn
    {
        /** @var Snowflake $columnDefinition */
        $columnDefinition = $column->getColumnDefinition();
        $normalizedDefinition = self::normalizeColumnDefinition($columnDefinition);
        if ($normalizedDefinition === $columnDefinition) {
            return $column;
        }

        return new SnowflakeColumn($column->getColumnName(), $normalizedDefinition);
    }

    public static function normalizeColumnDefinition(Snowflake $columnDefinition): Snowflake
    {
        if (!in_array(strtoupper($columnDefinition->getType()), self::STRING_TYPES, true)) {
            return $columnDefinition;
        }

        return new Snowflake(
            Snowflake::TYPE_VARCHAR,
            [
                'length' => null,
                'nullable' => $columnDefinition->isNullable(),
                'default' => $columnDefinition->getDefault(),
                'description' => $columnDefinition->getDescription(),
            ],
        );
    }
}
