<?php

declare(strict_types=1);

namespace Keboola\TableBackendUtils\Table\Snowflake;

use Keboola\Datatype\Definition\Snowflake;
use Keboola\TableBackendUtils\Column\ColumnCollection;
use Keboola\TableBackendUtils\Column\Snowflake\SnowflakeColumn;
use Keboola\TableBackendUtils\Escaping\Snowflake\SnowflakeQuote;
use Keboola\TableBackendUtils\IcebergUnsupportedColumnTypeException;
use Keboola\TableBackendUtils\QueryBuilderException;
use Keboola\TableBackendUtils\Table\TableDefinitionInterface;
use Keboola\TableBackendUtils\Table\TableQueryBuilderInterface;

class SnowflakeTableQueryBuilder implements TableQueryBuilderInterface
{
    private const CANNOT_CHANGE_DEFAULT_VALUE = 'cannotChangeDefaultValue';
    private const CANNOT_CHANGE_LENGTH = 'cannotChangeLength';
    private const CANNOT_CHANGE_SCALE = 'cannotChangeScale';
    private const CANNOT_CHANGE_TYPE = 'cannotChangeType';
    private const CANNOT_DECREASE_LENGTH = 'cannotDecreaseLength';
    private const CANNOT_DECREASE_PRECISION = 'cannotDecreasePrecision';
    private const CANNOT_INTRODUCE_COMPLEX_LENGTH = 'cannotIntroduceComplexLength';
    private const CANNOT_REDUCE_COMPLEX_LENGTH = 'cannotReduceComplexLength';
    private const INVALID_PKS_FOR_TABLE = 'invalidPKs';
    private const INVALID_TABLE_NAME = 'invalidTableName';
    private const INVALID_BASE_LOCATION = 'invalidBaseLocation';
    private const TEMPORARY_TABLE_NOT_SUPPORTED = 'temporaryTableNotSupported';
    private const EMPTY_COLUMNS_TO_UPDATE = 'emptyColumnsToUpdate';
    public const TEMP_TABLE_PREFIX = '__temp_';

    /**
     * Snowflake types that an Iceberg v2 table cannot hold. VARIANT, GEOGRAPHY and GEOMETRY are
     * Iceberg v3 types, VECTOR is not supported by Iceberg at all, and semi-structured OBJECT and
     * ARRAY cannot be mapped to Iceberg struct/list without explicit field types.
     *
     * https://docs.snowflake.com/en/user-guide/tables-iceberg-data-types
     */
    private const ICEBERG_UNSUPPORTED_COLUMN_TYPES = [
        Snowflake::TYPE_VARIANT,
        Snowflake::TYPE_OBJECT,
        Snowflake::TYPE_ARRAY,
        Snowflake::TYPE_GEOGRAPHY,
        Snowflake::TYPE_GEOMETRY,
        Snowflake::TYPE_VECTOR,
    ];

    /** Snowflake hard limit for a column/table COMMENT (characters). */
    public const COLUMN_COMMENT_MAX_LENGTH = 16_384;

    public function getCreateTempTableCommand(string $schemaName, string $tableName, ColumnCollection $columns): string
    {
        $this->assertStagingTableName($tableName);

        $columnsSqlDefinitions = [];
        /** @var SnowflakeColumn $column */
        foreach ($columns->getIterator() as $column) {
            /** @var Snowflake $columnDefinition */
            $columnDefinition = $column->getColumnDefinition();
            $columnsSqlDefinitions[] = sprintf(
                '%s %s',
                SnowflakeQuote::quoteSingleIdentifier($column->getColumnName()),
                $columnDefinition->getSQLDefinition(),
            );
        }

        $columnsSql = implode(",\n", $columnsSqlDefinitions);

        return sprintf(
            'CREATE TEMPORARY TABLE %s.%s
(
%s
);',
            SnowflakeQuote::quoteSingleIdentifier($schemaName),
            SnowflakeQuote::quoteSingleIdentifier($tableName),
            $columnsSql,
        );
    }

