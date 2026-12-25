CREATE TABLE IF NOT EXISTS golf_install_state (
 id TINYINT PRIMARY KEY,
 completed TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS admin_users (
 id INT NOT NULL PRIMARY KEY,
 username VARCHAR(80) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 failed_attempts INT NOT NULL DEFAULT 0,
 locked_until DATETIME DEFAULT NULL
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS golfers (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 first_name VARCHAR(50) NOT NULL,
 last_name VARCHAR(50) NOT NULL,
 email VARCHAR(254) NOT NULL DEFAULT '',
 phone VARCHAR(30) DEFAULT NULL,
 dupont_tee VARCHAR(20) DEFAULT NULL,
 nemours_tee VARCHAR(20) DEFAULT NULL,
 active TINYINT(1) DEFAULT 1
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS tees (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 course VARCHAR(20) NOT NULL,
 tee_name VARCHAR(20) NOT NULL,
 UNIQUE KEY uniq_course_tee(course,tee_name)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS events (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 play_date DATE NOT NULL,
 course VARCHAR(20) NOT NULL,
 game_type VARCHAR(20) NOT NULL DEFAULT 'stableford',
 ctp_played TINYINT(1) NOT NULL DEFAULT 1,
 notes VARCHAR(255) DEFAULT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 scoring_version TINYINT UNSIGNED NOT NULL DEFAULT 2,
 finalized TINYINT(1) NOT NULL DEFAULT 0,
 score_revision INT UNSIGNED NOT NULL DEFAULT 0,
 KEY idx_event_date(play_date,id),
 UNIQUE KEY uniq_round_date_course(play_date,course)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS event_teams (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 event_id INT NOT NULL,
 team_number INT NOT NULL,
 emailed TINYINT(1) DEFAULT 0,
 submission_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
 submitted_at DATETIME DEFAULT NULL,
 ctp_nominations JSON DEFAULT NULL,
 UNIQUE KEY uniq_event_team(event_id,team_number),
 UNIQUE KEY uniq_submission_token(submission_token),
 FOREIGN KEY(event_id) REFERENCES events(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS event_team_players (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 event_team_id INT NOT NULL,
 golfer_id INT NOT NULL,
 holes VARCHAR(2) NOT NULL DEFAULT '18',
 quota_18 DECIMAL(6,2) DEFAULT NULL,
 tee_used VARCHAR(20) DEFAULT NULL,
 quota DECIMAL(6,2) DEFAULT NULL,
 points DECIMAL(6,2) DEFAULT NULL,
 net DECIMAL(6,2) DEFAULT NULL,
 medal INT DEFAULT 0,
 birdies VARCHAR(50) NOT NULL DEFAULT '0',
 ctp_paid TINYINT(1) DEFAULT 0,
 fee DECIMAL(6,2) NOT NULL DEFAULT 0.00,
 UNIQUE KEY uniq_team_golfer(event_team_id,golfer_id),
 FOREIGN KEY(event_team_id) REFERENCES event_teams(id) ON DELETE CASCADE,
 FOREIGN KEY(golfer_id) REFERENCES golfers(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS event_team_scramble_scores (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 event_team_id INT NOT NULL UNIQUE,
 front_score INT DEFAULT NULL,
 back_score INT DEFAULT NULL,
 overall_score INT DEFAULT NULL,
 front_to_par DECIMAL(6,2) DEFAULT NULL,
 back_to_par DECIMAL(6,2) DEFAULT NULL,
 overall_to_par DECIMAL(6,2) DEFAULT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(event_team_id) REFERENCES event_teams(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ctp_winners (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 event_id INT NOT NULL,
 hole_number INT NOT NULL,
 golfer_id INT DEFAULT NULL,
 prize DECIMAL(6,2) DEFAULT 1.00,
 UNIQUE KEY uniq_event_hole(event_id,hole_number),
 FOREIGN KEY(event_id) REFERENCES events(id) ON DELETE CASCADE,
 FOREIGN KEY(golfer_id) REFERENCES golfers(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS winnings (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 event_id INT NOT NULL,
 golfer_id INT NOT NULL,
 amount DECIMAL(7,2) NOT NULL DEFAULT 0.00,
 FOREIGN KEY(event_id) REFERENCES events(id),
 FOREIGN KEY(golfer_id) REFERENCES golfers(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS golfer_event_totals (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 event_id INT NOT NULL,
 golfer_id INT NOT NULL,
 total_winnings DECIMAL(9,2) NOT NULL DEFAULT 0.00,
 notes VARCHAR(255) DEFAULT NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uniq_event_golfer_total(event_id,golfer_id),
 KEY idx_golfer_event_totals_golfer(golfer_id),
 FOREIGN KEY(event_id) REFERENCES events(id) ON DELETE CASCADE,
 FOREIGN KEY(golfer_id) REFERENCES golfers(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS golfer_audited_totals (
 golfer_id INT NOT NULL PRIMARY KEY,
 audited_total DECIMAL(9,2) NOT NULL DEFAULT 0.00,
 source_note VARCHAR(255) DEFAULT NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY(golfer_id) REFERENCES golfers(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS season_reset_balances (
 event_id INT NOT NULL,
 golfer_id INT NOT NULL,
 closing_balance DECIMAL(9,2) NOT NULL,
 PRIMARY KEY(event_id,golfer_id),
 FOREIGN KEY(event_id) REFERENCES events(id),
 FOREIGN KEY(golfer_id) REFERENCES golfers(id)
) ENGINE=InnoDB;
CREATE OR REPLACE SQL SECURITY INVOKER VIEW golfer_current_totals AS
 SELECT g.id AS golfer_id,CONCAT(g.first_name,' ',g.last_name) AS golfer_name,
 COALESCE((SELECT gt.total_winnings FROM golfer_event_totals gt JOIN events e ON e.id=gt.event_id WHERE gt.golfer_id=g.id AND e.finalized=1 ORDER BY e.play_date DESC,e.id DESC,gt.id DESC LIMIT 1),0.00) AS total_winnings
 FROM golfers g;
CREATE OR REPLACE SQL SECURITY INVOKER VIEW golfer_winnings_totals AS
 SELECT g.id AS golfer_id,CONCAT(g.first_name,' ',g.last_name) AS golfer_name,COALESCE(SUM(w.amount),0.00) AS total_winnings
 FROM golfers g LEFT JOIN winnings w ON w.golfer_id=g.id GROUP BY g.id,g.first_name,g.last_name;
CREATE OR REPLACE SQL SECURITY INVOKER VIEW winnings_detail AS
 SELECT w.id,w.event_id,e.play_date,e.course,w.golfer_id,CONCAT(g.first_name,' ',g.last_name) AS golfer_name,w.amount,e.notes
 FROM winnings w JOIN events e ON e.id=w.event_id JOIN golfers g ON g.id=w.golfer_id;
