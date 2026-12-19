<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219174610 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Plan tasks: files attached to a task (task_file), stored privately in S3.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE task_file (id INT AUTO_INCREMENT NOT NULL, s3_key VARCHAR(255) NOT NULL, original_filename VARCHAR(255) NOT NULL, mime_type VARCHAR(100) NOT NULL, size_bytes INT NOT NULL, uploaded_at DATETIME NOT NULL, task_id INT NOT NULL, note_id INT DEFAULT NULL, uploaded_by_id INT DEFAULT NULL, INDEX IDX_FF2CA26B8DB60186 (task_id), INDEX IDX_FF2CA26B26ED0855 (note_id), INDEX IDX_FF2CA26BA2B28FE8 (uploaded_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE task_file ADD CONSTRAINT FK_FF2CA26B8DB60186 FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task_file ADD CONSTRAINT FK_FF2CA26B26ED0855 FOREIGN KEY (note_id) REFERENCES note (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE task_file ADD CONSTRAINT FK_FF2CA26BA2B28FE8 FOREIGN KEY (uploaded_by_id) REFERENCES `user` (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task_file DROP FOREIGN KEY FK_FF2CA26B8DB60186');
        $this->addSql('ALTER TABLE task_file DROP FOREIGN KEY FK_FF2CA26B26ED0855');
        $this->addSql('ALTER TABLE task_file DROP FOREIGN KEY FK_FF2CA26BA2B28FE8');
        $this->addSql('DROP TABLE task_file');
    }
}
