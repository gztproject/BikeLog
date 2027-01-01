<?php

namespace App\Tests\Migrations;

/**
 * A refuelling paid in another currency: the price in euros may be missing
 * and what was paid stands next to it. Refuellings from before stay as they are.
 */
final class CurrencyMigrationTest extends MigrationTestCase
{
    private const MIGRATION = 'DoctrineMigrations\\Version20270105000000';

    public function testWhatIsRecordedStaysAndTheEurosCanWait(): void
    {
        $this->createTablesFromMappings();
        $current = $this->schema();
        $this->execute('--down');
        $this->add('00000000-0000-6000-8000-000000000001', ['price' => '15.20']);

        $this->execute('--up');

        $this->assertSameTables($current, $this->schema());
        self::assertSame(['price' => 15.2, 'paid_amount' => null, 'paid_currency' => null], $this->payment('00000000-0000-6000-8000-000000000001'));
        $this->add('00000000-0000-6000-8000-000000000002', ['price' => null, 'paid_amount' => '12400.00', 'paid_currency' => 'HUF']);

        // Without the euros there is no way back: the price was needed before.
        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--down' => true]);
        self::assertNotSame(0, $result->getStatusCode());
        self::assertStringContainsString('no price in euros yet', $this->printed($result));
        self::assertNull($this->payment('00000000-0000-6000-8000-000000000002')['price']);
    }

    private function execute(string $direction): void
    {
        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], $direction => true]);
        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
    }

    private function payment(string $id): array
    {
        return array_map(static fn ($value) => is_numeric($value) ? (float) $value : $value, $this->connection()->fetchAssociative('SELECT price, paid_amount, paid_currency FROM refueling WHERE id = ?', [$id]));
    }

    private function add(string $id, array $payment): void
    {
        $this->connection()->insert('refueling', $payment + [
            'id' => $id,
            'created_by_id' => '00000000-0000-6000-8000-0000000000aa',
            'datetime' => '2026-08-16 12:00:00',
            'odometer' => 1000,
            'fuel_quantity' => '10.50',
            'is_tank_full' => 1,
            'created_on' => '2026-08-16 12:00:00',
        ]);
    }
}
