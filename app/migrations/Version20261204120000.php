<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'add OAuth clients, grants, authorization codes and tokens';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_client (
                id CHAR(36) NOT NULL,
                client_id VARCHAR(255) CHARACTER SET ascii COLLATE `ascii_bin` NOT NULL,
                client_name VARCHAR(100) NOT NULL,
                last_consented_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE INDEX uniq_oauth_client_client_id (client_id),
                INDEX idx_oauth_client_last_consented (last_consented_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_grant (
                id CHAR(36) NOT NULL,
                user_id CHAR(36) NOT NULL,
                oauth_client_id CHAR(36) NOT NULL,
                scopes JSON NOT NULL,
                resource VARCHAR(255) NOT NULL,
                last_used_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE INDEX uniq_oauth_grant_user_client (user_id, oauth_client_id),
                INDEX idx_oauth_grant_client (oauth_client_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_authorization_code (
                id CHAR(36) NOT NULL,
                code_hash VARCHAR(64) NOT NULL,
                user_id CHAR(36) NOT NULL,
                oauth_client_id CHAR(36) NOT NULL,
                oauth_grant_id CHAR(36) DEFAULT NULL,
                redirect_uri VARCHAR(2048) NOT NULL,
                code_challenge VARCHAR(128) NOT NULL,
                scopes JSON NOT NULL,
                resource VARCHAR(255) NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE INDEX uniq_oauth_code_hash (code_hash),
                INDEX idx_oauth_code_user_client (user_id, oauth_client_id),
                INDEX idx_oauth_code_client (oauth_client_id),
                INDEX idx_oauth_code_grant (oauth_grant_id),
                INDEX idx_oauth_code_expires (expires_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_access_token (
                id CHAR(36) NOT NULL,
                oauth_grant_id CHAR(36) NOT NULL,
                token_hash VARCHAR(64) NOT NULL,
                scopes JSON NOT NULL,
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE INDEX uniq_oauth_access_token_hash (token_hash),
                INDEX idx_oauth_access_token_grant (oauth_grant_id),
                INDEX idx_oauth_access_token_expires (expires_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_refresh_token (
                id CHAR(36) NOT NULL,
                oauth_grant_id CHAR(36) NOT NULL,
                token_hash VARCHAR(64) NOT NULL,
                scopes JSON NOT NULL,
                expires_at DATETIME NOT NULL,
                rotated_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE INDEX uniq_oauth_refresh_token_hash (token_hash),
                INDEX idx_oauth_refresh_token_grant (oauth_grant_id),
                INDEX idx_oauth_refresh_token_expires (expires_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
        $this->addSql('ALTER TABLE oauth_grant ADD CONSTRAINT fk_oauth_grant_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_grant ADD CONSTRAINT fk_oauth_grant_client FOREIGN KEY (oauth_client_id) REFERENCES oauth_client (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_authorization_code ADD CONSTRAINT fk_oauth_code_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_authorization_code ADD CONSTRAINT fk_oauth_code_client FOREIGN KEY (oauth_client_id) REFERENCES oauth_client (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_authorization_code ADD CONSTRAINT fk_oauth_code_grant FOREIGN KEY (oauth_grant_id) REFERENCES oauth_grant (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE oauth_access_token ADD CONSTRAINT fk_oauth_access_token_grant FOREIGN KEY (oauth_grant_id) REFERENCES oauth_grant (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_refresh_token ADD CONSTRAINT fk_oauth_refresh_token_grant FOREIGN KEY (oauth_grant_id) REFERENCES oauth_grant (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE oauth_refresh_token');
        $this->addSql('DROP TABLE oauth_access_token');
        $this->addSql('DROP TABLE oauth_authorization_code');
        $this->addSql('DROP TABLE oauth_grant');
        $this->addSql('DROP TABLE oauth_client');
    }
}
