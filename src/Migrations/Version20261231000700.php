<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A colour for each vehicle, one of six. The vehicles that are already there
 * get theirs in the order they were added, for each owner from the first
 * colour on: the same ones the pages have shown so far.
 */
final class Version20261231000700 extends AbstractMigration
{
    /** How many colours there were when this was written; never edit it to follow the app. */
    private const COLOURS = 6;

    public function getDescription(): string
    {
        return 'Added the colour of a vehicle.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('bike') || $schema->getTable('bike')->hasColumn('colour')) {
            return;
        }

        $this->addSql('ALTER TABLE bike ADD colour SMALLINT DEFAULT 1 NOT NULL');

        $vehicles = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, owner_id FROM bike ORDER BY created_on, id') as $row) {
            $vehicles[(string) $row['owner_id']][] = $row['id'];
        }
        foreach ($vehicles as $ids) {
            foreach ($ids as $place => $id) {
                $colour = $place % self::COLOURS + 1;
                if ($colour !== 1) {
                    $this->addSql('UPDATE bike SET colour = ? WHERE id = ?', [$colour, $id]);
                }
            }
        }
    }

    /**
     * Removes the colours, also the ones an owner has chosen.
     */
    public function down(Schema $schema): void
    {
        if ($schema->hasTable('bike') && $schema->getTable('bike')->hasColumn('colour')) {
            $this->addSql('ALTER TABLE bike DROP COLUMN colour');
        }
    }
}
