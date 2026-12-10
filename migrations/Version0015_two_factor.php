<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version0015_two_factor extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Two-factor security update: drop the impersonation role';
    }

    public function up(Schema $schema): void
    {
        $sub = "(SELECT id FROM (SELECT id FROM netbs_secure_roles WHERE role = 'ROLE_ALLOWED_TO_SWITCH') r)";

        $this->addSql("DELETE FROM bsuser_role WHERE role_id IN $sub");
        $this->addSql("DELETE FROM fonction_role WHERE role_id IN $sub");
        $this->addSql("DELETE FROM autorisation_role WHERE role_id IN $sub");
        $this->addSql("UPDATE netbs_secure_roles SET parent_id = NULL WHERE parent_id IN $sub");
        $this->addSql("DELETE FROM netbs_secure_roles WHERE role = 'ROLE_ALLOWED_TO_SWITCH'");
    }

    public function down(Schema $schema): void
    {
    }
}
