<?php
// +----------------------------------------------------------------------
// | 档期统计口径回归测试（稀疏存储 / 非不可接即可用 / 过期锁归回可用）
// +----------------------------------------------------------------------
// | 说明：项目未安装 phpunit，沿用轻量断言 + 源码扫描风格。
// | 执行：php tests/regression/ScheduleStatsConsistencyTest.php
// +----------------------------------------------------------------------

declare(strict_types=1);

use app\common\model\schedule\Schedule;
use app\common\service\ScheduleStatsService;

require __DIR__ . '/../../vendor/autoload.php';

final class ScheduleStatsConsistencyTest
{
    private int $assertions = 0;

    private int $now = 1764547200; // 2026-12-01 00:00:00 UTC+8

    public function run(): void
    {
        $this->testSparseDefaultAvailable();
        $this->testOnlyUnavailableExcluded();
        $this->testExpiredLockFallsBackToAvailable();
        $this->testMultiSourceOverlapDeduplicated();
        $this->testBoundaries();
        $this->testAllCallersUseStatsService();

        echo 'OK - ' . $this->assertions . " assertions\n";
    }

    /**
     * 场景 1：5 位在职人员 × 30 天，0 条记录 → 全部可约
     */
    private function testSparseDefaultAvailable(): void
    {
        $stats = ScheduleStatsService::summarizeSparseSlots(5, 30, [], [], [], $this->now);

        $this->assertSame(150, $stats['calendar_total'], '无记录时日历总格应为 5×30');
        $this->assertSame(150, $stats['total'], '无记录时可用总档期应为 150');
        $this->assertSame(150, $stats['available'], '无记录时可用余量应为 150');
        $this->assertSame(0, $stats['occupied'], '无记录时占用应为 0');
        $this->assertSame(0, $stats['unavailable'], '无记录时不可接应为 0');
        $this->assertSame(0.0, $stats['booking_rate'], '无记录时占用率应为 0');
    }

    /**
     * 场景 2：只排除标明不可接的日期
     */
    private function testOnlyUnavailableExcluded(): void
    {
        $scheduleMap = [];

        for ($i = 1; $i <= 3; $i++) {
            $scheduleMap[1][$this->date($i)] = ['status' => Schedule::STATUS_UNAVAILABLE, 'lock_expire_time' => 0];
        }
        for ($i = 1; $i <= 10; $i++) {
            $scheduleMap[2][$this->date($i)] = ['status' => Schedule::STATUS_BOOKED, 'lock_expire_time' => 0];
        }
        for ($i = 1; $i <= 2; $i++) {
            $scheduleMap[3][$this->date($i)] = ['status' => Schedule::STATUS_RESERVED, 'lock_expire_time' => 0];
        }

        $stats = ScheduleStatsService::summarizeSparseSlots(5, 30, $scheduleMap, [], [], $this->now);

        $this->assertSame(150, $stats['calendar_total'], '日历总格仍为 150');
        $this->assertSame(3, $stats['unavailable'], '仅 3 天不可接');
        $this->assertSame(147, $stats['total'], '可用总档期应为 150-3');
        $this->assertSame(12, $stats['occupied'], '10 已订 + 2 预留 = 12 已占');
        $this->assertSame(135, $stats['available'], '可用余量应为 147-12');
        $this->assertSame(
            $stats['total'],
            $stats['available'] + $stats['occupied'],
            '恒等式：可用总档期 = 可约余量 + 已占'
        );
    }

    /**
     * 场景 3：过期临时锁归回可用，有效锁按视角决定是否占用
     */
    private function testExpiredLockFallsBackToAvailable(): void
    {
        $expired = ['status' => Schedule::STATUS_LOCKED, 'lock_expire_time' => $this->now - 60];
        $active = ['status' => Schedule::STATUS_LOCKED, 'lock_expire_time' => $this->now + 600];

        $this->assertSame(
            'available',
            ScheduleStatsService::classifySlot($expired, false, false, $this->now, true),
            '过期临时锁必须归回可用'
        );
        $this->assertSame(
            'locked',
            ScheduleStatsService::classifySlot($active, false, false, $this->now, true),
            '有效临时锁在后台视角计为占用'
        );
        $this->assertSame(
            'available',
            ScheduleStatsService::classifySlot($active, false, false, $this->now, false),
            '有效临时锁在服务人员视角不计占用'
        );

        $scheduleMap = [
            1 => [
                $this->date(1) => $expired,
                $this->date(2) => $expired,
            ],
            2 => [
                $this->date(1) => $active,
            ],
        ];

        $occupiedView = ScheduleStatsService::summarizeSparseSlots(5, 30, $scheduleMap, [], [], $this->now, true);
        $this->assertSame(1, $occupiedView['locked'], '两条过期锁不计入，有效锁仅 1 条');
        $this->assertSame(1, $occupiedView['occupied'], '过期锁不占用档期');
        $this->assertSame(149, $occupiedView['available'], '过期锁归回可用：150-1');

        $staffView = ScheduleStatsService::summarizeSparseSlots(5, 30, $scheduleMap, [], [], $this->now, false);
        $this->assertSame(0, $staffView['locked'], '服务人员视角有效锁也不计入占用');
        $this->assertSame(150, $staffView['available'], '服务人员视角全部可约');
    }

