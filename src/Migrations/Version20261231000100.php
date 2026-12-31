<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Release 0.0.8 added the location of a refueling as required columns. Release
 * 0.0.10 made the location optional, but shipped no migration for it, so an
 * install that was only ever updated through migrations still refuses a refueling
 * without a location. This brings such an install in line with every other one.
 */
final class Version20261231000100 extends AbstractMigration
{
    private const COLUMNS = ['latitude', 'longitude'];

    public function getDescription(): string
    {
        return 'Allowed refuelings without a location on installs updated from release 0.0.8 or 0.0.9.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('refueling')) {
            return;
        }

        $table = $schema->getTable('refueling');
        foreach (self::COLUMNS as $column) {
            if ($table->hasColumn($column) && $table->getColumn($column)->getNotnull()) {
                $table->modifyColumn($column, ['notnull' => false]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Nothing to undo: only some installs required a location before, and
        // refuelings saved without one could not be kept if it were required again.
        $this->write('The location of a refueling stays optional.');
    }
}
