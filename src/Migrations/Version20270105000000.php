<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A refuelling can be paid in another currency. What was paid is kept next to
 * the price in euros, which may be entered later.
 */
final class Version20270105000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added refuellings paid in another currency.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('refueling');
        if ($table->getColumn('price')->getNotnull()) {
            $table->modifyColumn('price', ['notnull' => false]);
        }
        if (! $table->hasColumn('paid_amount')) {
            $table->addColumn('paid_amount', 'decimal', ['precision' => 12, 'scale' => 2, 'notnull' => false]);
        }
        if (! $table->hasColumn('paid_currency')) {
            $table->addColumn('paid_currency', 'string', ['length' => 3, 'notnull' => false]);
        }
    }

    /**
     * What was paid in the other currency is lost; the euros stay.
     */
    public function down(Schema $schema): void
    {
        $this->abortIf(
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM refueling WHERE price IS NULL') > 0,
            'Some refuellings have no price in euros yet. Enter it on the page "Waiting for you" first.'
        );

        $table = $schema->getTable('refueling');
        $table->modifyColumn('price', ['notnull' => true]);
        $table->dropColumn('paid_amount');
        $table->dropColumn('paid_currency');
    }
}
