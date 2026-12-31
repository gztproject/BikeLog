<?php


declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\DecimalType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231000000 extends AbstractMigration
{
    /**
     * [table, column, new type, previous type]
     */
    private const COLUMNS = [
        ['maintenance', 'unspecified_costs', 'NUMERIC(10, 2)', 'NUMERIC(5, 2)'],
        ['maintenance_task', 'cost', 'NUMERIC(10, 2)', 'NUMERIC(5, 2)'],
        ['refueling', 'price', 'NUMERIC(10, 2)', 'NUMERIC(5, 2)'],
        ['bike', 'fuel_tank_size', 'NUMERIC(5, 2)', 'INT'],
        ['model', 'fuel_tank_size', 'NUMERIC(5, 2)', 'INT'],
    ];

    private const PREVIOUS_AMOUNT_LIMIT = '999.99';

    public function getDescription(): string
    {
        return 'Allowed costs and prices above 999.99 and decimal fuel tank sizes.';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$this->isSupportedPlatform(), 'This platform does not enforce the column sizes.');

        foreach (self::COLUMNS as [$table, $column, $newType]) {
            $this->changeType($schema, $table, $column, $newType);
        }
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->isSupportedPlatform(), 'This platform does not enforce the column sizes.');

        foreach (self::COLUMNS as [$table, $column, , $previousType]) {
            if ('INT' === $previousType || null === $this->findColumn($schema, $table, $column)) {
                continue;
            }

            $tooLarge = (int) $this->connection->fetchOne(
                sprintf('SELECT COUNT(*) FROM %s WHERE %s > %s', $table, $column, self::PREVIOUS_AMOUNT_LIMIT)
            );
            $this->abortIf(
                $tooLarge > 0,
                sprintf('%d value(s) in %s.%s are above %s and would not fit the previous column size.', $tooLarge, $table, $column, self::PREVIOUS_AMOUNT_LIMIT)
            );
        }

        foreach (self::COLUMNS as [$table, $column, , $previousType]) {
            $this->changeType($schema, $table, $column, $previousType);
        }
    }

    private function changeType(Schema $schema, string $table, string $columnName, string $type): void
    {
        $column = $this->findColumn($schema, $table, $columnName);
        if (null === $column || $this->hasType($column, $type)) {
            return;
        }

        if ($this->platform instanceof AbstractMySQLPlatform) {
            // MODIFY replaces the whole definition, so the nullability has to be repeated.
            $this->addSql(sprintf(
                'ALTER TABLE %s MODIFY %s %s %s',
                $table,
                $columnName,
                $type,
                $column->getNotnull() ? 'NOT NULL' : 'DEFAULT NULL'
            ));

            return;
        }

        $this->addSql(sprintf(
            'ALTER TABLE %s ALTER %s TYPE %s%s',
            $table,
            $columnName,
            $type,
            'INT' === $type ? sprintf(' USING ROUND(%s)::INT', $columnName) : ''
        ));
    }

    private function findColumn(Schema $schema, string $table, string $column): ?Column
    {
        if (!$schema->hasTable($table) || !$schema->getTable($table)->hasColumn($column)) {
            return null;
        }

        return $schema->getTable($table)->getColumn($column);
    }

    private function hasType(Column $column, string $type): bool
    {
        if ('INT' === $type) {
            return $column->getType() instanceof IntegerType;
        }

        if (1 !== preg_match('/^NUMERIC\((\d+), (\d+)\)$/', $type, $matches)) {
            throw new \LogicException(sprintf('Unsupported column type "%s".', $type));
        }

        return $column->getType() instanceof DecimalType
            && $column->getPrecision() === (int) $matches[1]
            && $column->getScale() === (int) $matches[2];
    }

    private function isSupportedPlatform(): bool
    {
        return $this->platform instanceof AbstractMySQLPlatform || $this->platform instanceof PostgreSQLPlatform;
    }
}
