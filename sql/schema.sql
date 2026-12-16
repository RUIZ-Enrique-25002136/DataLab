-- Création de la table utilisateurs
CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    login VARCHAR(50) DEFAULT NULL,
    password VARCHAR(255) DEFAULT NULL,
    role TINYINT DEFAULT '1' NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    verified BOOL DEFAULT FALSE,
    verify_token VARCHAR(64),
    activation_token VARCHAR(64) DEFAULT NULL,
    activation_expires_at DATETIME DEFAULT NULL,
    -- Contraintes et index pour le barème
    UNIQUE KEY uk_user_email (email),
    UNIQUE KEY uk_user_login (login),
    INDEX idx_user_created (created_at DESC),
    INDEX idx_user_activation_token (activation_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

