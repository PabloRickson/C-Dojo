<?php
/**
 * C Dojo - acesso ao banco (PDO, MySQL/MariaDB). Compatível com PHP 7.1+.
 * Só prepared statements; nenhuma entrada do usuário vira SQL.
 */
require_once __DIR__ . '/admin_lib.php';

define('DOJO_SCHEMA_VERSION', 2);

function dojo_db_config()
{
    if (!file_exists(DOJO_CONFIG)) {
        return null;
    }
    $c = include DOJO_CONFIG;
    return is_array($c) ? $c : null;
}

/** Retorna PDO ou lança PDOException/RuntimeException. */
function dojo_pdo($cfg = null)
{
    static $pdo = null;
    if ($pdo !== null && $cfg === null) {
        return $pdo;
    }
    if ($cfg === null) {
        $cfg = dojo_db_config();
    }
    if (!$cfg) {
        throw new RuntimeException('Sem configuração do banco (rode install.php).');
    }
    $dsn = 'mysql:host=' . $cfg['db_host'] . ';port=' . (int) $cfg['db_port']
        . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4';
    $p = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], array(
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION'",
    ));
    $pdo = $p;
    return $p;
}

/** Instruções de criação (idempotentes). */
function dojo_schema()
{
    $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    return array(
        "CREATE TABLE IF NOT EXISTS meta (
            k VARCHAR(40) NOT NULL PRIMARY KEY,
            v VARCHAR(255) NOT NULL
        ) $t",
        "CREATE TABLE IF NOT EXISTS users (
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
        ) $t",
        "CREATE TABLE IF NOT EXISTS periods (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(80) NOT NULL,
            starts_at DATETIME NOT NULL,
            ends_at DATETIME NOT NULL,
            is_public TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            CONSTRAINT ck_period_range CHECK (ends_at > starts_at),
            KEY ix_period_range (starts_at, ends_at)
        ) $t",
        "CREATE TABLE IF NOT EXISTS challenges (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(80) NOT NULL,
            description VARCHAR(1000) NOT NULL DEFAULT '',
            starts_at DATETIME NOT NULL,
            ends_at DATETIME NOT NULL,
            is_public TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            CONSTRAINT ck_chal_range CHECK (ends_at > starts_at),
            KEY ix_chal_range (starts_at, ends_at)
        ) $t",
        "CREATE TABLE IF NOT EXISTS challenge_questions (
            id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            challenge_id INT UNSIGNED NOT NULL,
            pos INT UNSIGNED NOT NULL DEFAULT 0,
            lv ENUM('easy','medium','hard') NOT NULL,
            body MEDIUMTEXT NOT NULL,
            CONSTRAINT fk_cq_chal FOREIGN KEY (challenge_id) REFERENCES challenges(id) ON DELETE CASCADE,
            KEY ix_cq_chal (challenge_id, pos)
        ) $t",
        "CREATE TABLE IF NOT EXISTS attempts (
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
        ) $t",
        "CREATE TABLE IF NOT EXISTS user_seen (
            user_id INT UNSIGNED NOT NULL,
            question_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            tries INT UNSIGNED NOT NULL DEFAULT 0,
            wrong INT UNSIGNED NOT NULL DEFAULT 0,
            last_at DATETIME NOT NULL,
            imported TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (user_id, question_id),
            CONSTRAINT fk_seen_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) $t",
        "CREATE TABLE IF NOT EXISTS rate_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            bucket VARCHAR(20) NOT NULL,
            subject CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL,
            KEY ix_rate (bucket, subject, created_at)
        ) $t",
    );
}

function dojo_col_exists(PDO $pdo, $table, $col)
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute(array($table, $col));
    return (int) $st->fetchColumn() > 0;
}

function dojo_index_exists(PDO $pdo, $table, $name)
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $st->execute(array($table, $name));
    return (int) $st->fetchColumn() > 0;
}

function dojo_fk_exists(PDO $pdo, $table, $name)
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'");
    $st->execute(array($table, $name));
    return (int) $st->fetchColumn() > 0;
}

/** Atualiza instalações antigas (v1 -> v2). Cada passo é independente e idempotente (pode rodar de novo se algo falhar). */
function dojo_migrate(PDO $pdo)
{
    if (!dojo_col_exists($pdo, 'attempts', 'challenge_id')) {
        $pdo->exec('ALTER TABLE attempts ADD COLUMN challenge_id INT UNSIGNED NULL');
    }
    if (!dojo_col_exists($pdo, 'attempts', 'cpoints')) {
        $pdo->exec('ALTER TABLE attempts ADD COLUMN cpoints SMALLINT NULL');
    }
    if (!dojo_index_exists($pdo, 'attempts', 'ix_att_chal')) {
        $pdo->exec('ALTER TABLE attempts ADD KEY ix_att_chal (challenge_id, user_id, question_id, id)');
    }
    if (!dojo_fk_exists($pdo, 'attempts', 'fk_att_chal')) {
        $pdo->exec('ALTER TABLE attempts ADD CONSTRAINT fk_att_chal FOREIGN KEY (challenge_id) REFERENCES challenges(id) ON DELETE SET NULL');
    }
}

function dojo_install_schema(PDO $pdo)
{
    foreach (dojo_schema() as $sql) {
        $pdo->exec($sql);
    }
    dojo_migrate($pdo);
    $st = $pdo->prepare("INSERT INTO meta (k, v) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)");
    $st->execute(array((string) DOJO_SCHEMA_VERSION));
}
