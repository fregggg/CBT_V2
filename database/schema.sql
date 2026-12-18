-- CBT v2 database schema (MySQL 5.7+ / MariaDB 10.2+)
-- Import this into an empty database, then run database/create_admin.php
-- (or database/migrate_legacy.php to bring data across from the old system).

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS admins (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name            VARCHAR(120) NOT NULL,
  email           VARCHAR(190) NOT NULL,
  password_hash   VARCHAR(255) NOT NULL,
  role            ENUM('superadmin','admin','ict','invigilator') NOT NULL DEFAULT 'admin',
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at   DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_admins_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS candidates (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  reg_no          VARCHAR(60)  NOT NULL,
  full_name       VARCHAR(160) NOT NULL,
  email           VARCHAR(190) NULL,
  phone           VARCHAR(40)  NULL,
  program         VARCHAR(120) NULL,
  department      VARCHAR(120) NULL,
  level           VARCHAR(60)  NULL,
  semester        VARCHAR(60)  NULL,
  photo           VARCHAR(120) NULL,                  -- passport file in storage/photos
  pin_hash        VARCHAR(255) NULL,                  -- sign-in PIN (hashed); printed on PIN slips
  pin_issued_at   DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_candidates_reg (reg_no),
  KEY idx_candidates_program (program),
  KEY idx_candidates_name (full_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A sitting groups several papers written on the same occasion (e.g. Paper 1, 2 and 3).
-- Assigning a candidate to a sitting assigns every paper in it.
CREATE TABLE IF NOT EXISTS sittings (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  title        VARCHAR(200) NOT NULL,
  description  TEXT NULL,
  sequential   TINYINT(1) NOT NULL DEFAULT 1,           -- papers must be written in order
  scheduled_for DATE NULL,
  created_by   INT UNSIGNED NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exams (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  sitting_id        INT UNSIGNED NULL,
  sitting_position  INT UNSIGNED NOT NULL DEFAULT 0,
  title             VARCHAR(200) NOT NULL,
  code              VARCHAR(60)  NULL,
  instructions      TEXT NULL,
  duration_minutes  INT UNSIGNED NOT NULL DEFAULT 60,
  question_limit    INT UNSIGNED NOT NULL DEFAULT 0,    -- 0 = every question in the bank
  shuffle_questions TINYINT(1) NOT NULL DEFAULT 1,
  shuffle_options   TINYINT(1) NOT NULL DEFAULT 0,
  show_result       TINYINT(1) NOT NULL DEFAULT 0,      -- 1 = results released to candidates by the Exam Office
  results_released_at DATETIME NULL,
  results_released_by INT UNSIGNED NULL,
  proctoring        TINYINT(1) NOT NULL DEFAULT 1,      -- full screen lock-down and violation tracking
  max_violations    INT UNSIGNED NOT NULL DEFAULT 3,    -- 0 = record only
  violation_action  ENUM('warn','lock','submit') NOT NULL DEFAULT 'lock',
  webcam            TINYINT(1) NOT NULL DEFAULT 0,      -- periodic camera snapshots
  pause_offline     TINYINT(1) NOT NULL DEFAULT 1,      -- stop the clock while a candidate's computer is off
  pass_mark         DECIMAL(5,2) NOT NULL DEFAULT 50.00, -- percent
  access_code       VARCHAR(40) NULL,                   -- optional PIN announced in the hall
  starts_at         DATETIME NULL,
  ends_at           DATETIME NULL,
  status            ENUM('draft','active','closed') NOT NULL DEFAULT 'draft',
  created_by        INT UNSIGNED NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_exams_status (status),
  KEY idx_exams_sitting (sitting_id, sitting_position),
  CONSTRAINT fk_exams_sitting FOREIGN KEY (sitting_id) REFERENCES sittings(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS questions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  exam_id     INT UNSIGNED NOT NULL,
  position    INT UNSIGNED NOT NULL,
  body        TEXT NOT NULL,
  option_a    TEXT NULL,
  option_b    TEXT NULL,
  option_c    TEXT NULL,
  option_d    TEXT NULL,
  option_e    TEXT NULL,
  correct     VARCHAR(5) NOT NULL,                    -- A-E, or BONUS (everyone gets the mark)
  image       VARCHAR(120) NULL,                      -- picture file in storage/questions
  image_ref   VARCHAR(190) NULL,                      -- picture named in the question file, waiting for upload
  PRIMARY KEY (id),
  KEY idx_questions_exam (exam_id, position),
  CONSTRAINT fk_questions_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per candidate per exam. A row with status 'assigned' is an assignment
-- that has not been started yet.
CREATE TABLE IF NOT EXISTS attempts (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  exam_id         INT UNSIGNED NOT NULL,
  candidate_id    INT UNSIGNED NOT NULL,
  status          ENUM('assigned','in_progress','submitted') NOT NULL DEFAULT 'assigned',
  question_order  MEDIUMTEXT NULL,                    -- JSON array of question ids
  option_order    MEDIUMTEXT NULL,                    -- JSON {question_id: "CABD"} when options are shuffled
  started_at      DATETIME NULL,
  duration_seconds INT UNSIGNED NULL,                 -- fixed when the attempt starts
  extra_seconds   INT NOT NULL DEFAULT 0,             -- time added by an administrator
  time_used_seconds INT UNSIGNED NOT NULL DEFAULT 0,  -- exam time charged so far
  last_tick_at    DATETIME NULL,                      -- when time was last charged
  pausable        TINYINT(1) NOT NULL DEFAULT 1,      -- clock stops while the computer is off
  current_index   INT UNSIGNED NOT NULL DEFAULT 0,    -- question on screen, for resuming
  violations      INT UNSIGNED NOT NULL DEFAULT 0,
  locked_at       DATETIME NULL,                      -- paused by proctoring until an invigilator unlocks
  lock_reason     VARCHAR(255) NULL,
  snapshot_at     DATETIME NULL,
  submitted_at    DATETIME NULL,
  submit_reason   ENUM('candidate','timeout','admin','proctor','imported') NULL,
  correct_count   INT UNSIGNED NULL,
  total_count     INT UNSIGNED NULL,
  score_percent   DECIMAL(5,2) NULL,
  last_seen_at    DATETIME NULL,
  focus_losses    INT UNSIGNED NOT NULL DEFAULT 0,    -- times the candidate left the exam tab
  session_token   VARCHAR(64) NULL,                   -- only the newest login may answer
  ip_address      VARCHAR(45) NULL,
  user_agent      VARCHAR(255) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_attempt (exam_id, candidate_id),
  KEY idx_attempts_candidate (candidate_id),
  KEY idx_attempts_status (exam_id, status),
  CONSTRAINT fk_attempts_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE,
  CONSTRAINT fk_attempts_candidate FOREIGN KEY (candidate_id) REFERENCES candidates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Proctoring timeline: everything notable that happened during an attempt.
CREATE TABLE IF NOT EXISTS proctor_events (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  attempt_id  INT UNSIGNED NOT NULL,
  type        VARCHAR(40) NOT NULL,
  detail      VARCHAR(255) NULL,
  counted     TINYINT(1) NOT NULL DEFAULT 0,          -- counted as a violation
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_pe_attempt (attempt_id, id),
  CONSTRAINT fk_pe_attempt FOREIGN KEY (attempt_id) REFERENCES attempts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS answers (
  attempt_id   INT UNSIGNED NOT NULL,
  question_id  INT UNSIGNED NOT NULL,
  choice       CHAR(1) NULL,                          -- original option letter A-E
  flagged      TINYINT(1) NOT NULL DEFAULT 0,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (attempt_id, question_id),
  CONSTRAINT fk_answers_attempt FOREIGN KEY (attempt_id) REFERENCES attempts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A copy of an attempt kept when an administrator resets it.
CREATE TABLE IF NOT EXISTS attempt_archive (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  attempt_id    INT UNSIGNED NOT NULL,
  exam_id       INT UNSIGNED NOT NULL,
  candidate_id  INT UNSIGNED NOT NULL,
  snapshot      MEDIUMTEXT NOT NULL,                  -- JSON of the attempt and its answers
  reason        VARCHAR(255) NULL,
  archived_by   INT UNSIGNED NULL,
  archived_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_archive_candidate (candidate_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcements (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  exam_id     INT UNSIGNED NULL,                      -- NULL = every candidate in an exam
  message     VARCHAR(500) NOT NULL,
  level       ENUM('info','warning') NOT NULL DEFAULT 'info',
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_announcements_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_type  ENUM('admin','candidate','system') NOT NULL,
  actor_id    INT UNSIGNED NULL,
  action      VARCHAR(60) NOT NULL,
  details     VARCHAR(1000) NULL,
  ip_address  VARCHAR(45) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_time (created_at),
  KEY idx_audit_action (action, ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  name   VARCHAR(60) NOT NULL,
  value  TEXT NULL,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Final (semester) results uploaded by the Exam Office and checked by students on the result portal.
-- A batch is one result, e.g. "ND II First Semester 2025/2026". scheme: letter = letter grades only,
-- gpa4 = grade points on a 4.00 scale with GPA and CGPA. access: card = scratch card, open = matric + surname.
CREATE TABLE IF NOT EXISTS result_batches (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  title         VARCHAR(200) NOT NULL,
  session       VARCHAR(20)  NULL,                    -- e.g. 2025/2026
  semester      VARCHAR(60)  NULL,
  program       VARCHAR(120) NULL,
  level         VARCHAR(60)  NULL,
  scheme        ENUM('letter','gpa4') NOT NULL DEFAULT 'letter',
  access        ENUM('card','open') NOT NULL DEFAULT 'card',
  published     TINYINT(1) NOT NULL DEFAULT 0,        -- 1 = students can check it (ICT decides)
  published_at  DATETIME NULL,
  published_by  INT UNSIGNED NULL,
  note          VARCHAR(500) NULL,                    -- printed on every statement
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_rb_published (published, published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS result_courses (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id    INT UNSIGNED NOT NULL,
  code        VARCHAR(30)  NOT NULL,
  title       VARCHAR(200) NULL,
  units       DECIMAL(4,1) NOT NULL DEFAULT 0,        -- credit units; used only for GPA
  position    INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rc_code (batch_id, code),
  CONSTRAINT fk_rc_batch FOREIGN KEY (batch_id) REFERENCES result_batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One grade per student per course. The grade is worked out from the score when shown;
-- letter holds a grade typed in the upload when there is no score.
CREATE TABLE IF NOT EXISTS result_scores (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id    INT UNSIGNED NOT NULL,
  course_id   INT UNSIGNED NOT NULL,
  reg_no      VARCHAR(60)  NOT NULL,
  full_name   VARCHAR(160) NULL,
  score       DECIMAL(5,2) NULL,
  letter      VARCHAR(4)   NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rs (course_id, reg_no),
  KEY idx_rs_student (reg_no, batch_id),
  KEY idx_rs_batch (batch_id),
  CONSTRAINT fk_rs_batch FOREIGN KEY (batch_id) REFERENCES result_batches(id) ON DELETE CASCADE,
  CONSTRAINT fk_rs_course FOREIGN KEY (course_id) REFERENCES result_courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Scratch cards for the result portal. A card belongs to the first student who uses it
-- and can be used max_uses times. batch_id NULL = any published result.
CREATE TABLE IF NOT EXISTS scratch_cards (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  serial        VARCHAR(20)  NOT NULL,
  pin           VARCHAR(20)  NOT NULL,
  print_run     VARCHAR(60)  NULL,
  batch_id      INT UNSIGNED NULL,
  max_uses      INT UNSIGNED NOT NULL DEFAULT 5,
  uses          INT UNSIGNED NOT NULL DEFAULT 0,
  reg_no        VARCHAR(60)  NULL,
  first_used_at DATETIME NULL,
  last_used_at  DATETIME NULL,
  disabled      TINYINT(1) NOT NULL DEFAULT 0,
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_card_serial (serial),
  KEY idx_card_run (print_run),
  KEY idx_card_student (reg_no),
  CONSTRAINT fk_card_batch FOREIGN KEY (batch_id) REFERENCES result_batches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (name, value) VALUES
  ('institution_name', 'Standard College'),
  ('portal_title', 'Computer Based Test'),
  ('support_note', 'If you have a problem, raise your hand and an invigilator will assist you.'),
  ('require_pin', '1'),
  ('snapshot_days', '30'),
  ('backup_keep', '14');

SET FOREIGN_KEY_CHECKS = 1;
