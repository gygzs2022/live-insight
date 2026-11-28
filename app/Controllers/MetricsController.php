<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\View;

/**
 * 指标口径字典（/metrics）
 *
 * 每个指标固定 6 个属性：定义 / 计算公式 / 数据来源字段 / 粒度 / 是否派生 / 可比性说明（note），
 * 内容与代码实现一一对应（Summary、Cleaner、Segmenter、Forecaster、Correlation）。
 * 单场页的图表标题链接到本页锚点 #metric-<key>，避免「同名指标两个数」的口径死链。
 */
final class MetricsController
{
    public function index(array $params): void
    {
        Auth::requireLogin();
        View::render('metrics/index', [
            'title' => '指标口径字典',
            'crumb' => '设置 / 指标口径',
            'groups' => self::groups(),
        ]);
    }

    /**
     * 指标分组（流量 / 互动 / 转化 / 质量与预测）。
     * 每组 items 的字段：key,name,alias,def,formula,source,grain,derived,note。
     * @return array<string, array{title:string,sub:string,items:array<int, array<string, string>>}>
     */
    public static function groups(): array
    {
        return [
            'traffic' => [
                'title' => '流量',
                'sub' => '进人、在线与停留',
                'items' => [
                    [
                        'key' => 'peak-online',
                        'name' => '峰值在线',
                        'alias' => 'peak_online · 最高在线',
                        'def' => '本场分钟级数据中同时在线人数的最大值，代表流量峰值与承接能力上限。',
                        'formula' => 'MAX(online_viewers)',
                        'source' => 'metric_fact.online_viewers（分钟级采样）',
                        'grain' => '分钟 → 场次',
                        'derived' => '否（原始值取最大值）',
                        'note' => '与平台「场观峰值」接近但不等价：5 秒级采样取分钟最大值会略高于平台 1 分钟口径；跨平台不可直接比较。',
                    ],
                    [
                        'key' => 'avg-online',
                        'name' => '平均在线（ACU）',
                        'alias' => 'avg_online · ACU',
                        'def' => '本场所有分钟在线人数的算术平均，代表本场的日常流量水位。',
                        'formula' => 'AVG(online_viewers)',
                        'source' => 'metric_fact.online_viewers；场次级汇总落 live_session.avg_online',
                        'grain' => '分钟 → 场次',
                        'derived' => '否',
                        'note' => 'ACU / 峰值在线 / UV 三个数不可互换；无分钟数据时展示平台场次汇总值，并注意两者口径可能不同。',
                    ],
                    [
                        'key' => 'uv',
                        'name' => 'UV（去重观众）',
                        'alias' => 'uv · viewers_total',
                        'def' => '本场去重后的观看人数（同一观众只计一次）。是所有「率」类指标默认的分母。',
                        'formula' => '平台聚合 live_session.uv；缺失时用 SUM(metric_fact.entering) 近似',
                        'source' => 'live_session.uv / metric_fact.entering',
                        'grain' => '场次',
                        'derived' => '否（平台口径优先；兜底为派生近似）',
                        'note' => 'SUM(entering) 会把重复进入重复计数，结果通常高于真实 UV；率类指标请固定用 UV，不要临时换成峰值在线或累计观看。',
                    ],
                    [
                        'key' => 'avg-stay',
                        'name' => '人均停留',
                        'alias' => 'avg_stay_sec · 平均观看时长',
                        'def' => '平均每个观众的观看时长。平台不提供「跳出率」，用停留类指标替代。',
                        'formula' => 'live_session.avg_stay_sec（平台口径，秒）',
                        'source' => 'live_session.avg_stay_sec',
                        'grain' => '场次',
                        'derived' => '否（平台直采）',
                        'note' => '口径替代说明：平台不提供跳出率，本系统任何页面都不展示跳出率；跨平台停留口径（是否含挂机）不同，只做同平台纵向比较。',
                    ],
                    [
                        'key' => 'short-stay',
                        'name' => '短停留占比',
                        'alias' => 'short_stay_ratio',
                        'def' => '估算的短停留观众比例：停留不足 10 分钟的观众占比，用来观察「进来就走」的严重程度。',
                        'formula' => '1 − avg_stay_sec / 600，结果截断到 [0, 1]',
                        'source' => 'live_session.avg_stay_sec（推算）',
                        'grain' => '场次',
                        'derived' => '是（估算值）',
                        'note' => '600 秒 = 10 分钟「有效停留」基准，属经验阈值；avg_stay_sec 为 0 时不计算；不能与平台「跳出率」直接对比。',
                    ],
                ],
            ],
            'interaction' => [
                'title' => '互动',
                'sub' => '评论、点赞、分享',
                'items' => [
                    [
                        'key' => 'engagement',
                        'name' => '互动量',
                        'alias' => 'engagement · 评+赞+分享',
                        'def' => '本场评论、点赞、分享三项互动次数的合计。',
                        'formula' => 'comments + likes + shares',
                        'source' => 'live_session.comments / likes / shares（分钟级见 metric_fact 同名列）',
                        'grain' => '场次',
                        'derived' => '是（组合指标：三项原始值求和）',
                        'note' => '是「次数」不是「人数」，同一人多次互动会重复计数；互动率的分母固定用 UV。',
                    ],
                    [
                        'key' => 'interaction-rate',
                        'name' => '互动率',
                        'alias' => 'interaction_rate',
                        'def' => '每单位观看人数产生的互动次数，衡量内容对观众的拉动力。',
                        'formula' => '(comments + likes + shares) / uv',
                        'source' => 'live_session 聚合字段（comments / likes / shares / uv）',
                        'grain' => '场次',
                        'derived' => '是',
                        'note' => '注意分母是 UV，不是峰值在线 —— 用峰值在线当分母会系统性偏高（常见放大 5–20 倍）；平台若提供互动率，以平台口径优先。',
                    ],
                ],
            ],
            'conversion' => [
                'title' => '转化',
                'sub' => '成交、订单与效率',
                'items' => [
                    [
                        'key' => 'gmv',
                        'name' => 'GMV（成交金额）',
                        'alias' => 'gmv（元）',
                        'def' => '本场成交金额合计，单位元。',
                        'formula' => 'SUM(metric_fact.gmv)；场次级取 live_session.gmv',
                        'source' => 'live_session.gmv / metric_fact.gmv',
                        'grain' => '分钟 → 场次',
                        'derived' => '否',
                        'note' => '平台口径未必做退款/取消校正；分钟 GMV 相加与场次 GMV 允许小数误差；跨平台含运费/优惠口径不同。',
                    ],
                    [
                        'key' => 'orders',
                        'name' => '订单数',
                        'alias' => 'order_count',
                        'def' => '本场成交订单笔数。',
                        'formula' => 'SUM(metric_fact.orders)；场次级取 live_session.order_count',
                        'source' => 'live_session.order_count / metric_fact.orders',
                        'grain' => '分钟 → 场次',
                        'derived' => '否',
                        'note' => '平台「成交件数」≠ 订单数（一单多件），不可混用；跨平台订单判定窗口可能不同。',
                    ],
                    [
                        'key' => 'aov',
                        'name' => '客单价',
                        'alias' => 'AOV',
                        'def' => '平均每笔订单的成交金额。',
                        'formula' => 'gmv / order_count',
                        'source' => 'live_session.gmv、live_session.order_count',
                        'grain' => '场次',
                        'derived' => '是',
                        'note' => 'order_count 为 0 时不计算（显示 —）；含大额异常单时客单价会被显著抬高，需结合订单数一起看。',
                    ],
                    [
                        'key' => 'conversion',
                        'name' => '转化率',
                        'alias' => 'conversion_rate',
                        'def' => '观看人数中完成下单的比例，是流量质量的核心判断。',
                        'formula' => 'order_count / uv（平台给出 conversion_rate 时优先用平台口径）',
                        'source' => 'live_session.conversion_rate / order_count / uv',
                        'grain' => '场次',
                        'derived' => '否（平台口径优先；无平台值时用公式派生）',
                        'note' => '分母是 UV 而非累计观看人次；用 viewers_total 当分母会系统性偏低；跨平台转化口径（是否含购物车）不同。',
                    ],
                    [
                        'key' => 'click-rate',
                        'name' => '点击率',
                        'alias' => 'click_rate',
                        'def' => '观看人数中点击商品的比例，反映「货」对「人」的吸引程度。',
                        'formula' => 'click_count / uv',
                        'source' => 'live_session.click_count / uv',
                        'grain' => '场次',
                        'derived' => '否（平台口径优先；无平台值时派生）',
                        'note' => '平台「商品点击」与「进入商品卡」口径不同；同一场次不要混用两套点击字段。',
                    ],
                    [
                        'key' => 'rpm',
                        'name' => '千次观看成交额',
                        'alias' => 'RPM',
                        'def' => '每千名观众带来的成交额，用于跨场次比较流量变现效率。',
                        'formula' => 'gmv / uv × 1000',
                        'source' => 'live_session.gmv、live_session.uv',
                        'grain' => '场次',
                        'derived' => '是',
                        'note' => '与广告「千次曝光成交额」不是同一口径（分母是 UV，不是曝光）；UV 为 0 时不计算。',
                    ],
                ],
            ],
            'quality' => [
                'title' => '质量与预测',
                'sub' => '数据可信度、时段分层、预测与相关性',
                'items' => [
                    [
                        'key' => 'quality-score',
                        'name' => '数据质量分',
                        'alias' => 'quality_score（0–100）',
                        'def' => '衡量本场分钟级数据完整度的分数；只评价「数据本身」是否可靠，不评价直播内容好坏。',
                        'formula' => '100 − min(30, 缺失率×100×0.6) − min(20, 裁剪率×100×0.8) − min(15, 静默率×100×0.3) − 断档/样本扣分；≥85 优、≥70 良、≥55 一般、其余警示',
                        'source' => 'analysis_run.type=clean 的 result.quality（Cleaner 计算）',
                        'grain' => '场次',
                        'derived' => '是',
                        'note' => '连续断档 >10 分钟 −10、>5 分钟 −5；有效分钟 <10 −10；与 AI「健康分」（经营表现）不是同一个分数，不要混用。',
                    ],
                    [
                        'key' => 'segment',
                        'name' => '时段价值分层',
                        'alias' => '高 / 中 / 低价值时段',
                        'def' => '把整场按 10 分钟切桶，评估每个时段的价值档位，用于定位黄金时段与低谷。',
                        'formula' => 'R/F/M 三维各按秩百分位归一（0–10）后落 12/9/6 三档，合成 0.3R + 0.3F + 0.4M；≥10.5 高、≥8.5 中、其余低',
                        'source' => 'segment_result（Segmenter 计算；输入 metric_fact + metric_processed）',
                        'grain' => '10 分钟桶',
                        'derived' => '是',
                        'note' => '借用 RFM 形式但**不是真正的 RFM**（R 是相对开播分钟，不是购买近因）；单桶统一记中档；页面同时给相对分钟与挂钟时间，避免「第几段」歧义。',
                    ],
                    [
                        'key' => 'forecast',
                        'name' => '下一场预测',
                        'alias' => 'pred · AR(5)',
                        'def' => '用同直播间历史场次序列预测下一场平均在线人数，并给出 95% 区间与误差基线。',
                        'formula' => 'AR(5)：y_t = c + Σφ_i·y_{t−i}（列标准化 + 岭 λ=0.01 最小二乘）；样本 <6 场降级为近 3 场 1:2:3 加权移动平均；MAPE = mean(|误差|/max(|实际|,1))×100%；区间 = pred ± 1.96σ',
                        'source' => 'forecast_result（Forecaster 计算；输入 live_session 历史序列）',
                        'grain' => '场次',
                        'derived' => '是',
                        'note' => 'MAPE 与「基线 MAPE（朴素法：下一场=上一场）」同时给出，基线更小说明模型没跑赢抄上一场；需求文档中的「指数平滑/Holt」未落地，当前实现以 AR(5) 为准；样本不足时自动降级并在页面提示。',
                    ],
                    [
                        'key' => 'correlation',
                        'name' => '指标相关性',
                        'alias' => 'Pearson r',
                        'def' => '分钟级 8 条指标序列两两之间的 Pearson 相关系数，用于观察「谁和谁一起动」。',
                        'formula' => 'r = Σ(x−x̄)(y−ȳ) / √(Σ(x−x̄)²·Σ(y−ȳ)²)；|r| ≥ 0.6 标为强相关',
                        'source' => 'analysis_run.type IN (corr, correlation) 的 result（Correlation 计算）',
                        'grain' => '分钟序列（同一 minute_idx 配对）',
                        'derived' => '是',
                        'note' => '只做描述性统计、不做显著性检验（分钟级数据自相关强，p 值会高估显著性）；相关不等于因果；整段恒定的指标（如无订单）r 记 0。',
                    ],
                ],
            ],
        ];
    }
}
