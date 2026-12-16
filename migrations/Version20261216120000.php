<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Task costs: GBP cost lines on plan tasks, each with a description and funding source code.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE task_cost (id INT AUTO_INCREMENT NOT NULL, amount NUMERIC(10, 2) NOT NULL, description VARCHAR(255) DEFAULT NULL, source VARCHAR(20) DEFAULT NULL, position INT DEFAULT 0 NOT NULL, task_id INT NOT NULL, INDEX IDX_6B9500878DB60186 (task_id), INDEX idx_task_cost_source (source), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE task_cost ADD CONSTRAINT FK_6B9500878DB60186 FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task_cost DROP FOREIGN KEY FK_6B9500878DB60186');
        $this->addSql('DROP TABLE task_cost');
    }
}
