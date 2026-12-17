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

CREATE TABLE IF NOT EXISTS student_groups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL,
    type ENUM('TD', 'TP') NOT NULL,
    parent_id INT UNSIGNED DEFAULT NULL,
    status ENUM('provisional', 'final') NOT NULL DEFAULT 'provisional',
    CONSTRAINT fk_group_parent FOREIGN KEY (parent_id) REFERENCES student_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS group_members (
    group_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    assigned_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, user_id),
    CONSTRAINT fk_gm_group FOREIGN KEY (group_id) REFERENCES student_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_gm_user  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

