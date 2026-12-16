-- =====================================================================
-- TOURS / IATA Quiz Platform - Complete Test Database
-- =====================================================================
-- Target: MySQL 5.7+ / MariaDB 10.4+ (XAMPP default: root / empty password)
-- Database name: `airlines`
--
-- WARNING: This script DROPS and RECREATES the listed tables in `airlines`.
--          Make a backup first if you have data you want to keep.
--
-- Import from project root (PowerShell):
--   Get-Content .\database\airlines_test.sql -Raw | & 'F:\XAMPP\mysql\bin\mysql.exe' -u root --default-character-set=utf8mb4
--
-- Or from cmd.exe:
--   F:\XAMPP\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 < database\airlines_test.sql
--
-- Or import through phpMyAdmin -> Import.
--
-- ---------------------------------------------------------------------
-- TEST LOGIN CREDENTIALS
-- ---------------------------------------------------------------------
--   Super Admin (redirects to super_admin.php)
--     Account ID: SA-001        Password: super123
--
--   Instructor 1 (redirects to admin.php; teaches BSIT-3A / BSIT-3B)
--     Account ID: INS-001       Password: admin123
--
--   Instructor 2 (redirects to admin.php; teaches BSA-2A)
--     Account ID: INS-002       Password: admin123
--
--   Students (redirect to index.php; password for ALL seeded students)
--     Account ID: STU-2024-001  Password: student123   (BSIT-3A, INS-001)
--     Account ID: STU-2024-002  Password: student123   (BSIT-3A, INS-001)
--     Account ID: STU-2024-003  Password: student123   (BSIT-3A, INS-001)
--     Account ID: STU-2024-004  Password: student123   (BSIT-3A, INS-001)
--     Account ID: STU-2024-005  Password: student123   (BSIT-3B, INS-001)
--     Account ID: STU-2024-006  Password: student123   (BSIT-3B, INS-001)
--     Account ID: STU-2024-007  Password: student123   (BSIT-3B, INS-001)
--     Account ID: STU-2024-008  Password: student123   (BSA-2A,  INS-002)
--     Account ID: STU-2024-009  Password: student123   (BSA-2A,  INS-002)
--     Account ID: STU-2024-010  Password: student123   (BSA-2A,  INS-002)
--
-- Seeded passwords are bcrypt hashes (password_hash / PASSWORD_DEFAULT),
-- compatible with login.php, Ad_log.php and students_edit.php.
-- Student birthdays are stored as YYYY-MM-DD, so the "Reset password to
-- birthday" feature in students.php / super_admin.php can also be tested.
--
-- ---------------------------------------------------------------------
-- SEEDED SCENARIOS
-- ---------------------------------------------------------------------
--   Quiz 1 (INS-001, BSIT-3A): ONE-WAY, code-airport, 2 matching + 1 mismatched submission
--   Quiz 2 (INS-001, BSIT-3A): ROUND-TRIP, airport-code (airport labels stored), 1 submission
--   Quiz 3 (INS-001, BSIT-3A,BSIT-3B): MULTI-CITY (3 legs), 1 submission
--   Quiz 4 (INS-001, BSIT-3A): ONE-WAY with passenger assistance, 0 submissions
--   Quiz 5 (INS-002, BSA-2A): ONE-WAY, 1 submission
--   Quiz 6 (INS-001, BSIT-3B): ROUND-TRIP, 1 submission
--   Quiz 7 (SA-001, BSIT-3A): ONE-WAY created by the super admin, 0 submissions
-- =====================================================================

SET NAMES utf8mb4;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS `airlines`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE `airlines`;

-- Drop in dependency-safe order
DROP TABLE IF EXISTS `submissions`;
DROP TABLE IF EXISTS `submitted_flights`;
DROP TABLE IF EXISTS `quiz_items`;
DROP TABLE IF EXISTS `quizzes`;
DROP TABLE IF EXISTS `airports`;
DROP TABLE IF EXISTS `students`;
DROP TABLE IF EXISTS `admins`;
DROP TABLE IF EXISTS `accounts`;

-- =====================================================================
-- SCHEMA
-- =====================================================================