    public function getDropTableCommand(string $schemaName, string $tableName): string
    {
        return sprintf(
            'DROP TABLE %s.%s',
            SnowflakeQuote::quoteSingleIdentifier($schemaName),
            SnowflakeQuote::quoteSingleIdentifier($tableName),
        );
    }

    public function getRenameTableCommand(
        string $schemaName,
        string $sourceTableName,
        string $newTableName,
        bool $isIceberg = false,
    ): string {
        $this->assertTableName($newTableName);

        $quotedDbName = SnowflakeQuote::quoteSingleIdentifier($schemaName);
        return sprintf(
            'ALTER %s %s.%s RENAME TO %s.%s',
            $isIceberg ? 'ICEBERG TABLE' : 'TABLE',
            $quotedDbName,
            SnowflakeQuote::quoteSingleIdentifier($sourceTableName),
            $quotedDbName,
            SnowflakeQuote::quoteSingleIdentifier($newTableName),
        );
    }

    public function getSwapTableCommand(
        string $schemaName,
        string $tableA,
        string $tableB,
        bool $isIceberg = false,
    ): string {
        $this->assertTableName($tableA);
        $this->assertTableName($tableB);

        $quotedDbName = SnowflakeQuote::quoteSingleIdentifier($schemaName);
        return sprintf(
            'ALTER %s %s.%s SWAP WITH %s.%s',
            $isIceberg ? 'ICEBERG TABLE' : 'TABLE',
            $quotedDbName,
            SnowflakeQuote::quoteSingleIdentifier($tableA),
            $quotedDbName,
            SnowflakeQuote::quoteSingleIdentifier($tableB),
        );
    }

    public function getTruncateTableCommand(string $schemaName, string $tableName): string
    {
        return sprintf(
            'TRUNCATE TABLE %s.%s',
            SnowflakeQuote::quoteSingleIdentifier($schemaName),
            SnowflakeQuote::quoteSingleIdentifier($tableName),
        );
    }

    public function getAddColumnCommand(
        string $schemaName,
        string $tableName,
        SnowflakeColumn $column,
        bool $isIceberg = false,
    ): string {
        $this->assertTableName($tableName);

        if ($isIceberg) {
            $column = SnowflakeIcebergTable::normalizeColumn($column);
            /** @var Snowflake $normalizedDefinition */
            $normalizedDefinition = $column->getColumnDefinition();
            $this->assertIcebergColumnType($column->getColumnName(), $normalizedDefinition);
        }

        /** @var Snowflake $columnDefinition */
        $columnDefinition = $column->getColumnDefinition();

        $columnSql = sprintf(
            '%s %s',
            SnowflakeQuote::quoteSingleIdentifier($column->getColumnName()),
            $columnDefinition->getSQLDefinition(),
        );
        if ($columnDefinition->getDescription() !== null) {
            $columnSql .= sprintf(
                ' COMMENT %s',
                SnowflakeQuote::quote(self::truncateDescription($columnDefinition->getDescription())),
            );
        }

        return sprintf(
            'ALTER %s %s.%s ADD COLUMN %s',
            $isIceberg ? 'ICEBERG TABLE' : 'TABLE',
            SnowflakeQuote::quoteSingleIdentifier($schemaName),
            SnowflakeQuote::quoteSingleIdentifier($tableName),
            $columnSql,
        );
    }

    /**
     * @inheritDoc
     */
    public function getCreateTableCommand(
        string $schemaName,
        string $tableName,
        ColumnCollection $columns,
        array $primaryKeys = [],
        bool $validateTableName = true,
    ): string {
        return $this->buildCreateTableCommand(
            'CREATE TABLE',
            $schemaName,
            $tableName,
            $columns,
            $primaryKeys,
            $validateTableName,
        );
    }

    /**
     * @param string[] $primaryKeys
     */
    public function getCreateIcebergTableCommand(
        string $schemaName,
        string $tableName,
        ColumnCollection $columns,
        string $baseLocation,
        array $primaryKeys = [],
        bool $validateTableName = true,
    ): string {
        $this->assertIcebergBaseLocation($baseLocation);
        $columns = SnowflakeIcebergTable::normalizeColumns($columns);
        $this->assertIcebergColumnTypes($columns);

        return $this->buildCreateTableCommand(
            'CREATE ICEBERG TABLE',
            $schemaName,
            $tableName,
            $columns,
            $primaryKeys,
            $validateTableName,
            $baseLocation,
        );
    }

