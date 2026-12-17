-- Migration 001 : Invitation de comptes par l'administrateur
ALTER TABLE users MODIFY COLUMN password VARCHAR(255) DEFAULT NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS activation_token VARCHAR(64) DEFAULT NULL AFTER verify_token;
ALTER TABLE users ADD COLUMN IF NOT EXISTS activation_expires_at DATETIME DEFAULT NULL AFTER activation_token;
CREATE INDEX IF NOT EXISTS idx_user_activation_token ON users (activation_token);
