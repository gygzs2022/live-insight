<?php
/**
 * 迁移 002：抖店订单归因通道（v1.2.0）。
 *
 * 为什么需要：罗盘直播明细接口未开放，但「订单」接口是开放的。
 * 用订单 + 支付时间把成交归因到场次，得到比后台报表更权威的场次 GMV / 订单数。
 *
 * 新增表 shop_order（订单明细，按 shop_id+order_id 幂等），
 * 新增场次列 order_attr_count / order_attr_gmv / order_attr_at（归因结果，不覆盖平台上报值）。
 */
declare(strict_types=1);

return [
    'version' => '002_shop_order',
    'tables' => [
        [
            'table' => 'shop_order',
            'sql' => "CREATE TABLE IF NOT EXISTS `shop_order` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `shop_id` VARCHAR(32) NOT NULL COMMENT '抖店店铺 ID',
  `order_id` VARCHAR(64) NOT NULL COMMENT '平台订单号',
  `pay_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `pay_time` DATETIME NOT NULL,
  `order_status` VARCHAR(32) NOT NULL DEFAULT '',
  `room_id` VARCHAR(64) NOT NULL DEFAULT '' COMMENT '订单归属直播间（平台给才填）',
  `product_name` VARCHAR(120) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_order` (`shop_id`, `order_id`),
  KEY `idx_pay_time` (`pay_time`),
  KEY `idx_room_pay` (`room_id`, `pay_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        ],
    ],
    'columns' => [
        ['table' => 'live_session', 'column' => 'order_attr_count', 'sql' => "ALTER TABLE `live_session` ADD COLUMN `order_attr_count` INT NOT NULL DEFAULT 0 COMMENT '订单归因笔数（抖店 API）' AFTER `quality_score`"],
        ['table' => 'live_session', 'column' => 'order_attr_gmv', 'sql' => "ALTER TABLE `live_session` ADD COLUMN `order_attr_gmv` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '订单归因成交额（抖店 API）' AFTER `order_attr_count`"],
        ['table' => 'live_session', 'column' => 'order_attr_at', 'sql' => "ALTER TABLE `live_session` ADD COLUMN `order_attr_at` DATETIME NULL COMMENT '最近一次订单归因时间' AFTER `order_attr_gmv`"],
    ],
];