    /**
     * @param string[] $primaryKeys
     */
    private function buildCreateTableCommand(
        string $createKeyword,
        string $schemaName,
        string $tableName,
        ColumnCollection $columns,
        array $primaryKeys,
        bool $validateTableName,
        ?string $baseLocation = null,
    ): string {
        if ($validateTableName) {
            $this->assertTableName($tableName);
        } elseif ($tableName === '' || preg_match('/[\x00-\x1F\x7F]/', $tableName) === 1) {
            throw new QueryBuilderException(
                sprintf(
                    'Invalid table name %s: Name must be non-empty and contain no control characters.',
                    $tableName,
                ),
                self::INVALID_TABLE_NAME,
            );
        }

        $columnsSqlDefinitions = [];
        $columnNames = [];
        /** @var SnowflakeColumn $column */
        foreach ($columns->getIterator() as $column) {
            $columnName = $column->getColumnName();
            $columnNames[] = $columnName;
            /** @var Snowflake $columnDefinition */
            $columnDefinition = $column->getColumnDefinition();

            $columnSql = sprintf(
                '%s %s',
                SnowflakeQuote::quoteSingleIdentifier($columnName),
                $columnDefinition->getSQLDefinition(),
            );
            if ($columnDefinition->getDescription() !== null) {
                $columnSql .= sprintf(
                    ' COMMENT %s',
                    SnowflakeQuote::quote(self::truncateDescription($columnDefinition->getDescription())),
                );
            }

            $columnsSqlDefinitions[] = $columnSql;
        }

        // check that all PKs are valid columns
        $pksNotPresentInColumns = array_diff($primaryKeys, $columnNames);
        if ($pksNotPresentInColumns !== []) {
            throw new QueryBuilderException(
                sprintf(
                    'Trying to set %s as PKs but not present in columns',
                    implode(',', $pksNotPresentInColumns),
                ),
                self::INVALID_PKS_FOR_TABLE,
            );
        }

        if ($primaryKeys !== []) {
            $columnsSqlDefinitions[] =
                sprintf(
                    'PRIMARY KEY (%s)',
                    implode(',', array_map(
                        static fn($item) => SnowflakeQuote::quoteSingleIdentifier($item),
                        $primaryKeys,
                    )),
                );
        }

        $columnsSql = implode(",\n", $columnsSqlDefinitions);
        $tableOptionsSql = $baseLocation === null
            ? ''
            : sprintf("\nBASE_LOCATION = %s", SnowflakeQuote::quote($baseLocation));

        // brackets on single rows because in order to have much more beautiful query at the end
        return sprintf(
            '%s %s.%s
(
%s
)%s;',
            $createKeyword,
            SnowflakeQuote::quoteSingleIdentifier($schemaName),
            SnowflakeQuote::quoteSingleIdentifier($tableName),
            $columnsSql,
            $tableOptionsSql,
        );
    }

    /**
     * @param SnowflakeTableDefinition $definition
     */
    public function getCreateTableCommandFromDefinition(
        TableDefinitionInterface $definition,
        bool $definePrimaryKeys = self::CREATE_TABLE_WITHOUT_PRIMARY_KEYS,
        bool $validateTableName = true,
    ): string {
        /** @phpstan-ignore instanceof.alwaysTrue, function.alreadyNarrowedType */
        assert($definition instanceof SnowflakeTableDefinition);
        if ($definition->isTemporary()) {
            return $this->getCreateTempTableCommand(
                $definition->getSchemaName(),
                $definition->getTableName(),
                $definition->getColumnsDefinitions(),
            );
        }

        return $this->appendDescription(
            $definition,
            $this->getCreateTableCommand(
                $definition->getSchemaName(),
                $definition->getTableName(),
                $definition->getColumnsDefinitions(),
                $definePrimaryKeys === self::CREATE_TABLE_WITH_PRIMARY_KEYS
                    ? $definition->getPrimaryKeysNames()
                    : [],
                $validateTableName,
            ),
        );
    }

