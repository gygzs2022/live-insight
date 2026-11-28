-- 电商直播间访客行为数据挖掘与趋势研判系统 - MySQL 结构
-- 兼容 MySQL 5.7 / 8.0，InnoDB，utf8mb4
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------- 账号与权限
CREATE TABLE IF NOT EXISTS app_user (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(64)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  display_name  VARCHAR(64)  NOT NULL DEFAULT '',
  role          VARCHAR(16)  NOT NULL DEFAULT 'viewer',
  status        TINYINT      NOT NULL DEFAULT 1,
  must_change_password TINYINT NOT NULL DEFAULT 0,
  password_changed_at  DATETIME NULL,
  last_login_at DATETIME     NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_user_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 登录尝试（限流与审计用；定期由 bin/maintenance.php 清理）
CREATE TABLE IF NOT EXISTS login_attempt (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username   VARCHAR(64)  NOT NULL DEFAULT '',
  ip         VARCHAR(45)  NOT NULL DEFAULT '',
  ok         TINYINT      NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_attempt_user (username, created_at),
  KEY idx_attempt_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 结构版本（升级脚本据此判断是否已应用）
CREATE TABLE IF NOT EXISTS schema_version (
  version    VARCHAR(32)  NOT NULL,
  applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NULL,
  action      VARCHAR(64)  NOT NULL,
  target_type VARCHAR(32)  NOT NULL DEFAULT '',
  target_id   VARCHAR(64)  NOT NULL DEFAULT '',
  detail      TEXT NULL,
  ip          VARCHAR(64)  NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_created (created_at),
  KEY idx_audit_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------- 直播间与会话
CREATE TABLE IF NOT EXISTS live_room (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  platform     VARCHAR(16)  NOT NULL DEFAULT 'douyin',
  room_id      VARCHAR(96)  NOT NULL,
  room_name    VARCHAR(191) NOT NULL DEFAULT '',
  anchor_name  VARCHAR(96)  NOT NULL DEFAULT '',
  category     VARCHAR(64)  NOT NULL DEFAULT '',
  follow_count INT UNSIGNED NOT NULL DEFAULT 0,
  note         VARCHAR(255) NOT NULL DEFAULT '',
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_room (platform, room_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS live_session (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  room_id          INT UNSIGNED NOT NULL,
  session_no       INT UNSIGNED NOT NULL DEFAULT 1,
  title            VARCHAR(191) NOT NULL DEFAULT '',
  started_at       DATETIME     NOT NULL,
  ended_at         DATETIME     NULL,
  duration_sec     INT UNSIGNED NOT NULL DEFAULT 0,
  viewers_total    INT UNSIGNED NOT NULL DEFAULT 0,
  uv               INT UNSIGNED NOT NULL DEFAULT 0,
  peak_online      INT UNSIGNED NOT NULL DEFAULT 0,
  avg_online       INT UNSIGNED NOT NULL DEFAULT 0,
  avg_stay_sec     INT UNSIGNED NOT NULL DEFAULT 0,
  new_followers    INT UNSIGNED NOT NULL DEFAULT 0,
  likes            INT UNSIGNED NOT NULL DEFAULT 0,
  comments         INT UNSIGNED NOT NULL DEFAULT 0,
  shares           INT UNSIGNED NOT NULL DEFAULT 0,
  gift_value       DECIMAL(14,2) NOT NULL DEFAULT 0,
  order_count      INT UNSIGNED NOT NULL DEFAULT 0,
  gmv              DECIMAL(14,2) NOT NULL DEFAULT 0,
  click_count      INT UNSIGNED NOT NULL DEFAULT 0,
  conversion_rate  DECIMAL(8,4)  NOT NULL DEFAULT 0,
  click_rate       DECIMAL(8,4)  NOT NULL DEFAULT 0,
  quality_score    DECIMAL(5,2)  NOT NULL DEFAULT 0,
  order_attr_count INT           NOT NULL DEFAULT 0,
  order_attr_gmv   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  order_attr_at    DATETIME NULL,
  source           VARCHAR(24)   NOT NULL DEFAULT 'manual',
  source_ref       VARCHAR(191)  NOT NULL DEFAULT '',
  status           VARCHAR(16)   NOT NULL DEFAULT 'ready',
  data_grade       CHAR(1)       NOT NULL DEFAULT 'B',
  review_note      TEXT NULL,
  reviewed_by      INT UNSIGNED NULL,
  reviewed_at      DATETIME NULL,
  deleted_at       DATETIME NULL,
  deleted_by       INT UNSIGNED NULL,
  raw_json         MEDIUMTEXT NULL,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_session_start (room_id, started_at),
  KEY idx_session_time (started_at),
  KEY idx_session_status (status),
  KEY idx_session_deleted (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------- 分钟级事实
CREATE TABLE IF NOT EXISTS metric_fact (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id      INT UNSIGNED NOT NULL,
  minute_idx      SMALLINT UNSIGNED NOT NULL,
  ts              DATETIME NOT NULL,
  online_viewers  INT UNSIGNED NOT NULL DEFAULT 0,
  entering        INT UNSIGNED NOT NULL DEFAULT 0,
  leaving         INT UNSIGNED NOT NULL DEFAULT 0,
  product_clicks  INT UNSIGNED NOT NULL DEFAULT 0,
  orders          INT UNSIGNED NOT NULL DEFAULT 0,
  gmv             DECIMAL(12,2) NOT NULL DEFAULT 0,
  comments        INT UNSIGNED NOT NULL DEFAULT 0,
  likes           INT UNSIGNED NOT NULL DEFAULT 0,
  shares          INT UNSIGNED NOT NULL DEFAULT 0,
  followers_added INT UNSIGNED NOT NULL DEFAULT 0,
  is_filled       TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uk_fact (session_id, minute_idx),
  KEY idx_fact_session (session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS metric_processed (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id          INT UNSIGNED NOT NULL,
  minute_idx          SMALLINT UNSIGNED NOT NULL,
  ts                  DATETIME NOT NULL,
  online_raw          INT UNSIGNED NOT NULL DEFAULT 0,
  online_sm           DECIMAL(12,2) NOT NULL DEFAULT 0,
  is_filled           TINYINT NOT NULL DEFAULT 0,
  is_clipped          TINYINT NOT NULL DEFAULT 0,
  quality_flag        VARCHAR(32) NOT NULL DEFAULT '',
  momentum            DECIMAL(12,4) NOT NULL DEFAULT 0,
  accel               DECIMAL(12,4) NOT NULL DEFAULT 0,
  engage_score        DECIMAL(12,4) NOT NULL DEFAULT 0,
  participation_index DECIMAL(12,6) NOT NULL DEFAULT 0,
  gmv_per_capita      DECIMAL(12,4) NOT NULL DEFAULT 0,
  lag1                DECIMAL(12,2) NOT NULL DEFAULT 0,
  lag3                DECIMAL(12,2) NOT NULL DEFAULT 0,
  ma5                 DECIMAL(12,2) NOT NULL DEFAULT 0,
  ma15                DECIMAL(12,2) NOT NULL DEFAULT 0,
  hour_sin            DECIMAL(10,6) NOT NULL DEFAULT 0,
  hour_cos            DECIMAL(10,6) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uk_proc (session_id, minute_idx),
  KEY idx_proc_session (session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------- 分析运行与结果
CREATE TABLE IF NOT EXISTS analysis_run (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id  INT UNSIGNED NOT NULL DEFAULT 0,
  type        VARCHAR(24) NOT NULL,
  params      TEXT NULL,
  status      VARCHAR(16) NOT NULL DEFAULT 'done',
  result      MEDIUMTEXT NULL,
  summary     TEXT NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  user_id     INT UNSIGNED NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_run_session (session_id, type),
  KEY idx_run_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS anomaly_event (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id  INT UNSIGNED NOT NULL,
  run_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  minute_idx  SMALLINT UNSIGNED NOT NULL,
  ts          DATETIME NOT NULL,
  metric      VARCHAR(32) NOT NULL,
  value       DECIMAL(14,2) NOT NULL DEFAULT 0,
  baseline    DECIMAL(14,2) NOT NULL DEFAULT 0,
  z_score     DECIMAL(8,2) NOT NULL DEFAULT 0,
  direction   VARCHAR(8) NOT NULL DEFAULT 'up',
  level       VARCHAR(8) NOT NULL DEFAULT 'warn',
  rule        VARCHAR(64) NOT NULL DEFAULT '',
  status      VARCHAR(16) NOT NULL DEFAULT 'open',
  note        VARCHAR(255) NOT NULL DEFAULT '',
  detected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_anom_session (session_id, detected_at),
  KEY idx_anom_level (level, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS peak_valley (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id INT UNSIGNED NOT NULL,
  run_id     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  type       VARCHAR(8) NOT NULL DEFAULT 'peak',
  minute_idx SMALLINT UNSIGNED NOT NULL,
  ts         DATETIME NOT NULL,
  value      DECIMAL(14,2) NOT NULL DEFAULT 0,
  prominence DECIMAL(12,2) NOT NULL DEFAULT 0,
  width      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  detected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_pv_session (session_id, type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS forecast_result (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id   INT UNSIGNED NOT NULL DEFAULT 0,
  room_id      INT UNSIGNED NOT NULL DEFAULT 0,
  target       VARCHAR(32) NOT NULL DEFAULT 'next_session',
  horizon      SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  pred_value   DECIMAL(14,2) NOT NULL DEFAULT 0,
  lower_bound  DECIMAL(14,2) NOT NULL DEFAULT 0,
  upper_bound  DECIMAL(14,2) NOT NULL DEFAULT 0,
  mae          DECIMAL(12,2) NOT NULL DEFAULT 0,
  rmse         DECIMAL(12,2) NOT NULL DEFAULT 0,
  mape         DECIMAL(8,2)  NOT NULL DEFAULT 0,
  baseline_mape DECIMAL(8,2) NOT NULL DEFAULT 0,
  model        VARCHAR(32) NOT NULL DEFAULT 'ar5',
  params       TEXT NULL,
  run_id       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_fc_session (session_id),
  KEY idx_fc_room (room_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS segment_result (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id INT UNSIGNED NOT NULL,
  run_id     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  bucket     VARCHAR(8) NOT NULL DEFAULT 'mid',
  segment_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  minute_from SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  minute_to   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  share      DECIMAL(8,4) NOT NULL DEFAULT 0,
  avg_online DECIMAL(12,2) NOT NULL DEFAULT 0,
  avg_gmv    DECIMAL(12,2) NOT NULL DEFAULT 0,
  label      VARCHAR(64) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_seg_session (session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------- 告警
CREATE TABLE IF NOT EXISTS alert_rule (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(96) NOT NULL,
  metric     VARCHAR(32) NOT NULL DEFAULT 'online_viewers',
  op         VARCHAR(8)  NOT NULL DEFAULT 'drop_pct',
  threshold  DECIMAL(12,2) NOT NULL DEFAULT 30,
  window_min SMALLINT UNSIGNED NOT NULL DEFAULT 5,
  level      VARCHAR(8) NOT NULL DEFAULT 'warn',
  channel    VARCHAR(32) NOT NULL DEFAULT 'inapp',
  room_id    INT UNSIGNED NULL COMMENT '为空表示对所有直播间生效',
  enabled    TINYINT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_rule_room (room_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS alert_event (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  rule_id    INT UNSIGNED NOT NULL DEFAULT 0,
  session_id INT UNSIGNED NOT NULL DEFAULT 0,
  metric     VARCHAR(32) NOT NULL DEFAULT '',
  value      DECIMAL(14,2) NOT NULL DEFAULT 0,
  level      VARCHAR(8) NOT NULL DEFAULT 'warn',
  message    VARCHAR(255) NOT NULL DEFAULT '',
  dedupe_key VARCHAR(96) NOT NULL DEFAULT '',
  status     VARCHAR(16) NOT NULL DEFAULT 'open',
  ack_by     INT UNSIGNED NULL,
  ack_at     DATETIME NULL,
  ack_note   VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_alert_dedupe (dedupe_key),
  KEY idx_alert_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------- 数据源与采集
CREATE TABLE IF NOT EXISTS data_source (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name          VARCHAR(96) NOT NULL,
  platform      VARCHAR(16) NOT NULL DEFAULT 'douyin',
  type          VARCHAR(24) NOT NULL DEFAULT 'csv',
  config_enc    TEXT NULL,
  enabled       TINYINT NOT NULL DEFAULT 1,
  last_run_at   DATETIME NULL,
  last_ok_at    DATETIME NULL,
  last_status   VARCHAR(16) NOT NULL DEFAULT '',
  last_error    VARCHAR(500) NOT NULL DEFAULT '',
  expires_at    DATETIME NULL COMMENT '凭据到期时间，用于提前提醒',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 抖店订单（订单归因通道：罗盘直播明细接口未开放，但订单接口开放）
CREATE TABLE IF NOT EXISTS shop_order (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  shop_id       VARCHAR(32) NOT NULL COMMENT '抖店店铺 ID',
  order_id      VARCHAR(64) NOT NULL COMMENT '平台订单号',
  pay_amount    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  pay_time      DATETIME NOT NULL,
  order_status  VARCHAR(32) NOT NULL DEFAULT '',
  room_id       VARCHAR(64) NOT NULL DEFAULT '' COMMENT '订单归属直播间（平台给才填）',
  product_name  VARCHAR(120) NOT NULL DEFAULT '',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_shop_order (shop_id, order_id),
  KEY idx_shop_pay (pay_time),
  KEY idx_shop_room_pay (room_id, pay_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS ingest_job (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  data_source_id INT UNSIGNED NOT NULL DEFAULT 0,
  session_id     INT UNSIGNED NOT NULL DEFAULT 0,
  source         VARCHAR(24) NOT NULL DEFAULT '',
  status         VARCHAR(16) NOT NULL DEFAULT 'running',
  rows_total     INT UNSIGNED NOT NULL DEFAULT 0,
  rows_ok        INT UNSIGNED NOT NULL DEFAULT 0,
  rows_fail      INT UNSIGNED NOT NULL DEFAULT 0,
  message        VARCHAR(500) NOT NULL DEFAULT '',
  detail         MEDIUMTEXT NULL,
  started_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at    DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_job_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------- AI
CREATE TABLE IF NOT EXISTS ai_summary (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id   INT UNSIGNED NOT NULL,
  provider     VARCHAR(32) NOT NULL DEFAULT 'offline',
  model        VARCHAR(64) NOT NULL DEFAULT '',
  style        VARCHAR(24) NOT NULL DEFAULT 'standard',
  status       VARCHAR(16) NOT NULL DEFAULT 'done',
  content_text MEDIUMTEXT NULL,
  content_json MEDIUMTEXT NULL,
  input_hash   CHAR(40) NOT NULL DEFAULT '',
  tokens_in    INT UNSIGNED NOT NULL DEFAULT 0,
  tokens_out   INT UNSIGNED NOT NULL DEFAULT 0,
  latency_ms   INT UNSIGNED NOT NULL DEFAULT 0,
  user_id      INT UNSIGNED NOT NULL DEFAULT 0,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ai_session (session_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS ai_message (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  conversation_id VARCHAR(40) NOT NULL DEFAULT '',
  session_id      INT UNSIGNED NOT NULL DEFAULT 0,
  role            VARCHAR(12) NOT NULL DEFAULT 'user',
  content         MEDIUMTEXT NOT NULL,
  tokens          INT UNSIGNED NOT NULL DEFAULT 0,
  user_id         INT UNSIGNED NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_msg_conv (conversation_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS api_token (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name         VARCHAR(96) NOT NULL,
  token_prefix VARCHAR(16) NOT NULL DEFAULT '',
  token_hash   CHAR(64) NOT NULL,
  scopes       VARCHAR(191) NOT NULL DEFAULT 'read',
  enabled      TINYINT NOT NULL DEFAULT 1,
  expires_at   DATETIME NULL,
  last_used_at DATETIME NULL,
  created_by   INT UNSIGNED NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_token_hash (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------- 配置与报告
CREATE TABLE IF NOT EXISTS app_setting (
  sk         VARCHAR(64) NOT NULL,
  sv         MEDIUMTEXT NULL,
  is_secret  TINYINT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (sk)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS report_file (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id INT UNSIGNED NOT NULL DEFAULT 0,
  kind       VARCHAR(16) NOT NULL DEFAULT 'csv',
  filename   VARCHAR(191) NOT NULL,
  path       VARCHAR(255) NOT NULL,
  size_bytes INT UNSIGNED NOT NULL DEFAULT 0,
  user_id    INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET FOREIGN_KEY_CHECKS = 1;
