<?php
declare(strict_types=1);

namespace App\Services\Collector;

/**
 * 采集器注册表：统一入口。
 *
 * - 采集器通过 Collector 接口自描述（code/label/description/configFields/sampleConfig/collect/selfTest），
 *   这里只做注册与别名解析，不写任何采集逻辑；
 * - 别名让 CLI/后台配置能用人话（"douyin"/"快手"/"csv"）指到具体通道；
 * - 采集器实现必须是 final class 且方法全静态，注册表只存类名，不持有状态。
 */
final class CollectorRegistry
{
    /** 通道别名 → 采集器 code（大小写、下划线、连字符均不敏感） */
    private const ALIASES = [
        'mock'            => MockCollector::class,
        'demo'            => MockCollector::class,
        'simulate'        => MockCollector::class,
        'csv'             => CsvCollector::class,
        'upload'          => CsvCollector::class,
        'file'            => CsvCollector::class,
        'douyin'          => DouyinApiCollector::class,
        'douyin_api'      => DouyinApiCollector::class,
        'dy'              => DouyinApiCollector::class,
        'kuaishou'        => KuaishouApiCollector::class,
        'kuaishou_api'    => KuaishouApiCollector::class,
        'ks'              => KuaishouApiCollector::class,
        'browser'         => BrowserCaptureCollector::class,
        'browser_capture' => BrowserCaptureCollector::class,
        'export'          => BrowserCaptureCollector::class,    ];

    /** 默认主通道（无凭据时的保底选择） */
    public const PRIMARY_DEFAULT = 'csv';

    /** @var array<string,class-string<Collector>>|null */
    private static ?array $resolved = null;

    /** @return array<string,class-string<Collector>> code => 类名 */
    public static function all(): array
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }
        $classes = [
            MockCollector::class,
            CsvCollector::class,
            DouyinApiCollector::class,
            KuaishouApiCollector::class,
            BrowserCaptureCollector::class,
        ];
        $map = [];
        foreach ($classes as $class) {
            $code = $class::code();
            if (isset($map[$code])) {
                throw new \LogicException('采集器 code 重复注册：' . $code);
            }
            $map[$code] = $class;
        }
        return self::$resolved = $map;
    }

    /** @return string[] 规范 code 列表 */
    public static function codes(): array
    {
        return array_keys(self::all());
    }

    public static function has(string $code): bool
    {
        try {
            return self::resolve($code) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 解析别名为规范 code 与类名。
     *
     * @return array{code:string,class:class-string<Collector>}
     */
    public static function resolve(string $code): array
    {
        $key = strtolower(trim($code));
        $key = str_replace(['-', ' '], '_', $key);
        if ($key === '') {
            throw new \InvalidArgumentException('未指定采集通道（--source），可选：' . implode('、', self::codes()));
        }
        $map = self::all();
        if (isset($map[$key])) {
            return ['code' => $key, 'class' => $map[$key]];
        }
        if (isset(self::ALIASES[$key])) {
            $class = self::ALIASES[$key];
            return ['code' => $class::code(), 'class' => $class];
        }
        // 允许用中文名或 label 直接指定
        foreach ($map as $c => $class) {
            if (mb_strtolower($class::label()) === mb_strtolower(trim($code))) {
                return ['code' => $c, 'class' => $class];
            }
        }
        throw new \InvalidArgumentException(
            '未知的采集通道：' . $code . '。可选：' . implode('、', self::codes())
            . '（别名同样可用：mock/demo、csv/upload、douyin/dy、kuaishou/ks、browser/export）'
        );
    }

    /** 元数据列表（后台「数据源」页面与 CLI --list 共用） */
    public static function list(): array
    {
        $out = [];
        foreach (self::all() as $code => $class) {
            $out[] = self::metaOf($class);
        }
        return $out;
    }

    /** 单个通道元数据：code/label/description/config_fields/sample_config/primary */
    public static function meta(string $code): array
    {
        $r = self::resolve($code);
        return self::metaOf($r['class']);
    }

    /** 调度采集 */
    public static function collect(string $code, array $config): array
    {
        $r = self::resolve($code);
        $payload = $r['class']::collect($config);
        if (!is_array($payload) || !isset($payload['session']) || !is_array($payload['session'])) {
            throw new \RuntimeException($r['code'] . ' 采集器返回的数据结构不符合 §1.1 归一化载荷（缺 session）');
        }
        return $payload;
    }

    /** 单通道自检 */
    public static function selfTest(string $code, array $config = []): array
    {
        $r = self::resolve($code);
        $res = $r['class']::selfTest($config);
        return [
            'code'    => $r['code'],
            'label'   => $r['class']::label(),
            'ok'      => (bool) ($res['ok'] ?? false),
            'message' => (string) ($res['message'] ?? ''),
            'log'     => (array) ($res['log'] ?? []),
        ];
    }

    /**
     * 全部通道自检。
     *
     * 注意：无凭据的官方 API 通道返回 ok=false 是**正确行为**，不能算失败；
     * 这里额外给出 ready（可用）与 needs_config（缺配置）的区分，方便后台提示。
     */
    public static function selfTestAll(array $configs = []): array
    {
        $out = [];
        foreach (self::all() as $code => $class) {
            $res = self::selfTest($code, $configs[$code] ?? []);
            $res['ready'] = $res['ok'];
            $res['needs_config'] = !$res['ok'];
            $out[] = $res;
        }
        return $out;
    }

    /** 主通道（保底顺序：csv → mock），供无配置时的默认导入使用 */
    public static function primary(): string
    {
        foreach (['csv', 'mock'] as $code) {
            if (isset(self::all()[$code])) {
                return $code;
            }
        }
        return self::PRIMARY_DEFAULT;
    }

    private static function metaOf(string $class): array
    {
        return [
            'code'          => $class::code(),
            'label'         => $class::label(),
            'description'   => $class::description(),
            'config_fields' => $class::configFields(),
            'sample_config' => $class::sampleConfig(),
            'primary'       => $class::code() === self::primary(),
            'compliance'    => Support::complianceNote(),
        ];
    }
}