    /**
     * @param SnowflakeTableDefinition $definition
     */
    public function getCreateIcebergTableCommandFromDefinition(
        TableDefinitionInterface $definition,
        string $baseLocation,
        bool $definePrimaryKeys = self::CREATE_TABLE_WITHOUT_PRIMARY_KEYS,
        bool $validateTableName = true,
    ): string {
        /** @phpstan-ignore instanceof.alwaysTrue, function.alreadyNarrowedType */
        assert($definition instanceof SnowflakeTableDefinition);
        if ($definition->isTemporary()) {
            throw new QueryBuilderException(
                'Iceberg tables cannot be temporary.',
                self::TEMPORARY_TABLE_NOT_SUPPORTED,
            );
        }

        return $this->appendDescription(
            $definition,
            $this->getCreateIcebergTableCommand(
                $definition->getSchemaName(),
                $definition->getTableName(),
                $definition->getColumnsDefinitions(),
                $baseLocation,
                $definePrimaryKeys === self::CREATE_TABLE_WITH_PRIMARY_KEYS
                    ? $definition->getPrimaryKeysNames()
                    : [],
                $validateTableName,
            ),
        );
    }

    /**
     * Same as {@see getCreateIcebergTableCommandFromDefinition()}, but replaces an existing table atomically.
     * Temporary definitions are rejected: a temporary table has no persistent counterpart to replace.
     */
    public function getCreateOrReplaceIcebergTableCommandFromDefinition(
        SnowflakeTableDefinition $definition,
        string $baseLocation,
        bool $definePrimaryKeys = self::CREATE_TABLE_WITHOUT_PRIMARY_KEYS,
        bool $validateTableName = true,
    ): string {
        if ($definition->isTemporary()) {
            throw new QueryBuilderException(
                'Iceberg tables cannot be temporary.',
                self::TEMPORARY_TABLE_NOT_SUPPORTED,
            );
        }

        $this->assertIcebergBaseLocation($baseLocation);
        $columns = SnowflakeIcebergTable::normalizeColumns($definition->getColumnsDefinitions());
        $this->assertIcebergColumnTypes($columns);

        return $this->appendDescription(
            $definition,
            $this->buildCreateTableCommand(
                'CREATE OR REPLACE ICEBERG TABLE',
                $definition->getSchemaName(),
                $definition->getTableName(),
                $columns,
                $definePrimaryKeys === self::CREATE_TABLE_WITH_PRIMARY_KEYS
                    ? $definition->getPrimaryKeysNames()
                    : [],
                $validateTableName,
                $baseLocation,
            ),
        );
    }

    private function assertIcebergBaseLocation(string $baseLocation): void
    {
        if (trim($baseLocation) === '') {
            throw new QueryBuilderException(
                'Base location is required for an Iceberg table.',
                self::INVALID_BASE_LOCATION,
            );
        }
    }

    private function assertIcebergColumnTypes(ColumnCollection $columns): void
    {
        /** @var SnowflakeColumn $column */
        foreach ($columns->getIterator() as $column) {
            /** @var Snowflake $columnDefinition */
            $columnDefinition = $column->getColumnDefinition();
            $this->assertIcebergColumnType($column->getColumnName(), $columnDefinition);
        }
    }

    private function assertIcebergColumnType(string $columnName, Snowflake $columnDefinition): void
    {
        $type = $columnDefinition->getType();
        if (in_array(strtoupper($type), self::ICEBERG_UNSUPPORTED_COLUMN_TYPES, true)) {
            throw new IcebergUnsupportedColumnTypeException($columnName, $type);
        }
    }

