<?php
/**
 * 迁移 001：V1.1 账号安全、软删、数据等级、告警确认、数据源健康度。
 *
 * 每条声明一个「列/索引是否存在」检查 + 对应 DDL，upgrade.php 只执行缺失的项，
 * 因此本文件可以被安全地重复执行（MySQL 5.7 不支持 ADD COLUMN IF NOT EXISTS）。
 */
declare(strict_types=1);

return [
    'version' => '001_v1_1',
    'columns' => [
        ['table' => 'app_user', 'column' => 'must_change_password', 'sql' => "ALTER TABLE `app_user` ADD COLUMN `must_change_password` TINYINT NOT NULL DEFAULT 0 AFTER `status`"],
        ['table' => 'app_user', 'column' => 'password_changed_at', 'sql' => "ALTER TABLE `app_user` ADD COLUMN `password_changed_at` DATETIME NULL AFTER `must_change_password`"],

        ['table' => 'live_session', 'column' => 'data_grade', 'sql' => "ALTER TABLE `live_session` ADD COLUMN `data_grade` CHAR(1) NOT NULL DEFAULT 'B' AFTER `status`"],
        ['table' => 'live_session', 'column' => 'review_note', 'sql' => "ALTER TABLE `live_session` ADD COLUMN `review_note` TEXT NULL AFTER `data_grade`"],
        ['table' => 'live_session', 'column' => 'reviewed_by', 'sql' => "ALTER TABLE `live_session` ADD COLUMN `reviewed_by` INT UNSIGNED NULL AFTER `review_note`"],
        ['table' => 'live_session', 'column' => 'reviewed_at', 'sql' => "ALTER TABLE `live_session` ADD COLUMN `reviewed_at` DATETIME NULL AFTER `reviewed_by`"],
        ['table' => 'live_session', 'column' => 'deleted_at', 'sql' => "ALTER TABLE `live_session` ADD COLUMN `deleted_at` DATETIME NULL AFTER `reviewed_at`"],
        ['table' => 'live_session', 'column' => 'deleted_by', 'sql' => "ALTER TABLE `live_session` ADD COLUMN `deleted_by` INT UNSIGNED NULL AFTER `deleted_at`"],

        ['table' => 'api_token', 'column' => 'expires_at', 'sql' => "ALTER TABLE `api_token` ADD COLUMN `expires_at` DATETIME NULL AFTER `enabled`"],
        ['table' => 'api_token', 'column' => 'created_by', 'sql' => "ALTER TABLE `api_token` ADD COLUMN `created_by` INT UNSIGNED NULL AFTER `last_used_at`"],

        ['table' => 'alert_rule', 'column' => 'room_id', 'sql' => "ALTER TABLE `alert_rule` ADD COLUMN `room_id` INT UNSIGNED NULL COMMENT '为空表示对所有直播间生效' AFTER `channel`"],
        ['table' => 'alert_event', 'column' => 'ack_by', 'sql' => "ALTER TABLE `alert_event` ADD COLUMN `ack_by` INT UNSIGNED NULL AFTER `status`"],
        ['table' => 'alert_event', 'column' => 'ack_at', 'sql' => "ALTER TABLE `alert_event` ADD COLUMN `ack_at` DATETIME NULL AFTER `ack_by`"],
        ['table' => 'alert_event', 'column' => 'ack_note', 'sql' => "ALTER TABLE `alert_event` ADD COLUMN `ack_note` VARCHAR(255) NOT NULL DEFAULT '' AFTER `ack_at`"],

        ['table' => 'data_source', 'column' => 'last_ok_at', 'sql' => "ALTER TABLE `data_source` ADD COLUMN `last_ok_at` DATETIME NULL AFTER `last_run_at`"],
        ['table' => 'data_source', 'column' => 'expires_at', 'sql' => "ALTER TABLE `data_source` ADD COLUMN `expires_at` DATETIME NULL COMMENT '凭据到期时间，用于提前提醒' AFTER `last_error`"],
    ],
];