-- ---------------------------------------------------------------------
-- accounts (students; login.php checks this table BEFORE admins)
-- NOTE: Admin / Super Admin account IDs must NOT exist here, otherwise
--       login.php authenticates them as students (accounts => student).
-- ---------------------------------------------------------------------
CREATE TABLE `accounts` (
  `acc_id`     VARCHAR(64)  NOT NULL,
  `acc_name`   VARCHAR(150) NOT NULL DEFAULT '',
  `password`   VARCHAR(255) NOT NULL DEFAULT '',
  `acc_role`   VARCHAR(32)  NOT NULL DEFAULT 'student',
  `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`acc_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- admins (instructors + super admin)
-- ---------------------------------------------------------------------
CREATE TABLE `admins` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `acc_id`        VARCHAR(64)  NOT NULL,
  `name`          VARCHAR(150) NOT NULL DEFAULT '',
  `role`          VARCHAR(32)  NOT NULL DEFAULT 'admin',
  `avatar`        VARCHAR(255) DEFAULT NULL,
  `password_hash` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admins_acc_id` (`acc_id`),
  KEY `idx_admins_role` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- students (student_id matches accounts.acc_id)
-- ---------------------------------------------------------------------
CREATE TABLE `students` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `student_id`  VARCHAR(64)  NOT NULL DEFAULT '',
  `last_name`   VARCHAR(100) NOT NULL DEFAULT '',
  `first_name`  VARCHAR(100) NOT NULL DEFAULT '',
  `middle_name` VARCHAR(100) NOT NULL DEFAULT '',
  `suffix`      VARCHAR(20)  NOT NULL DEFAULT '',
  `section`     VARCHAR(100) DEFAULT NULL,
  `avatar`      VARCHAR(255) DEFAULT NULL,
  `birthday`    DATE         DEFAULT NULL,
  `sex`         CHAR(1)      DEFAULT NULL,
  `teacher_id`  VARCHAR(64)  DEFAULT NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_students_student_id` (`student_id`),
  KEY `idx_students_teacher` (`teacher_id`),
  KEY `idx_students_section` (`section`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- airports (IATA autocomplete + reference mapping)
-- ---------------------------------------------------------------------
CREATE TABLE `airports` (
  `IATACode`      VARCHAR(3)   NOT NULL,
  `AirportName`   VARCHAR(255) NOT NULL DEFAULT '',
  `City`          VARCHAR(120) NOT NULL DEFAULT '',
  `CountryRegion` VARCHAR(120) NOT NULL DEFAULT '',
  PRIMARY KEY (`IATACode`),
  KEY `idx_airports_city` (`City`),
  KEY `idx_airports_country` (`CountryRegion`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- quizzes
-- Both `section` (used by takequiz.php / save_quiz.php) and legacy
-- `from` (read by ticket.php / quizmaker.php) are present.
-- ---------------------------------------------------------------------
CREATE TABLE `quizzes` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `public_id`     VARCHAR(32)  DEFAULT NULL,
  `title`         VARCHAR(255) NOT NULL DEFAULT 'Untitled Quiz',
  `section`       VARCHAR(255) DEFAULT NULL,
  `from`          VARCHAR(255) DEFAULT NULL,
  `to`            VARCHAR(255) DEFAULT NULL,
  `quiz_code`     VARCHAR(32)  NOT NULL DEFAULT '',
  `duration`      INT          NOT NULL DEFAULT 0,
  `num_questions` INT          NOT NULL DEFAULT 0,
  `input_type`    VARCHAR(32)  NOT NULL DEFAULT 'code-airport',
  `created_by`    VARCHAR(64)  DEFAULT NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_quizzes_public_id` (`public_id`),
  KEY `idx_quizzes_section` (`section`),
  KEY `idx_quizzes_created_by` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- quiz_items (reference booking prompts for each quiz)
-- For code-airport quizzes origin_iata/destination_iata hold 3-letter
-- codes; for airport-code quizzes they hold full airport labels
-- ("AIRPORT NAME - CITY - COUNTRY"), matching quizmaker behavior.
-- ---------------------------------------------------------------------
CREATE TABLE `quiz_items` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `public_id`        VARCHAR(32)  DEFAULT NULL,
  `quiz_id`          INT UNSIGNED NOT NULL,
  `item_index`       INT          NOT NULL DEFAULT 1,
  `origin_iata`      VARCHAR(255) NOT NULL DEFAULT '',
  `destination_iata` VARCHAR(255) NOT NULL DEFAULT '',
  `adults`           INT          NOT NULL DEFAULT 1,
  `children`         INT          NOT NULL DEFAULT 0,
  `infants`          INT          NOT NULL DEFAULT 0,
  `flight_type`      VARCHAR(20)  NOT NULL DEFAULT 'ONE-WAY',
  `departure_date`   VARCHAR(20)  NOT NULL DEFAULT '',
  `return_date`      VARCHAR(20)  NOT NULL DEFAULT '',
  `flight_number`    VARCHAR(32)  NOT NULL DEFAULT '',
  `seats`            VARCHAR(100) NOT NULL DEFAULT '',
  `travel_class`     VARCHAR(50)  NOT NULL DEFAULT 'ECONOMY',
  `legs_json`        TEXT         NULL,
  `assistance_json`  TEXT         NULL,
  PRIMARY KEY (`id`),
  KEY `idx_quiz_items_quiz` (`quiz_id`, `item_index`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- submitted_flights (student booking submissions)
-- ---------------------------------------------------------------------
CREATE TABLE `submitted_flights` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `public_id`       VARCHAR(32)  DEFAULT NULL,
  `quiz_id`         INT UNSIGNED NOT NULL DEFAULT 0,
  `acc_id`          VARCHAR(64)  NOT NULL DEFAULT '',
  `adults`          INT          NOT NULL DEFAULT 0,
  `children`        INT          NOT NULL DEFAULT 0,
  `infants`         INT          NOT NULL DEFAULT 0,
  `flight_type`     VARCHAR(20)  NOT NULL DEFAULT 'ONE-WAY',
  `origin`          VARCHAR(255) NOT NULL DEFAULT '',
  `destination`     VARCHAR(255) NOT NULL DEFAULT '',
  `departure`       VARCHAR(20)  NOT NULL DEFAULT '',
  `return_date`     VARCHAR(20)  NOT NULL DEFAULT '',
  `flight_number`   VARCHAR(32)  NOT NULL DEFAULT '',
  `seat_number`     VARCHAR(120) NOT NULL DEFAULT '',
  `travel_class`    VARCHAR(100) NOT NULL DEFAULT '',
  `legs_json`       TEXT         NULL,
  `assistance_json` TEXT         NULL,
  `submitted_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_submitted_public_id` (`public_id`),
  KEY `idx_sf_quiz_acc` (`quiz_id`, `acc_id`),
  KEY `idx_sf_acc` (`acc_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- submissions (read by quiz_report.php)
-- ---------------------------------------------------------------------
CREATE TABLE `submissions` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `quiz_id`    INT UNSIGNED NOT NULL DEFAULT 0,
  `student_id` VARCHAR(64)  NOT NULL DEFAULT '',
  `answers`    TEXT         NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_submissions_quiz_student` (`quiz_id`, `student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- SEED DATA
-- =====================================================================

-- ---------------------------------------------------------------------
-- ADMINS
-- bcrypt hashes generated with PHP password_hash(..., PASSWORD_DEFAULT)
--   super123 -> $2y$10$R.l.lQFkSJh94oGfmfKEm.n.MUtTMJQB3mLd6yBLfFxp0rnO53HKq
--   admin123 -> $2y$10$rEiDL5kko./UF2Q0LbxY4O4Wnr1.1ZwnNAlwByt0pCyUkA44Ivdi.
-- ---------------------------------------------------------------------
INSERT INTO `admins` (`id`, `acc_id`, `name`, `role`, `avatar`, `password_hash`) VALUES
(1, 'SA-001',  'Dr. Elena Reyes',   'super_admin', NULL, '$2y$10$R.l.lQFkSJh94oGfmfKEm.n.MUtTMJQB3mLd6yBLfFxp0rnO53HKq'),
(2, 'INS-001', 'Prof. Miguel Santos', 'admin',       NULL, '$2y$10$rEiDL5kko./UF2Q0LbxY4O4Wnr1.1ZwnNAlwByt0pCyUkA44Ivdi.'),
(3, 'INS-002', 'Ms. Andrea Cruz',     'admin',       NULL, '$2y$10$rEiDL5kko./UF2Q0LbxY4O4Wnr1.1ZwnNAlwByt0pCyUkA44Ivdi.');

-- ---------------------------------------------------------------------
-- ACCOUNTS + STUDENTS
-- student123 -> $2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu
-- ---------------------------------------------------------------------
INSERT INTO `accounts` (`acc_id`, `acc_name`, `password`, `acc_role`) VALUES
('STU-2024-001', 'Juan Cruz',        '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student'),
('STU-2024-002', 'Maria Reyes',      '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student'),
('STU-2024-003', 'Jose Garcia',      '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student'),
('STU-2024-004', 'Ana Mendoza',      '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student'),
('STU-2024-005', 'Carlo Torres',     '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student'),
('STU-2024-006', 'Sofia Aquino',     '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student'),
('STU-2024-007', 'Liam Navarro',     '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student'),
('STU-2024-008', 'Angela Dela Cruz', '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student'),
('STU-2024-009', 'Miguel Ramos',     '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student'),
('STU-2024-010', 'Isabella Flores',  '$2y$10$LTD8JSKM2/0fNlFxICP8E.Zf2gi8/NVETva/0R2xvl1CpHJjymRzu', 'student');

INSERT INTO `students`
(`id`, `student_id`, `last_name`, `first_name`, `middle_name`, `suffix`, `section`, `avatar`, `birthday`, `sex`, `teacher_id`, `created_at`, `updated_at`) VALUES
(1,  'STU-2024-001', 'Cruz',      'Juan',     'Santos',     '', 'BSIT-3A', NULL, '2004-03-15', 'M', 'INS-001', '2026-01-02 08:00:00', '2026-01-02 08:00:00'),
(2,  'STU-2024-002', 'Reyes',     'Maria',    'Lopez',      '', 'BSIT-3A', NULL, '2003-08-22', 'F', 'INS-001', '2026-01-02 08:00:00', '2026-01-02 08:00:00'),
(3,  'STU-2024-003', 'Garcia',    'Jose',     'Ramos',      '', 'BSIT-3A', NULL, '2004-01-10', 'M', 'INS-001', '2026-01-02 08:00:00', '2026-01-02 08:00:00'),
(4,  'STU-2024-004', 'Mendoza',   'Ana',      'Flores',     '', 'BSIT-3A', NULL, '2004-06-05', 'F', 'INS-001', '2026-01-02 08:00:00', '2026-01-02 08:00:00'),
(5,  'STU-2024-005', 'Torres',    'Carlo',    'Bautista',   '', 'BSIT-3B', NULL, '2003-11-30', 'M', 'INS-001', '2026-01-02 08:00:00', '2026-01-02 08:00:00'),
(6,  'STU-2024-006', 'Aquino',    'Sofia',    'Villanueva', '', 'BSIT-3B', NULL, '2004-02-14', 'F', 'INS-001', '2026-01-02 08:00:00', '2026-01-02 08:00:00'),
(7,  'STU-2024-007', 'Navarro',   'Liam',     'Domingo',    '', 'BSIT-3B', NULL, '2004-04-25', 'M', 'INS-001', '2026-01-02 08:00:00', '2026-01-02 08:00:00'),
(8,  'STU-2024-008', 'Dela Cruz', 'Angela',   'Mercado',    '', 'BSA-2A',  NULL, '2005-05-12', 'F', 'INS-002', '2026-01-02 08:00:00', '2026-01-02 08:00:00'),
(9,  'STU-2024-009', 'Ramos',     'Miguel',   'Castillo',   '', 'BSA-2A',  NULL, '2005-09-03', 'M', 'INS-002', '2026-01-02 08:00:00', '2026-01-02 08:00:00'),
(10, 'STU-2024-010', 'Flores',    'Isabella', 'Gonzales',   '', 'BSA-2A',  NULL, '2005-12-18', 'F', 'INS-002', '2026-01-02 08:00:00', '2026-01-02 08:00:00');

-- ---------------------------------------------------------------------
-- AIRPORTS
-- ---------------------------------------------------------------------
INSERT INTO `airports` (`IATACode`, `AirportName`, `City`, `CountryRegion`) VALUES
('MNL', 'Ninoy Aquino International Airport',          'Manila',          'Philippines'),
('CEB', 'Mactan-Cebu International Airport',           'Cebu',            'Philippines'),
('DVO', 'Francisco Bangoy International Airport',      'Davao',           'Philippines'),
('ILO', 'Iloilo International Airport',                'Iloilo',          'Philippines'),
('BCD', 'Bacolod-Silay International Airport',         'Bacolod',         'Philippines'),
('CGY', 'Laguindingan Airport',                        'Cagayan de Oro',  'Philippines'),
('ZAM', 'Zamboanga International Airport',             'Zamboanga',       'Philippines'),
('DGT', 'Sibulan Airport',                             'Dumaguete',       'Philippines'),
('KLO', 'Kalibo International Airport',                'Kalibo',          'Philippines'),
('MPH', 'Godofredo P. Ramos Airport',                  'Malay',           'Philippines'),
('PPS', 'Puerto Princesa International Airport',       'Puerto Princesa', 'Philippines'),
('TAC', 'Daniel Z. Romualdez Airport',                 'Tacloban',        'Philippines'),
('CRK', 'Clark International Airport',                 'Angeles',         'Philippines'),
('USU', 'Francisco B. Reyes Airport',                  'Coron',           'Philippines'),
('TAG', 'Panglao Island International Airport',        'Panglao',         'Philippines'),
('SIN', 'Changi Airport',                              'Singapore',       'Singapore'),
('NRT', 'Narita International Airport',                'Tokyo',           'Japan'),
('HND', 'Haneda Airport',                              'Tokyo',           'Japan'),
('KIX', 'Kansai International Airport',                'Osaka',           'Japan'),
('HKG', 'Hong Kong International Airport',             'Hong Kong',       'Hong Kong'),
('BKK', 'Suvarnabhumi Airport',                        'Bangkok',         'Thailand'),
('DMK', 'Don Mueang International Airport',            'Bangkok',         'Thailand'),
('SGN', 'Tan Son Nhat International Airport',          'Ho Chi Minh City','Vietnam'),
('HAN', 'Noi Bai International Airport',               'Hanoi',           'Vietnam'),
('KUL', 'Kuala Lumpur International Airport',          'Kuala Lumpur',    'Malaysia'),
('ICN', 'Incheon International Airport',               'Seoul',           'South Korea'),
('GMP', 'Gimpo International Airport',                 'Seoul',           'South Korea'),
('TPE', 'Taiwan Taoyuan International Airport',        'Taipei',          'Taiwan'),
('DPS', 'Ngurah Rai International Airport',            'Denpasar',        'Indonesia'),
('CGK', 'Soekarno-Hatta International Airport',        'Jakarta',         'Indonesia'),
('PVG', 'Shanghai Pudong International Airport',       'Shanghai',        'China'),
('PEK', 'Beijing Capital International Airport',       'Beijing',         'China'),
('DEL', 'Indira Gandhi International Airport',         'Delhi',           'India'),
('BOM', 'Chhatrapati Shivaji Maharaj International Airport', 'Mumbai',    'India'),
('DXB', 'Dubai International Airport',                 'Dubai',           'United Arab Emirates'),
('DOH', 'Hamad International Airport',                 'Doha',            'Qatar'),
('LHR', 'Heathrow Airport',                            'London',          'United Kingdom'),
('CDG', 'Charles de Gaulle Airport',                   'Paris',           'France'),
('FRA', 'Frankfurt Airport',                           'Frankfurt',       'Germany'),
('AMS', 'Amsterdam Airport Schiphol',                  'Amsterdam',       'Netherlands'),
('LAX', 'Los Angeles International Airport',           'Los Angeles',     'United States'),
('JFK', 'John F. Kennedy International Airport',       'New York',        'United States'),
('SFO', 'San Francisco International Airport',         'San Francisco',   'United States'),
('SYD', 'Sydney Kingsford Smith Airport',              'Sydney',          'Australia'),
('MEL', 'Melbourne Airport',                           'Melbourne',       'Australia'),
('AKL', 'Auckland Airport',                            'Auckland',        'New Zealand');

-- ---------------------------------------------------------------------
-- QUIZZES
-- ---------------------------------------------------------------------
INSERT INTO `quizzes`
(`id`, `public_id`, `title`, `section`, `from`, `to`, `quiz_code`, `duration`, `num_questions`, `input_type`, `created_by`, `created_at`) VALUES
(1, 'QZ7A1B2C3D4E', 'Practice Quiz 1 - Manila to Singapore (One-Way)',            'BSIT-3A',          'BSIT-3A',          'Students',          'QZ-MNL-SIN',      15, 1, 'code-airport', 'INS-001', '2026-01-05 08:00:00'),
(2, 'QZ2B3C4D5E6F', 'Practice Quiz 2 - Manila to Tokyo Round-Trip',              'BSIT-3A',          'BSIT-3A',          'Students',          'QZ-MNL-NRT',      20, 1, 'airport-code','INS-001', '2026-01-06 08:00:00'),
(3, 'QZ3C4D5E6F7G', 'Practice Quiz 3 - Manila-Bangkok-Ho Chi Minh Multi-City',   'BSIT-3A,BSIT-3B',  'BSIT-3A,BSIT-3B',  'BSIT-3A, BSIT-3B',  'QZ-MNL-BKK-SGN',  25, 1, 'code-airport', 'INS-001', '2026-01-07 08:00:00'),
(4, 'QZ4D5E6F7G8H', 'Practice Quiz 4 - Cebu to Hong Kong with Special Assistance','BSIT-3A',         'BSIT-3A',          'Students',          'QZ-CEB-HKG',      20, 1, 'code-airport', 'INS-001', '2026-01-08 08:00:00'),
(5, 'QZ5E6F7G8H9I', 'Accounting Quiz 1 - Manila to Dubai (One-Way)',             'BSA-2A',           'BSA-2A',           'BSA-2A',            'QZ-MNL-DXB',      15, 1, 'code-airport', 'INS-002', '2026-01-09 08:00:00'),
(6, 'QZ6F7G8H9I0J', 'Practice Quiz 5 - Davao to Seoul Round-Trip',               'BSIT-3B',          'BSIT-3B',          'BSIT-3B',           'QZ-DVO-ICN',      20, 1, 'code-airport', 'INS-001', '2026-01-10 08:00:00'),
(7, 'QZ7G8H9I0J1K', 'Final Exam - Manila to Hong Kong (One-Way)',                'BSIT-3A',          'BSIT-3A',          'BSIT-3A',           'QZ-FINAL-MNL-HKG',30, 1, 'code-airport', 'SA-001',  '2026-01-11 08:00:00');

-- ---------------------------------------------------------------------
-- QUIZ ITEMS
-- Note: JSON strings are written as single-quoted SQL strings.
-- ---------------------------------------------------------------------
INSERT INTO `quiz_items`
(`id`, `public_id`, `quiz_id`, `item_index`, `origin_iata`, `destination_iata`, `adults`, `children`, `infants`, `flight_type`, `departure_date`, `return_date`, `flight_number`, `seats`, `travel_class`, `legs_json`, `assistance_json`) VALUES
-- Q1: code-airport one-way MNL -> SIN
(1, 'IT1A2B3C4D', 1, 1, 'MNL', 'SIN', 1, 0, 0, 'ONE-WAY', '2026-02-10', '', 'PR-507', '12A', 'ECONOMY',
 '[{"origin":"MNL","destination":"SIN","date":"2026-02-10"}]', NULL),

-- Q2: airport-code round-trip (labels stored, as quizmaker does for airport-code)
(2, 'IT2B3C4D5E', 2, 1,
 'NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES',
 'NARITA INTERNATIONAL AIRPORT - TOKYO - JAPAN',
 2, 0, 0, 'ROUND-TRIP', '2026-03-12', '2026-03-19', 'PR-428', '3C, 3D', 'BUSINESS',
 '[{"origin":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","destination":"NARITA INTERNATIONAL AIRPORT - TOKYO - JAPAN","date":"2026-03-12"},{"origin":"NARITA INTERNATIONAL AIRPORT - TOKYO - JAPAN","destination":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","date":"2026-03-19"}]', NULL),

-- Q3: code-airport multi-city MNL -> BKK -> SGN -> HAN
(3, 'IT3C4D5E6F', 3, 1, 'MNL', 'HAN', 2, 1, 0, 'MULTI-CITY', '2026-04-05', '2026-04-14', 'PR-730', '18A, 18B, 18C', 'PREMIUM',
 '[{"origin":"MNL","destination":"BKK","date":"2026-04-05"},{"origin":"BKK","destination":"SGN","date":"2026-04-09"},{"origin":"SGN","destination":"HAN","date":"2026-04-14"}]', NULL),

-- Q4: code-airport one-way CEB -> HKG with wheelchair assistance for passenger 2
(4, 'IT4D5E6F7G', 4, 1, 'CEB', 'HKG', 3, 0, 0, 'ONE-WAY', '2026-05-20', '', 'CX-922', '21A, 21B, 21C', 'ECONOMY',
 '[{"origin":"CEB","destination":"HKG","date":"2026-05-20"}]',
 '[{"passenger":2,"type":"Wheelchair Assistance"}]'),

-- Q5: code-airport one-way MNL -> DXB (INS-002 / BSA-2A)
(5, 'IT5E6F7G8H', 5, 1, 'MNL', 'DXB', 1, 0, 0, 'ONE-WAY', '2026-06-02', '', 'EK-335', '32F', 'ECONOMY',
 '[{"origin":"MNL","destination":"DXB","date":"2026-06-02"}]', NULL),

-- Q6: code-airport round-trip DVO -> ICN -> DVO
(6, 'IT6F7G8H9I', 6, 1, 'DVO', 'ICN', 1, 0, 0, 'ROUND-TRIP', '2026-07-10', '2026-07-17', '5J-188', '14F', 'ECONOMY',
 '[{"origin":"DVO","destination":"ICN","date":"2026-07-10"},{"origin":"ICN","destination":"DVO","date":"2026-07-17"}]', NULL),

-- Q7: code-airport one-way MNL -> HKG (created by SA-001)
(7, 'IT7G8H9I0J', 7, 1, 'MNL', 'HKG', 1, 0, 0, 'ONE-WAY', '2026-08-05', '', 'CX-904', '45K', 'ECONOMY',
 '[{"origin":"MNL","destination":"HKG","date":"2026-08-05"}]', NULL);

-- ---------------------------------------------------------------------
-- SUBMITTED FLIGHTS
-- For code-airport quizzes, student answers are airport labels (matching
-- the reference label format "AIRPORT NAME - CITY - COUNTRY") so that
-- submissions.php marks them as MATCH.
-- For airport-code quizzes, student answers are 3-letter IATA codes.
-- ---------------------------------------------------------------------
INSERT INTO `submitted_flights`
(`id`, `public_id`, `quiz_id`, `acc_id`, `adults`, `children`, `infants`, `flight_type`, `origin`, `destination`, `departure`, `return_date`, `flight_number`, `seat_number`, `travel_class`, `legs_json`, `assistance_json`, `submitted_at`) VALUES
-- Q1 / STU-2024-001: MATCH
(1, 'BK7A1B2C3D4', 1, 'STU-2024-001', 1, 0, 0, 'ONE-WAY',
 'NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES',
 'CHANGI AIRPORT - SINGAPORE - SINGAPORE',
 '2026-02-10', '', 'PR-507', '12A', 'ECONOMY',
 '[{"origin":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","destination":"CHANGI AIRPORT - SINGAPORE - SINGAPORE","date":"2026-02-10"}]',
 NULL, '2026-01-15 09:30:00'),

-- Q1 / STU-2024-002: MATCH
(2, 'BK7A1B2C3D5', 1, 'STU-2024-002', 1, 0, 0, 'ONE-WAY',
 'NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES',
 'CHANGI AIRPORT - SINGAPORE - SINGAPORE',
 '2026-02-10', '', 'PR-507', '14C', 'ECONOMY',
 '[{"origin":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","destination":"CHANGI AIRPORT - SINGAPORE - SINGAPORE","date":"2026-02-10"}]',
 NULL, '2026-01-15 10:05:00'),

-- Q1 / STU-2024-003: deliberate mismatch (adults 2 instead of 1) -> NOT MATCH
(3, 'BK7A1B2C3D6', 1, 'STU-2024-003', 2, 0, 0, 'ONE-WAY',
 'NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES',
 'CHANGI AIRPORT - SINGAPORE - SINGAPORE',
 '2026-02-11', '', 'PR-507', '20A, 20B', 'ECONOMY',
 '[{"origin":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","destination":"CHANGI AIRPORT - SINGAPORE - SINGAPORE","date":"2026-02-11"}]',
 NULL, '2026-01-15 10:45:00'),

-- Q2 / STU-2024-002: airport-code round-trip MATCH
(4, 'BK7B2C3D4E5', 2, 'STU-2024-002', 2, 0, 0, 'ROUND-TRIP',
 'MNL', 'NRT',
 '2026-03-12', '2026-03-19', 'PR-428', '3C,3D', 'BUSINESS',
 '[{"origin":"MNL","destination":"NRT","date":"2026-03-12"},{"origin":"NRT","destination":"MNL","date":"2026-03-19"}]',
 NULL, '2026-01-16 11:20:00'),

-- Q3 / STU-2024-005: multi-city MATCH
(5, 'BK7C3D4E5F6', 3, 'STU-2024-005', 2, 1, 0, 'MULTI-CITY',
 'MNL', 'HAN',
 '2026-04-05', '2026-04-14', 'PR-730', '18A,18B,18C', 'PREMIUM',
 '[{"origin":"MNL","destination":"BKK","date":"2026-04-05"},{"origin":"BKK","destination":"SGN","date":"2026-04-09"},{"origin":"SGN","destination":"HAN","date":"2026-04-14"}]',
 NULL, '2026-01-17 13:45:00'),

-- Q5 / STU-2024-008: MATCH
(6, 'BK7D4E5F6G7', 5, 'STU-2024-008', 1, 0, 0, 'ONE-WAY',
 'NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES',
 'DUBAI INTERNATIONAL AIRPORT - DUBAI - UNITED ARAB EMIRATES',
 '2026-06-02', '', 'EK-335', '32F', 'ECONOMY',
 '[{"origin":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","destination":"DUBAI INTERNATIONAL AIRPORT - DUBAI - UNITED ARAB EMIRATES","date":"2026-06-02"}]',
 NULL, '2026-01-18 14:10:00'),

-- Q6 / STU-2024-006: round-trip MATCH
(7, 'BK7E5F6G7H8', 6, 'STU-2024-006', 1, 0, 0, 'ROUND-TRIP',
 'DVO', 'ICN',
 '2026-07-10', '2026-07-17', '5J-188', '14F', 'ECONOMY',
 '[{"origin":"DVO","destination":"ICN","date":"2026-07-10"},{"origin":"ICN","destination":"DVO","date":"2026-07-17"}]',
 NULL, '2026-01-19 15:00:00');

-- ---------------------------------------------------------------------
-- SUBMISSIONS (used by quiz_report.php pie chart / recent submissions)
-- ---------------------------------------------------------------------
INSERT INTO `submissions` (`id`, `quiz_id`, `student_id`, `answers`, `created_at`) VALUES
(1, 1, 'STU-2024-001', '{"origin":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","destination":"CHANGI AIRPORT - SINGAPORE - SINGAPORE"}', '2026-01-15 09:30:00'),
(2, 1, 'STU-2024-002', '{"origin":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","destination":"CHANGI AIRPORT - SINGAPORE - SINGAPORE"}', '2026-01-15 10:05:00'),
(3, 1, 'STU-2024-003', '{"origin":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","destination":"CHANGI AIRPORT - SINGAPORE - SINGAPORE"}', '2026-01-15 10:45:00'),
(4, 2, 'STU-2024-002', '{"origin":"MNL","destination":"NRT"}', '2026-01-16 11:20:00'),
(5, 3, 'STU-2024-005', '{"legs":[{"origin":"MNL","destination":"BKK"},{"origin":"BKK","destination":"SGN"},{"origin":"SGN","destination":"HAN"}]}', '2026-01-17 13:45:00'),
(6, 5, 'STU-2024-008', '{"origin":"NINOY AQUINO INTERNATIONAL AIRPORT - MANILA - PHILIPPINES","destination":"DUBAI INTERNATIONAL AIRPORT - DUBAI - UNITED ARAB EMIRATES"}', '2026-01-18 14:10:00'),
(7, 6, 'STU-2024-006', '{"origin":"DVO","destination":"ICN"}', '2026-01-19 15:00:00');

SET FOREIGN_KEY_CHECKS = 1;

-- =====================================================================
-- Done. Quick verification queries (run manually if desired):
--   SELECT COUNT(*) FROM accounts;          -- 10
--   SELECT COUNT(*) FROM admins;            -- 3
--   SELECT COUNT(*) FROM students;          -- 10
--   SELECT COUNT(*) FROM airports;          -- 46
--   SELECT COUNT(*) FROM quizzes;           -- 7
--   SELECT COUNT(*) FROM quiz_items;        -- 7
--   SELECT COUNT(*) FROM submitted_flights; -- 7
--   SELECT COUNT(*) FROM submissions;       -- 7
-- =====================================================================
