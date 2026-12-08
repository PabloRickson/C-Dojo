-- C Dojo - esquema do banco v2 (MySQL/MariaDB, utf8mb4). Opcional: o install.php cria as mesmas tabelas e atualiza bancos antigos.
-- Importe no phpMyAdmin dentro do banco ja criado. Pode rodar mais de uma vez (IF NOT EXISTS).
-- Atencao: para banco da v1 ja existente, use o install.php (ele faz o ALTER TABLE das colunas de desafio).

CREATE TABLE IF NOT EXISTS meta (
    k VARCHAR(40) NOT NULL PRIMARY KEY,
    v VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    username_lc VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    real_name VARCHAR(100) NOT NULL,
    pass_hash VARCHAR(255) NOT NULL,
    status ENUM('active','blocked') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL,
    last_login_at DATETIME NULL,
    pw_changed_at DATETIME NULL,
    UNIQUE KEY uq_username_lc (username_lc)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS periods (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    is_public TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    CONSTRAINT ck_period_range CHECK (ends_at > starts_at),
    KEY ix_period_range (starts_at, ends_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS challenges (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    description VARCHAR(1000) NOT NULL DEFAULT '',
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    is_public TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    CONSTRAINT ck_chal_range CHECK (ends_at > starts_at),
    KEY ix_chal_range (starts_at, ends_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS challenge_questions (
    id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    challenge_id INT UNSIGNED NOT NULL,
    pos INT UNSIGNED NOT NULL DEFAULT 0,
    lv ENUM('easy','medium','hard') NOT NULL,
    body MEDIUMTEXT NOT NULL,
    CONSTRAINT fk_cq_chal FOREIGN KEY (challenge_id) REFERENCES challenges(id) ON DELETE CASCADE,
    KEY ix_cq_chal (challenge_id, pos)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    question_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    lv ENUM('easy','medium','hard') NOT NULL,
    correct TINYINT(1) NOT NULL,
    points TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    challenge_id INT UNSIGNED NULL,
    cpoints SMALLINT NULL,
    CONSTRAINT fk_att_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_att_chal FOREIGN KEY (challenge_id) REFERENCES challenges(id) ON DELETE SET NULL,
    CONSTRAINT ck_att_points CHECK (points IN (0,1,3,5)),
    KEY ix_att_uq (user_id, question_id, id),
    KEY ix_att_time (created_at, user_id),
    KEY ix_att_chal (challenge_id, user_id, question_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_seen (
    user_id INT UNSIGNED NOT NULL,
    question_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tries INT UNSIGNED NOT NULL DEFAULT 0,
    wrong INT UNSIGNED NOT NULL DEFAULT 0,
    last_at DATETIME NOT NULL,
    imported TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, question_id),
    CONSTRAINT fk_seen_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bucket VARCHAR(20) NOT NULL,
    subject CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    KEY ix_rate (bucket, subject, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO meta (k, v) VALUES ('schema_version', '2') ON DUPLICATE KEY UPDATE v = VALUES(v);
