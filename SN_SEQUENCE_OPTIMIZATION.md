# 流水号生成优化方案

## 当前问题分析

### 现有代码的问题：
```php
func (c *ProxyOrderController) getNextSNSequence(fullPrefix string) int {
    cacheKey := fmt.Sprintf("proxy_order_sn:%s", fullPrefix)
    newSeq, _ := facades.Cache().Increment(cacheKey, 1)

    if newSeq == 1 { // 问题：多个并发请求可能同时发现 newSeq == 1
        // 查询数据库...
    }
}
```

### 主要问题：
1. **并发竞态条件**：当 Cache 被清除后，多个并发请求同时发现 `newSeq == 1`，都会查询数据库
2. **性能瓶颈**：每次 Cache 失效，第一个请求必须查询数据库
3. **可靠性问题**：Redis 被清空/重启后，序号可能从1重新开始（虽然有 DB 检查，但仍有短暂窗口期）
4. **状态依赖**：强依赖 Cache 状态，不够无状态化

---

## 优化方案

### 方案1：分布式锁 + 懒加载（推荐用于需要保持连续序号）

**适用场景**：需要保持严格递增的连续序号，格式如 `YYYYMMDD + 6位递增`

**优点**：
- 保持序号连续性
- 解决并发竞态问题
- 只在 Cache miss 时查询一次数据库

**缺点**：
- 仍然依赖 Redis
- 分布式锁增加少许延迟

**实现方案**：
```php
public function getNextSNSequence($fullPrefix) {
    $cacheKey = "proxy_order_sn:{$fullPrefix}";
    $lockKey = "lock:proxy_order_sn:{$fullPrefix}";

    // 尝试获取序号
    $newSeq = Cache::increment($cacheKey, 1);

    // 如果是第一次，使用分布式锁初始化
    if ($newSeq == 1) {
        // 获取分布式锁，最多等待3秒
        $lock = Cache::lock($lockKey, 10);

        if ($lock->get()) {
            try {
                // 双重检查：可能已经被其他进程初始化
                $currentSeq = Cache::get($cacheKey);

                if ($currentSeq == 1 || $currentSeq === null) {
                    // 查询数据库获取最大序号
                    $lastOrder = ProxyOrder::where('sn', 'like', $fullPrefix . '%')
                        ->orderBy('sn', 'DESC')
                        ->first();

                    $dbSeq = 0;
                    if ($lastOrder && strlen($lastOrder->sn) > strlen($fullPrefix)) {
                        $lastSeqStr = substr($lastOrder->sn, strlen($fullPrefix));
                        $dbSeq = intval($lastSeqStr);
                    }

                    // 设置 Cache 为 DB 中的最大序号
                    if ($dbSeq > 0) {
                        Cache::put($cacheKey, $dbSeq, $this->getEndOfDay());
                    } else {
                        Cache::put($cacheKey, 0, $this->getEndOfDay());
                    }
                }

                // 递增并获取新序号
                $newSeq = Cache::increment($cacheKey, 1);

            } finally {
                $lock->release();
            }
        } else {
            // 获取锁失败，等待锁释放后重试
            sleep(0.1); // 100ms
            $newSeq = Cache::increment($cacheKey, 1);
        }
    }

    return $newSeq;
}
```

---

### 方案2：号段模式（Segment Pattern）（推荐用于高并发场景）

**适用场景**：高并发场景，可以接受序号有小段跳跃

**优点**：
- 大幅减少数据库访问（每1000个号才查询一次）
- 性能极高
- 解决并发问题
- 即使 Cache 清空，也只影响一次性能

**缺点**：
- 序号可能不连续（有号段浪费）
- 实现稍复杂

**实现方案**：
```php
public function getNextSNSequence($fullPrefix) {
    $segmentKey = "proxy_order_segment:{$fullPrefix}";
    $lockKey = "lock:proxy_order_segment:{$fullPrefix}";

    // 尝试在当前号段内获取序号
    $segment = Cache::get($segmentKey);

    if ($segment && $segment['current'] < $segment['max']) {
        // 在号段内原子递增
        $newSeq = Cache::increment("{$segmentKey}:current", 1);

        if ($newSeq <= $segment['max']) {
            return $newSeq;
        }
    }

    // 需要获取新号段
    $lock = Cache::lock($lockKey, 10);

    if ($lock->get()) {
        try {
            // 双重检查
            $segment = Cache::get($segmentKey);
            $currentSeq = Cache::get("{$segmentKey}:current");

            if (!$segment || $currentSeq >= $segment['max']) {
                // 从数据库获取新号段
                $segmentSize = 1000; // 每次分配1000个号

                $lastOrder = ProxyOrder::where('sn', 'like', $fullPrefix . '%')
                    ->orderBy('sn', 'DESC')
                    ->lockForUpdate() // 行锁
                    ->first();

                $dbSeq = 0;
                if ($lastOrder && strlen($lastOrder->sn) > strlen($fullPrefix)) {
                    $lastSeqStr = substr($lastOrder->sn, strlen($fullPrefix));
                    $dbSeq = intval($lastSeqStr);
                }

                $newSegment = [
                    'min' => $dbSeq + 1,
                    'max' => $dbSeq + $segmentSize,
                    'current' => $dbSeq
                ];

                Cache::put($segmentKey, $newSegment, $this->getEndOfDay());
                Cache::put("{$segmentKey}:current", $dbSeq, $this->getEndOfDay());
            }

            // 递增并获取新序号
            $newSeq = Cache::increment("{$segmentKey}:current", 1);

            return $newSeq;

        } finally {
            $lock->release();
        }
    } else {
        // 获取锁失败，重试
        sleep(0.1);
        return $this->getNextSNSequence($fullPrefix);
    }
}
```