    /**
     * 场景 4：同一 (staff_id, date) 多来源重叠只计 1 次占用
     */
    private function testMultiSourceOverlapDeduplicated(): void
    {
        $date = $this->date(1);
        $scheduleMap = [1 => [$date => ['status' => Schedule::STATUS_BOOKED, 'lock_expire_time' => 0]]];
        $manualMap = [1 => [$date => true]];
        $paidOrderMap = [1 => [$date => true]];

        $stats = ScheduleStatsService::summarizeSparseSlots(1, 1, $scheduleMap, $paidOrderMap, $manualMap, $this->now);

        $this->assertSame(1, $stats['occupied'], '多来源重叠只计 1 天占用');
        $this->assertSame(0, $stats['available'], '唯一档期被占后无余量');
        $this->assertSame(100.0, $stats['booking_rate'], '占用率夹在 100');
    }

    /**
     * 场景 5：零值与溢出边界
     */
    private function testBoundaries(): void
    {
        $empty = ScheduleStatsService::summarizeSparseSlots(0, 30, [], [], [], $this->now);
        $this->assertSame(0, $empty['total'], '零人员时可用总档期为 0');
        $this->assertSame(0, $empty['available'], '零人员时可约余量为 0');
        $this->assertSame(0.0, $empty['booking_rate'], '零人员时不得除零');

        $zeroDays = ScheduleStatsService::summarizeSparseSlots(5, 0, [], [], [], $this->now);
        $this->assertSame(0, $zeroDays['calendar_total'], '零天数时日历总格为 0');
        $this->assertSame(0.0, $zeroDays['booking_rate'], '零天数时不得除零');

        $over = ScheduleStatsService::summarizeSparseSlots(1, 1, [
            1 => [
                $this->date(1) => ['status' => Schedule::STATUS_BOOKED, 'lock_expire_time' => 0],
                $this->date(2) => ['status' => Schedule::STATUS_BOOKED, 'lock_expire_time' => 0],
            ],
        ], [], [], $this->now);
        $this->assertSame(2, $over['occupied'], '占用可超过窗口总格（脏数据）');
        $this->assertSame(0, $over['available'], '占用超过总量时可约余量夹为 0');
        $this->assertSame(100.0, $over['booking_rate'], '占用率夹为 100');

        $range = ScheduleStatsService::getRangeCapacityStats([], '2026-12-01', '2026-12-31', $this->now);
        $this->assertSame(0, $range['total'], '空人员列表返回全 0 结构');
        $this->assertSame(0, $range['available'], '空人员列表可约余量为 0');
    }

    /**
     * 场景 6：全栈源码接入断言
     */
    private function testAllCallersUseStatsService(): void
    {
        $callers = [
            'app/adminapi/logic/dashboard/DashboardLogic.php',
            'app/adminapi/logic/schedule/ScheduleLogic.php',
            'app/api/logic/StaffCenterLogic.php',
            'app/common/service/StaffTeamWorkbenchService.php',
        ];

        foreach ($callers as $caller) {
            $this->assertContains(
                'ScheduleStatsService',
                $this->readSource($caller),
                $caller . ' 必须接入统一档期统计口径'
            );
        }

        $scheduleLogic = $this->readSource('app/adminapi/logic/schedule/ScheduleLogic.php');
        $this->assertNotContains(
            "where('status', Schedule::STATUS_AVAILABLE)->count()",
            $scheduleLogic,
            '档期统计不得再直接按 status=可预约 计数'
        );
    }

    private function date(int $dayOffset): string
    {
        return date('Y-m-d', $this->now + ($dayOffset - 1) * 86400);
    }

    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relativePath;
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('无法读取文件：' . $path);
        }
        return $contents;
    }

    private function assertSame(mixed $expected, mixed $actual, string $message): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            throw new RuntimeException(
                $message . '，期望 ' . var_export($expected, true) . '，实际 ' . var_export($actual, true)
            );
        }
    }

    private function assertContains(string $needle, string $haystack, string $message): void
    {
        $this->assertions++;
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException($message . '，缺少片段：' . $needle);
        }
    }

    private function assertNotContains(string $needle, string $haystack, string $message): void
    {
        $this->assertions++;
        if (str_contains($haystack, $needle)) {
            throw new RuntimeException($message . '，不应包含片段：' . $needle);
        }
    }
}

try {
    (new ScheduleStatsConsistencyTest())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL - ' . $e->getMessage() . "\n");
    exit(1);
}
