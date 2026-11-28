<?php
declare(strict_types=1);

namespace App\Services\Collector;

/**
 * 采集器统一接口（契约见 docs/INTERFACES.md §1.2）。
 *
 * 所有采集器必须输出同一套「归一化载荷」（§1.1），入库统一由
 * App\Services\SessionIngestor 完成，采集器不直接写库。
 *
 * 硬约束：
 * - 没有凭据 / 未授权时 collect() 必须抛 \RuntimeException 说明缺什么，
 *   绝对不允许返回伪造数据（合规红线，见 docs/DATA-SOURCES.md）。
 * - selfTest() 只做连通性与配置自检，不写库。
 */
interface Collector
{
    /** 采集器唯一标识：mock|csv|douyin_api|kuaishou_api|browser */
    public static function code(): string;

    /** 中文名称，用于界面下拉/卡片 */
    public static function label(): string;

    /** 一句话说明（面向业务人员） */
    public static function description(): string;

    /**
     * 配置表单字段声明。
     * [['key'=>'room_id','label'=>'直播间ID','type'=>'text','required'=>true,
     *   'placeholder'=>'','help'=>'','default'=>'','options'=>['k'=>'v']]]
     */
    public static function configFields(): array;

    /** 默认配置（用于新建数据源时预填） */
    public static function sampleConfig(): array;

    /** 执行采集，返回归一化载荷；失败抛 \RuntimeException */
    public static function collect(array $config): array;

    /** 连通性自检，不写库：['ok'=>bool,'message'=>string,'log'=>string[]] */
    public static function selfTest(array $config): array;
}