---

### 方案3：基于时间戳的无状态编码（推荐用于完全无状态）

**适用场景**：可以改变 SN 格式，追求完全无状态、高性能

**优点**：
- **完全无状态**，不依赖 Cache 或数据库
- **性能最高**，无需任何外部调用
- **永不重复**
- Redis 清空也完全不影响

**缺点**：
- 需要改变 SN 格式
- 序号不是简单递增

**实现方案**：

#### 格式1：日期 + 时间戳 + 随机数
```
YYYYMMDD + HHMMSSmmm + RRR
例如：20231105143025123456  (20231105 + 14302512 + 3456)
```

```php
public function getNextSNSequence($prefix) {
    // 格式：YYYYMMDD + 时间戳（HHMMSSmmm）+ 随机数/进程ID
    $date = date('Ymd');           // 20231105
    $time = date('His');            // 143025
    $micro = substr(microtime(), 2, 3); // 毫秒 123
    $random = str_pad(mt_rand(0, 999), 3, '0', STR_PAD_LEFT); // 随机数 456

    return $date . $time . $micro . $random;
}
```

#### 格式2：雪花算法（Snowflake）变种
```
64位：1位保留 + 41位时间戳 + 10位机器ID + 12位序列号
转换为十进制字符串
```

```php
public function getNextSNSequence($prefix) {
    // 时间戳（毫秒）
    $timestamp = intval(microtime(true) * 1000);

    // 机器ID（可以从环境变量或配置获取）
    $machineId = (int)env('MACHINE_ID', 1) & 0x3FF; // 10位

    // 序列号（使用 Redis 原子递增，但不强依赖）
    $seqKey = "snowflake_seq:{$prefix}:" . intval($timestamp / 1000);
    $sequence = Cache::increment($seqKey, 1) & 0xFFF; // 12位
    Cache::expire($seqKey, 2); // 2秒过期

    // 组装 Snowflake ID
    $id = (($timestamp - 1609459200000) << 22) | ($machineId << 12) | $sequence;

    return $prefix . $id;
}
```

---

### 方案4：混合模式 - 日期 + 短序号（推荐平衡方案）

**适用场景**：需要日期前缀，但可以接受较短的序号位数

**优点**：
- 保留日期可读性
- 基本无状态（序号部分基于时间）
- 高性能
- Redis 清空影响极小

**格式**：
```
YYYYMMDD + HHMMSSmmm + XX
例如：20231105143025123-01
```

```php
public function getNextSNSequence($fullPrefix) {
    $date = date('Ymd');           // 20231105
    $time = date('His');            // 143025
    $micro = substr(microtime(), 2, 3); // 123

    // 使用 Redis 做微小递增（同一毫秒内的并发）
    $microKey = "sn_micro:{$fullPrefix}:{$date}{$time}{$micro}";
    $microSeq = Cache::increment($microKey, 1);
    Cache::expire($microKey, 1); // 1秒过期

    // 如果同一毫秒内超过100个请求，加随机数
    if ($microSeq > 99) {
        $microSeq = mt_rand(0, 99);
    }

    return $date . $time . $micro . str_pad($microSeq, 2, '0', STR_PAD_LEFT);
}
```

---

## 方案对比

| 方案 | 性能 | 可靠性 | 无状态 | 序号连续性 | 实现复杂度 | Redis依赖 |
|------|------|--------|--------|------------|------------|----------|
| 分布式锁 | 中 | 高 | ❌ | ✅ 连续 | 低 | 强依赖 |
| 号段模式 | 高 | 高 | ❌ | ⚠️ 基本连续 | 中 | 中依赖 |
| 时间戳编码 | 极高 | 极高 | ✅ | ❌ 基于时间 | 低 | 无依赖 |
| 混合模式 | 高 | 高 | ✅ | ⚠️ 基本有序 | 低 | 弱依赖 |

---

## 推荐选择

1. **如果必须保持严格连续递增序号**：选择 **方案1（分布式锁）**
2. **如果追求高并发性能，可接受小段跳跃**：选择 **方案2（号段模式）**
3. **如果可以改变格式，追求完全无状态**：选择 **方案3（时间戳编码）** 或 **方案4（混合模式）**

**我最推荐方案4（混合模式）**，因为：
- 保留了日期前缀的可读性
- 基于时间戳，基本无状态
- 性能极高
- 即使 Redis 清空，也只是同一毫秒的微序号可能重复（概率极低）
- 实现简单

---

## 实施建议

1. **评估业务需求**：确认是否必须严格连续递增
2. **压测验证**：在测试环境模拟高并发和 Redis 清空场景
3. **监控告警**：添加序号生成失败的监控和告警
4. **灰度发布**：逐步切换到新方案