    /**
     * Same as {@see getCreateTableCommandFromDefinition()}, but replaces an existing table of that name atomically.
     * Temporary definitions are rejected: a temporary table has no persistent counterpart to replace.
     */
    public function getCreateOrReplaceTableCommandFromDefinition(
        SnowflakeTableDefinition $definition,
        bool $definePrimaryKeys = self::CREATE_TABLE_WITHOUT_PRIMARY_KEYS,
        bool $validateTableName = true,
    ): string {
        if ($definition->isTemporary()) {
            throw new QueryBuilderException(
                'CREATE OR REPLACE is not supported for temporary tables.',
                self::INVALID_TABLE_NAME,
            );
        }

        return $this->appendDescription(
            $definition,
            $this->buildCreateTableCommand(
                'CREATE OR REPLACE TABLE',
                $definition->getSchemaName(),
                $definition->getTableName(),
                $definition->getColumnsDefinitions(),
                $definePrimaryKeys === self::CREATE_TABLE_WITH_PRIMARY_KEYS
                    ? $definition->getPrimaryKeysNames()
                    : [],
                $validateTableName,
            ),
        );
    }

    private function appendDescription(SnowflakeTableDefinition $definition, string $sql): string
    {
        if ($definition->getDescription() === null) {
            return $sql;
        }

        return sprintf(
            "%s\nCOMMENT = %s;",
            rtrim($sql, ';'),
            SnowflakeQuote::quote(self::truncateDescription($definition->getDescription())),
        );
    }

    /**
     * checks that table name has __temp_ prefix which is required for temp tables
     */
    private function assertStagingTableName(string $tableName): void
    {
        $this->assertTableName($tableName);
        if ($tableName === self::TEMP_TABLE_PREFIX || strpos($tableName, self::TEMP_TABLE_PREFIX) !== 0) {
            throw new QueryBuilderException(
                sprintf(
                    'Invalid table name %s: Table must start with __temp_ prefix',
                    $tableName,
                ),
                self::INVALID_TABLE_NAME,
            );
        }
    }

    private function assertTableName(string $tableName): void
    {
        if (preg_match('/^[-_A-Za-z\d$]+$/', $tableName, $out) !== 1) {
            throw new QueryBuilderException(
                sprintf(
                    // phpcs:ignore
                    'Invalid table name %s: Only alphanumeric characters, dash, underscores and dollar signs are allowed.',
                    $tableName,
                ),
                self::INVALID_TABLE_NAME,
            );
        }

        if (ctype_print($tableName) === false) {
            throw new QueryBuilderException(
                sprintf(
                    'Invalid table name %s: Name can contain only printable characters.',
                    $tableName,
                ),
                self::INVALID_TABLE_NAME,
            );
        }
    }

    public static function buildTempTableName(string $realTableName): string
    {
        return self::TEMP_TABLE_PREFIX . $realTableName;
    }

    public function getUpdateColumnFromDefinitionQuery(
        Snowflake $existingColumnDefinition,
        Snowflake $desiredColumnDefinition,
        string $schemaName,
        string $tableName,
        string $columnName,
        bool $isIceberg = false,
    ): string {
        $existingForSql = $existingColumnDefinition;
        $desiredForSql = $desiredColumnDefinition;
        if ($isIceberg) {
            $existingForSql = SnowflakeIcebergTable::normalizeColumnDefinition($existingColumnDefinition);
            $desiredForSql = SnowflakeIcebergTable::normalizeColumnDefinition($desiredColumnDefinition);
            $this->assertIcebergColumnType($columnName, $desiredForSql);
        }

        $sql = sprintf(
            'ALTER %s %s.%s MODIFY ',
            $isIceberg ? 'ICEBERG TABLE' : 'TABLE',
            SnowflakeQuote::quoteSingleIdentifier($schemaName),
            SnowflakeQuote::quoteSingleIdentifier($tableName),
        );
        $sqlParts = $this->getUpdateColumnDefinitionSqlParts(
            $existingForSql,
            $desiredForSql,
            $columnName,
            null,
        );
        if ($isIceberg
            && $sqlParts === []
            && (array) $existingColumnDefinition !== (array) $desiredColumnDefinition
        ) {
            // Iceberg strings are all one unbounded VARCHAR; normalize a string-only change to it
            $sqlParts[] = sprintf('SET DATA TYPE %s', $desiredForSql->getType());
        }
        $partsWithColumnPrefix = array_map(function (string $part) use ($columnName) {
            return sprintf(
                'COLUMN %s %s',
                SnowflakeQuote::quoteSingleIdentifier($columnName),
                $part,
            );
        }, $sqlParts);
        return $sql . implode(', ', $partsWithColumnPrefix);
    }

