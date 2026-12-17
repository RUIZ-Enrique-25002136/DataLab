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

CREATE TABLE IF NOT EXISTS promotions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL,
    year TINYINT UNSIGNED NOT NULL,
    UNIQUE KEY uk_promotion_year (year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO promotions (name, year) VALUES
    ('1ère année', 1),
    ('2ème année', 2),
    ('3ème année', 3);

CREATE TABLE IF NOT EXISTS student_groups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    promotion_id INT UNSIGNED NOT NULL,
    name VARCHAR(50) NOT NULL,
    type ENUM('TD', 'TP') NOT NULL,
    track ENUM('A', 'B') DEFAULT NULL,
    parent_id INT UNSIGNED DEFAULT NULL,
    status ENUM('provisional', 'final') NOT NULL DEFAULT 'provisional',
    UNIQUE KEY uk_group_promo_name (promotion_id, name),
    CONSTRAINT fk_group_promotion FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE CASCADE,
    CONSTRAINT fk_group_parent    FOREIGN KEY (parent_id)    REFERENCES student_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS group_members (
    group_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    assigned_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, user_id),
    CONSTRAINT fk_gm_group FOREIGN KEY (group_id) REFERENCES student_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_gm_user  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teaching_sessions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(120) NOT NULL,
    type ENUM('TD', 'TP') NOT NULL,
    professor_id INT UNSIGNED NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ts_prof FOREIGN KEY (professor_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS session_groups (
    session_id INT UNSIGNED NOT NULL,
    group_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (session_id, group_id),
    CONSTRAINT fk_sg_session FOREIGN KEY (session_id) REFERENCES teaching_sessions(id) ON DELETE CASCADE,
    CONSTRAINT fk_sg_group   FOREIGN KEY (group_id)   REFERENCES student_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

