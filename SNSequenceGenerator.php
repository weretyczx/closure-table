<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 流水号生成器 - 多种优化方案实现
 *
 * 解决原有代码的并发竞态、性能瓶颈和状态依赖问题
 */
class SNSequenceGenerator
{
    /**
     * 获取今日结束时间
     */
    protected function getEndOfDay()
    {
        return now()->endOfDay();
    }

    // ==================== 方案1：分布式锁 + 懒加载 ====================

    /**
     * 方案1：使用分布式锁解决并发问题
     *
     * 优点：保持序号连续性，解决并发竞态
     * 缺点：仍依赖 Redis，分布式锁增加少许延迟
     *
     * @param string $fullPrefix 日期前缀，如 "20231105"
     * @return int 序号
     */
    public function getNextSNWithLock($fullPrefix)
    {
        $cacheKey = "proxy_order_sn:{$fullPrefix}";
        $lockKey = "lock:proxy_order_sn:{$fullPrefix}";

        // 尝试获取序号
        $newSeq = Cache::increment($cacheKey, 1);

        // 如果是第一次，使用分布式锁初始化
        if ($newSeq == 1) {
            // 获取分布式锁，最多等待3秒，持有10秒
            $lock = Cache::lock($lockKey, 10);

            if ($lock->block(3)) {
                try {
                    // 双重检查：可能已经被其他进程初始化
                    $currentSeq = Cache::get($cacheKey);

                    if ($currentSeq == 1 || $currentSeq === null) {
                        // 查询数据库获取最大序号
                        $dbSeq = $this->getMaxSequenceFromDB($fullPrefix);

                        // 设置 Cache 为 DB 中的最大序号
                        Cache::put($cacheKey, $dbSeq, $this->getEndOfDay());
                    }

                    // 递增并获取新序号
                    $newSeq = Cache::increment($cacheKey, 1);

                } finally {
                    $lock->release();
                }
            } else {
                // 获取锁失败，等待后重试
                usleep(100000); // 100ms
                $newSeq = Cache::increment($cacheKey, 1);
            }
        }

        return $newSeq;
    }

    // ==================== 方案2：号段模式 ====================

    /**
     * 方案2：号段模式（Segment Pattern）
     *
     * 优点：大幅减少数据库访问，性能极高
     * 缺点：序号可能不连续（有号段浪费）
     *
     * @param string $fullPrefix 日期前缀
     * @param int $segmentSize 号段大小，默认1000
     * @return int 序号
     */
    public function getNextSNWithSegment($fullPrefix, $segmentSize = 1000)
    {
        $segmentKey = "proxy_order_segment:{$fullPrefix}";
        $currentKey = "proxy_order_segment:current:{$fullPrefix}";
        $lockKey = "lock:proxy_order_segment:{$fullPrefix}";

        // 尝试在当前号段内获取序号
        $segment = Cache::get($segmentKey);

        if ($segment && isset($segment['max'])) {
            // 原子递增
            $newSeq = Cache::increment($currentKey, 1);

            // 在号段范围内，直接返回
            if ($newSeq <= $segment['max']) {
                return $newSeq;
            }
        }

        // 需要获取新号段，使用分布式锁
        $lock = Cache::lock($lockKey, 10);

        if ($lock->block(3)) {
            try {
                // 双重检查
                $segment = Cache::get($segmentKey);
                $currentSeq = Cache::get($currentKey, 0);

                if (!$segment || $currentSeq >= $segment['max']) {
                    // 从数据库获取新号段
                    $dbSeq = $this->getMaxSequenceFromDB($fullPrefix);

                    $newSegment = [
                        'min' => $dbSeq + 1,
                        'max' => $dbSeq + $segmentSize,
                    ];

                    // 保存新号段信息
                    Cache::put($segmentKey, $newSegment, $this->getEndOfDay());
                    Cache::put($currentKey, $dbSeq, $this->getEndOfDay());
                }

                // 递增并获取新序号
                $newSeq = Cache::increment($currentKey, 1);

                return $newSeq;

            } finally {
                $lock->release();
            }
        } else {
            // 获取锁失败，递归重试
            usleep(100000); // 100ms
            return $this->getNextSNWithSegment($fullPrefix, $segmentSize);
        }
    }

    // ==================== 方案3：基于时间戳的无状态编码 ====================

    /**
     * 方案3A：日期 + 时间戳 + 毫秒 + 随机数
     *
     * 优点：完全无状态，不依赖 Cache，性能最高
     * 缺点：需要改变 SN 格式，不是简单递增
     *
     * 格式：YYYYMMDD + HHMMSSmmm + RRR (20位)
     * 示例：20231105143025123456
     *
     * @return string 序列号
     */
    public function getStatelessSNWithTimestamp()
    {
        $date = date('Ymd');                    // 20231105 (8位)
        $time = date('His');                     // 143025 (6位)

        // 获取毫秒（3位）
        list($usec, $sec) = explode(" ", microtime());
        $micro = substr($usec, 2, 3);

        // 随机数（3位）
        $random = str_pad(mt_rand(0, 999), 3, '0', STR_PAD_LEFT);

        return $date . $time . $micro . $random;
    }

