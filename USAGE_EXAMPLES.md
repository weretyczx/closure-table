# 流水号生成器使用示例

## 快速开始

### 1. 安装配置

```php
// config/app.php 添加配置
'machine_id' => env('MACHINE_ID', 1), // 机器ID，用于分布式部署
```

```bash
# .env 文件添加
MACHINE_ID=1  # 每台服务器设置不同的ID (1-1023)
```

### 2. 基本使用

```php
use App\Services\SNSequenceGenerator;

class ProxyOrderController extends Controller
{
    protected $snGenerator;

    public function __construct(SNSequenceGenerator $snGenerator)
    {
        $this->snGenerator = $snGenerator;
    }

    public function createOrder()
    {
        // 生成订单号
        $orderSN = $this->snGenerator->generateOrderSN('PO');

        // 创建订单
        $order = ProxyOrder::create([
            'sn' => $orderSN,
            // ... 其他字段
        ]);

        return response()->json(['order_sn' => $orderSN]);
    }
}
```

---

## 各方案使用示例

### 方案1：分布式锁方案（适合需要严格连续序号）

```php
// 生成格式：PO20231105000001
public function generateOrderSN()
{
    $datePrefix = date('Ymd'); // 20231105

    // 使用分布式锁获取序号
    $sequence = $this->snGenerator->getNextSNWithLock($datePrefix);

    // 格式化为6位序号
    $sn = 'PO' . $datePrefix . str_pad($sequence, 6, '0', STR_PAD_LEFT);

    return $sn; // PO20231105000001
}
```

**优点**：
- ✅ 严格连续递增：000001, 000002, 000003...
- ✅ 序号格式简洁
- ✅ 可控长度

**缺点**：
- ❌ 依赖 Redis，Redis 重启需要查询数据库
- ❌ 分布式锁有轻微性能开销

**适用场景**：对账、报表等需要严格连续性的业务

---

### 方案2：号段模式（适合高并发场景）

```php
// 生成格式：PO20231105001234
public function generateOrderSN()
{
    $datePrefix = date('Ymd');

    // 使用号段模式，每次预分配1000个号
    $sequence = $this->snGenerator->getNextSNWithSegment($datePrefix, 1000);

    $sn = 'PO' . $datePrefix . str_pad($sequence, 6, '0', STR_PAD_LEFT);

    return $sn;
}
```

**优点**：
- ✅ 极高性能：1000个请求只查询1次数据库
- ✅ 基本连续（可能有小段跳跃）
- ✅ 减少数据库压力

**缺点**：
- ⚠️ 序号可能不完全连续（服务重启时号段作废）
- ❌ 仍依赖 Redis

**性能对比**：
- 方案1：每次 Redis miss 查询 DB，QPS 约 1000-2000
- 方案2：1000次只查询1次 DB，QPS 约 10000+

**适用场景**：电商订单、秒杀等高并发场景

---

### 方案3A：时间戳无状态方案（完全无状态）

```php
// 生成格式：PO20231105143025123456 (20位数字)
public function generateOrderSN()
{
    $sn = $this->snGenerator->getStatelessSNWithTimestamp();

    return 'PO' . $sn; // PO20231105143025123456
}
```

**格式说明**：
- `20231105`：日期 (8位)
- `143025`：时间 HH:MM:SS (6位)
- `123`：毫秒 (3位)
- `456`：随机数 (3位)

**优点**：
- ✅ **完全无状态**，不依赖任何外部存储
- ✅ **性能最高**，无需任何 I/O 操作
- ✅ Redis 宕机/重启完全不影响
- ✅ 天然按时间排序
- ✅ 可以反推生成时间

**缺点**：
- ⚠️ 序号较长 (20位)
- ⚠️ 极端高并发下有微小重复概率（同一毫秒 + 同一随机数）

**碰撞概率**：
- 同一毫秒生成1000个号，重复概率 ≈ 1/1000
- 可通过增加随机数位数降低概率

**适用场景**：大部分业务场景，特别是分布式系统

---

### 方案3B：雪花算法（Snowflake）

```php
// 生成格式：PO1234567890123456789 (长整型ID)
public function generateOrderSN()
{
    $snowflakeId = $this->snGenerator->getStatelessSNWithSnowflake();

    return 'PO' . $snowflakeId;
}
```

**格式说明**（64位二进制）：
- 41位时间戳（毫秒级）
- 10位机器ID
- 12位序列号（同一毫秒内的递增序列）