    /**
     * @param array<array-key, array{
     *     existing: Snowflake,
     *     desired: Snowflake,
     *     updateDefault?: bool,
     *     updateNullable?: bool,
     *     updateDataType?: bool,
     *     updateDescription?: bool,
     * }> $columns keyed by column name; a purely numeric name is an int key
     */
    public function getUpdateColumnsFromDefinitionsQuery(
        string $schemaName,
        string $tableName,
        array $columns,
        bool $isIceberg = false,
    ): string {
        if ($columns === []) {
            throw new QueryBuilderException(
                'At least one column update is required.',
                self::EMPTY_COLUMNS_TO_UPDATE,
            );
        }

        $stringNormalizedColumns = [];
        if ($isIceberg) {
            $normalizedColumns = [];
            foreach ($columns as $columnName => $column) {
                $normalizedExisting = SnowflakeIcebergTable::normalizeColumnDefinition($column['existing']);
                $normalizedDesired = SnowflakeIcebergTable::normalizeColumnDefinition($column['desired']);
                $this->assertIcebergColumnType((string) $columnName, $normalizedDesired);
                if ($normalizedExisting !== $column['existing'] || $normalizedDesired !== $column['desired']) {
                    $stringNormalizedColumns[(string) $columnName] = true;
                }
                $column['existing'] = $normalizedExisting;
                $column['desired'] = $normalizedDesired;
                $normalizedColumns[$columnName] = $column;
            }
            $columns = $normalizedColumns;
        }

        $sqlParts = [];
        foreach ($columns as $columnName => $column) {
            $columnName = (string) $columnName;
            $columnSqlParts = $this->getUpdateColumnDefinitionSqlParts(
                $column['existing'],
                $column['desired'],
                $columnName,
                [
                    'default' => $column['updateDefault'] ?? false,
                    'nullable' => $column['updateNullable'] ?? false,
                    'dataType' => $column['updateDataType'] ?? false,
                    'description' => $column['updateDescription'] ?? false,
                ],
            );
            if ($isIceberg
                && $columnSqlParts === []
                && isset($stringNormalizedColumns[$columnName])
                && ($column['updateDataType'] ?? false)
            ) {
                // Iceberg strings are all one unbounded VARCHAR; normalize a string-only change to it
                $columnSqlParts[] = sprintf('SET DATA TYPE %s', $column['desired']->getType());
            }
            foreach ($columnSqlParts as $sqlPart) {
                $sqlParts[] = sprintf(
                    'COLUMN %s %s',
                    SnowflakeQuote::quoteSingleIdentifier($columnName),
                    $sqlPart,
                );
            }
        }

        if ($sqlParts === []) {
            throw new QueryBuilderException(
                'At least one column attribute update is required.',
                self::EMPTY_COLUMNS_TO_UPDATE,
            );
        }

        return sprintf(
            'ALTER %s %s.%s MODIFY %s',
            $isIceberg ? 'ICEBERG TABLE' : 'TABLE',
            SnowflakeQuote::quoteSingleIdentifier($schemaName),
            SnowflakeQuote::quoteSingleIdentifier($tableName),
            implode(', ', $sqlParts),
        );
    }

