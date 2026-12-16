<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Task costs: a cost type alongside the code, as a second way to group the budget.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task_cost ADD cost_type VARCHAR(20) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_task_cost_type ON task_cost (cost_type)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_task_cost_type ON task_cost');
        $this->addSql('ALTER TABLE task_cost DROP cost_type');
    }
}