**优点**：
- ✅ 工业级方案（Twitter、美团等使用）
- ✅ 全局唯一
- ✅ 趋势递增
- ✅ 支持分布式部署（通过机器ID）

**配置机器ID**：
```bash
# .env
MACHINE_ID=1  # 服务器1
MACHINE_ID=2  # 服务器2
# ... 最多1024台
```

**适用场景**：大型分布式系统、微服务架构

---

### 方案4：混合模式（★ 推荐方案）

```php
// 生成格式：PO20231105143025123-01 (带分隔符)
public function generateOrderSN()
{
    $sn = $this->snGenerator->getHybridSNReadable();

    return 'PO' . $sn; // PO20231105-143025123-01
}

// 或无分隔符格式：PO2023110514302512301 (20位)
public function generateOrderSNCompact()
{
    $sn = $this->snGenerator->getHybridSN();

    return 'PO' . $sn; // PO2023110514302512301
}
```

**格式说明**：
- `20231105`：日期
- `143025123`：时间+毫秒
- `01`：同一毫秒内的递增序号（00-99）

**优点**：
- ✅ 保留日期可读性（方便人工识别）
- ✅ **基本无状态**（仅同一毫秒内使用 Redis 递增）
- ✅ 性能极高（Redis 仅用于极端并发）
- ✅ Redis 宕机时自动降级为随机数
- ✅ 序号基本有序

**Redis 降级逻辑**：
```php
try {
    $microSeq = Cache::increment($microKey, 1);
} catch (\Exception $e) {
    // Redis 不可用时，使用随机数（0-99）
    $microSeq = mt_rand(0, 99);
}
```

**性能特点**：
- 正常情况：利用 Redis 保证同一毫秒内唯一
- Redis 故障：自动降级为随机数，仍能正常工作
- 最大并发：同一毫秒最多100个请求保证唯一

**适用场景**：**推荐大部分业务使用**，平衡了可读性、性能和可靠性

---

## 方案选择指南

### 根据业务需求选择

```php
// 1️⃣ 财务对账、需要严格连续
$sn = $this->snGenerator->getNextSNWithLock($datePrefix);

// 2️⃣ 电商高并发、可接受小段跳跃
$sn = $this->snGenerator->getNextSNWithSegment($datePrefix, 1000);

// 3️⃣ 分布式系统、追求无状态
$sn = $this->snGenerator->getHybridSN(); // 推荐

// 4️⃣ 微服务架构、全局唯一ID
$sn = $this->snGenerator->getStatelessSNWithSnowflake();
```

### 根据性能要求选择

| QPS需求 | 推荐方案 |
|---------|---------|
| < 1000 | 方案1（分布式锁） |
| 1000 - 5000 | 方案2（号段模式） |
| 5000 - 10000 | 方案4（混合模式） |
| > 10000 | 方案3（时间戳/雪花算法） |

---

## 压力测试

### 测试各方案性能

```php
use App\Services\SNSequenceGenerator;

Route::get('/test-sn-performance', function (SNSequenceGenerator $generator) {

    $results = [];

    // 测试方案1：分布式锁
    $results['lock'] = $generator->stressTest('getNextSNWithLock', 100);

    // 测试方案2：号段模式
    $results['segment'] = $generator->stressTest('getNextSNWithSegment', 100);

    // 测试方案3：时间戳
    $results['timestamp'] = $generator->stressTest('getStatelessSNWithTimestamp', 100);

    // 测试方案4：混合模式
    $results['hybrid'] = $generator->stressTest('getHybridSN', 100);

    return response()->json($results);
});
```

### 测试结果示例

```json
{
  "lock": {
    "method": "getNextSNWithLock",
    "concurrent": 100,
    "duration": "0.523s",
    "avg_time": "5.23ms",
    "duplicates": 0,
    "success_rate": "100%"
  },
  "segment": {
    "method": "getNextSNWithSegment",
    "concurrent": 100,
    "duration": "0.245s",
    "avg_time": "2.45ms",
    "duplicates": 0,
    "success_rate": "100%"
  },
  "timestamp": {
    "method": "getStatelessSNWithTimestamp",
    "concurrent": 100,
    "duration": "0.012s",
    "avg_time": "0.12ms",
    "duplicates": 0,
    "success_rate": "100%"
  },
  "hybrid": {
    "method": "getHybridSN",
    "concurrent": 100,
    "duration": "0.089s",
    "avg_time": "0.89ms",
    "duplicates": 0,
    "success_rate": "100%"
  }
}
```

---

## 迁移指南

### 从旧方案迁移到新方案

