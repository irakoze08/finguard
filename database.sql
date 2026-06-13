-- ============================================================
--  FinGuard Uganda — MySQL Database Schema
--  Run this file ONCE in phpMyAdmin or MySQL CLI
--  to set up your entire database.
-- ============================================================

CREATE DATABASE IF NOT EXISTS finguard_ug
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE finguard_ug;

-- ── 1. USERS ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS users (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  first_name    VARCHAR(50)  NOT NULL,
  last_name     VARCHAR(50)  NOT NULL,
  phone         VARCHAR(15)  NOT NULL UNIQUE,
  nin           VARCHAR(20)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  pin_hash      VARCHAR(255) NOT NULL DEFAULT '',
  account_number VARCHAR(20) NOT NULL UNIQUE,
  wallet_balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  total_in      DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  total_out     DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  points        INT          NOT NULL DEFAULT 0,
  scams_blocked INT          NOT NULL DEFAULT 0,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                             ON UPDATE CURRENT_TIMESTAMP
);

-- ── 2. SESSIONS (stay-logged-in) ────────────────────────────
CREATE TABLE IF NOT EXISTS sessions (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT          NOT NULL,
  token       VARCHAR(128) NOT NULL UNIQUE,
  ip_address  VARCHAR(45),
  user_agent  VARCHAR(255),
  expires_at  DATETIME     NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ── 3. TRANSACTIONS ─────────────────────────────────────────
CREATE TABLE IF NOT EXISTS transactions (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       INT           NOT NULL,
  ref           VARCHAR(30)   NOT NULL UNIQUE,
  type          ENUM('deposit','send','withdraw','save') NOT NULL,
  provider      VARCHAR(30)   NOT NULL,
  amount        DECIMAL(15,2) NOT NULL,
  fee           DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  net           DECIMAL(15,2) NOT NULL,
  recipient     VARCHAR(100),
  phone         VARCHAR(20),
  note          VARCHAR(255),
  momo_ref      VARCHAR(100),          -- MTN/Airtel reference ID
  status        ENUM('pending','success','failed') NOT NULL DEFAULT 'pending',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ── 4. SAVINGS GOALS ────────────────────────────────────────
CREATE TABLE IF NOT EXISTS savings_goals (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT           NOT NULL,
  name        VARCHAR(100)  NOT NULL,
  emoji       VARCHAR(10)   NOT NULL DEFAULT '🏦',
  target      DECIMAL(15,2) NOT NULL,
  saved       DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  deadline    DATE,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ── 5. EXPENSES ─────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS expenses (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT           NOT NULL,
  description VARCHAR(200)  NOT NULL,
  amount      DECIMAL(15,2) NOT NULL,
  category    VARCHAR(50)   NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ── 6. BADGES ───────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS badges (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT         NOT NULL,
  badge_id   VARCHAR(50) NOT NULL,
  earned_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY unique_badge (user_id, badge_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ── 7. LESSONS COMPLETED ────────────────────────────────────
CREATE TABLE IF NOT EXISTS lessons_read (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  lesson_index INT NOT NULL,
  completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY unique_lesson (user_id, lesson_index),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ── INDEXES for speed ────────────────────────────────────────
CREATE INDEX idx_transactions_user    ON transactions(user_id);
CREATE INDEX idx_transactions_created ON transactions(created_at);
CREATE INDEX idx_sessions_token       ON sessions(token);
CREATE INDEX idx_sessions_expires     ON sessions(expires_at);

-- ── DEMO USER (password: uganda123 | PIN: 1234) ──────────────
-- You can delete this row after testing
INSERT IGNORE INTO users
  (first_name, last_name, phone, nin, password_hash, pin_hash,
   account_number, wallet_balance, total_in)
VALUES (
  'Amara', 'Nakato',
  '0701234567',
  'CM9001234567XXXX',
  '$2y$12$abcdefghijklmnopqrstuuVGZQZ8Ry6KlMnOpQrStUvWxYz012345',  -- placeholder, replaced on first login
  '$2y$12$abcdefghijklmnopqrstuuVGZQZ8Ry6KlMnOpQrStUvWxYz012345',  -- placeholder
  'FG1234567',
  650000.00,
  650000.00
);
