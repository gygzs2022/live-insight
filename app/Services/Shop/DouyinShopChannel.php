<?php
declare(strict_types=1);

namespace App\Services\Shop;

/**
 * 抖店订单通道的「界面元数据 + 自检」。
 *
 * 为什么不做成 Collector：Collector 的契约是「输出一场直播的归一化载荷」，
 * 而订单同步产出的是「订单明细 + 对已有场次的成交归因」，两者语义不同。
 * 因此这里只提供配置字段、说明与连通性自检，真正的同步由 SourceSync → ShopOrderSync 完成。
 */
final class DouyinShopChannel
{
    public const CODE = ShopOrderSync::CODE;

    public static function code(): string
    {
        return self::CODE;
    }

    public static function label(): string
    {
        return '抖店订单归因（订单/成交）';
    }

    public static function description(): string
    {
        return '抖店开放平台「自用型应用」：拉取店铺订单，按支付时间归因到具体场次，得到更权威的场次成交额与订单数。';
    }

    /** @return array<int,array<string,mixed>> */
    public static function configFields(): array
    {
        return [
            [
                'key' => 'app_key',
                'label' => 'app_key（= app_id）',
                'type' => 'text',
                'required' => true,
                'placeholder' => '抖店开放平台 → 应用概览 → App Key',
                'help' => '抖店的 app_id 与 appkey 是同一个值',
                'default' => '',
            ],
            [
                'key' => 'app_secret',
                'label' => 'app_secret',
                'type' => 'password',
                'required' => true,
                'placeholder' => '应用概览里的 App Secret',
                'help' => '加密存储，页面只显示掩码',
                'default' => '',
            ],
            [
                'key' => 'shop_id',
                'label' => '店铺 ID（shop_id）',
                'type' => 'text',
                'required' => true,
                'placeholder' => '抖店后台 → 店铺设置 → 基本信息',
                'help' => '自用型应用用它换 access_token，无需授权码页面',
                'default' => '',
            ],
            [
                'key' => 'room_id',
                'label' => '只归因到该直播间（可选）',
                'type' => 'text',
                'required' => false,
                'placeholder' => '留空 = 归因到所有场次',
                'help' => '一店多号时可指定；留空按「支付时间落在场次内」归因',
                'default' => '',
            ],
            [
                'key' => 'days',
                'label' => '每次回溯天数',
                'type' => 'number',
                'required' => false,
                'placeholder' => '7',
                'help' => '1–90 天；增量同步建议 7 天（覆盖退款与补单延迟）',
                'default' => '7',
            ],
            [
                'key' => 'orders_method',
                'label' => '订单接口方法名',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'order.searchList',
                'help' => '不同权限包方法名可能不同，按平台文档填写；默认 order.searchList',
                'default' => ShopApiClient::DEFAULT_ORDERS_METHOD,
            ],
            [
                'key' => 'page_size',
                'label' => '每页条数',
                'type' => 'number',
                'required' => false,
                'placeholder' => '100',
                'help' => '平台上限通常 100',
                'default' => '100',
            ],
            [
                'key' => 'max_pages',
                'label' => '最多翻页数',
                'type' => 'number',
                'required' => false,
                'placeholder' => '30',
                'help' => '防止误配后一次拉爆配额（30 页 ≈ 3000 单）',
                'default' => '30',
            ],
        ];
    }

    /** @return array<string,mixed> */
    public static function sampleConfig(): array
    {
        return [
            'app_key' => '',
            'app_secret' => '',
            'shop_id' => '',
            'room_id' => '',
            'days' => 7,
            'orders_method' => ShopApiClient::DEFAULT_ORDERS_METHOD,
            'page_size' => 100,
            'max_pages' => 30,
        ];
    }

    /**
     * 连通性自检：换令牌 + 查一页订单，不写业务数据。
     * @param array $cfg
     * @return array{ok:bool,message:string,log:array<int,string>}
     */
    public static function selfTest(array $cfg): array
    {
        $log = [];
        $appKey = trim((string) ($cfg['app_key'] ?? ''));
        $secret = trim((string) ($cfg['app_secret'] ?? ''));
        $shopId = trim((string) ($cfg['shop_id'] ?? ''));
        if ($appKey === '' || $secret === '' || $shopId === '') {
            return [
                'ok' => false,
                'message' => '凭据不完整：请填写 app_key、app_secret、shop_id（三项缺一不可）',
                'log' => $log,
            ];
        }
        $log[] = 'app_key=' . ShopApiClient::mask($appKey) . '，shop_id=' . $shopId;
        try {
            $client = new ShopApiClient($appKey, $secret, $shopId);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => '客户端初始化失败：' . $e->getMessage(), 'log' => $log];
        }
        $res = $client->selfTest();
        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'message' => (string) ($res['message'] ?? ''),
            'log' => array_merge($log, array_values(array_map('strval', (array) ($res['log'] ?? [])))),
        ];
    }

    /** 供 SourceController 合并进「通道卡片」列表 */
    public static function meta(): array
    {
        return [
            'code' => self::CODE,
            'class' => self::class,
            'label' => self::label(),
            'description' => self::description(),
            'fields' => self::configFields(),
            'sample' => self::sampleConfig(),
        ];
    }
}