```php
class ProxyOrderController extends Controller
{
    // 旧代码
    public function getNextSNSequenceOld($fullPrefix)
    {
        $cacheKey = "proxy_order_sn:{$fullPrefix}";
        $newSeq = Cache::increment($cacheKey, 1);

        if ($newSeq == 1) {
            // ... 查询数据库 ...
        }

        return $newSeq;
    }

    // 新代码 - 直接替换
    public function getNextSNSequence($fullPrefix)
    {
        $generator = new SNSequenceGenerator();

        // 方案1：保持原有逻辑，只是加了锁
        return $generator->getNextSNWithLock($fullPrefix);

        // 或者，推荐使用混合模式
        // return $generator->getHybridSN($fullPrefix);
    }

    // 完整示例
    public function createOrder()
    {
        $generator = new SNSequenceGenerator();

        // 生成订单号
        $orderSN = $generator->generateOrderSN('PO');

        // 创建订单
        $order = ProxyOrder::create([
            'sn' => $orderSN,
            // ...
        ]);

        return $order;
    }
}
```

### 灰度发布建议

```php
// 1. 先在配置中添加开关
// config/order.php
'use_new_sn_generator' => env('USE_NEW_SN_GENERATOR', false),

// 2. 代码中兼容新旧方案
public function generateOrderSN()
{
    if (config('order.use_new_sn_generator')) {
        // 新方案
        return app(SNSequenceGenerator::class)->generateOrderSN('PO');
    } else {
        // 旧方案
        $datePrefix = date('Ymd');
        $seq = $this->getNextSNSequenceOld($datePrefix);
        return 'PO' . $datePrefix . str_pad($seq, 6, '0', STR_PAD_LEFT);
    }
}

// 3. 分步开启
// .env
USE_NEW_SN_GENERATOR=false  # 第一步：部署代码，开关关闭
USE_NEW_SN_GENERATOR=true   # 第二步：小流量测试，开关打开
                              # 第三步：观察一段时间，全量开启
```

---

## 监控和告警

### 添加监控指标

```php
use Illuminate\Support\Facades\Log;

public function generateOrderSN()
{
    $startTime = microtime(true);

    try {
        $sn = $this->snGenerator->generateOrderSN('PO');

        // 记录性能指标
        $duration = microtime(true) - $startTime;
        if ($duration > 0.1) { // 超过100ms告警
            Log::warning('SN generation slow', [
                'duration' => $duration,
                'sn' => $sn
            ]);
        }

        return $sn;

    } catch (\Exception $e) {
        Log::error('SN generation failed', [
            'error' => $e->getMessage()
        ]);

        // 降级方案：使用纯时间戳
        return 'PO' . date('YmdHis') . mt_rand(1000, 9999);
    }
}
```

---

## 常见问题

### Q1: 如何保证分布式环境下的唯一性？

**A:**
- **方案3B（雪花算法）**：每台服务器配置不同的 `MACHINE_ID`
- **方案4（混合模式）**：时间戳 + 毫秒已经基本保证唯一，极端情况使用 Redis 递增

### Q2: Redis 宕机怎么办？

**A:**
- **方案1、2**：会降级到数据库查询（性能下降但仍可用）
- **方案3、4**：完全不受影响（推荐）

### Q3: 如何处理时钟回拨？

**A:**
```php
// 在 Snowflake 方案中添加时钟回拨检测
protected $lastTimestamp = 0;

public function getStatelessSNWithSnowflake($prefix = '')
{
    $timestamp = intval(microtime(true) * 1000);

    // 检测时钟回拨
    if ($timestamp < $this->lastTimestamp) {
        throw new \Exception('Clock moved backwards!');
    }

    $this->lastTimestamp = $timestamp;

    // ... 生成ID
}
```

### Q4: 如何自定义格式？

**A:**
```php
// 自定义前缀和格式
public function generateCustomSN($type = 'ORDER')
{
    $date = date('Ymd');
    $sn = $this->snGenerator->getHybridSN();

    // ORDER-20231105-143025123-01
    return sprintf('%s-%s', $type, $sn);
}
```

---

## 总结

### 最佳实践推荐

🌟 **通用推荐**：方案4（混合模式）
- 平衡了性能、可靠性和可读性
- Redis 宕机自动降级
- 适合大部分业务场景

🚀 **高并发场景**：方案2（号段模式）或方案3（雪花算法）
- 每秒万级以上请求
- 分布式部署

📊 **财务业务**：方案1（分布式锁）
- 需要严格连续递增
- 对性能要求不高

