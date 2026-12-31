<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Last of the three steps to the shared catalogue: removes the tables and the
 * column that the previous migration emptied into components and plan lines.
 */
final class Version20261231000400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Removed the parts and service interval tables that the shared catalogue replaced.';
    }

    public function up(Schema $schema): void
    {
        $schemaManager = $this->connection->createSchemaManager();

        if ($schema->hasTable('task') && $schema->getTable('task')->hasColumn('part_id')) {
            $current = $schemaManager->introspectTable('task');
            $wanted = clone $current;

            // By column, not by name: an install whose tables were created by an
            // older Doctrine may have named its keys differently.
            foreach ($wanted->getForeignKeys() as $foreignKey) {
                if (array_map('strtolower', $foreignKey->getLocalColumns()) === ['part_id']) {
                    $wanted->removeForeignKey($foreignKey->getName());
                }
            }

            foreach ($wanted->getIndexes() as $index) {
                if (array_map('strtolower', $index->getColumns()) === ['part_id']) {
                    $wanted->dropIndex($index->getName());
                }
            }

            $wanted->dropColumn('part_id');

            // As one change to the one table, so that every platform can do it
            // its own way; a platform that cannot drop a key rebuilds the table.
            $change = $schemaManager->createComparator()->compareTables($current, $wanted);
            foreach ($this->platform->getAlterTableSQL($change) as $sql) {
                $this->addSql($sql);
            }
        }

        // manufacturer_part and service_interval point at part and task, so they go first.
        foreach (['manufacturer_part', 'service_interval', 'part'] as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE '.$table);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'The parts and service interval tables were emptied into the shared catalogue before they were removed. Restore the database from the backup taken before the update.'
        );
    }
}
