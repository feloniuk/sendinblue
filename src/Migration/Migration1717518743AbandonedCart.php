<?php declare(strict_types=1);

namespace NewsletterSendinblue\Migration;

use Doctrine\DBAL\Connection;
use Exception;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1717518743AbandonedCart extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1717518743;
    }

    public function update(Connection $connection): void
    {
        try {
            $connection->executeStatement('
                CREATE TABLE IF NOT EXISTS `brevo_abandoned_cart`
                (
                    `id`         BINARY(16)   NOT NULL,
                    `email`      VARCHAR(255) NOT NULL,
                    `payload`    LONGBLOB     NULL,
                    `created_at` DATETIME(3)  NOT NULL,
                    `updated_at` DATETIME(3)  NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ');
        } catch (Exception $e) {
        }
    }

    public function updateDestructive(Connection $connection): void
    {
        // implement update destructive
    }
}