    /**
     * 方案3B：雪花算法（Snowflake）变种
     *
     * 64位：1位保留 + 41位时间戳 + 10位机器ID + 12位序列号
     *
     * @param string $prefix 前缀（可选）
     * @return string 序列号
     */
    public function getStatelessSNWithSnowflake($prefix = '')
    {
        // 时间戳（毫秒）- 41位
        $timestamp = intval(microtime(true) * 1000);

        // 机器ID（从环境变量或配置获取）- 10位
        $machineId = (int)config('app.machine_id', 1) & 0x3FF;

        // 序列号（使用 Redis 原子递增，但不强依赖）- 12位
        $seqKey = "snowflake_seq:" . intval($timestamp / 1000);

        try {
            $sequence = Cache::increment($seqKey, 1) & 0xFFF;
            Cache::put($seqKey, $sequence, 2); // 2秒过期
        } catch (\Exception $e) {
            // Redis 不可用时使用随机数
            $sequence = mt_rand(0, 0xFFF);
        }

        // 组装 Snowflake ID (使用自定义起始时间 2021-01-01)
        $epochOffset = 1609459200000; // 2021-01-01 00:00:00
        $id = (($timestamp - $epochOffset) << 22) | ($machineId << 12) | $sequence;

        return $prefix . $id;
    }

    // ==================== 方案4：混合模式（推荐） ====================

    /**
     * 方案4：混合模式 - 日期 + 时间戳 + 短序号
     *
     * 优点：保留日期可读性，基本无状态，性能极高
     * 缺点：序号位数较长
     *
     * 格式：YYYYMMDD + HHMMSSmmm + XX (20位)
     * 示例：20231105143025123-01
     *
     * @param string $datePrefix 日期前缀（可选，不传则自动生成）
     * @return string 序列号
     */
    public function getHybridSN($datePrefix = null)
    {
        $date = $datePrefix ?: date('Ymd');     // 20231105 (8位)
        $time = date('His');                     // 143025 (6位)

        // 获取毫秒（3位）
        list($usec, $sec) = explode(" ", microtime());
        $micro = substr($usec, 2, 3);

        // 使用 Redis 做微小递增（同一毫秒内的并发）
        $microKey = "sn_micro:{$date}:{$time}{$micro}";

        try {
            $microSeq = Cache::increment($microKey, 1);
            Cache::put($microKey, $microSeq, 1); // 1秒过期

            // 如果同一毫秒内超过99个请求，使用随机数
            if ($microSeq > 99) {
                $microSeq = mt_rand(0, 99);
            }
        } catch (\Exception $e) {
            // Redis 不可用时使用随机数
            $microSeq = mt_rand(0, 99);
        }

        return $date . $time . $micro . str_pad($microSeq, 2, '0', STR_PAD_LEFT);
    }

    /**
     * 方案4B：混合模式（带分隔符，更易读）
     *
     * 格式：YYYYMMDD-HHMMSSmmm-XX
     * 示例：20231105-143025123-01
     *
     * @param string $datePrefix 日期前缀
     * @return string 序列号
     */
    public function getHybridSNReadable($datePrefix = null)
    {
        $date = $datePrefix ?: date('Ymd');
        $time = date('His');

        list($usec, $sec) = explode(" ", microtime());
        $micro = substr($usec, 2, 3);

        $microKey = "sn_micro:{$date}:{$time}{$micro}";

        try {
            $microSeq = Cache::increment($microKey, 1);
            Cache::put($microKey, $microSeq, 1);

            if ($microSeq > 99) {
                $microSeq = mt_rand(0, 99);
            }
        } catch (\Exception $e) {
            $microSeq = mt_rand(0, 99);
        }

        return sprintf('%s-%s%s-%02d', $date, $time, $micro, $microSeq);
    }

    // ==================== 辅助方法 ====================

    /**
     * 从数据库获取最大序号
     *
     * @param string $fullPrefix 前缀
     * @return int 最大序号
     */
    protected function getMaxSequenceFromDB($fullPrefix)
    {
        // 这里需要根据实际的模型和表名调整
        $lastOrder = DB::table('proxy_orders')
            ->where('sn', 'like', $fullPrefix . '%')
            ->orderBy('sn', 'DESC')
            ->first();

        if (!$lastOrder || empty($lastOrder->sn)) {
            return 0;
        }

        // 提取序号部分
        if (strlen($lastOrder->sn) > strlen($fullPrefix)) {
            $lastSeqStr = substr($lastOrder->sn, strlen($fullPrefix));
            return intval($lastSeqStr);
        }

        return 0;
    }

    /**
     * 生成完整的订单编号（带前缀）
     *
     * @param string $type 订单类型（可选）
     * @return string 完整订单号
     */
    public function generateOrderSN($type = 'PO')
    {
        $datePrefix = date('Ymd');

        // 使用混合模式生成序号（推荐）
        $sn = $this->getHybridSN($datePrefix);

        return $type . $sn;
    }

    /**
     * 压力测试方法 - 测试并发性能
     *
     * @param string $method 测试的方法名
     * @param int $concurrent 并发数
     * @return array 测试结果
     */
    public function stressTest($method = 'getHybridSN', $concurrent = 100)
    {
        $results = [];
        $startTime = microtime(true);

        // 模拟并发请求
        for ($i = 0; $i < $concurrent; $i++) {
            $sn = $this->$method();
            $results[] = $sn;
        }

        $endTime = microtime(true);
        $duration = $endTime - $startTime;

        // 检查重复
        $unique = array_unique($results);
        $duplicates = $concurrent - count($unique);

        return [
            'method' => $method,
            'concurrent' => $concurrent,
            'duration' => round($duration, 4) . 's',
            'avg_time' => round($duration / $concurrent * 1000, 2) . 'ms',
            'duplicates' => $duplicates,
            'success_rate' => round((count($unique) / $concurrent) * 100, 2) . '%',
            'samples' => array_slice($results, 0, 5),
        ];
    }
}