    /**
     * Sets or unsets column comments without reading the existing column definitions.
     *
     * @param array<array-key, string|null> $descriptions keyed by column name; null or '' unsets the comment
     */
    public function getUpdateColumnCommentsQuery(
        string $schemaName,
        string $tableName,
        array $descriptions,
        bool $isIceberg = false,
    ): string {
        if ($descriptions === []) {
            throw new QueryBuilderException(
                'At least one column update is required.',
                self::EMPTY_COLUMNS_TO_UPDATE,
            );
        }

        $sqlParts = [];
        foreach ($descriptions as $columnName => $description) {
            $sqlParts[] = sprintf(
                'COLUMN %s %s',
                SnowflakeQuote::quoteSingleIdentifier((string) $columnName),
                self::getColumnCommentSqlPart($description),
            );
        }

        return sprintf(
            'ALTER %s %s.%s MODIFY %s',
            $isIceberg ? 'ICEBERG TABLE' : 'TABLE',
            SnowflakeQuote::quoteSingleIdentifier($schemaName),
            SnowflakeQuote::quoteSingleIdentifier($tableName),
            implode(', ', $sqlParts),
        );
    }

    private static function getColumnCommentSqlPart(?string $description): string
    {
        return $description === null || $description === ''
            ? 'UNSET COMMENT'
            : sprintf('COMMENT %s', SnowflakeQuote::quote(self::truncateDescription($description)));
    }

    /**
     * @param array{default: bool, nullable: bool, dataType: bool, description: bool}|null $updates
     * @return string[]
     */
    private function getUpdateColumnDefinitionSqlParts(
        Snowflake $existingColumnDefinition,
        Snowflake $desiredColumnDefinition,
        string $columnName,
        ?array $updates,
    ): array {
        $sqlParts = [];
        // allowed from https://docs.snowflake.com/en/sql-reference/sql/alter-table-column

        // drop default
        if ($this->shouldUpdateDefault($updates)
            && $existingColumnDefinition->getDefault() !== null
            && $desiredColumnDefinition->getDefault() === null) {
            $sqlParts[] = 'DROP DEFAULT';
        } elseif ($this->shouldUpdateDefault($updates)
            && $existingColumnDefinition->getDefault() !== $desiredColumnDefinition->getDefault()) {
            throw new QueryBuilderException(
                sprintf(
                    'Cannot change default value of column "%s" from "%s" to "%s"',
                    $columnName,
                    $existingColumnDefinition->getDefault(),
                    $desiredColumnDefinition->getDefault(),
                ),
                self::CANNOT_CHANGE_DEFAULT_VALUE,
            );
        }

        if ($this->shouldUpdateNullable($updates)
            && $existingColumnDefinition->isNullable() !== $desiredColumnDefinition->isNullable()) {
            $sqlParts[] = $desiredColumnDefinition->isNullable() ? 'DROP NOT NULL' : 'SET NOT NULL';
        }

        $notSameLength = $existingColumnDefinition->getLength() !== $desiredColumnDefinition->getLength();
        $isNewLengthBigger = $existingColumnDefinition->getLength() < $desiredColumnDefinition->getLength();
        $shouldUpdateDataType = $this->shouldUpdateDataType($updates);

        if ($shouldUpdateDataType && $existingColumnDefinition->getType() !== $desiredColumnDefinition->getType()) {
            throw new QueryBuilderException(
                sprintf(
                    'Cannot change type of column "%s" from "%s" to "%s"',
                    $columnName,
                    $existingColumnDefinition->getType(),
                    $desiredColumnDefinition->getType(),
                ),
                self::CANNOT_CHANGE_TYPE,
            );
        }

        // increase precision
        if ($shouldUpdateDataType && $existingColumnDefinition->isTypeWithComplexLength() && $notSameLength) {
            if (!$desiredColumnDefinition->isTypeWithComplexLength()) {
                throw new QueryBuilderException(
                    sprintf(
                        'Cannot reduce column "%s" with complex length "%s" to simple length "%s"',
                        $columnName,
                        $existingColumnDefinition->getLength(),
                        $desiredColumnDefinition->getLength(),
                    ),
                    self::CANNOT_REDUCE_COMPLEX_LENGTH,
                );
            }
            [
                'numeric_precision' => $existingPrecision,
                'numeric_scale' => $existingScale,
            ] = $existingColumnDefinition->getArrayFromLength();
            [
                'numeric_precision' => $desiredPrecision,
                'numeric_scale' => $desiredScale,
            ] = $desiredColumnDefinition->getArrayFromLength();

            if ($existingScale !== $desiredScale) {
                throw new QueryBuilderException(
                    sprintf(
                        'Cannot change scale of a column "%s" from "%s" to "%s"',
                        $columnName,
                        $existingScale,
                        $desiredScale,
                    ),
                    self::CANNOT_CHANGE_SCALE,
                );
            }

            if ($existingPrecision >= $desiredPrecision) {
                throw new QueryBuilderException(
                    sprintf(
                        'Cannot decrease precision of column "%s" from "%s" to "%s"',
                        $columnName,
                        $existingPrecision,
                        $desiredPrecision,
                    ),
                    self::CANNOT_DECREASE_PRECISION,
                );
            }

            $sqlParts[] = sprintf(
                'SET DATA TYPE %s(%s, %s)',
                $desiredColumnDefinition->getType(),
                $desiredPrecision,
                $desiredScale,
            );
        } elseif ($shouldUpdateDataType && $notSameLength) {
            if ($desiredColumnDefinition->isTypeWithComplexLength()) {
                throw new QueryBuilderException(
                    sprintf(
                        'Cannot convert column "%s" from simple length "%s" to complex length "%s"',
                        $columnName,
                        $existingColumnDefinition->getLength(),
                        $desiredColumnDefinition->getLength(),
                    ),
                    self::CANNOT_INTRODUCE_COMPLEX_LENGTH,
                );
            }
            if (strtoupper($existingColumnDefinition->getBackendBasetype()) !== Snowflake::TYPE_VARCHAR) {
                throw new QueryBuilderException(
                    sprintf(
                        'Cannot change length of column "%s" of type "%s" from "%s" to "%s"',
                        $columnName,
                        $existingColumnDefinition->getType(),
                        $existingColumnDefinition->getLength(),
                        $desiredColumnDefinition->getLength(),
                    ),
                    self::CANNOT_CHANGE_LENGTH,
                );
            }
            if (!$isNewLengthBigger) {
                throw new QueryBuilderException(
                    sprintf(
                        'Cannot decrease length of column "%s" from "%s" to "%s"',
                        $columnName,
                        $existingColumnDefinition->getLength(),
                        $desiredColumnDefinition->getLength(),
                    ),
                    self::CANNOT_DECREASE_LENGTH,
                );
            }
            // increase length
            $sqlParts[] = sprintf(
                'SET DATA TYPE %s(%s)',
                $desiredColumnDefinition->getType(),
                $desiredColumnDefinition->getLength(),
            );
        }

        if ($this->shouldUpdateDescription($updates, $existingColumnDefinition, $desiredColumnDefinition)) {
            $sqlParts[] = self::getColumnCommentSqlPart($desiredColumnDefinition->getDescription());
        }

        return $sqlParts;
    }

