<?php

declare(strict_types=1);

namespace App\Infrastructure\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record account blocks independently of account deletion.';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('user')->addColumn('blocked_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('user')->dropColumn('blocked_at');
    }
}
