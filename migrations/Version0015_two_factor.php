<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version0015_two_factor extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Two-factor security update: drop the impersonation role, add the 2FA / email-verification columns';
    }

    /** MySQL commits implicitly on ALTER TABLE: the migration cannot be atomic anyway. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $sub = "(SELECT id FROM (SELECT id FROM netbs_secure_roles WHERE role = 'ROLE_ALLOWED_TO_SWITCH') r)";

        $this->addSql("DELETE FROM bsuser_role WHERE role_id IN $sub");
        $this->addSql("DELETE FROM fonction_role WHERE role_id IN $sub");
        $this->addSql("DELETE FROM autorisation_role WHERE role_id IN $sub");
        $this->addSql("UPDATE netbs_secure_roles SET parent_id = NULL WHERE parent_id IN $sub");
        $this->addSql("DELETE FROM netbs_secure_roles WHERE role = 'ROLE_ALLOWED_TO_SWITCH'");

        // Every existing account starts with 2FA off and its email unverified.
        // totp_secret holds a SecretBox ciphertext (encrypted_string type), never the raw secret.
        $this->addSql(<<<'SQL'
            ALTER TABLE sauvabelin_netbs_users
                ADD totp_secret VARCHAR(255) DEFAULT NULL,
                ADD totp_enabled_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                ADD email_auth_enabled TINYINT(1) DEFAULT 0 NOT NULL,
                ADD email_auth_code VARCHAR(255) DEFAULT NULL,
                ADD email_auth_code_sent_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                ADD backup_codes JSON DEFAULT NULL COMMENT '(DC2Type:json)',
                ADD trusted_version INT DEFAULT 0 NOT NULL,
                ADD email_verified_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                ADD pending_email VARCHAR(255) DEFAULT NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        // The deleted impersonation role is not restored.
        $this->addSql(<<<'SQL'
            ALTER TABLE sauvabelin_netbs_users
                DROP totp_secret,
                DROP totp_enabled_at,
                DROP email_auth_enabled,
                DROP email_auth_code,
                DROP email_auth_code_sent_at,
                DROP backup_codes,
                DROP trusted_version,
                DROP email_verified_at,
                DROP pending_email
            SQL);
    }
}
