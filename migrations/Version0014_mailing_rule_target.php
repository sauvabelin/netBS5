<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version0014_mailing_rule_target extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mailing list recipients selected by a membre rule';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mailing_target ADD target_rule_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE mailing_target ADD CONSTRAINT FK_97811C27BF26BA3A FOREIGN KEY (target_rule_id) REFERENCES netbs_core_rules (id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_97811C27BF26BA3A ON mailing_target (target_rule_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mailing_target DROP FOREIGN KEY FK_97811C27BF26BA3A');
        $this->addSql('DROP INDEX UNIQ_97811C27BF26BA3A ON mailing_target');
        $this->addSql('ALTER TABLE mailing_target DROP target_rule_id');
    }
}