    /**
     * @param array{default: bool, nullable: bool, dataType: bool, description: bool}|null $updates
     */
    private function shouldUpdateDefault(?array $updates): bool
    {
        return $updates === null || $updates['default'];
    }

    /**
     * @param array{default: bool, nullable: bool, dataType: bool, description: bool}|null $updates
     */
    private function shouldUpdateNullable(?array $updates): bool
    {
        return $updates === null || $updates['nullable'];
    }

    /**
     * @param array{default: bool, nullable: bool, dataType: bool, description: bool}|null $updates
     */
    private function shouldUpdateDataType(?array $updates): bool
    {
        return $updates === null || $updates['dataType'];
    }

    /**
     * @param array{default: bool, nullable: bool, dataType: bool, description: bool}|null $updates
     */
    private function shouldUpdateDescription(
        ?array $updates,
        Snowflake $existingColumnDefinition,
        Snowflake $desiredColumnDefinition,
    ): bool {
        if ($updates === null) {
            return $existingColumnDefinition->getDescription() !== $desiredColumnDefinition->getDescription();
        }

        return $updates['description'];
    }

    private static function truncateDescription(string $description): string
    {
        return mb_strlen($description) > self::COLUMN_COMMENT_MAX_LENGTH
            ? mb_substr($description, 0, self::COLUMN_COMMENT_MAX_LENGTH)
            : $description;
    }
}
