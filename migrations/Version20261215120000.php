<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Project plans: boards with milestones (columns), streams (rows), task tags, and tasks with dependencies, assignees and CRM contacts.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE milestone (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(160) NOT NULL, description LONGTEXT DEFAULT NULL, end_date DATE DEFAULT NULL, color VARCHAR(7) DEFAULT NULL, position INT DEFAULT 0 NOT NULL, board_id INT NOT NULL, INDEX IDX_4FAC8382E7EC5785 (board_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE task (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) NOT NULL, description LONGTEXT DEFAULT NULL, start_date DATE DEFAULT NULL, due_date DATE DEFAULT NULL, status VARCHAR(20) DEFAULT \'todo\' NOT NULL, completed_at DATETIME DEFAULT NULL, position INT DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, board_id INT DEFAULT NULL, milestone_id INT DEFAULT NULL, stream_id INT DEFAULT NULL, completed_by_id INT DEFAULT NULL, assignee_id INT DEFAULT NULL, created_by_id INT DEFAULT NULL, INDEX IDX_527EDB25E7EC5785 (board_id), INDEX IDX_527EDB254B3E2EDA (milestone_id), INDEX IDX_527EDB25D0ED463E (stream_id), INDEX IDX_527EDB2585ECDE76 (completed_by_id), INDEX IDX_527EDB2559EC7D60 (assignee_id), INDEX IDX_527EDB25B03A8386 (created_by_id), INDEX idx_task_due (due_date), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE task_task_tag (task_id INT NOT NULL, task_tag_id INT NOT NULL, INDEX IDX_2CCBA5488DB60186 (task_id), INDEX IDX_2CCBA548817BE7C2 (task_tag_id), PRIMARY KEY (task_id, task_tag_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE task_contact (task_id INT NOT NULL, user_id INT NOT NULL, INDEX IDX_5383CCD28DB60186 (task_id), INDEX IDX_5383CCD2A76ED395 (user_id), PRIMARY KEY (task_id, user_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE task_dependency (task_id INT NOT NULL, depends_on_id INT NOT NULL, INDEX IDX_334B1EAA8DB60186 (task_id), INDEX IDX_334B1EAA1E088F8 (depends_on_id), PRIMARY KEY (task_id, depends_on_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE stream (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(100) NOT NULL, color VARCHAR(7) DEFAULT NULL, position INT DEFAULT 0 NOT NULL, board_id INT NOT NULL, INDEX IDX_F0E9BE1CE7EC5785 (board_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE board (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(120) NOT NULL, description LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE task_tag (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(60) NOT NULL, color VARCHAR(7) DEFAULT NULL, position INT DEFAULT 0 NOT NULL, board_id INT NOT NULL, INDEX IDX_6C0B4F04E7EC5785 (board_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE milestone ADD CONSTRAINT FK_4FAC8382E7EC5785 FOREIGN KEY (board_id) REFERENCES board (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task ADD CONSTRAINT FK_527EDB25E7EC5785 FOREIGN KEY (board_id) REFERENCES board (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task ADD CONSTRAINT FK_527EDB254B3E2EDA FOREIGN KEY (milestone_id) REFERENCES milestone (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE task ADD CONSTRAINT FK_527EDB25D0ED463E FOREIGN KEY (stream_id) REFERENCES stream (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE task ADD CONSTRAINT FK_527EDB2585ECDE76 FOREIGN KEY (completed_by_id) REFERENCES `user` (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE task ADD CONSTRAINT FK_527EDB2559EC7D60 FOREIGN KEY (assignee_id) REFERENCES `user` (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE task ADD CONSTRAINT FK_527EDB25B03A8386 FOREIGN KEY (created_by_id) REFERENCES `user` (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE task_task_tag ADD CONSTRAINT FK_2CCBA5488DB60186 FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task_task_tag ADD CONSTRAINT FK_2CCBA548817BE7C2 FOREIGN KEY (task_tag_id) REFERENCES task_tag (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task_contact ADD CONSTRAINT FK_5383CCD28DB60186 FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task_contact ADD CONSTRAINT FK_5383CCD2A76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task_dependency ADD CONSTRAINT FK_334B1EAA8DB60186 FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task_dependency ADD CONSTRAINT FK_334B1EAA1E088F8 FOREIGN KEY (depends_on_id) REFERENCES task (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE stream ADD CONSTRAINT FK_F0E9BE1CE7EC5785 FOREIGN KEY (board_id) REFERENCES board (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task_tag ADD CONSTRAINT FK_6C0B4F04E7EC5785 FOREIGN KEY (board_id) REFERENCES board (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE milestone DROP FOREIGN KEY FK_4FAC8382E7EC5785');
        $this->addSql('ALTER TABLE task DROP FOREIGN KEY FK_527EDB25E7EC5785');
        $this->addSql('ALTER TABLE task DROP FOREIGN KEY FK_527EDB254B3E2EDA');
        $this->addSql('ALTER TABLE task DROP FOREIGN KEY FK_527EDB25D0ED463E');
        $this->addSql('ALTER TABLE task DROP FOREIGN KEY FK_527EDB2585ECDE76');
        $this->addSql('ALTER TABLE task DROP FOREIGN KEY FK_527EDB2559EC7D60');
        $this->addSql('ALTER TABLE task DROP FOREIGN KEY FK_527EDB25B03A8386');
        $this->addSql('ALTER TABLE task_task_tag DROP FOREIGN KEY FK_2CCBA5488DB60186');
        $this->addSql('ALTER TABLE task_task_tag DROP FOREIGN KEY FK_2CCBA548817BE7C2');
        $this->addSql('ALTER TABLE task_contact DROP FOREIGN KEY FK_5383CCD28DB60186');
        $this->addSql('ALTER TABLE task_contact DROP FOREIGN KEY FK_5383CCD2A76ED395');
        $this->addSql('ALTER TABLE task_dependency DROP FOREIGN KEY FK_334B1EAA8DB60186');
        $this->addSql('ALTER TABLE task_dependency DROP FOREIGN KEY FK_334B1EAA1E088F8');
        $this->addSql('ALTER TABLE stream DROP FOREIGN KEY FK_F0E9BE1CE7EC5785');
        $this->addSql('ALTER TABLE task_tag DROP FOREIGN KEY FK_6C0B4F04E7EC5785');
        $this->addSql('DROP TABLE task_task_tag');
        $this->addSql('DROP TABLE task_contact');
        $this->addSql('DROP TABLE task_dependency');
        $this->addSql('DROP TABLE task');
        $this->addSql('DROP TABLE task_tag');
        $this->addSql('DROP TABLE stream');
        $this->addSql('DROP TABLE milestone');
        $this->addSql('DROP TABLE board');
    }
}
